<?php

declare(strict_types=1);

namespace Infocyph;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use ReflectionClass;
use Redis;

require_once __DIR__ . '/ProbeInput.php';
$argv = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::fromServer($_SERVER);

use Infocyph\Foundation\Cache\CacheLayerFactory;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Filesystem\PathManager;

if (count($argv) !== 5) {
    throw new InvalidArgumentException('Expected phase, project, versioned autoloader, and report directory.');
}

$phase = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::argument($argv, 1);
$project = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::argument($argv, 2);
$autoload = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::argument($argv, 3);
$reports = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::argument($argv, 4);
if (!in_array($phase, ['old-seed', 'new-read', 'old-restore', 'new-rollforward'], true)) {
    throw new InvalidArgumentException('Unknown cross-major Redis cache phase.');
}

$project = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::project($project);
$reports = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::path($reports);
\Infocyph\Foundation\Tests\Fixtures\ProbeInput::autoload($autoload);

$config = new ConfigRepository([
    'app' => ['base_path' => $project],
    'cache' => [
        'default' => 'retained',
        'stores' => [
            'retained' => [
                'driver' => 'redis',
                'dsn' => 'redis://127.0.0.1:6379',
                'namespace' => 'foundation-major-cutover',
            ],
        ],
    ],
]);
$factory = new CacheLayerFactory(
    $config,
    new PathManager($project, ['cache' => 'storage/cache']),
    static function (?string $name = null): never {
        unset($name);

        throw new LogicException('Native Redis cache verification must not resolve a SQL connection.');
    },
);
$cache = $factory->make('retained');

$redis = new Redis();
if ($redis->connect('127.0.0.1', 6379, 2.0) !== true) {
    throw new RuntimeException('Dedicated Redis snapshot service is unavailable.');
}

$expected = ['session' => 'legacy-session', 'replay_denied' => true, 'account' => 'legacy-account'];
$snapshot = $reports . '/original-cache-snapshot.json';

try {
    if ($phase === 'old-seed') {
        if (!$cache->set('replay-state', $expected, 3600)) {
            throw new RuntimeException('Original native CacheLayer could not persist replay-denial state.');
        }
        if ($cache->get('replay-state') !== $expected) {
            throw new RuntimeException('Original native CacheLayer could not read its persisted state.');
        }

        $keys = foundationCutoverRedisKeys($redis->keys('*'));
        if ($keys === []) {
            throw new RuntimeException('Native Redis contains no persisted original-source cache entries.');
        }

        $entries = [];
        foreach ($keys as $key) {
            $entries[$key] = foundationCutoverRedisEntry($redis->dump($key), $redis->pttl($key));
        }
        ksort($entries, SORT_STRING);
        if (file_put_contents($snapshot, json_encode($entries, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL) === false) {
            throw new RuntimeException('Unable to preserve dedicated Redis state snapshot.');
        }
    } elseif ($phase === 'old-restore') {
        $entries = json_decode((string) file_get_contents($snapshot), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($entries) || $entries === []) {
            throw new RuntimeException('Dedicated Redis recovery snapshot is missing.');
        }

        $restore = [];
        foreach ($entries as $key => $entry) {
            if (!is_array($entry)) {
                throw new \UnexpectedValueException('Expected a structured rehearsal record.');
            }
            if (!is_string($entry['dump'] ?? null) || !is_int($entry['ttl_ms'] ?? null)) {
                throw new RuntimeException('Redis recovery snapshot requires encoded bytes and an integer TTL.');
            }
            $bytes = base64_decode($entry['dump'], true);
            if (!is_string($bytes) || $bytes === '' || $entry['ttl_ms'] < -1 || $entry['ttl_ms'] === 0) {
                throw new RuntimeException('Invalid Redis recovery snapshot bytes or TTL.');
            }
            $restore[$key] = ['bytes' => $bytes, 'ttl_ms' => max(0, $entry['ttl_ms'])];
        }

        $keys = foundationCutoverRedisKeys($redis->keys('*'));
        if ($keys !== []) {
            $redis->del(...$keys);
        }
        foreach ($restore as $key => $entry) {
            if ($redis->restore((string) $key, $entry['ttl_ms'], $entry['bytes']) !== true) {
                throw new RuntimeException('Native Redis recovery failed for stored cache entry.');
            }
        }
    } elseif ($phase === 'new-read') {
        if (!$cache->set('candidate-only', 'must-not-survive-rollback', 3600)) {
            throw new RuntimeException('New source cannot write to selected Redis cache.');
        }
    }

    if ($cache->get('replay-state') !== $expected) {
        throw new RuntimeException('Original replay-denial/session cache state changed across versions or rollback.');
    }
    if ($phase === 'new-rollforward' && $cache->get('candidate-only') !== null) {
        throw new RuntimeException('Uncommitted candidate cache writes survived the coherent old-source restore.');
    }

    $report = [
        'phase' => $phase,
        'source_file' => (new ReflectionClass(CacheLayerFactory::class))->getFileName(),
        'retained_sha256' => hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR)),
        'redis_entries' => count(foundationCutoverRedisKeys($redis->keys('*'))),
    ];
    if (file_put_contents($reports . '/cache-' . $phase . '.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL) === false) {
        throw new RuntimeException('Cannot write Redis cutover evidence.');
    }
    fwrite(STDOUT, json_encode($report, JSON_THROW_ON_ERROR) . PHP_EOL);
} finally {
    $redis->close();
}

/**
 * @return list<string>
 * @throws \RuntimeException
 */
function foundationCutoverRedisKeys(mixed $keys): array
{
    if (!is_array($keys)) {
        throw new RuntimeException('Unable to enumerate dedicated Redis snapshot keys.');
    }

    $result = [];
    foreach ($keys as $key) {
        if (!is_string($key)) {
            throw new RuntimeException('Native Redis snapshot keys must be strings.');
        }
        $result[] = $key;
    }

    return $result;
}

/**
 * Native Redis dump and TTL replies must be checked even when a stub narrows the return type.
 *
 * @return array{dump:string,ttl_ms:int}
 * @throws \RuntimeException
 */
function foundationCutoverRedisEntry(mixed $bytes, mixed $ttl): array
{
    if (!is_string($bytes) || !is_int($ttl) || $ttl < -1 || $ttl === 0) {
        throw new RuntimeException('Unable to snapshot raw Redis cache entry.');
    }

    return ['dump' => base64_encode($bytes), 'ttl_ms' => $ttl];
}
