# Caddy with the Mercure hub and the cbrotli encoder, so responses can be
# Brotli-compressed on the fly like FrankenPHP's `encode zstd br gzip`.
FROM golang:1.27-trixie AS caddy
ARG CADDY_VERSION=v2.11.9
ARG MERCURE_VERSION=v1.1.8
ARG CBROTLI_VERSION=v1.0.1
ARG XCADDY_VERSION=v0.4.7
RUN apt-get update \
    && apt-get install -y --no-install-recommends libbrotli-dev \
    && rm -rf /var/lib/apt/lists/*
# Caddy's own source, verified against Go's checksum database, patched so that
# static files are still sent with sendfile under the write idle timeout (see
# the patch). Caddy's tests for that code run here, so an upgrade that conflicts
# with the patch fails the build.
COPY --link php/8.5-swoole/caddy/*.patch /usr/local/src/caddy-patches/
RUN go mod download github.com/caddyserver/caddy/v2@${CADDY_VERSION} \
    && cp -R "$(go env GOMODCACHE)/github.com/caddyserver/caddy/v2@${CADDY_VERSION}" /usr/src/caddy \
    && chmod -R u+w /usr/src/caddy \
    && cd /usr/src/caddy \
    && git apply /usr/local/src/caddy-patches/*.patch \
    && go test -count=1 -run 'TestIdleTimeoutWriter' ./modules/caddyhttp/
RUN go install github.com/caddyserver/xcaddy/cmd/xcaddy@${XCADDY_VERSION} \
    && CGO_ENABLED=1 xcaddy build ${CADDY_VERSION} \
        --output /usr/local/bin/caddy \
        --with github.com/caddyserver/caddy/v2=/usr/src/caddy \
        --with github.com/dunglas/mercure/caddy@${MERCURE_VERSION} \
        --with github.com/dunglas/caddy-cbrotli@${CBROTLI_VERSION}

FROM php:8.5-cli AS toolchain

WORKDIR /app

ARG SWOOLE_VERSION=6.2.7
ARG SWOOLE_SHA256=fe9019a07cd72d7c349e1baff841a9956d3531aacb90e6515159dc73788db5d3

COPY --link --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
COPY --link php/8.5-swoole/patch-swoole.php /usr/local/src/patch-swoole.php

# Generic updates & dependencies
RUN set -eux \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        bash \
        git \
        brotli \
        curl \
        libbrotli1 \
        libcap2-bin \
        tini \
        zstd \
        openssh-client \
        unzip \
    # Swoole's PECL source, patched to keep Pdo\Pgsql and Pdo\Sqlite (see patch-swoole.php).
    && curl -fsSL -o /tmp/swoole.tgz "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" \
    && echo "${SWOOLE_SHA256}  /tmp/swoole.tgz" | sha256sum -c - \
    && mkdir /usr/src/swoole \
    && tar -xzf /tmp/swoole.tgz -C /usr/src/swoole package.xml \
    && tar -xzf /tmp/swoole.tgz -C /usr/src/swoole --strip-components=1 "swoole-${SWOOLE_VERSION}" \
    && php /usr/local/src/patch-swoole.php /usr/src/swoole \
    # Docker's default seccomp profile blocks io_uring, and Swoole workers built
    # with it exit at startup there. File I/O uses Swoole's thread pool instead.
    && PHP_MODULESOURCECODEPATH_swoole=/usr/src/swoole IPE_SWOOLE_WITHOUT_IOURING=1 install-php-extensions \
        bcmath \
        exif \
        excimer \
        gd \
        gmp \
        igbinary \
        imagick \
        inotify \
        intl \
        mbstring \
        opcache \
        pcntl \
        pdo_pgsql \
        redis \
        swoole-${SWOOLE_VERSION} \
        uuid \
        xsl \
        zip \
    && rm -rf /usr/src/swoole /tmp/swoole.tgz /usr/local/src/patch-swoole.php \
    && IPE_DONT_ENABLE=1 install-php-extensions xdebug \
    && apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false \
    && apt-get autoremove -y \
    && rm -rf /var/lib/apt/lists/*

# Coroutines need these hooks; fail the build rather than ship a server that
# would block every request on a PostgreSQL query or an HTTP call.
RUN php -d opcache.preload= --ri swoole | grep -E '^(coroutine_pgsql|curl-native) => enabled' | wc -l | grep -qx 2 \
    && ! php -d opcache.preload= --ri swoole | grep -q '^io_uring => enabled' \
    && php -d opcache.preload= -r 'exit(PDO::connect("sqlite::memory:") instanceof Pdo\Sqlite ? 0 : 1);'

# Install composer
COPY --link --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_HOME="/composer" \
    COMPOSER_CACHE_DIR="/composer/cache" \
    COMPOSER_ALLOW_SUPERUSER=1

# Base Configuration
RUN cp $PHP_INI_DIR/php.ini-production $PHP_INI_DIR/php.ini
COPY --link php/8.5-swoole/php.ini $PHP_INI_DIR/conf.d/90-base.ini
COPY --link php/php.dev.ini $PHP_INI_DIR/conf.d/99-dev.ini.disabled
COPY --link --from=caddy /usr/local/bin/caddy /usr/local/bin/caddy
COPY --link php/8.5-swoole/Caddyfile /etc/caddy/Caddyfile
COPY --link php/8.5-swoole/runtime/ /usr/local/lib/swoole-runtime/
COPY --link php/8.5-swoole/start.sh /usr/local/bin/start-swoole
COPY --link php/8.5-swoole/healthcheck.sh /usr/local/bin/swoole-healthcheck
RUN chmod +x /usr/local/bin/start-swoole /usr/local/bin/swoole-healthcheck \
    && mkdir -p /composer/cache /data/caddy /config/caddy \
    && chown -R www-data:www-data /app /composer /data /config \
    && setcap cap_net_bind_service=+ep /usr/local/bin/caddy \
    && find / -xdev -perm /6000 -type f -exec chmod a-s {} + 2>/dev/null || true

ENV XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data
EXPOSE 80 443 443/udp 2019
HEALTHCHECK --start-period=30s CMD ["swoole-healthcheck"]
# No process-group forwarding: start-swoole stops Caddy before Swoole.
ENTRYPOINT ["tini", "--", "start-swoole"]
CMD ["--config", "/etc/caddy/Caddyfile", "--adapter", "caddyfile"]

# Purge in a preparation stage, then copy its filesystem into a fresh image.
# Deleting tools in a child of the upstream image would retain their old layers.
FROM toolchain AS runtime-clean
COPY php/8.5-swoole/prepare-runtime.sh /usr/local/bin/prepare-runtime
RUN sh /usr/local/bin/prepare-runtime

FROM scratch AS runtime
COPY --from=runtime-clean / /
ENV PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin" \
    PHP_INI_DIR="/usr/local/etc/php" \
    XDG_CONFIG_HOME="/config" \
    XDG_DATA_HOME="/data"
WORKDIR /app
# BuildKit preserves the capability prepared before the filesystem copy.
RUN getcap /usr/local/bin/caddy | grep -q "cap_net_bind_service=ep"
EXPOSE 80 443 443/udp 2019
HEALTHCHECK --start-period=30s CMD ["swoole-healthcheck"]
ENTRYPOINT ["tini", "--", "start-swoole"]
CMD ["--config", "/etc/caddy/Caddyfile", "--adapter", "caddyfile"]

FROM toolchain AS test-fixtures
COPY tests/frankenphp-assets-fixtures.sh /tmp/assets-fixtures.sh
COPY tests/swoole-app.sh /tmp/swoole-app.sh
# php.ini preloads the application's preload file.
RUN mkdir -p /app/config && printf '<?php\n' > /app/config/preload.php \
    && sh /tmp/assets-fixtures.sh /fixtures && sh /tmp/swoole-app.sh /fixtures/app

FROM runtime AS runtime-test
COPY --from=test-fixtures /fixtures /fixtures

# Keep an untargeted build and existing tags compatible with development.
FROM toolchain AS dev
