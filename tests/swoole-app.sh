#!/bin/sh
# Installs the Symfony packages the Swoole test application needs into $1.
set -eu
mkdir -p "$1"
cd "$1"
composer require --no-interaction --no-progress --no-scripts --no-plugins --quiet \
    'symfony/runtime:^8.0' 'symfony/http-kernel:^8.0' 'symfony/dependency-injection:^8.0' \
    'symfony/config:^8.0' 'symfony/service-contracts:^3.0' >/dev/null
# Generate autoload_runtime.php via the Symfony Composer plugin.
composer config allow-plugins.symfony/runtime true
composer dump-autoload --classmap-authoritative --no-interaction --no-scripts >/dev/null
