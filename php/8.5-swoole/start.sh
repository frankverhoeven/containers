#!/usr/bin/env bash
set -eu

# Keep the official PHP image's command override behavior for CLI/build tasks.
if [[ $# -gt 0 && "$1" != -* ]]; then
    exec docker-php-entrypoint "$@"
fi

if [[ $# == 0 ]]; then
    set -- --config /etc/caddy/Caddyfile --adapter caddyfile
fi

socket=${SWOOLE_SOCKET:-/tmp/swoole.sock}
export SWOOLE_SOCKET=$socket
rm -f "$socket"

php /usr/local/lib/swoole-runtime/worker.php &
worker_pid=$!
caddy run "$@" &
caddy_pid=$!

# Stop Caddy first: it stops accepting connections and waits for the requests it
# is proxying, which still need Swoole. Swoole then drains what is left.
# Invoked through traps.
# shellcheck disable=SC2329
stop() {
    trap '' TERM INT
    kill -TERM "$caddy_pid" 2>/dev/null || true
    wait "$caddy_pid" 2>/dev/null || true
    kill -TERM "$worker_pid" 2>/dev/null || true
    wait "$worker_pid" 2>/dev/null || true
}
trap 'stop; exit 0' TERM INT

# Stop the whole container if either server exits, even after a successful exit.
set +e
wait -n "$worker_pid" "$caddy_pid"
status=$?
set -e
trap '' TERM INT
kill -TERM "$worker_pid" "$caddy_pid" 2>/dev/null || true
wait "$worker_pid" 2>/dev/null || true
wait "$caddy_pid" 2>/dev/null || true
if [[ "$status" == 0 ]]; then status=1; fi
exit "$status"
