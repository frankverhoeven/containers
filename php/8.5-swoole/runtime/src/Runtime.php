<?php

declare(strict_types=1);

namespace SwooleRuntime;

use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Runtime\RunnerInterface;
use Symfony\Component\Runtime\SymfonyRuntime;

/**
 * Serves an HttpKernel application from a Swoole HTTP server.
 *
 * Selected only for HTTP startup (see worker.php); bin/console keeps the default runtime.
 */
final class Runtime extends SymfonyRuntime
{
    public function getRunner(?object $application): RunnerInterface
    {
        if ($application instanceof HttpKernelInterface) {
            return new KernelPoolRunner($application, Config::fromEnvironment());
        }

        return parent::getRunner($application);
    }
}
