<?php

declare(strict_types=1);

namespace SwooleRuntime;

/**
 * Server settings read from the environment once, before the Swoole master starts.
 */
final readonly class Config
{
    /**
     * @param list<string> $watch
     */
    private function __construct(
        public int $workers,
        public int $kernels,
        public bool $coroutines,
        public int $maxRequests,
        public int $maxWaitTime,
        public int $maxRequestBody,
        public float $requestTimeout,
        public string $socket,
        public string $entrypoint,
        public array $watch,
        public string $watchMode,
        public int $watchInterval,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $coroutines = self::boolean('SWOOLE_COROUTINES', true);
        $watchMode = self::string('SWOOLE_WATCH_MODE', 'auto');
        if (!\in_array($watchMode, ['auto', 'inotify', 'poll'], true)) {
            throw new \InvalidArgumentException('SWOOLE_WATCH_MODE must be auto, inotify or poll.');
        }

        return new self(
            workers: self::integer('SWOOLE_WORKERS', 2, 1),
            // Without coroutines a worker handles one request at a time, so one kernel suffices.
            kernels: $coroutines ? self::integer('SWOOLE_KERNELS', 4, 1) : 1,
            coroutines: $coroutines,
            maxRequests: self::integer('SWOOLE_MAX_REQUESTS', 1000, 0),
            maxWaitTime: self::integer('SWOOLE_MAX_WAIT_TIME', 10, 1),
            maxRequestBody: self::integer('SWOOLE_MAX_REQUEST_BODY', 128 * 1024 * 1024, 1),
            // The CLI SAPI ignores max_execution_time; this takes its place. PHP's default.
            requestTimeout: self::number('SWOOLE_REQUEST_TIMEOUT', 30),
            socket: self::string('SWOOLE_SOCKET', '/tmp/swoole.sock'),
            entrypoint: self::string('SWOOLE_ENTRYPOINT', '/app/public/index.php'),
            watch: array_values(array_filter(preg_split('/\s+/', self::string('SWOOLE_WATCH', '')) ?: [])),
            watchMode: $watchMode,
            watchInterval: self::integer('SWOOLE_WATCH_INTERVAL', 500, 50),
        );
    }

    private static function string(string $name, string $default): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return \is_string($value) && '' !== trim($value) ? trim($value) : $default;
    }

    private static function integer(string $name, int $default, int $min): int
    {
        $value = filter_var(self::string($name, (string) $default), \FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]]);
        if (false === $value) {
            throw new \InvalidArgumentException(\sprintf('%s must be an integer of at least %d.', $name, $min));
        }

        return $value;
    }

    private static function number(string $name, float $default): float
    {
        $value = filter_var(self::string($name, (string) $default), \FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0]]);
        if (false === $value) {
            throw new \InvalidArgumentException(\sprintf('%s must be a number of at least 0.', $name));
        }

        return $value;
    }

    private static function boolean(string $name, bool $default): bool
    {
        $value = filter_var(self::string($name, $default ? '1' : '0'), \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
        if (null === $value) {
            throw new \InvalidArgumentException(\sprintf('%s must be a boolean.', $name));
        }

        return $value;
    }
}
