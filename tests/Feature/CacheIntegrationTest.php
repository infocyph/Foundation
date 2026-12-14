<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Adapter\TieredCacheAdapter;
use Infocyph\CacheLayer\Cache\AuthenticationStateCacheInterface;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\CacheLayer\Cache\Lock\FileLockProvider;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\CacheLayer\Cache\Metrics\InMemoryCacheMetricsCollector;
use Infocyph\CacheLayer\Memoize\Memoizer;
use Infocyph\CacheLayer\Memoize\OnceMemoizer;
use Infocyph\DBLayer\DB;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Cache\CacheSchemaManager;
use Infocyph\Foundation\Foundation;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface as SimpleCacheInterface;

it('exposes one native CacheLayer store through Foundation and PSR bindings', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-cache-' . uniqid('', true);
    mkdir($basePath . '/storage/cache/locks', 0775, true);
    mkdir($basePath . '/database', 0775, true);

    $app = Foundation::web([
        'app' => ['base_path' => $basePath],
        'database' => [
            'default' => 'cache',
            'connections' => [
                'cache' => [
                    'driver' => 'sqlite',
                    'database' => 'database/cache.sqlite',
                ],
            ],
        ],
        'cache' => [
            'default' => 'database',
            'compression' => [
                'threshold_bytes' => 1,
                'level' => 5,
            ],
            'security' => [
                'integrity_key' => 'cache-secret',
                'max_payload_bytes' => 4096,
            ],
            'serialization' => [
                'allow_closure_payloads' => false,
                'allow_object_payloads' => false,
            ],
            'stores' => [
                'database' => [
                    'driver' => 'pdo',
                    'connection' => 'cache',
                    'table' => 'cache_entries',
                    'lock' => [
                        'driver' => 'file',
                        'path' => 'storage/cache/locks',
                        'prefix' => 'cache:test:lock:',
                    ],
                ],
            ],
        ],
    ]);

    try {
        $cache = $app->make(CacheInterface::class);

        expect($cache)->toBeInstanceOf(Cache::class)
            ->and($app->make(Cache::class))->toBe($cache)
            ->and($app->make(AuthenticationStateCacheInterface::class))->toBe($cache)
            ->and($app->make(SimpleCacheInterface::class))->toBe($cache)
            ->and($app->make(CacheItemPoolInterface::class))->toBe($cache)
            ->and($app->make('foundation.cache'))->toBe($cache)
            ->and($cache->set('name', 'Ada'))->toBeTrue()
            ->and($cache->get('name'))->toBe('Ada')
            ->and($cache->exportMetrics())->toHaveKey('pdo')
            ->and($basePath . '/database/cache.sqlite')->toBeFile()
            ->and($cache->set('user', (object) ['name' => 'Ada']))->toBeFalse()
            ->and($cache->get('user'))->toBeNull();
    } finally {
        DB::purge();
    }
});

it('passes CacheLayer-native tier descriptors and applies Foundation lock policy', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-cache-tiered-' . uniqid('', true);
    mkdir($basePath . '/storage/cache/tiered', 0775, true);
    mkdir($basePath . '/storage/cache/locks', 0775, true);

    $app = Foundation::web([
        'app' => ['base_path' => $basePath],
        'cache' => [
            'default' => 'tiered',
            'prefix' => 'suite:',
            'stores' => [
                'tiered' => [
                    'driver' => 'tiered',
                    'tiers' => [
                        ['driver' => 'memory'],
                        [
                            'type' => 'file',
                            'dir' => 'storage/cache/tiered/file',
                        ],
                    ],
                    'lock' => [
                        'driver' => 'file',
                        'path' => 'storage/cache/locks',
                    ],
                ],
            ],
        ],
    ]);

    $cache = $app->make(CacheInterface::class);

    expect($cache->set('framework', 'Infbyte'))->toBeTrue()
        ->and($cache->get('framework'))->toBe('Infbyte');

    $reflection = new ReflectionClass($cache);
    $adapter = $reflection->getProperty('adapter')->getValue($cache);
    $lockProvider = $reflection->getProperty('lockProvider')->getValue($cache);

    if (!$adapter instanceof TieredCacheAdapter || !$lockProvider instanceof FileLockProvider) {
        throw new \UnexpectedValueException('Cache adapter and lock provider must match the selected native backends.');
    }

    $chainReflection = new ReflectionClass($adapter);
    $pools = $chainReflection->getProperty('pools')->getValue($adapter);

    expect($pools)->toHaveCount(2);
});

it('rejects malformed native tier descriptor keys rather than discarding them', function (): void {
    $resolver = new \Infocyph\Foundation\Cache\Internal\CacheTierDescriptorResolver(
        new \Infocyph\Foundation\Config\ConfigRepository([]),
        static fn(?string $name): never => throw new \LogicException('Unexpected database resolution: ' . ($name ?? 'default')),
    );

    expect(fn() => $resolver->resolve('tiered', ['tiers' => [['driver' => 'memory', 'unexpected']]]))
        ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'descriptor keys must be strings');
});

it('exposes the configured CacheLayer lock provider directly', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-cache-lock-' . uniqid('', true);
    mkdir($basePath . '/storage/cache/locks', 0775, true);

    $app = Foundation::web([
        'app' => ['base_path' => $basePath],
        'cache' => [
            'default' => 'memory',
            'lock' => [
                'driver' => 'file',
                'path' => 'storage/cache/locks',
            ],
            'stores' => [
                'memory' => ['driver' => 'memory'],
            ],
        ],
    ]);

    $cache = $app->make(CacheInterface::class);
    $lockProperty = new ReflectionProperty($cache, 'lockProvider');
    $cacheLock = $lockProperty->getValue($cache);
    $sharedLock = $app->make(LockProviderInterface::class);

    expect($cacheLock)->toBeInstanceOf(FileLockProvider::class)
        ->and($sharedLock)->toBeInstanceOf(FileLockProvider::class);

    $handle = $sharedLock->acquire('shared-lock', 0.0, 10.0);
    expect($handle)->not->toBeNull()
        ->and($sharedLock->refresh($handle, 10.0))->toBeTrue();
    $sharedLock->release($handle);
});

it('keeps bounded process-local memoizers warm without clearing the shared cache', function (): void {
    $app = Foundation::web([
        'cache' => [
            'default' => 'memory',
            'stores' => [
                'memory' => ['driver' => 'memory'],
            ],
        ],
    ]);

    $cache = $app->make(CacheInterface::class);
    $memoizer = Memoizer::instance();
    $once = OnceMemoizer::instance();
    $memoizer->flush();
    $once->flush();

    $memoCalls = 0;
    $onceCalls = 0;
    $resolver = static function () use (&$memoCalls): int {
        return ++$memoCalls;
    };

    $cache->set('persistent', 'shared');

    $first = [
        $memoizer->get($resolver),
        $memoizer->get($resolver),
        foundationCacheOnceValue($once, $onceCalls),
        foundationCacheOnceValue($once, $onceCalls),
    ];
    $second = [
        $memoizer->get($resolver),
        $memoizer->get($resolver),
        foundationCacheOnceValue($once, $onceCalls),
        foundationCacheOnceValue($once, $onceCalls),
    ];

    expect($first)->toBe([1, 1, 1, 1])
        ->and($second)->toBe([1, 1, 1, 1])
        ->and($memoCalls)->toBe(1)
        ->and($onceCalls)->toBe(1)
        ->and($cache->get('persistent'))->toBe('shared');
});

/**
 * @throws \UnexpectedValueException
 * @throws \LogicException
 */
function foundationCacheOnceValue(OnceMemoizer $memoizer, int &$calls): int
{
    $value = $memoizer->once(static function () use (&$calls): int {
        return ++$calls;
    });
    if (!is_int($value)) {
        throw new \UnexpectedValueException('Once memoizer must preserve its integer payload.');
    }

    return $value;
}

it('keeps CacheLayer database schema lifecycle under the core cache subsystem', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-cache-schema-' . bin2hex(random_bytes(5));
    $cachePath = $basePath . '/storage/cache/cachelayer.sqlite';
    mkdir($basePath . '/storage/cache', 0775, true);

    $app = Foundation::cli([
        'base_path' => $basePath,
        '_config_cache' => false,
        'app' => ['capabilities' => ['cache']],
        'cache' => [
            'default' => 'sqlite',
            'stores' => [
                'sqlite' => [
                    'driver' => 'sqlite',
                    'path' => 'storage/cache/cachelayer.sqlite',
                    'table' => 'foundation_cache_entries',
                ],
            ],
            'transports' => [],
            'clusters' => [],
        ],
    ])->boot();

    try {
        $schemas = new CacheSchemaManager($app);
        $before = $schemas->statuses();

        expect($cachePath)->not->toBeFile()
            ->and($before[0]['state'] ?? null)->toBe('pending')
            ->and($before[0]['installed'] ?? null)->toBeFalse();

        $schemas->install();
        $after = $schemas->statuses(afterInstall: true);

        expect($cachePath)->toBeFile()
            ->and($after[0]['state'] ?? null)->toBe('installed')
            ->and($after[0]['installed'] ?? null)->toBeTrue();
    } finally {
        DB::purge();
        if (is_file($cachePath)) {
            unlink($cachePath);
        }
        if (is_dir($basePath . '/storage/cache')) {
            rmdir($basePath . '/storage/cache');
        }
        if (is_dir($basePath . '/storage')) {
            rmdir($basePath . '/storage');
        }
        if (is_dir($basePath)) {
            rmdir($basePath);
        }
    }
});

it('preserves native tag invalidation and metrics on isolated named application stores', function (): void {
    $app = Foundation::web([
        'cache' => [
            'default' => 'catalog',
            'stores' => [
                'catalog' => ['driver' => 'memory'],
                'reports' => ['driver' => 'memory'],
            ],
        ],
    ]);
    $manager = $app->make(CacheManager::class);
    $catalog = $manager->store();
    $reports = $manager->store('reports');
    $metrics = new InMemoryCacheMetricsCollector();
    $catalog->setMetricsCollector($metrics);

    expect($catalog)->toBe($app->make(CacheInterface::class))
        ->and($reports)->not->toBe($catalog)
        ->and($catalog->setTagged('summary', 'catalog', ['daily'], 300))->toBeTrue()
        ->and($reports->setTagged('summary', 'reports', ['daily'], 300))->toBeTrue()
        ->and($catalog->get('summary'))->toBe('catalog')
        ->and($reports->get('summary'))->toBe('reports')
        ->and($catalog->invalidateTag('daily'))->toBeTrue()
        ->and($catalog->get('summary'))->toBeNull()
        ->and($reports->get('summary'))->toBe('reports')
        ->and($metrics->export())->not->toBeEmpty()
        ->and($catalog->exportMetrics())->not->toBeEmpty();
});

it('uses the same store-local coordination lock for cache and named lock resolution', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-cache-local-lock-' . bin2hex(random_bytes(8));
    mkdir($basePath . '/global', 0775, true);
    mkdir($basePath . '/local', 0775, true);

    $app = Foundation::cli([
        'app' => ['base_path' => $basePath, 'capabilities' => ['cache']],
        'cache' => [
            'default' => 'memory',
            'lock' => ['driver' => 'file', 'path' => 'global'],
            'stores' => [
                'memory' => ['driver' => 'memory', 'lock' => ['path' => 'local']],
                'secondary' => ['driver' => 'memory'],
            ],
        ],
    ]);
    $manager = $app->make(CacheManager::class);
    $cache = $manager->store('memory');
    if (!$cache instanceof AuthenticationStateCacheInterface) {
        throw new LogicException('Expected native authentication-state cache.');
    }
    $cacheLock = $cache->authenticationStateLock();
    if ($cacheLock === null) {
        throw new LogicException('Expected configured native cache lock.');
    }
    $namedLock = $manager->lock('memory');
    $globalLock = $manager->lock('secondary');
    $handle = $cacheLock->acquire('same-resource', 0.0, 10.0);
    $other = null;
    try {
        expect($handle)->not->toBeNull()
            ->and($namedLock->acquire('same-resource', 0.0, 10.0))->toBeNull();
        $other = $globalLock->acquire('same-resource', 0.0, 10.0);
        expect($other)->not->toBeNull();
    } finally {
        if ($handle !== null) {
            $cacheLock->release($handle);
        }
        if ($other !== null) {
            $globalLock->release($other);
        }
    }
});

it('rejects missing Redis connection names rather than silently selecting localhost', function (): void {
    $config = new \Infocyph\Foundation\Config\ConfigRepository([
        'cache' => [
            'connections' => [
                'shared.primary' => ['driver' => 'redis', 'dsn' => 'redis://cache.example.test:6380'],
            ],
        ],
    ]);
    $resolver = \Infocyph\Foundation\Cache\Internal\CacheTierDescriptorResolver::class;
    expect($resolver::redisConnection($config, ['connection' => 'shared.primary'], 'redis'))->toBe([
        'client' => null, 'dsn' => 'redis://cache.example.test:6380',
    ])->and($resolver::redisConnection($config, [], 'valkey'))->toBe([
        'client' => null, 'dsn' => 'valkey://127.0.0.1:6379',
    ])->and(fn() => $resolver::redisConnection($config, ['connection' => 'missing'], 'redis'))
        ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'Cache connection "missing" is not configured.');
});
