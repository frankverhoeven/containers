<?php

declare(strict_types=1);

namespace SwooleRuntime;

use Swoole\Http\Server;
use Swoole\Process;

/**
 * Development live reload: restarts the workers when watched files change.
 *
 * Watches with inotify when the extension is loaded and by polling file
 * modification times and sizes, as SWOOLE_WATCH_MODE selects (both in "auto"):
 * file events from host bind mounts do not reach every container runtime, so
 * polling is the fallback. A reload is graceful: in-flight requests finish and
 * new workers boot fresh kernels, so the next request sees the change.
 */
final class FileWatcher
{
    private const QUIET_PERIOD = 0.15;

    /** @var resource|null */
    private $inotify;

    /** @var array<int, string> */
    private array $watchDescriptors = [];

    private string $signature = '';

    private function __construct(private readonly Config $config)
    {
    }

    public static function process(Server $server, Config $config): Process
    {
        return new Process(static function () use ($server, $config): void {
            (new self($config))->watch(static function (string $reason) use ($server): void {
                fwrite(\STDERR, \sprintf("[swoole] %s; reloading workers\n", $reason));
                $server->reload();
            });
        }, false, 0, false);
    }

    /**
     * @param callable(string): void $reload
     */
    private function watch(callable $reload): void
    {
        if ('poll' !== $this->config->watchMode && \extension_loaded('inotify')) {
            $this->inotify = inotify_init() ?: null;
            if (null !== $this->inotify) {
                stream_set_blocking($this->inotify, false);
                foreach ($this->config->watch as $path) {
                    $this->addWatches($path);
                }
            }
        } elseif ('inotify' === $this->config->watchMode) {
            throw new \RuntimeException('SWOOLE_WATCH_MODE=inotify requires the inotify extension.');
        }
        $usePolling = 'inotify' !== $this->config->watchMode;
        $this->signature = $usePolling ? $this->signature() : '';
        fwrite(\STDERR, \sprintf("[swoole] watching %s (%s)\n", implode(', ', $this->config->watch), implode(' + ', array_filter([
            null !== $this->inotify ? 'inotify' : null,
            $usePolling ? \sprintf('polling every %d ms', $this->config->watchInterval) : null,
        ]))));

        $interval = $this->config->watchInterval / 1000;
        $nextPoll = microtime(true) + $interval;
        $changedAt = null;
        $reason = '';
        while (true) {
            $timeout = null !== $changedAt ? self::QUIET_PERIOD : max(0.0, $nextPoll - microtime(true));
            if (null !== $this->inotify) {
                $read = [$this->inotify];
                $write = $except = null;
                if (stream_select($read, $write, $except, (int) $timeout, (int) (fmod($timeout, 1) * 1e6)) > 0) {
                    foreach ($this->readEvents() as $path) {
                        $changedAt = microtime(true);
                        $reason = $path.' changed';
                    }
                }
            } else {
                usleep((int) ($timeout * 1e6));
            }

            if ($usePolling && microtime(true) >= $nextPoll) {
                $nextPoll = microtime(true) + $interval;
                $signature = $this->signature();
                if ($signature !== $this->signature) {
                    $this->signature = $signature;
                    $changedAt = microtime(true);
                    $reason = 'a watched file changed';
                }
            }

            // Wait for a quiet moment so editors and git checkouts reload once.
            if (null !== $changedAt && microtime(true) - $changedAt >= self::QUIET_PERIOD) {
                $changedAt = null;
                if ($usePolling) {
                    $this->signature = $this->signature();
                }
                $reload($reason);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function readEvents(): array
    {
        $paths = [];
        foreach (inotify_read($this->inotify) ?: [] as $event) {
            $directory = $this->watchDescriptors[$event['wd']] ?? '';
            $path = rtrim($directory, '/').('' !== $event['name'] ? '/'.$event['name'] : '');
            if (($event['mask'] & \IN_ISDIR) && ($event['mask'] & (\IN_CREATE | \IN_MOVED_TO))) {
                $this->addWatches($path);
            }
            if ($event['mask'] & \IN_IGNORED) {
                unset($this->watchDescriptors[$event['wd']]);
                continue;
            }
            $paths[] = $path;
        }

        return $paths;
    }

    private function addWatches(string $path): void
    {
        $mask = \IN_MODIFY | \IN_ATTRIB | \IN_CLOSE_WRITE | \IN_CREATE | \IN_DELETE | \IN_MOVED_FROM | \IN_MOVED_TO | \IN_DELETE_SELF;
        if (!file_exists($path)) {
            return;
        }
        $descriptor = @inotify_add_watch($this->inotify, $path, $mask);
        if (false !== $descriptor) {
            $this->watchDescriptors[$descriptor] = $path;
        }
        if (is_dir($path)) {
            foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $child) {
                if ($child->isDir() && !$child->isLink()) {
                    $this->addWatches($child->getPathname());
                }
            }
        }
    }

    private function signature(): string
    {
        $hash = hash_init('xxh128');
        foreach ($this->config->watch as $path) {
            if (is_file($path)) {
                hash_update($hash, $path.filemtime($path).filesize($path));
                continue;
            }
            if (!is_dir($path)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                hash_update($hash, $file->getPathname().$file->getMTime().$file->getSize());
            }
        }
        clearstatcache();

        return hash_final($hash);
    }
}
