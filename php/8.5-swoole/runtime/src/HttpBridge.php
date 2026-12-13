<?php

declare(strict_types=1);

namespace SwooleRuntime;

use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Converts between Swoole and HttpFoundation the way PHP's SAPIs populate a request.
 *
 * Caddy passes the connection details in X-Swoole-* headers, because Swoole only
 * sees the local socket. Caddy always overwrites them, so clients cannot spoof them.
 */
final class HttpBridge
{
    private const PRIVATE_HEADER_PREFIX = 'x-swoole-';
    private const CHUNK_SIZE = 1024 * 1024;

    /** @var array<string, mixed> */
    private readonly array $baseServer;
    private readonly int $postMaxSize;
    private readonly int $uploadMaxFilesize;

    public function __construct(private readonly string $entrypoint)
    {
        // Like Symfony's FrankenPHP worker runner: startup variables (environment and
        // Dotenv values) without request headers, plus the worker runtime mode.
        $this->baseServer = array_filter(
            $_SERVER,
            static fn (string $key): bool => !str_starts_with($key, 'HTTP_') && !\in_array($key, ['argv', 'argc'], true),
            \ARRAY_FILTER_USE_KEY,
        ) + ['APP_RUNTIME_MODE' => 'web=1&worker=1'];
        $this->postMaxSize = self::iniBytes('post_max_size');
        $this->uploadMaxFilesize = self::iniBytes('upload_max_filesize');
    }

    public function toSymfony(SwooleRequest $request): Request
    {
        $swoole = $request->server ?? [];
        $private = [];
        $server = $this->baseServer;
        foreach ($request->header ?? [] as $name => $value) {
            $name = strtolower((string) $name);
            if (str_starts_with($name, self::PRIVATE_HEADER_PREFIX)) {
                $private[substr($name, \strlen(self::PRIVATE_HEADER_PREFIX))] = (string) $value;
                continue;
            }
            $key = strtoupper(str_replace('-', '_', $name));
            $server[\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = (string) $value;
        }

        $https = 'https' === ($private['scheme'] ?? 'http');
        $query = (string) ($swoole['query_string'] ?? '');
        $host = (string) ($server['HTTP_HOST'] ?? '');
        $server['REQUEST_METHOD'] = strtoupper((string) ($swoole['request_method'] ?? 'GET'));
        $server['REQUEST_URI'] = ($swoole['request_uri'] ?? '/').('' !== $query ? '?'.$query : '');
        $server['QUERY_STRING'] = $query;
        $server['SERVER_PROTOCOL'] = $swoole['server_protocol'] ?? 'HTTP/1.1';
        $server['REQUEST_TIME'] = $swoole['request_time'] ?? time();
        $server['REQUEST_TIME_FLOAT'] = $swoole['request_time_float'] ?? microtime(true);
        $server['REMOTE_ADDR'] = $private['remote-addr'] ?? $swoole['remote_addr'] ?? '127.0.0.1';
        $server['REMOTE_PORT'] = $private['remote-port'] ?? $swoole['remote_port'] ?? '';
        $server['SERVER_NAME'] = preg_replace('/:\d+$/', '', $host) ?: 'localhost';
        $server['SERVER_PORT'] = ($private['server-port'] ?? '') ?: ($https ? '443' : '80');
        $server['SCRIPT_FILENAME'] = $this->entrypoint;
        $server['SCRIPT_NAME'] = $server['PHP_SELF'] = '/'.basename($this->entrypoint);
        $server['DOCUMENT_ROOT'] = \dirname($this->entrypoint);
        $server['GATEWAY_INTERFACE'] = 'CGI/1.1';
        if ($https) {
            $server['HTTPS'] = 'on';
        } else {
            unset($server['HTTPS']);
        }

        parse_str($query, $get);
        [$post, $files, $content] = $this->body($request, $server);

        return new Request($get, $post, [], $request->cookie ?? [], $files, $server, $content);
    }

    public function send(Response $response, SwooleResponse $swoole, Request $request): void
    {
        $code = $response->getStatusCode();
        $swoole->status($code, Response::$statusTexts[$code] ?? '');

        $head = $request->isMethod('HEAD');
        $this->applyDefaultContentType($response);
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            // Swoole computes the length of bodies it sends; HEAD keeps Symfony's value.
            if (!$head && 0 === strcasecmp($name, 'Content-Length')) {
                continue;
            }
            $swoole->header($name, array_values(array_map('strval', $values)), false);
        }
        $cookies = array_map('strval', $response->headers->getCookies());
        if ($cookies) {
            $swoole->header('Set-Cookie', $cookies, false);
        }

        $content = $response->getContent();
        if (false === $content) {
            // Streamed and binary file responses write their own output.
            $this->stream($response, $swoole);

            return;
        }
        if ($head || \strlen($content) <= self::CHUNK_SIZE) {
            $swoole->end($head ? '' : $content);

            return;
        }
        foreach (str_split($content, self::CHUNK_SIZE) as $chunk) {
            $swoole->write($chunk);
        }
        $swoole->end();
    }

    /**
     * Content-Type as PHP's SAPIs send it: default_mimetype when the response sets
     * none, and default_charset appended to text/* types without a charset.
     */
    private function applyDefaultContentType(Response $response): void
    {
        $charset = (string) \ini_get('default_charset');
        $type = $response->headers->get('Content-Type');
        if (null === $type) {
            $mimetype = (string) \ini_get('default_mimetype');
            if ('' !== $mimetype) {
                $response->headers->set('Content-Type', '' !== $charset && str_starts_with($mimetype, 'text/') ? $mimetype.'; charset='.$charset : $mimetype);
            }

            return;
        }
        if ('' !== $charset && str_starts_with($type, 'text/') && !str_contains($type, 'charset=')) {
            $response->headers->set('Content-Type', $type.';charset='.$charset);
        }
    }

    private function stream(Response $response, SwooleResponse $swoole): void
    {
        // Output buffers are per coroutine in Swoole, so this captures only this response.
        // One echo can exceed Swoole's output buffer, which refuses larger writes.
        ob_start(static function (string $buffer) use ($swoole): string {
            if ('' !== $buffer) {
                foreach (str_split($buffer, self::CHUNK_SIZE) as $chunk) {
                    $swoole->write($chunk);
                }
            }

            return '';
        }, 64 * 1024);
        try {
            $response->sendContent();
        } finally {
            ob_end_flush();
        }
        $swoole->end();
    }

    /**
     * Applies post_max_size and upload_max_filesize like PHP does, since Swoole enforces neither.
     *
     * @param array<string, mixed> $server
     *
     * @return array{array<array-key, mixed>, array<array-key, mixed>, string}
     */
    private function body(SwooleRequest $request, array $server): array
    {
        $length = (int) ($server['CONTENT_LENGTH'] ?? 0);
        if ($this->postMaxSize > 0 && $length > $this->postMaxSize) {
            // PHP does not read the body at all: no parameters, files or input stream.
            error_log(\sprintf('PHP Warning:  PHP Request Startup: POST Content-Length of %d bytes exceeds the limit of %d bytes', $length, $this->postMaxSize));
            self::discardFiles($request->files ?? []);

            return [[], [], ''];
        }

        $content = (string) $request->rawContent();
        $type = strtolower((string) ($server['CONTENT_TYPE'] ?? ''));
        $post = [];
        if (str_starts_with($type, 'application/x-www-form-urlencoded')) {
            parse_str($content, $post);
        } elseif (str_starts_with($type, 'multipart/form-data')) {
            $post = $request->post ?? [];
            // PHP does not expose multipart bodies through php://input.
            $content = '';
        }

        return [$post, $this->limitFiles($request->files ?? []), $content];
    }

    /**
     * @param array<array-key, mixed> $files
     *
     * @return array<array-key, mixed>
     */
    private function limitFiles(array $files): array
    {
        if (isset($files['tmp_name']) && \is_string($files['tmp_name'])) {
            if ($this->uploadMaxFilesize <= 0 || (int) ($files['size'] ?? 0) <= $this->uploadMaxFilesize) {
                return $files;
            }
            if (is_file($files['tmp_name'])) {
                unlink($files['tmp_name']);
            }

            // The same entry PHP registers for a file over upload_max_filesize.
            return ['name' => $files['name'] ?? '', 'full_path' => $files['full_path'] ?? $files['name'] ?? '', 'type' => '', 'tmp_name' => '', 'error' => \UPLOAD_ERR_INI_SIZE, 'size' => 0];
        }

        return array_map(fn (mixed $file): mixed => \is_array($file) ? $this->limitFiles($file) : $file, $files);
    }

    /**
     * @param array<array-key, mixed> $files
     */
    private static function discardFiles(array $files): void
    {
        array_walk_recursive($files, static function (mixed $value, int|string $key): void {
            if ('tmp_name' === $key && \is_string($value) && '' !== $value && is_file($value)) {
                unlink($value);
            }
        });
    }

    private static function iniBytes(string $name): int
    {
        $value = trim((string) \ini_get($name));
        if ('' === $value) {
            return 0;
        }

        return (int) ini_parse_quantity($value);
    }
}
