<?php

// How the workers share concurrent requests, measured through Caddy with the
// fixture's /sleep route. Usage: php swoole-dispatch.php BASE_URL bursts|mixed ROUNDS
// Exits 1 when a request failed or took more than 300 ms longer than its own sleep
// (it waited for a kernel while the workers should have had one free).

declare(strict_types=1);

[, $base, $scenario, $rounds] = $argv;
mt_srand(42);

/**
 * Sends the requests (milliseconds to sleep, keyed by start offset in ms) and
 * returns, per request, its sleep, extra wait in ms and worker pid.
 *
 * @param array<int, int> $plan
 *
 * @return list<array{ms: int, wait: int, pid: string}>
 */
function send(string $base, array $plan, bool $reuseConnections = true): array
{
    $multi = curl_multi_init();
    $requests = [];
    $started = microtime(true);
    $pending = $plan;
    do {
        foreach ($pending as $offset => $ms) {
            if ((microtime(true) - $started) * 1000 < $offset) {
                break;
            }
            $handle = curl_init("$base/sleep?ms=$ms");
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FORBID_REUSE => !$reuseConnections]);
            curl_multi_add_handle($multi, $handle);
            $requests[spl_object_id($handle)] = ['handle' => $handle, 'ms' => $ms, 'start' => microtime(true)];
            unset($pending[$offset]);
        }
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.005);
        while ($info = curl_multi_info_read($multi)) {
            $requests[spl_object_id($info['handle'])]['end'] = microtime(true);
        }
    } while ($running || [] !== $pending);

    return array_values(array_map(static fn (array $r): array => [
        'ms' => $r['ms'],
        'wait' => (int) (($r['end'] - $r['start']) * 1000) - $r['ms'],
        'pid' => (string) (json_decode((string) curl_multi_getcontent($r['handle']), true)['pid'] ?? 'failed'),
    ], $requests));
}

$failed = 0;
for ($round = 1; $round <= (int) $rounds; ++$round) {
    if ('bursts' === $scenario) {
        // Mixed traffic first, so Caddy's upstream connections open and close in between.
        for ($i = mt_rand(1, 3); $i > 0; --$i) {
            send($base, array_fill(0, mt_rand(1, 7), mt_rand(10, 120)), (bool) mt_rand(0, 1));
        }
        // 8 requests at once fill both workers' 4 kernels: none should wait.
        $requests = send($base, array_fill(0, 8, 500));
    } else {
        // 12 requests 40 ms apart, alternating 2 s and 100 ms: shared evenly, each worker
        // holds 3 long requests and keeps a kernel free for the short ones.
        $plan = [];
        for ($i = 0; $i < 12; ++$i) {
            $plan[$i * 40] = 0 === $i % 2 ? 2000 : 100;
        }
        $requests = send($base, $plan);
    }
    $perWorker = array_count_values(array_column($requests, 'pid'));
    $wait = max(array_column($requests, 'wait'));
    echo "  - $scenario round $round: max wait {$wait} ms, requests per worker ".implode('/', $perWorker).\PHP_EOL;
    if ($wait > 300 || isset($perWorker['failed'])) {
        ++$failed;
    }
}
exit($failed > 0 ? 1 : 0);
