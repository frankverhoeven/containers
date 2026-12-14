#!/usr/bin/env sh
set -eu

test_dir=$(mktemp -d)
server_pid=
cleanup() {
    result=$?
    if [ "$result" -ne 0 ] && [ -f "$test_dir/server.log" ]; then cat "$test_dir/server.log"; fi
    stop_server
    rm -rf "$test_dir"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

export SERVER_NAME=http://127.0.0.1:8080
export CADDY_GLOBAL_OPTIONS=''
export SWOOLE_MAX_REQUESTS=0
HEALTHCHECK_URL=http://127.0.0.1:2020/.swoole/health

start_server() {
    # Append: PHP reopens /proc/self/fd/2 for error_log, which would otherwise
    # write at offset 0 and be overwritten by Caddy's output.
    start-swoole >> "$test_dir/server.log" 2>&1 &
    server_pid=$!
    attempt=0
    until curl -fsS --max-time 2 "$SERVER_NAME/state" -o /dev/null 2>/dev/null; do
        attempt=$((attempt + 1))
        if [ "$attempt" -ge 100 ] || ! kill -0 "$server_pid" 2>/dev/null; then
            cat "$test_dir/server.log"
            exit 1
        fi
        sleep 0.1
    done
}
stop_server() {
    if [ -n "$server_pid" ]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
        server_pid=
    fi
}
request() {
    curl -fsS --max-time 10 -D "$test_dir/headers" -o "$test_dir/body" "$@"
}
status() {
    curl -sS --max-time 10 -o "$test_dir/body" -w '%{http_code}' "$@"
}
header() {
    sed -n "s/^$1: *//Ip" "$test_dir/headers" | tr -d '\r'
}
assert_header() {
    if ! grep -Eiq "$1" "$test_dir/headers"; then
        cat "$test_dir/headers"
        echo "Missing expected header: $1" >&2
        exit 1
    fi
}
now_ms() {
    echo $(($(date +%s%N) / 1000000))
}

mkdir -p /app/public/assets /app/watched
if [ -d /fixtures ]; then
    cp /fixtures/test.css* /app/public/assets/
else
    sh /tests/frankenphp-assets-fixtures.sh /app/public/assets
fi
cp /app/public/assets/test.css /app/public/assets/fallback.css
cp /tests/swoole-fixture.php /app/public/index.php
echo '<?php echo "must stay hidden";' > /app/public/secret.php
for extension in br zst gz; do
    cp /app/public/secret.php "/app/public/secret.php.$extension"
done
# Small limits, so the upload tests stay fast.
printf 'post_max_size = 1M\nupload_max_filesize = 256K\n' > "$PHP_INI_DIR/conf.d/95-test-limits.ini"
caddy validate --config /etc/caddy/Caddyfile >/dev/null 2>&1

echo "✓ Static files..."
export SWOOLE_WORKERS=1 SWOOLE_KERNELS=4
start_server

# Byte equality proves the server used the build artifact, not live encoding.
for encoding in br zstd gzip; do
    case "$encoding" in
        br) extension=br ;;
        zstd) extension=zst ;;
        gzip) extension=gz ;;
    esac
    request -H "Accept-Encoding: $encoding" "$SERVER_NAME/assets/test.css"
    assert_header "^Content-Encoding: $encoding"
    assert_header '^Content-Type: text/css'
    assert_header '^Vary:.*Accept-Encoding'
    cmp "$test_dir/body" "/app/public/assets/test.css.$extension"
done
request -H 'Accept-Encoding: br, zstd, gzip' "$SERVER_NAME/assets/test.css"
assert_header '^Content-Encoding: br'
request -H 'Accept-Encoding: br;q=0.5, gzip;q=1' "$SERVER_NAME/assets/test.css"
assert_header '^Content-Encoding: gzip'
# Identity responses, including clients explicitly rejecting all encodings.
request -H 'Accept-Encoding: br;q=0, zstd;q=0, gzip;q=0' "$SERVER_NAME/assets/test.css"
if grep -qi '^Content-Encoding:' "$test_dir/headers"; then exit 1; fi
cmp "$test_dir/body" /app/public/assets/test.css
if grep -qi '^Cache-Control:' "$test_dir/headers"; then exit 1; fi
assert_header '^Last-Modified:'
assert_header '^Permissions-Policy: browsing-topics=\(\)'
etag=$(header etag)
test -n "$etag"
request -H "If-None-Match: $etag" "$SERVER_NAME/assets/test.css"
assert_header '^HTTP/1.1 304'
request -H 'Accept-Encoding: br' "$SERVER_NAME/assets/test.css"
etag=$(header etag)
request -H 'Accept-Encoding: br' -H "If-None-Match: $etag" "$SERVER_NAME/assets/test.css"
assert_header '^HTTP/1.1 304'
request -H 'Accept-Encoding: identity' -H 'Range: bytes=0-9' "$SERVER_NAME/assets/test.css"
assert_header '^HTTP/1.1 206'
test "$(wc -c < "$test_dir/body" | tr -d ' ')" -eq 10
request -I -H 'Accept-Encoding: br' "$SERVER_NAME/assets/test.css"
assert_header '^Content-Encoding: br'
# No sidecars: live compression still works and returns the original content.
request -H 'Accept-Encoding: gzip' "$SERVER_NAME/assets/fallback.css"
assert_header '^Content-Encoding: gzip'
gzip -dc "$test_dir/body" | cmp - /app/public/assets/fallback.css
request "$SERVER_NAME/assets/fallback.css"
cmp "$test_dir/body" /app/public/assets/fallback.css
for path in /secret.php /secret.php.br /secret.php.zst /secret.php.gz /.well-known/mercure; do
    test "$(status "$SERVER_NAME$path")" = 404
done

echo "✓ PHP requests..."
for path in /application-route /assets/missing.css; do
    request "$SERVER_NAME$path"
    assert_header '^Cache-Control: (private, no-store|no-store, private)'
    test "$(cat "$test_dir/body")" = 'PHP fallback'
done
# Dynamic responses are compressed on the fly, Brotli included.
request -H 'Accept-Encoding: br' "$SERVER_NAME/text"
assert_header '^Content-Encoding: br'
assert_header '^Server: Caddy'
if grep -Eqi 'swoole|^Via:' "$test_dir/headers"; then exit 1; fi
request "$SERVER_NAME/state?first=1"
assert_header '^X-Request-Uri: /state\?first=1'
assert_header '^Set-Cookie: first=1'
assert_header '^Set-Cookie: second=2'
assert_header '^X-Multi: one'
assert_header '^X-Multi: two'
assert_header '^X-Port: 8080'
worker_pid=$(header x-worker-pid)
requests=$(header x-worker-requests)
request -X POST --data 'payload' "$SERVER_NAME/state?second=2"
assert_header "^X-Worker-Pid: $worker_pid"
assert_header "^X-Worker-Requests: $((requests + 1))"
# kernel.terminate ran for every earlier request.
assert_header "^X-Terminated: $requests"
assert_header '^X-Request-Method: POST'
assert_header '^X-Request-Body: payload'
# Request data must not leak into the next request.
request "$SERVER_NAME/clean"
assert_header '^X-Request-Method: GET'
test -z "$(header x-request-body)"
assert_header '^X-Scheme: http'
# Caddy must discard spoofed forwarding headers and private headers from clients.
request -H 'X-Forwarded-For: 203.0.113.123' -H 'X-Forwarded-Proto: https' \
    -H 'X-Swoole-Remote-Addr: 203.0.113.7' -H 'X-Swoole-Scheme: https' "$SERVER_NAME/clean"
assert_header '^X-Client-Ip: 127.0.0.1'
assert_header '^X-Runtime-Mode: true/1'
assert_header '^X-Scheme: http'
assert_header '^X-Swoole-Leak: none'
# HEAD keeps headers without a body.
request -I "$SERVER_NAME/clean"
assert_header '^HTTP/1.1 200'
assert_header '^X-Request-Method: HEAD'
request "$SERVER_NAME/stream"
test "$(cat "$test_dir/body")" = "$(printf 'one\ntwo\nthree')"
request "$SERVER_NAME/stream-large"
test "$(wc -c < "$test_dir/body")" -eq 5242880
# A failing request answers 500 and the worker keeps serving.
test "$(status "$SERVER_NAME/fail")" = 500
grep -q 'Fixture failure' "$test_dir/server.log"
request "$SERVER_NAME/clean"
assert_header "^X-Worker-Pid: $worker_pid"
# Sessions persist for the same cookie and stay isolated for another client.
# Collections run between requests, but not after every request: each pooled
# kernel leaves its live objects in the root buffer, 6,000 of them here.
request "$SERVER_NAME/gc-roots"
gc_runs=$(header x-gc-runs)
for _ in 1 2 3 4 5 6 7 8 9 10; do request "$SERVER_NAME/gc-roots"; done
test "$(($(header x-gc-runs) - gc_runs))" -le 2

request -c "$test_dir/cookies" "$SERVER_NAME/session"
test "$(cat "$test_dir/body")" = 1
request -b "$test_dir/cookies" "$SERVER_NAME/session"
test "$(cat "$test_dir/body")" = 2
request "$SERVER_NAME/session"
test "$(cat "$test_dir/body")" = 1

echo "✓ PHP upload limits..."
head -c 1000 /dev/urandom > "$test_dir/small.bin"
head -c 300000 /dev/urandom > "$test_dir/large.bin"
head -c 1100000 /dev/urandom > "$test_dir/huge.bin"
request -F name=value -F "file=@$test_dir/small.bin" "$SERVER_NAME/upload"
grep -q '"post":{"name":"value"}' "$test_dir/body"
grep -q '"file":{"error":0,"size":1000,"valid":true}' "$test_dir/body"
grep -q '"content":""' "$test_dir/body"
# Over upload_max_filesize: the file is reported like PHP does (UPLOAD_ERR_INI_SIZE).
request -F name=value -F "file=@$test_dir/large.bin" "$SERVER_NAME/upload"
grep -q '"post":{"name":"value"}' "$test_dir/body"
grep -q '"file":{"error":1,"size":0,"valid":false}' "$test_dir/body"
# Over post_max_size: no parameters, files or body, like PHP.
request -F name=value -F "file=@$test_dir/huge.bin" "$SERVER_NAME/upload"
grep -q '"post":\[\],"content":"","files":\[\]' "$test_dir/body"
grep -q 'POST Content-Length of .* exceeds the limit of 1048576 bytes' "$test_dir/server.log"
request --data 'a=1&b[]=2' "$SERVER_NAME/upload"
grep -q '"post":{"a":"1","b":\["2"\]}' "$test_dir/body"
test -z "$(find /tmp -maxdepth 1 -name 'swoole.upfile.*')"

echo "✓ Coroutines: one worker serves overlapping requests on separate kernels..."
started=$(now_ms)
clients=
for i in 1 2 3 4 5 6 7 8; do
    curl -fsS --max-time 10 -o "$test_dir/sleep-$i.json" "$SERVER_NAME/sleep?ms=600" &
    clients="$clients $!"
done
for client in $clients; do
    wait "$client"
done
elapsed=$(($(now_ms) - started))
# Sequentially 8 × 600 ms = 4.8 s; four kernels need two rounds (~1.2 s).
echo "  - 8 × 600 ms requests on 1 worker with 4 kernels took ${elapsed} ms"
test "$elapsed" -lt 2400
# One worker process, four kernels, and requests that overlap in time never share a kernel.
# shellcheck disable=SC2016
php -r '
$requests = array_map(fn ($f) => json_decode(file_get_contents($f), true), glob($argv[1]."/sleep-*.json"));
if (count(array_unique(array_column($requests, "pid"))) !== 1 || count(array_unique(array_column($requests, "kernel"))) !== 4) {
    fwrite(STDERR, "Expected one worker and four kernels\n");
    exit(1);
}
foreach ($requests as $i => $a) {
    foreach ($requests as $j => $b) {
        if ($i < $j && $a["kernel"] === $b["kernel"] && $a["start"] < $b["end"] && $b["start"] < $a["end"]) {
            fwrite(STDERR, "Overlapping requests shared a kernel\n");
            exit(1);
        }
    }
}' "$test_dir"

echo "✓ Healthcheck answers without a kernel..."
# All four kernels busy, more requests queued: the probe still answers at once.
clients=
for i in 1 2 3 4 5 6; do
    curl -fsS --max-time 10 -o /dev/null "$SERVER_NAME/sleep?ms=2000" &
    clients="$clients $!"
done
sleep 0.3
started=$(now_ms)
swoole-healthcheck
elapsed=$(($(now_ms) - started))
echo "  - healthcheck with every kernel busy took ${elapsed} ms"
test "$elapsed" -lt 1000
request "$HEALTHCHECK_URL"
assert_header '^Content-Type: application/json'
# shellcheck disable=SC2016
php -r '
$health = json_decode(file_get_contents($argv[1]), true);
exit($health["status"] === "ok" && $health["kernels"] === ["size" => 4, "idle" => 0]
    && $health["max_execution_time"] === 0 && $health["request_timeout"] == 30 ? 0 : 1);' "$test_dir/body"
for client in $clients; do
    wait "$client"
done
# Only the loopback-bound healthcheck site gets the probe. On the site, even from
# loopback and with the private header, the path reaches the application, which
# never sees that header.
address=$(hostname -i | cut -d' ' -f1)
if curl -fsS --max-time 2 -o /dev/null "http://$address:2020/.swoole/health"; then exit 1; fi
request -H 'X-Swoole-Health: 1' "$SERVER_NAME/.swoole/health"
test "$(cat "$test_dir/body")" = 'PHP fallback'
request -H 'X-Swoole-Health: 1' "$SERVER_NAME/clean"
test "$(cat "$test_dir/body")" = 'PHP fallback'
assert_header '^X-Swoole-Leak: none'

# Content-Type follows PHP's SAPI defaults (default_mimetype, default_charset for text/*).
request "$SERVER_NAME/content-type"
test "$(header content-type)" = "text/html; charset=UTF-8"
request "$SERVER_NAME/content-type?type=text/css"
test "$(header content-type)" = "text/css;charset=UTF-8"
request "$SERVER_NAME/content-type?type=text/plain;%20charset=ISO-8859-1"
test "$(header content-type)" = "text/plain; charset=ISO-8859-1"
request "$SERVER_NAME/content-type?type=application/json"
test "$(header content-type)" = "application/json"
# Network I/O yields; files, stdio and DNS functions stay blocking (see KernelPoolRunner).
request "$SERVER_NAME/hooks"
php -r '
$flags = json_decode(file_get_contents($argv[1]), true)["flags"];
$on = SWOOLE_HOOK_TCP | SWOOLE_HOOK_SLEEP | SWOOLE_HOOK_NATIVE_CURL | SWOOLE_HOOK_PDO_PGSQL | SWOOLE_HOOK_SOCKETS;
$off = SWOOLE_HOOK_FILE | SWOOLE_HOOK_STDIO | SWOOLE_HOOK_NET_FUNCTION;
exit(($flags & $on) === $on && 0 === ($flags & $off) ? 0 : 1);' "$test_dir/body"
# Local file I/O does not switch coroutines, so state held while reading a file stays private.
clients=
for i in 1 2 3 4 5 6 7 8; do
    curl -sS --max-time 10 -o /dev/null -w '%{http_code}\n' "$SERVER_NAME/static-file" >> "$test_dir/static-file" &
    clients="$clients $!"
done
for client in $clients; do
    wait "$client"
done
test "$(sort -u "$test_dir/static-file")" = 200

echo "✓ Graceful shutdown finishes in-flight requests..."
curl -fsS --max-time 10 -o "$test_dir/inflight.json" "$SERVER_NAME/sleep?ms=1500" &
inflight=$!
sleep 0.3
kill -TERM "$server_pid"
wait "$inflight"
grep -q '"pid"' "$test_dir/inflight.json"
wait "$server_pid"
server_pid=
if swoole-healthcheck 2>/dev/null; then exit 1; fi

echo "✓ Without coroutines..."
SWOOLE_COROUTINES=0 start_server
request "$SERVER_NAME/sleep?ms=10"
grep -q '"coroutine":-1' "$test_dir/body"
stop_server

echo "✓ Requests over SWOOLE_REQUEST_TIMEOUT are cancelled at their wait..."
SWOOLE_REQUEST_TIMEOUT=1 start_server
curl -fsS --max-time 10 -o "$test_dir/neighbour.json" "$SERVER_NAME/sleep?ms=700" &
neighbour=$!
started=$(now_ms)
test "$(status "$SERVER_NAME/sleep?ms=5000")" = 500
elapsed=$(($(now_ms) - started))
echo "  - a 5 s request ended after ${elapsed} ms"
test "$elapsed" -lt 2500
# Another request on the same worker carries on.
wait "$neighbour"
grep -q '"pid"' "$test_dir/neighbour.json"
test "$(grep -c 'GET /sleep exceeded SWOOLE_REQUEST_TIMEOUT (1 s) and was cancelled.' "$test_dir/server.log")" = 1
# The cancelled request's kernel was replaced and shut down: the pool is whole and serves again.
if grep 'Could not' "$test_dir/server.log"; then exit 1; fi
request "$HEALTHCHECK_URL"
grep -q '"kernels":{"size":4,"idle":4}' "$test_dir/body"
test "$(status "$SERVER_NAME/sleep?ms=10")" = 200
stop_server

echo "✓ Two workers share concurrent requests..."
SWOOLE_WORKERS=2 start_server
php /tests/swoole-dispatch.php "$SERVER_NAME" bursts 5
php /tests/swoole-dispatch.php "$SERVER_NAME" mixed 2
stop_server

echo "✓ Healthcheck with a hostname site..."
# The probe has its own loopback site, so it does not depend on SERVER_NAME.
SERVER_NAME=localhost start-swoole >> "$test_dir/server.log" 2>&1 &
server_pid=$!
attempt=0
until swoole-healthcheck 2>/dev/null; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 100 ] || ! kill -0 "$server_pid" 2>/dev/null; then
        cat "$test_dir/server.log"
        exit 1
    fi
    sleep 0.1
done
stop_server

for mode in poll inotify; do
    echo "✓ File watcher ($mode) reloads workers..."
    SWOOLE_WATCH=/app/watched SWOOLE_WATCH_MODE=$mode SWOOLE_WATCH_INTERVAL=100 start_server
    request "$SERVER_NAME/state"
    before=$(header x-worker-pid)
    sleep 0.3
    echo change > /app/watched/file.txt
    attempt=0
    while :; do
        request "$SERVER_NAME/state"
        if [ "$(header x-worker-pid)" != "$before" ]; then break; fi
        attempt=$((attempt + 1))
        test "$attempt" -lt 50
        sleep 0.1
    done
    rm /app/watched/file.txt
    stop_server
done

echo "✓ Healthcheck and supervision..."
start_server
swoole-healthcheck
# If the Swoole master exits, the supervisor must also stop Caddy.
kill -TERM "$(cat /tmp/swoole.pid)"
attempt=0
while kill -0 "$server_pid" 2>/dev/null; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 50 ]; then
        echo 'Supervisor survived worker exit' >&2
        exit 1
    fi
    sleep 0.1
done
if wait "$server_pid"; then exit 1; fi
server_pid=
if swoole-healthcheck 2>/dev/null; then exit 1; fi
rm "$PHP_INI_DIR/conf.d/95-test-limits.ini"
