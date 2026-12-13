<?php

declare(strict_types=1);

namespace SwooleRuntime;

use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;
use Swoole\Process;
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
        if (null === $this->pool || null === $this->bridge) {
            $swooleResponse->status(503);
            $swooleResponse->end('Service Unavailable');

            return;
        }

        $kernel = $this->pool->acquire();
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
                $request = $response = null;
                $this->pool->release($kernel);
            }
        }

        // Like Symfony's worker runners: collect cycles between requests, not during one.
        if (($gc = gc_status())['roots'] >= $gc['threshold'] / 2) {
            gc_collect_cycles();
        }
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
