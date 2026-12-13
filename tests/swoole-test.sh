#!/bin/sh
set -eu
mkdir -p /app/config
printf '<?php\n' > /app/config/preload.php
php -v | grep "PHP ${PHP_VERSION:-8.5}"
for extension in bcmath exif excimer gd gmp igbinary imagick inotify intl mbstring pcntl pdo_pgsql redis swoole uuid xsl zip; do
    # PHP expression, not shell expansion.
    # shellcheck disable=SC2016
    php -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$extension"
done
php -r 'exit(extension_loaded("Zend OPcache") && !extension_loaded("xdebug") ? 0 : 1);'
# Coroutines need the PostgreSQL and native cURL hooks.
php --ri swoole | grep -q '^coroutine_pgsql => enabled'
php --ri swoole | grep -q '^curl-native => enabled'
# Swoole's PDO drivers keep PHP's driver classes (see patch-swoole.php). Without a
# PostgreSQL server, PDO's error for the wrong class shows which class pgsql maps to.
php -r 'exit(PDO::connect("sqlite::memory:") instanceof Pdo\Sqlite ? 0 : 1);'
php -r 'try { Pdo\Sqlite::connect("pgsql:host=localhost"); } catch (PDOException $e) { exit(str_contains($e->getMessage(), "call Pdo\\Pgsql::connect()") ? 0 : 1); } exit(1);'
caddy list-modules | grep -qx 'http.handlers.mercure'
caddy list-modules | grep -qx 'http.encoders.br'
getcap /usr/local/bin/caddy | grep -q 'cap_net_bind_service=ep'
test -s /etc/ssl/certs/ca-certificates.crt
# shellcheck disable=SC2016
php -r '$d = new DateTimeImmutable("2026-07-01", new DateTimeZone("Europe/Amsterdam")); exit($d->format("P") === "+02:00" ? 0 : 1);'
find /usr/local/bin /usr/local/lib -type f \( -name '*.so' -o -perm /111 \) -exec ldd '{}' ';' > /tmp/test-libraries.txt 2>&1
if grep -q 'not found' /tmp/test-libraries.txt; then
    cat /tmp/test-libraries.txt
    exit 1
fi

if [ "${IMAGE_VARIANT:-dev}" = runtime ]; then
    for tool in composer git gcc g++ phpize phpdbg php-cgi brotli zstd ssh; do
        if command -v "$tool" >/dev/null 2>&1; then
            echo "Build tool unexpectedly present: $tool" >&2
            exit 1
        fi
    done
    test -z "$(find /usr/local/lib/php/extensions -name '*xdebug*')"
    # The runtime has no Composer: use the application prepared at build time.
    cp -R /fixtures/app/. /app/
else
    composer --version
    git --version
    docker-php-ext-enable xdebug
    php -r 'exit(extension_loaded("xdebug") ? 0 : 1);'
    rm -f /usr/local/etc/php/conf.d/*xdebug*.ini
    sh /tests/swoole-app.sh /app
fi

sh /tests/swoole-http-test.sh
# Caddy startup errors must also stop the worker.
if start-swoole --config /does-not-exist > /tmp/missing-caddy.log 2>&1; then exit 1; fi
# Missing front controller must stop both services promptly.
rm /app/public/index.php
start-swoole > /tmp/missing-app.log 2>&1 &
pid=$!
for _ in $(seq 1 20); do
    kill -0 "$pid" 2>/dev/null || break
    sleep 0.5
done
if kill -0 "$pid" 2>/dev/null; then
    kill "$pid"
    echo 'Container survived a failed worker startup' >&2
    exit 1
fi
if wait "$pid"; then exit 1; fi
# CLI overrides must work without starting the HTTP services.
start-swoole php -r 'echo "CLI OK\n";' | grep 'CLI OK'
echo 'All Swoole tests passed'
