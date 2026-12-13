#!/bin/sh
set -eu
# Healthy only when PHP answers on the Swoole socket and Caddy answers on its
# HTTP listener. Any HTTP status counts: applications need not define a route,
# and a redirect to HTTPS still proves Caddy is serving. Caddy's own upstream
# errors (502-504) mean Swoole is not reachable.
curl -sS --max-time 5 -o /dev/null --unix-socket "${SWOOLE_SOCKET:-/tmp/swoole.sock}" http://localhost/
status=$(curl -sS --max-time 5 -o /dev/null -w '%{http_code}' "${SWOOLE_HEALTHCHECK_URL:-http://127.0.0.1/}")
case "$status" in
    000|502|503|504) echo "Caddy answered $status" >&2; exit 1 ;;
esac
