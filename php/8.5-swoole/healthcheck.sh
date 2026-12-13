#!/bin/sh
set -eu
# Liveness through both hops: Caddy proxies this request to a Swoole worker, which
# answers it itself once its kernels have booted (see the Caddyfile). It does not
# render the application or wait for a free kernel, so it passes under full load.
url=${SWOOLE_HEALTHCHECK_URL:-http://127.0.0.1:${SWOOLE_HEALTHCHECK_PORT:-2020}/.swoole/health}
if ! body=$(curl -fsS --max-time 5 "$url"); then
    exit 1
fi
case "$body" in
    *'"status":"ok"'*) ;;
    *) echo "Unexpected healthcheck response from $url: $body" >&2; exit 1 ;;
esac
