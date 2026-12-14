<?php

use Swoole\Coroutine;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

/**
 * A Symfony kernel without bundles, so the runtime can pool cloned instances.
 */
final class FixtureKernel extends Kernel
{
    public static int $requests = 0;
    public static int $terminated = 0;
    /** @var list<\stdClass>|null */
    private static ?array $liveObjects = null;

    public function registerBundles(): iterable
    {
        return [];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__);
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        $this->boot();
        ++self::$requests;
        // Each pooled kernel owns a separate container.
        $kernelId = (string) spl_object_id($this->getContainer());

        switch ($request->getPathInfo()) {
            case '/sleep':
                $start = microtime(true);
                // Hooked by SWOOLE_HOOK_ALL: yields to other requests while waiting.
                usleep(1000 * $request->query->getInt('ms', 500));

                return new JsonResponse([
                    'pid' => getmypid(),
                    'kernel' => $kernelId,
                    'coroutine' => class_exists(Coroutine::class) ? Coroutine::getCid() : -1,
                    'start' => $start,
                    'end' => microtime(true),
                ]);
            case '/static-file':
                // Process-wide state held across a file read, as Symfony's config
                // loaders do: concurrent requests must never observe it.
                static $reading = false;
                if ($reading) {
                    return new Response('interleaved', 409);
                }
                $reading = true;
                try {
                    for ($i = 0; $i < 20; ++$i) {
                        file_get_contents(__DIR__.'/assets/test.css');
                    }
                } finally {
                    $reading = false;
                }

                return new Response('ok');
            case '/content-type':
                $response = new Response('typed');
                $response->headers->remove('Content-Type');
                if ($request->query->has('type')) {
                    $response->headers->set('Content-Type', $request->query->get('type'));
                }

                return $response;
            case '/hooks':
                return new JsonResponse(['flags' => class_exists(\Swoole\Runtime::class) ? \Swoole\Runtime::getHookFlags() : 0]);
            case '/text':
                return new Response(str_repeat("Compressible text.\n", 200), 200, ['Content-Type' => 'text/plain']);
            case '/stream-large':
                // 5 MiB in one echo: more than Swoole's 4 MiB output buffer.
                return new StreamedResponse(static function (): void {
                    echo str_repeat('x', 5 * 1024 * 1024);
                }, 200, ['Content-Type' => 'application/octet-stream']);
            case '/stream':
                return new StreamedResponse(static function (): void {
                    foreach (['one', 'two', 'three'] as $chunk) {
                        echo $chunk, "\n";
                        flush();
                    }
                }, 200, ['Content-Type' => 'text/plain']);
            case '/upload':
                return new JsonResponse([
                    'post' => $request->request->all(),
                    'content' => $request->getContent(),
                    'files' => array_map(static fn ($file) => $file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile ? [
                        'error' => $file->getError(),
                        'size' => $file->isValid() ? $file->getSize() : 0,
                        'valid' => $file->isValid(),
                    ] : null, $request->files->all()),
                ]);
            case '/fail':
                throw new \RuntimeException('Fixture failure');
            case '/session':
                return $this->session($request, $type);
            case '/gc-roots':
                // Like a pooled kernel's services, these objects live on and are touched
                // by every request, which puts each of them in the garbage collector's
                // root buffer until the next collection.
                self::$liveObjects ??= array_map(static fn (int $i): \stdClass => new \stdClass(), range(1, 6000));
                foreach (self::$liveObjects as $object) {
                    $touched = $object;
                }

                return new Response('', 200, ['X-Gc-Runs' => (string) gc_status()['runs']]);
        }

        $response = new Response('PHP fallback', 200, [
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'private, no-store',
            'X-Worker-Pid' => (string) getmypid(),
            'X-Kernel' => $kernelId,
            'X-Worker-Requests' => (string) self::$requests,
            'X-Terminated' => (string) self::$terminated,
            'X-Request-Uri' => $request->getRequestUri(),
            'X-Client-Ip' => $request->getClientIp(),
            'X-Multi' => ['one', 'two'],
            'X-Scheme' => $request->getScheme(),
            'X-Port' => (string) $request->getPort(),
            'X-Request-Method' => $request->getMethod(),
            'X-Request-Body' => $request->getContent(),
            'X-Swoole-Leak' => implode(',', preg_grep('/^x-swoole-/', array_keys($request->headers->all()))) ?: 'none',
            'X-Runtime-Mode' => var_export($this->container->getParameter('kernel.runtime_mode.web'), true).'/'.var_export($this->container->getParameter('kernel.runtime_mode.worker'), true),
        ]);
        $response->headers->setCookie(Cookie::create('first', '1'));
        $response->headers->setCookie(Cookie::create('second', '2'));

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        ++self::$terminated;
    }

    private function session(Request $request, int $type): Response
    {
        // Exercise Symfony's actual session listener and native storage.
        $listener = new class(null, false, ['cookie_secure' => false]) extends AbstractSessionListener {
            protected function getSession(): ?SessionInterface
            {
                return new Session(new NativeSessionStorage(['cookie_secure' => false]));
            }
        };
        $listener->onKernelRequest(new RequestEvent($this, $request, $type));
        $session = $request->getSession();
        $visits = $session->get('visits', 0) + 1;
        $session->set('visits', $visits);
        $response = new Response((string) $visits);
        $listener->onKernelResponse(new ResponseEvent($this, $request, $type, $response));
        $listener->reset();

        return $response;
    }
}

return static fn (array $context) => new FixtureKernel('prod', false);
