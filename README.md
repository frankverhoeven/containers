# Docker Containers for Web Development

This repository contains a collection of Docker container configurations optimized for web development. These containers are designed to be used as base images for your web applications, providing a consistent and reliable environment for development and production.

## Repository Structure

- `nginx/` - Nginx web server container configurations
- `php/` - PHP-FPM, FrankenPHP and Swoole container configurations
- `Makefile` - Build automation scripts

## Available Containers

### Nginx

A customized Nginx container based on the official Alpine image with:
- Latest Nginx
- Optimized configuration for web applications
- CloudFlare integration
- Custom configuration files

**compose.yaml**
```yaml
services:
    nginx:
        image: ghcr.io/frankverhoeven/nginx
        ports:
            - "80:80"
        volumes:
            - ./:/var/www/html
        depends_on:
            - php
```

**Dockerfile**
```Dockerfile
FROM ghcr.io/frankverhoeven/nginx
```

### PHP versions

FPM, FrankenPHP and the FrankenPHP runtime are published for PHP 8.5 and PHP 8.6.
Swap `8.5` for `8.6` in the image name, for example
`ghcr.io/frankverhoeven/php-8.6-fpm`. Swoole is PHP 8.5 only until Swoole
supports PHP 8.6.

The PHP 8.6 images build igbinary, imagick, phpredis, excimer and Xdebug from
pinned upstream commits, because their latest releases do not support PHP 8.6
yet. Switch back to releases once they do.

### PHP

A customized PHP-FPM container based on Debian Bookworm:

- PHP 8.5 FPM on Debian Bookworm
- Common PHP extensions pre-installed
- Xdebug (disabled by default)
- Composer 2
- Optimized configuration for web applications

**Available extensions**: bcmath, exif, gd, gmp, igbinary, imagick, intl, mbstring, opcache, pcntl, pdo_pgsql, redis, uuid, xsl, zip, xdebug

**compose.yaml**
```yaml
services:
    php:
        image: ghcr.io/frankverhoeven/php-8.5-fpm
        volumes:
            - ./:/var/www/html
```

**Dockerfile**
```Dockerfile
FROM ghcr.io/frankverhoeven/php-8.5-fpm
```

### PHP (FrankenPHP)

A customized FrankenPHP container based on the official `dunglas/frankenphp` image:

- PHP 8.5 with FrankenPHP (Caddy-based application server)
- Same set of PHP extensions as the FPM image
- Xdebug (disabled by default)
- Composer 2
- Working directory: `/app`

**Available extensions**: bcmath, exif, gd, gmp, igbinary, imagick, intl, mbstring, opcache, pcntl, pdo_pgsql, redis, uuid, xsl, zip, xdebug

**compose.yaml**
```yaml
services:
    php:
        image: ghcr.io/frankverhoeven/php-8.5-frankenphp
        ports:
            - "80:80"
        volumes:
            - ./:/app
        environment:
            # Enable hot reloading on development environments
            # https://frankenphp.dev/docs/symfony/#hot-reload-for-symfony
            CADDY_SERVER_EXTRA_DIRECTIVES: |
                mercure {
                    anonymous
                }
            FRANKENPHP_SITE_CONFIG: 'hot_reload'
            FRANKENPHP_WORKER_CONFIG: 'watch'
            # Raise logging level in production environments
            CADDY_SERVER_LOG_OPTIONS: 'level WARN'
```

**Dockerfile**
```Dockerfile
FROM ghcr.io/frankverhoeven/php-8.5-frankenphp
```

#### Static asset performance

The file server serves existing static files directly, outside the PHP worker pool.
It supports precompressed `.br`, `.zst`, and `.gz` sidecar files, preferring Brotli,
then Zstandard, then gzip when the client gives them equal priority. This avoids
per-request compression and lets builds use higher compression levels. Clients
without a supported sidecar still receive the original file or on-demand
compression through the existing `encode` directive. Keep each original file
alongside its sidecars and regenerate them whenever its contents change.

Brotli and Zstandard CLI tools are included for application builds. For Symfony
AssetMapper versions supporting precompression, enable it in production:

```yaml
# config/packages/asset_mapper.yaml
when@prod:
    framework:
        asset_mapper:
            precompress:
                format: ['brotli', 'zstandard', 'gzip']
```

Then run `APP_ENV=prod php bin/console asset-map:compile` after installing the
application dependencies and building its assets. Other build pipelines can
generate the same sidecars using `brotli`, `zstd`, and `gzip`.

For a directory containing **only content-versioned public assets**, browser
caching can also avoid repeat downloads and validation requests. Opt in using
the existing configuration hook (merge this into any existing directives):

```yaml
environment:
    CADDY_SERVER_EXTRA_DIRECTIVES: |
        @immutableAssets {
            path /assets/*
            file {path}
            not path *.php *.json
        }
        header @immutableAssets Cache-Control "public, max-age=31536000, immutable" {
            match status 200 206 304
        }
```

Use this only when a changed asset always gets a new URL. JSON manifests are
excluded because build tools commonly give them stable names. The base image
does not impose a cache lifetime on mutable files, uploaded media, or application
responses; the file server retains its standard ETag and Last-Modified validators.

References: [FrankenPHP Symfony integration](https://frankenphp.dev/docs/symfony/#pre-compressing-assets),
[Caddy file server](https://caddyserver.com/docs/caddyfile/directives/file_server),
and [Symfony AssetMapper precompression](https://symfony.com/doc/current/frontend/asset_mapper.html#pre-compressing-assets).

### PHP (Swoole)

PHP 8.5 CLI with Swoole 6.2.7 (coroutine hooks for PostgreSQL, Redis, native
cURL, sockets and sleep), the same PHP extensions, disabled Xdebug, Composer and
asset compression tools as the FrankenPHP development image. Caddy (with Mercure
and the Brotli encoder) handles TLS, HTTP/2, HTTP/3, Mercure, static files,
precompressed Brotli/Zstandard/gzip sidecars and on-the-fly Zstandard/Brotli/gzip
compression, with the same Caddyfile hooks as the FrankenPHP image. PHP requests go
to a Swoole HTTP server on a Unix socket (`/tmp/swoole.sock`).

Caddy is built from its own source with one patch
(`php/8.5-swoole/caddy/idletimeout-sendfile.patch`). Since Caddy 2.11.5 the write
idle timeout, which is on by default, kept static files from being sent with
`sendfile`, so each one was copied through Caddy and cost about four times the CPU.
The build runs Caddy's tests for that code, so an upgrade that conflicts with the
patch fails the build. Drop the patch once Caddy fixes this upstream.

Two variants are published, as for FrankenPHP:

| Image | Use |
| --- | --- |
| `ghcr.io/frankverhoeven/php-8.5-swoole:latest` | development and build stages: Composer, Git, Xdebug (disabled), compression tools |
| `ghcr.io/frankverhoeven/php-8.5-swoole:runtime` | production: build tools, headers, Composer and Xdebug removed, flattened to one layer |

For Symfony applications using `vendor/autoload_runtime.php`, change the base
image. Keep the application in `/app`, the front controller at
`/app/public/index.php`, and the preload file at `/app/config/preload.php`. The
image ships its own Symfony Runtime (`SwooleRuntime\Runtime`, in
`/usr/local/lib/swoole-runtime`) and selects it only during HTTP startup; console
commands keep the application's own runtime. No Composer dependency or
front-controller change is required.

```Dockerfile
FROM ghcr.io/frankverhoeven/php-8.5-swoole:runtime
```

```yaml
services:
    php:
        image: ghcr.io/frankverhoeven/php-8.5-swoole
        ports:
            - "80:80"
            - "443:443"
            - "443:443/udp"
        volumes:
            - ./:/app
        environment:
            SERVER_NAME: localhost
            SWOOLE_WORKERS: 2
            SWOOLE_KERNELS: 4
            CADDY_SERVER_LOG_OPTIONS: 'level WARN'
```

#### Coroutines and request isolation

Coroutines are on: a worker process serves several requests at once, switching
between them while one waits for PostgreSQL, Redis, HTTP or another network call.
Local file I/O stays blocking: libraries hold process-wide state while they read
files (Symfony's config loaders track the files they load in a static property
while building caches), and switching there would mix up concurrent requests. DNS
functions (`gethostbyname()`, `dns_get_record()`, `checkdnsrr()`) stay blocking
too: Swoole's coroutine versions need a helper process and a writable `~/.swoole`. Every
request checks out a whole Symfony kernel from the worker's pool for its entire
lifetime, `kernel.terminate` included. The pool holds `SWOOLE_KERNELS` clones of the
application kernel, each booted with its own container, so request-scoped services
(request stack, security token, entity manager and database connection, Twig,
Redis clients) are never shared between concurrent requests. When all kernels are
busy, further requests wait for one. A worker therefore keeps up to
`SWOOLE_KERNELS` database connections open, and memory per worker grows with the
number of kernels; `memory_limit` applies to the whole worker process.

State that PHP keeps per process is still shared between the coroutines of a
worker, and applications must not rely on it per request:

- native sessions (`session_start()`, `$_SESSION`, `session_id()`): use a session
  storage that keeps the session in the request, not Symfony's native storage;
- superglobals, `ini_set()`, `setlocale()`, `date_default_timezone_set()`,
  `error_reporting()` and the error and exception handlers;
- static properties and other process-wide singletons, such as the Sentry SDK's
  current hub (Sentry PHP 4.38+ accepts a coroutine-aware context storage).

Applications other than a Symfony `KernelInterface` cannot be cloned; they are
served one request at a time per worker, with a warning. With
`SWOOLE_COROUTINES=0` each worker serves one request at a time with one kernel.

#### Settings

| Variable | Default | Meaning |
| --- | --- | --- |
| `SWOOLE_WORKERS` | `2` | worker processes |
| `SWOOLE_KERNELS` | `4` | kernels, and so concurrent requests, per worker |
| `SWOOLE_COROUTINES` | `1` | `0` serves one request at a time per worker |
| `SWOOLE_MAX_REQUESTS` | `1000` | requests before a worker is replaced (`0`: never) |
| `SWOOLE_MAX_WAIT_TIME` | `10` | seconds a stopping or reloading worker may finish its requests |
| `SWOOLE_MAX_REQUEST_BODY` | `134217728` (128 MiB) | largest request body accepted at all; larger bodies are refused before PHP |
| `SWOOLE_REQUEST_TIMEOUT` | `30` | seconds before a request is cancelled at its next wait (`0`: never); see below |
| `SWOOLE_WATCH` | | paths whose changes reload the workers (development) |
| `SWOOLE_WATCH_MODE` | `auto` | `inotify`, `poll`, or both (`auto`) |
| `SWOOLE_WATCH_INTERVAL` | `500` | polling interval in milliseconds |
| `SWOOLE_ENTRYPOINT` | `/app/public/index.php` | front controller |
| `SWOOLE_HEALTHCHECK_PORT` | `2020` | loopback port of Caddy's healthcheck site |
| `SWOOLE_HEALTHCHECK_URL` | `http://127.0.0.1:2020/.swoole/health` | URL the healthcheck requests |

The runtime applies `post_max_size` and `upload_max_filesize` the way PHP's SAPIs
do: a body over `post_max_size` arrives without parameters, files or content (and a
warning is logged), and a file over `upload_max_filesize` arrives with
`UPLOAD_ERR_INI_SIZE`.

`SERVER_NAME`, `CADDY_GLOBAL_OPTIONS`, `CADDY_EXTRA_CONFIG`,
`CADDY_SERVER_EXTRA_DIRECTIVES` (including Mercure) and
`CADDY_SERVER_LOG_OPTIONS` remain available. The Caddyfile lives at
`/etc/caddy/Caddyfile`. Caddy state uses `/data` and `/config`, as in FrankenPHP.
Caddy replaces `X-Forwarded-*` headers from untrusted clients; behind a reverse
proxy, trust it with `CADDY_GLOBAL_OPTIONS: "servers { trusted_proxies static private_ranges }"`.
The client address, port and scheme reach PHP as `REMOTE_ADDR`, `REMOTE_PORT`,
`SERVER_PORT` and `HTTPS`, as under a SAPI.

The healthcheck requests `/.swoole/health` from a Caddy site of its own, on port
`SWOOLE_HEALTHCHECK_PORT` (2020) bound to `127.0.0.1`, so it works whatever
`SERVER_NAME` is and cannot be reached from outside the container. Caddy marks the
request, and the worker answers it with its status before taking a kernel. The
probe therefore proves that Caddy and a booted worker answer, without rendering the
application, and passes while every kernel is busy. On the application's site that
path reaches the application as before, and Caddy removes the marker header from
every request. The answer is JSON with the worker's kernels (size and idle), its
memory (usage, peak and `memory_limit`, for the whole worker) and the request
timeout. The entrypoint supervises
both services and stops the container if either exits. On `SIGTERM` it stops Caddy
first, which finishes the requests in flight, and then Swoole. Command overrides
such as `php bin/console` and `composer install` work as usual.

#### Development

`SWOOLE_WATCH` reloads the workers when a watched file changes; enable the shared
development INI (it turns on `opcache.validate_timestamps`) so reloaded workers
compile the changed files. inotify events from macOS bind mounts arrive in
OrbStack; where they do not, `SWOOLE_WATCH_MODE=poll` detects changes by
modification time and size. Changes to the runtime itself, the Caddyfile or the
environment need a container restart. Xdebug reads its triggers once per process,
so the runtime connects to the debugger per request when `XDEBUG_SESSION`,
`XDEBUG_TRIGGER` or `XDEBUG_PROFILE` is present (cookie, query or header). While a
request is paused at a breakpoint the whole worker waits; use one worker in
development, and `SWOOLE_REQUEST_TIMEOUT=0` so a long debugging session is not
cancelled. Sampling profilers such as Excimer see all coroutines of a worker.

Requests are dispatched to workers by upstream connection (`dispatch_mode` 2).
Caddy keeps a pool of connections to the socket, and in the image tests concurrent
requests spread evenly over the workers, both in bursts and with long and short
requests mixed. Round robin piled long requests onto one worker, and Swoole's
load-based modes (8 to 10) mostly sent a burst to a single worker.

PHP's CLI SAPI, which Swoole runs under, always sets `max_execution_time` to `0`,
whatever php.ini says. `SWOOLE_REQUEST_TIMEOUT` takes its place as far as
coroutines allow. When a request exceeds it while waiting on I/O (database, Redis,
HTTP, sleep), that wait throws `Swoole\Coroutine\CanceledException`, the
application answers with its error response, and the worker's other requests carry
on. A request waiting somewhere that cannot be interrupted throws when it resumes,
which may be during `kernel.terminate`, whose remaining listeners then do not run.
The request's kernel is then replaced by a freshly booted copy, as its
connections may be left mid-query. A request that keeps the CPU busy cannot be
interrupted: it holds its whole worker until it finishes, as coroutines switch only
at I/O. Ending it would mean ending the worker process and every request on it.

Swoole is built without io_uring, which Docker's default seccomp profile blocks.

Swoole replaces PHP's pgsql and sqlite PDO drivers with coroutine-aware copies, and
in doing so drops PHP 8.4's driver classes: `PDO::connect()` returns plain `PDO`
instead of `Pdo\Pgsql`, so `getNotify()` (Symfony Messenger's PostgreSQL transport)
and the other `Pdo\Pgsql` methods are missing. The build patches Swoole's PECL
source (`php/8.5-swoole/patch-swoole.php`, checksum-pinned) to register `Pdo\Pgsql`
for Swoole's driver again, whose database handle is laid out exactly as PHP's, and
to keep PHP's own SQLite driver, because `Pdo\Sqlite` needs fields Swoole's copy
lacks and SQLite's file I/O stays blocking anyway. Check the patch when updating
`SWOOLE_VERSION`: it fails the build when the code it changes has moved.

CI tests and publishes both Swoole variants for amd64 and arm64 under `latest`,
`runtime` and version tags.

```sh
make swoole-build swoole-test swoole-size
# Intel hosts: make swoole-build swoole-test SWOOLE_PLATFORM=linux/amd64
# Or: docker compose -f tests/docker-compose.test.yml run --build --rm php-swoole
```

#### Why Debian instead of Alpine?

While Alpine images are smaller, **PHP performance on Alpine is approximately 10% lower than on Debian**. For PHP applications, this performance difference outweighs the image size benefit.

**Technical Details**: Alpine Linux uses musl libc instead of glibc (GNU C Library). While musl is smaller and simpler, PHP's performance characteristics differ significantly between the two:
- glibc (Debian) has more optimized memory allocation and string operations
- musl's malloc implementation can be slower for PHP's memory-intensive workloads
- PHP's core and many extensions are primarily developed and tested against glibc

For production PHP workloads, the 10% performance improvement from using Debian typically provides better value than the reduced image size and faster deployment times of Alpine.

#### Development INI

Enable development configuration:

```Dockerfile
RUN mv /usr/local/etc/php/conf.d/99-dev.ini.disabled /usr/local/etc/php/conf.d/99-dev.ini
```

If using `APP_DEBUG` (Symfony) env vars you could use:

```Dockerfile
RUN if [ "${APP_DEBUG}" = "1" ]; then \
        mv /usr/local/etc/php/conf.d/99-dev.ini.disabled /usr/local/etc/php/conf.d/99-dev.ini; \
    fi
```

#### Healthcheck

```yaml
services:
    php:
        healthcheck:
            test: "SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep 'pong' || exit 1"
            start_period: 10s
            interval: 30s
            timeout: 10s
            retries: 3
```

## Usage

### Building Images

Use the provided Makefile to build images:

```bash
# Build PHP (FPM)
make build php/8.5-fpm/Dockerfile

# Build PHP (FrankenPHP)
make build php/8.5-frankenphp/Dockerfile

# Build PHP (Swoole)
make build php/8.5-swoole/Dockerfile

# PHP 8.6 variants live next to them
make build php/8.6-fpm/Dockerfile

# Build Nginx
make build nginx/Dockerfile
```

### Testing Images

Test images locally using Docker Compose:

```bash
cd tests
docker compose -f docker-compose.test.yml up --build php-debian
# Includes HTTP checks for precompressed files, fallback compression and routing.
docker compose -f docker-compose.test.yml run --build --rm php-frankenphp
# PHP 8.6 services carry a -8.6 suffix
docker compose -f docker-compose.test.yml run --build --rm php-debian-8.6
```

### Local Development

Create a `docker-compose.yml` file in your project that references these images and customize as needed.

## License

This project is licensed under the MIT License.

### Lean FrankenPHP runtime

The existing default/version tags remain development images. The `runtime` and
`<version>-runtime` tags contain the same Debian PHP/FrankenPHP runtime and PHP
extensions, without compilers, Composer, Git, SSH, Xdebug or asset build tools.
Build application dependencies/assets with the default image, then copy runtime
artifacts into an image based on the runtime tag. Pin that tag to a tested digest
for deployment. The cleaned filesystem is copied into a fresh final stage so
removed upstream build tools do not remain in inherited layers.

Local builds and tests (use `linux/amd64` on Intel hosts):

```sh
make frankenphp-build frankenphp-test FRANKENPHP_PLATFORM=linux/arm64
make frankenphp-size
```

HTTP fixtures are compressed in the development stage, then copied into the
runtime test stage. Tests cover worker routing, sidecar negotiation, PHP
extensions, image processing, timezone data and missing shared libraries on both
amd64 and arm64 in CI. Runtime consumers must supply `/app/config/preload.php`,
just like consumers of the existing development image.
