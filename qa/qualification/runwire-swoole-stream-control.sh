#!/usr/bin/env bash
set -euo pipefail
root="$RUNNER_TEMP/runwire-control"
cd "$root"
mkdir -p evidence
cat > stream-server.php <<'PHP'
<?php
declare(strict_types=1);

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime\Driver\SwooleDriver;
use Infocyph\Runwire\Runtime\Host\RuntimeApplication;
use Infocyph\Runwire\SwooleOptions;

require __DIR__ . '/vendor/autoload.php';

$handler = static function (HttpRequest $request, ResponseWriterInterface $writer): void {
    $mode = match ($request->target) {
        '/abort-blocking' => 'abort-blocking',
        '/abort-cooperative' => 'abort-cooperative',
        '/complete' => 'complete',
        default => null,
    };
    if ($mode === null) {
        $writer->end('ok');
        return;
    }

    $chunks = 0;
    $closed = false;
    $terminal = 0;
    $writer->onTerminal(static function () use (&$terminal): void {
        ++$terminal;
    });
    try {
        $writer->start(200, Headers::fromArray(['content-type' => 'application/octet-stream']));
        $limit = $mode === 'complete' ? 16 : 512;
        // A timed empty channel yields without changing process-wide hook flags.
        $delay = $mode === 'abort-cooperative' && extension_loaded('openswoole')
            ? new \OpenSwoole\Coroutine\Channel(1)
            : null;
        for ($i = 0; $i < $limit; ++$i) {
            ++$chunks;
            $result = $writer->write(str_repeat(chr($i % 256), 8192));
            if ($result->state === \Infocyph\Runwire\Network\Enum\WriteState::CLOSED) {
                $closed = true;
                break;
            }
            if (!$result->accepted()) {
                throw new RuntimeException('Unexpected write result.');
            }
            if ($mode === 'abort-cooperative') {
                if ($delay !== null) {
                    if ($delay->pop(0.01) !== false || $delay->errCode !== \OpenSwoole\Coroutine\Channel::CHANNEL_TIMEOUT) {
                        throw new RuntimeException('Unexpected coroutine pacing result.');
                    }
                } else {
                    \Swoole\Coroutine::sleep(0.01);
                }
            } else {
                usleep(10000);
            }
        }
        if (!$closed) {
            $writer->end();
        }
    } catch (Throwable $error) {
        file_put_contents(__DIR__ . '/evidence/' . $mode . '-error.txt', $error::class . ': ' . $error->getMessage(), LOCK_EX);
        throw $error;
    } finally {
        file_put_contents(__DIR__ . '/evidence/' . $mode . '.json', json_encode([
            'chunks' => $chunks,
            'closed' => $closed,
            'cancelled' => $request->context->cancelled(),
            'reason' => $request->context->cancellation->reason()?->value,
            'terminal' => $terminal,
        ], JSON_THROW_ON_ERROR), LOCK_EX);
    }
};
$driver = new SwooleDriver(new SwooleOptions(host: '127.0.0.1', port: 18793, workerCount: 1));
$driver->run(new RuntimeApplication($handler));
PHP
cat > stream-client.php <<'PHP'
<?php
declare(strict_types=1);

$mode = $argv[1];
$client = curl_init('http://127.0.0.1:18793/' . $mode);
if (!$client instanceof CurlHandle) {
    throw new RuntimeException('Client initialization failed.');
}
$bytes = 0;
$hash = hash_init('sha256');
curl_setopt_array($client, [
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use ($mode, &$bytes, $hash): int {
        $bytes += strlen($chunk);
        hash_update($hash, $chunk);
        return $mode === 'complete' ? strlen($chunk) : 0;
    },
]);
$result = curl_exec($client);
$status = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
$error = curl_errno($client);
unset($client);
$digest = hash_final($hash);
$expected = hash_init('sha256');
for ($i = 0; $i < 16; ++$i) {
    hash_update($expected, str_repeat(chr($i), 8192));
}
if ($status !== 200 || ($mode === 'complete'
    ? ($result !== true || $bytes !== 131072 || $digest !== hash_final($expected))
    : ($result !== false || $error !== CURLE_WRITE_ERROR || $bytes === 0))) {
    throw new RuntimeException('Client did not reach the intended boundary.');
}
echo json_encode(['mode' => $mode, 'bytes' => $bytes, 'status' => $status, 'errno' => $error], JSON_THROW_ON_ERROR), PHP_EOL;
PHP
php -l stream-server.php
php -l stream-client.php
php stream-server.php > evidence/stream-server.log 2>&1 &
pid=$!
trap 'kill "$pid" 2>/dev/null || :; wait "$pid" 2>/dev/null || :' EXIT
ready=false
for attempt in $(seq 1 40); do
    if curl -fsS --max-time 1 http://127.0.0.1:18793/health >/dev/null; then
        ready=true
        break
    fi
    sleep 0.25
done
test "$ready" = true
for mode in complete abort-blocking abort-cooperative; do
    php stream-client.php "$mode" | tee "evidence/$mode-client.json"
    for attempt in $(seq 1 150); do
        if [[ -s "evidence/$mode.json" ]]; then break; fi
        sleep 0.1
    done
    test -s "evidence/$mode.json"
    curl -fsS --max-time 5 http://127.0.0.1:18793/health > "evidence/$mode-health.txt"
done
python3 - <<'PY'
import json
from pathlib import Path

failures = []
for mode in ("complete", "abort-blocking", "abort-cooperative"):
    record = json.loads(Path(f"evidence/{mode}.json").read_text())
    print(mode, record)
    if Path(f"evidence/{mode}-health.txt").read_text() != "ok":
        failures.append(f"{mode}: worker did not recover")
    if mode == "complete":
        if record != {"chunks": 16, "closed": False, "cancelled": False, "reason": None, "terminal": 1}:
            failures.append(f"{mode}: normal terminal contract mismatch")
    else:
        observed = (0 < record["chunks"] < 512 and record["closed"] and record["cancelled"]
                    and record["reason"] == "transport_cancelled" and record["terminal"] == 1)
        # Blocking operations do not promise asynchronous disconnect visibility.
        # Keep this negative control and require a coherent terminal result.
        exhausted = (record == {"chunks": 512, "closed": False, "cancelled": False,
                                "reason": None, "terminal": 1})
        if not observed and not (mode == "abort-blocking" and exhausted):
            failures.append(f"{mode}: cancellation or terminal contract mismatch")
        if mode == "abort-blocking" and exhausted:
            print("Blocking negative control: scheduler did not observe disconnect before completion.")
    error = Path(f"evidence/{mode}-error.txt")
    if error.exists():
        failures.append(f"{mode}: {error.read_text()}")
if failures:
    raise SystemExit("\n".join(failures))
PY
