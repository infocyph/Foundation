<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\Foundation\Cache\CacheLayerFactory;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\Foundation\Foundation;

it('resolves the configured default and explicit store to the same instance in either order', function (): void {
    foreach ([false, true] as $namedFirst) {
        $application = Foundation::cli([
            'app' => ['capabilities' => ['cache']],
            'cache' => [
                'default' => 'memory',
                'prefix' => 'foundation-4-cache-identity:',
                'stores' => ['memory' => ['driver' => 'memory']],
            ],
        ]);

        $manager = $application->make(CacheManager::class);
        $first = $manager->store($namedFirst ? 'memory' : null);
        $second = $manager->store($namedFirst ? null : 'memory');

        expect($first)->toBe($second);

    }
});

it('replaces both names of the configured default without divergent instances', function (): void {
    $application = Foundation::cli([
        'app' => ['capabilities' => ['cache']],
        'cache' => [
            'default' => 'memory',
            'prefix' => 'foundation-4-cache-replacement:',
            'stores' => ['memory' => ['driver' => 'memory']],
        ],
    ]);

    $manager = $application->make(CacheManager::class);
    $replacement = Cache::memory('foundation-4-cache-replacement-custom');

    $manager->useStore($replacement);

    expect($manager->store())->toBe($replacement)
        ->and($manager->store('memory'))->toBe($replacement);

});

it('follows configuration default changes without using a reserved cache alias', function (): void {
    $application = Foundation::cli([
        'app' => ['capabilities' => ['cache']],
        'cache' => [
            'default' => 'memory',
            'prefix' => 'foundation-4-cache-switch:',
            'stores' => [
                'memory' => ['driver' => 'memory'],
                'secondary' => ['driver' => 'memory'],
            ],
        ],
    ]);
    $manager = $application->make(CacheManager::class);
    $original = $manager->store();
    $original->set('switch-marker', 'original', 60);

    $application->config()->set('cache.default', 'secondary');

    expect($manager->store())->toBe($manager->store('secondary'))
        ->and($manager->store())->not->toBe($original)
        ->and($manager->store('memory')->get('switch-marker'))->toBe('original')
        ->and($manager->store()->get('switch-marker'))->toBeNull();

});

it('shares native lock providers by named resource but not acquired handles', function (): void {
    $application = Foundation::cli([
        'app' => ['capabilities' => ['cache']],
        'cache' => [
            'default' => 'memory',
            'prefix' => 'foundation-4-cache-lock:',
            'stores' => ['memory' => ['driver' => 'memory']],
        ],
    ]);
    $manager = $application->make(CacheManager::class);
    $provider = $manager->lock();
    $explicit = $manager->lock('memory');

    expect($provider)->toBe($explicit);

    $first = $provider->acquire('resource-one', 0.0, 5.0);
    $second = $explicit->acquire('resource-two', 0.0, 5.0);
    try {
        expect($first)->not->toBeNull()
            ->and($second)->not->toBeNull()
            ->and($first)->not->toBe($second);

        $manager->useStore(Cache::memory('foundation-4-replacement-lock'), 'memory');

        expect($manager->lock('memory'))->not->toBe($provider)
            ->and($manager->lock())->toBe($manager->lock('memory'));
    } finally {
        $provider->release($first);
        $explicit->release($second);
    }
});

it('does not instantiate the cache backend for a separately configured native lock driver', function (): void {
    $config = new ConfigRepository([
        'cache' => [
            'default' => 'pdo-store',
            'stores' => [
                'pdo-store' => ['driver' => 'pdo', 'connection' => 'primary'],
            ],
            'lock' => ['driver' => 'file', 'directory' => sys_get_temp_dir()],
        ],
    ]);
    $factory = new CacheLayerFactory(
        $config,
        new PathManager(sys_get_temp_dir()),
        static fn(?string $name = null): never => throw new LogicException('Database backend ' . ($name ?? 'default') . ' must remain cold.'),
    );
    $manager = new CacheManager(
        $factory,
        static fn(?string $name = null): never => throw new LogicException('Database backend ' . ($name ?? 'default') . ' must remain cold.'),
    );

    $provider = $manager->lock();

    expect($manager->lock('pdo-store'))->toBe($provider);
});

it('rejects ambiguous derived cache namespaces without changing explicitly selected namespaces', function (): void {
    $config = new ConfigRepository([
        'cache' => [
            'default' => 'auth:state',
            'prefix' => 'foundation:',
            'stores' => [
                'auth:state' => ['driver' => 'memory'],
                'auth.state' => ['driver' => 'memory'],
            ],
        ],
    ]);
    $factory = new CacheLayerFactory(
        $config,
        new PathManager(sys_get_temp_dir()),
        static fn(?string $name = null): never => throw new LogicException('Unexpected database: ' . ($name ?? 'default')),
    );

    expect(fn() => $factory->make('auth:state'))
        ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'same namespace')
        ->and(fn() => $factory->make('auth.state'))
        ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'same namespace');

    $config->set('cache.stores', [
        'auth:state' => ['driver' => 'memory', 'namespace' => 'foundation.auth.state.first'],
        'auth.state' => ['driver' => 'memory', 'namespace' => 'foundation.auth.state.second'],
    ]);
    $first = $factory->make('auth:state');
    $second = $factory->make('auth.state');
    $first->set('marker', 'first');
    expect($second->get('marker'))->toBeNull();
});

it('rejects node cache path traversal and symlink escapes consistently at readiness and construction', function (): void {
    $base = sys_get_temp_dir() . '/foundation-node-containment-' . bin2hex(random_bytes(8));
    $directory = $base . '/storage/cache';
    mkdir($directory, 0700, true);
    mkdir($base . '/outside', 0700);

    try {
        expect(symlink($base . '/outside', $directory . '/escape'))->toBeTrue()
            ->and(PathManager::containsLocalFile($directory, $directory . '/valid.sqlite'))->toBeTrue();
        $config = new ConfigRepository(['app' => ['base_path' => $base], 'paths' => ['cache' => 'storage/cache']]);
        $factory = new CacheLayerFactory(
            $config,
            new PathManager($base, ['cache' => 'storage/cache']),
            static fn(?string $name = null): never => throw new LogicException('Unexpected database resolution: ' . ($name ?? 'default')),
        );
        foreach (['storage/cache/../../outside/escaped.sqlite', 'storage/cache/escape/escaped.sqlite', 'storage/cache'] as $file) {
            $config->set('cache.stores', ['node' => ['driver' => 'node', 'sqlite_file' => $file]]);
            expect(new \Infocyph\Foundation\Config\Internal\CacheTopologyValidator($config)->validate())->toHaveCount(1)
                ->and(fn() => $factory->make('node'))
                ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'inside the configured cache directory');
        }
        expect(is_file($base . '/outside/escaped.sqlite'))->toBeFalse();
    } finally {
        if (is_link($directory . '/escape')) {
            unlink($directory . '/escape');
        }
        rmdir($directory);
        rmdir($base . '/storage');
        rmdir($base . '/outside');
        rmdir($base);
    }
});

it('rejects derived tier namespace collisions before opening any cache backend', function (): void {
    $config = new ConfigRepository([
        'cache' => [
            'prefix' => 'foundation:',
            'stores' => [
                'tiered' => [
                    'driver' => 'tiered',
                    'tiers' => [
                        'a:b' => ['driver' => 'memory'],
                        'a.b' => ['driver' => 'memory'],
                    ],
                ],
            ],
        ],
    ]);
    $factory = new CacheLayerFactory(
        $config,
        new PathManager(sys_get_temp_dir()),
        static fn(?string $name = null): never => throw new LogicException('Unexpected database: ' . ($name ?? 'default')),
    );

    expect(fn() => $factory->make('tiered'))
        ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'same namespace');

    $config->set('cache.stores', [
        'tiered' => ['driver' => 'tiered', 'tiers' => [['driver' => 'memory']]],
        'tiered.tier.0' => ['driver' => 'memory'],
    ]);
    expect(fn() => $factory->make('tiered'))
        ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'same namespace')
        ->and(fn() => $factory->make('tiered.tier.0'))
        ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'same namespace');

    $config->set('cache.stores', [
        'tiered' => ['driver' => 'tiered', 'tiers' => [['driver' => 'memory', 'namespace' => 'tier-memory']]],
        'tiered.tier.0' => ['driver' => 'memory', 'namespace' => 'independent-memory'],
    ]);
    $tiered = $factory->make('tiered');
    $independent = $factory->make('tiered.tier.0');
    expect($tiered->set('marker', 'tiered'))->toBeTrue()
        ->and($independent->get('marker'))->toBeNull();
});

it('validates node references and PDO transport policy using runtime driver normalization', function (): void {
    $config = new ConfigRepository([
        'app' => ['base_path' => sys_get_temp_dir()],
        'paths' => ['cache' => 'foundation-cache-topology-validation'],
        'database' => ['connections' => ['shared' => ['driver' => 'sqlite']]],
        'cache' => [
            'stores' => ['node' => ['database' => 'foundation-cache-topology-validation/node.sqlite']],
            'clusters' => ['events' => [
                'node_id' => 'node-1',
                'transport_identity' => 'events-v1',
                'store' => 'node',
                'transport' => 'shared',
            ]],
            'transports' => ['shared' => ['driver' => 'PDO', 'connection' => 'shared']],
            'counters' => ['rate' => ['driver' => 'REDIS']],
        ],
    ]);
    $validator = new \Infocyph\Foundation\Config\Internal\CacheTopologyValidator($config);
    $issues = $validator->validate();
    expect($issues)->toHaveCount(1)
        ->and($issues[0]->key ?? null)->toBe('cache.transports.shared');

    $config->set('database.connections.shared.driver', 'mysql');
    $config->set('cache.stores.node.driver', 'NODE');
    expect($validator->validate())->toBe([]);

    $config->set('cache.stores.node.database', 'outside.sqlite');
    expect($validator->validate())->toHaveCount(1);
});

it('materializes tier namespaces using the same rules as namespace claims', function (): void {
    $config = new ConfigRepository(['cache' => ['prefix' => 'foundation:']]);
    $resolver = new \Infocyph\Foundation\Cache\Internal\CacheTierDescriptorResolver(
        $config,
        static fn(?string $name = null): never => throw new LogicException('Unexpected database: ' . ($name ?? 'default')),
    );
    $store = ['driver' => 'tiered', 'tiers' => [
        ['driver' => 'memory', 'namespace' => ''],
        ['driver' => 'memory', 'namespace' => 'explicit'],
    ]];

    $tiers = $resolver->resolve('tiered', $store);
    expect($tiers[0]['namespace'])->toBe('foundation.tiered.tier.0')
        ->and($tiers[1]['namespace'])->toBe('explicit');
});
