<?php

declare(strict_types=1);

// Scope runtime selection to HTTP startup so bin/console keeps its normal runtime.
spl_autoload_register(static function (string $class): void {
    $prefix = 'SwooleRuntime\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($file)) {
        require $file;
    }
}, true, true);

$entrypoint = getenv('SWOOLE_ENTRYPOINT') ?: '/app/public/index.php';
$autoloadRuntime = dirname($entrypoint, 2).'/vendor/autoload_runtime.php';
if (!is_file($entrypoint) || !is_file($autoloadRuntime)) {
    fwrite(STDERR, sprintf("Swoole requires %s and %s.\n", $entrypoint, $autoloadRuntime));
    exit(1);
}

$_SERVER['APP_RUNTIME'] = $_ENV['APP_RUNTIME'] = SwooleRuntime\Runtime::class;
// Swoole runs under the CLI SAPI; tell Symfony it serves web requests in a long-lived
// worker, as FrankenPHP's worker mode does (error pages, profiler logs, dumps).
$_SERVER['APP_RUNTIME_MODE'] = $_ENV['APP_RUNTIME_MODE'] = $_SERVER['APP_RUNTIME_MODE'] ?? $_ENV['APP_RUNTIME_MODE'] ?? (getenv('APP_RUNTIME_MODE') ?: 'web=1&worker=1');
// The runtime re-includes SCRIPT_FILENAME to obtain the application factory.
$_SERVER['SCRIPT_FILENAME'] = $entrypoint;
$_SERVER['SCRIPT_NAME'] = '/'.basename($entrypoint);

require $entrypoint;
