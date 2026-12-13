<?php

declare(strict_types=1);

namespace SwooleRuntime;

use Swoole\Coroutine\Channel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Independent application instances for one worker process.
 *
 * Every kernel has its own container, so request-scoped services (request stack,
 * security token, entity manager and database connection, Twig, ...) are never
 * shared. A request checks one kernel out for its whole lifetime, including
 * kernel.terminate, so concurrent coroutines never touch the same services.
 */
final class KernelPool
{
    private ?Channel $channel = null;

    /** @var list<HttpKernelInterface> */
    private array $idle = [];

    public function __construct(HttpKernelInterface $application, int $size, bool $coroutines)
    {
        if ($size > 1 && !$application instanceof KernelInterface) {
            // Only a Symfony kernel can be cloned into an independent instance; other
            // applications are shared, so their requests wait for each other.
            error_log(\sprintf('Swoole serves %s one request at a time per worker: only a Symfony kernel can be pooled.', get_debug_type($application)));
            $size = 1;
        }
        if ($coroutines) {
            $this->channel = new Channel($size);
        }

        // Clone before booting: a cloned Symfony kernel starts unbooted with its own container.
        $kernels = [$application];
        for ($i = 1; $i < $size; ++$i) {
            $kernels[] = clone $application;
        }

        // Boot sequentially so debug-mode cache rebuilds never race; the channel
        // makes early requests wait for the first booted kernel instead of failing.
        foreach ($kernels as $kernel) {
            if ($kernel instanceof KernelInterface) {
                $kernel->boot();
            }
            $this->release($kernel);
        }
    }

    public function acquire(): HttpKernelInterface
    {
        if (null === $this->channel) {
            return array_pop($this->idle) ?? throw new \LogicException('No idle kernel; requests must not overlap without coroutines.');
        }

        $kernel = $this->channel->pop();
        if (!$kernel instanceof HttpKernelInterface) {
            throw new \RuntimeException('The kernel pool is closed.');
        }

        return $kernel;
    }

    public function release(HttpKernelInterface $kernel): void
    {
        if (null === $this->channel) {
            $this->idle[] = $kernel;

            return;
        }

        $this->channel->push($kernel);
    }
}
