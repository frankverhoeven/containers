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
    private int $size;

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
        $this->size = $size;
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

    /**
     * Puts a fresh copy in place of a kernel whose services may be left mid-operation,
     * such as a connection whose query was cancelled.
     */
    public function replace(HttpKernelInterface $kernel): void
    {
        if ($kernel instanceof KernelInterface) {
            try {
                // A cloned Symfony kernel starts unbooted with a container of its own.
                $fresh = clone $kernel;
                $fresh->boot();
            } catch (\Throwable $exception) {
                error_log(\sprintf('Could not replace a kernel, keeping it: %s', $exception));
                $this->release($kernel);

                return;
            }

            try {
                // Closes the old kernel's connections now instead of whenever its
                // container is garbage collected.
                $kernel->shutdown();
            } catch (\Throwable $exception) {
                error_log(\sprintf('Could not shut down a replaced kernel: %s', $exception));
            }
            $kernel = $fresh;
        }

        $this->release($kernel);
    }

    public function size(): int
    {
        return $this->size;
    }

    public function idle(): int
    {
        return null === $this->channel ? \count($this->idle) : $this->channel->length();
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
