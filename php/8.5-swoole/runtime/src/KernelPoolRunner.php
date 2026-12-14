<?php

declare(strict_types=1);

namespace SwooleRuntime;

use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;
use Swoole\Process;
use Swoole\Timer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Runtime\RunnerInterface;

/**
 * Runs a Swoole HTTP server on a Unix socket behind Caddy.
 *
 * With coroutines every request runs in its own coroutine and checks out a whole
 * kernel from the worker's pool, so I/O waits (PostgreSQL, Redis, HTTP, files)
 * let other requests proceed without sharing any container service.
 */
final class KernelPoolRunner implements RunnerInterface
{
    /**
     * Network I/O (PostgreSQL, Redis, HTTP, sockets), sleep and processes yield to
     * other requests. Not hooked:
     *  - local file I/O and stdio: libraries keep process-wide state while they read
     *    files (Symfony's config loaders track the files they load in a static
     *    property while building caches), and a coroutine switch there would let
     *    concurrent requests see each other's state;
     *  - DNS functions (gethostbyname(), dns_get_record(), checkdnsrr()): Swoole runs
     *    them through a helper process that needs a writable ~/.swoole, so they fail
     *    for www-data. They stay blocking, as in any other SAPI.
     */
    private const HOOK_FLAGS = \SWOOLE_HOOK_ALL & ~(\SWOOLE_HOOK_FILE | \SWOOLE_HOOK_STDIO | \SWOOLE_HOOK_NET_FUNCTION);

    /** Set by Caddy only for the healthcheck's own request (see the Caddyfile). */
    private const HEALTH_HEADER = 'x-swoole-health';

    /**
     * Possible roots one request may add before PHP collects in the middle of it.
     * A typical Symfony request adds a few hundred; PHP's threshold starts at 10,001.
     */
    private const GC_REQUEST_ROOTS = 2000;

    private int $workerId = -1;

    private ?KernelPool $pool = null;
    private ?HttpBridge $bridge = null;

    public function __construct(
        private readonly HttpKernelInterface $application,
        private readonly Config $config,
    ) {
    }

    public function run(): int
    {
        if (file_exists($this->config->socket)) {
            unlink($this->config->socket);
        }

        $server = new Server($this->config->socket, 0, \SWOOLE_PROCESS, \SWOOLE_SOCK_UNIX_STREAM);
        $postMaxSize = (int) ini_parse_quantity((string) \ini_get('post_max_size') ?: '8M');
        $server->set([
            'worker_num' => $this->config->workers,
            // Caddy keeps a pool of upstream connections, each pinned to a worker by
            // its connection number. That split concurrent requests evenly in tests
            // with bursts and with mixed long and short requests; round robin piles
            // long requests onto one worker, and the load-based modes (8 to 10) see
            // stale counts during a burst.
            'dispatch_mode' => \SWOOLE_DISPATCH_FDMOD,
            'enable_coroutine' => $this->config->coroutines,
            'hook_flags' => $this->config->coroutines ? self::HOOK_FLAGS : 0,
            'max_request' => $this->config->maxRequests,
            'max_wait_time' => $this->config->maxWaitTime,
            'reload_async' => true,
            // Bodies up to post_max_size stay in memory; larger ones are spooled to
            // disk so HttpBridge can reject them the way PHP does, instead of Swoole
            // closing the connection with a 413.
            'package_max_length' => max($postMaxSize, 2 * 1024 * 1024),
            'upload_max_filesize' => max($this->config->maxRequestBody, $postMaxSize),
            'upload_tmp_dir' => sys_get_temp_dir(),
            'buffer_output_size' => 4 * 1024 * 1024,
            'socket_buffer_size' => 32 * 1024 * 1024,
            'http_compression' => false,
            'http_parse_cookie' => true,
            'http_parse_post' => true,
            'http_parse_files' => true,
            'daemonize' => false,
            'pid_file' => '/tmp/swoole.pid',
            'log_level' => \SWOOLE_LOG_WARNING,
        ]);

        $server->on('workerStart', function (Server $server, int $workerId): void {
            if ($server->taskworker) {
                return;
            }
            $this->workerId = $workerId;
            $this->bridge = new HttpBridge($this->config->entrypoint);
            try {
                $this->pool = new KernelPool($this->application, $this->config->kernels, $this->config->coroutines);
            } catch (\Throwable $exception) {
                error_log(\sprintf('Swoole worker %d failed to boot the application: %s', $workerId, $exception));
                // The manager restarts the worker; pause so a broken deployment does not spin.
                sleep(1);
                Process::kill(getmypid(), \SIGKILL);
            }
        });
        $server->on('request', $this->handle(...));

        if ($this->config->watch) {
            $server->addProcess(FileWatcher::process($server, $this->config));
        }

        return $server->start() ? 0 : 1;
    }

    private function handle(SwooleRequest $swooleRequest, SwooleResponse $swooleResponse): void
    {
        if ('1' === ($swooleRequest->header[self::HEALTH_HEADER] ?? null)) {
            $this->answerHealthcheck($swooleResponse);

            return;
        }

        if (null === $this->pool || null === $this->bridge) {
            $swooleResponse->status(503);
            $swooleResponse->end('Service Unavailable');

            return;
        }

        $kernel = $this->pool->acquire();
        $cancelled = false;
        $timer = $this->startTimeout($swooleRequest, $cancelled);
        $request = $response = null;
        try {
            $this->connectDebugger($swooleRequest);
            $request = $this->bridge->toSymfony($swooleRequest);
            $response = $kernel->handle($request);
            $this->bridge->send($response, $swooleResponse, $request);
        } catch (\Throwable $exception) {
            error_log(\sprintf('Uncaught exception while handling a request: %s', $exception));
            if ($swooleResponse->isWritable()) {
                $swooleResponse->status(500);
                $swooleResponse->header('Content-Type', 'text/plain; charset=UTF-8');
                $swooleResponse->end('Internal Server Error');
            }
        } finally {
            try {
                if ($kernel instanceof TerminableInterface && $request instanceof Request && $response instanceof Response) {
                    $kernel->terminate($request, $response);
                }
            } catch (\Throwable $exception) {
                error_log(\sprintf('Uncaught exception while terminating a request: %s', $exception));
            } finally {
                if (null !== $timer) {
                    Timer::clear($timer);
                }
                $request = $response = null;
                if ($cancelled) {
                    $this->pool->replace($kernel);
                } else {
                    $this->pool->release($kernel);
                }
            }
        }

        // Collect cycles between requests, not during one, like Symfony's worker
        // runners. They collect at half the threshold, which assumes the root buffer
        // empties after each request. Here every pooled kernel leaves its live services
        // in it, so with several kernels that point came after a few requests and each
        // collection walked all of them. Leave room for one request instead.
        if (($gc = gc_status())['roots'] >= $gc['threshold'] - self::GC_REQUEST_ROOTS) {
            gc_collect_cycles();
        }
    }

    /**
     * Bounds the request as max_execution_time does under other SAPIs, as far as
     * coroutines allow: when the time is up and the request waits on I/O (database,
     * Redis, HTTP, sleep), that wait throws, so the application answers with an
     * error and the worker's other requests carry on. Its kernel is replaced
     * afterwards, as its connections may be left mid-query. A request that keeps
     * the CPU busy holds the whole worker and cannot be interrupted.
     */
    private function startTimeout(SwooleRequest $swooleRequest, bool &$cancelled): ?int
    {
        $cid = Coroutine::getCid();
        if (!$this->config->coroutines || $cid < 0 || $this->config->requestTimeout <= 0) {
            return null;
        }

        $timeout = $this->config->requestTimeout;
        $timer = Timer::after((int) ceil($timeout * 1000), static function () use ($cid, $timeout, $swooleRequest, &$cancelled): void {
            // With an exception, cancel() always succeeds: the request throws
            // CanceledException as soon as it resumes, at once from an I/O wait.
            Coroutine::cancel($cid, true);
            $cancelled = true;
            error_log(\sprintf(
                '%s %s exceeded SWOOLE_REQUEST_TIMEOUT (%s s) and was cancelled.',
                $swooleRequest->server['request_method'] ?? 'GET',
                $swooleRequest->server['request_uri'] ?? '/',
                $timeout,
            ));
        });

        return \is_int($timer) ? $timer : null;
    }

    /**
     * Answers the healthcheck without a kernel: it proves that Caddy reaches a booted
     * worker without rendering the application or waiting for a free kernel.
     */
    private function answerHealthcheck(SwooleResponse $swooleResponse): void
    {
        $booted = null !== $this->pool;
        $swooleResponse->status($booted ? 200 : 503);
        $swooleResponse->header('Content-Type', 'application/json');
        $swooleResponse->header('Cache-Control', 'no-store');
        $swooleResponse->end((string) json_encode([
            'status' => $booted ? 'ok' : 'starting',
            'worker' => $this->workerId,
            'pid' => getmypid(),
            // No kernels are booted yet while the worker starts.
            'kernels' => ['size' => $this->pool?->size() ?? 0, 'idle' => $this->pool?->idle() ?? 0],
            'memory' => [
                'usage' => memory_get_usage(true),
                'peak' => memory_get_peak_usage(true),
                'limit' => ini_parse_quantity((string) \ini_get('memory_limit')),
            ],
            'request_timeout' => $this->config->requestTimeout,
            'max_execution_time' => (int) \ini_get('max_execution_time'),
        ]));
    }

    /**
     * Xdebug reads its triggers once per process, so connect per request instead.
     */
    private function connectDebugger(SwooleRequest $request): void
    {
        if (!\extension_loaded('xdebug') || !\function_exists('xdebug_connect_to_client')) {
            return;
        }
        foreach (['XDEBUG_SESSION', 'XDEBUG_TRIGGER', 'XDEBUG_PROFILE'] as $trigger) {
            if (isset($request->cookie[$trigger]) || isset($request->get[$trigger]) || isset($request->header[strtolower(str_replace('_', '-', $trigger))])) {
                xdebug_connect_to_client();

                return;
            }
        }
    }
}
