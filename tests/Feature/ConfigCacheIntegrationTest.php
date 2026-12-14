<?php

declare(strict_types=1);

use Infocyph\ArrayKit\Config\Config as ArrayKitConfig;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Cache\CacheServiceProvider;
use Infocyph\Foundation\Config\ConfigCacheManager;
use Infocyph\Foundation\Config\ConfigLoader;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Foundation;

it('loads lazy namespace caches before project config files', function (): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'source'];\n",
    ]);

    try {
        $config = (new ConfigLoader())->load(['base_path' => $project]);
        $config->warmLazyCache();
        file_put_contents($project . '/config/app.php', "<?php\n\nreturn ['name' => 'changed'];\n");

        $cached = (new ConfigLoader())->load(['base_path' => $project]);

        expect($cached->get('app.name'))->toBe('source')
            ->and(configCacheNamespaceArtifact($project . '/bootstrap/cache/config', 'app'))->toBeFile()
            ->and(configCacheFlatIndexArtifact($project . '/bootstrap/cache/config'))->toBeFile();
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('can bypass and clear lazy config caches', function (): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'source'];\n",
    ]);

    try {
        $cached = (new ConfigLoader())->load(['base_path' => $project]);
        $cached->warmLazyCache();
        file_put_contents($project . '/config/app.php', "<?php\n\nreturn ['name' => 'changed'];\n");

        $bypassed = (new ConfigLoader())->load([
            'base_path' => $project,
            '_config_cache' => false,
        ]);

        $cached->clearLazyCache();

        expect($bypassed->get('app.name'))->toBe('changed')
            ->and(configCacheNamespaceArtifact($project . '/bootstrap/cache/config', 'app'))->not->toBeFile();
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('applies an active preset over lazy project config', function (): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'source'];\n",
    ]);

    try {
        $cached = (new ConfigLoader())->load(['base_path' => $project]);
        $cached->warmLazyCache();

        $config = (new ConfigLoader())->load([
            'base_path' => $project,
            '_preset' => ['app' => ['debug' => true]],
        ]);

        expect($config->get('app.name'))->toBe('source')
            ->and($config->get('app.debug'))->toBeTrue();
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('falls back to source config when a lazy cache file is invalid', function (): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'source'];\n",
        'bootstrap/cache/config/app.php' => "<?php\n\nreturn 'invalid';\n",
    ]);

    try {
        $config = (new ConfigLoader())->load(['base_path' => $project]);

        expect($config->get('app.name'))->toBe('source');
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('boots from a sharded lazy cache without loading environment or scanning config files', function (): void {
    $project = configCacheProject([
        '.env' => "APP_NAME=environment\n",
        'config/app.php' => "<?php\n\nreturn ['name' => 'source'];\n",
    ]);
    $environment = [
        'env_exists' => array_key_exists('APP_NAME', $_ENV),
        'env_value' => $_ENV['APP_NAME'] ?? null,
        'server_exists' => array_key_exists('APP_NAME', $_SERVER),
        'server_value' => $_SERVER['APP_NAME'] ?? null,
        'process_value' => getenv('APP_NAME'),
    ];

    try {
        $loader = new ConfigLoader();
        $config = $loader->load(['base_path' => $project]);
        $loader->writeCache($config, $project . '/bootstrap/cache/config');

        $manifest = $project . '/bootstrap/cache/config/__manifest.php';
        $namespace = configCacheNamespaceArtifact($project . '/bootstrap/cache/config', 'app');
        $flat = configCacheFlatIndexArtifact($project . '/bootstrap/cache/config');
        expect((($__f158_manifestMode = fileperms($manifest)) === false ? throw new \RuntimeException('Unable to read manifest permissions.') : $__f158_manifestMode) & 0777)->toBe(0640)
            ->and((($__f158_namespaceMode = fileperms($namespace)) === false ? throw new \RuntimeException('Unable to read namespace permissions.') : $__f158_namespaceMode) & 0777)->toBe(0640)
            ->and($flat)->toBeFile();

        unlink($project . '/.env');
        unlink($project . '/config/app.php');

        $cached = $loader->load([
            'base_path' => $project,
            '_preset' => ['app' => ['debug' => true]],
        ]);

        expect($cached->get('app.name'))->toBe('source')
            ->and($cached->get('app.debug'))->toBeTrue()
            ->and($cached->get('cache.default'))->toBe('local')
            ->and($cached->lazyNamespaces())->toContain('app', 'auth', 'cache', 'router')
            ->and($manifest)->toBeFile();
    } finally {
        if ($environment['env_exists']) {
            $_ENV['APP_NAME'] = $environment['env_value'];
        } else {
            unset($_ENV['APP_NAME']);
        }

        if ($environment['server_exists']) {
            $_SERVER['APP_NAME'] = $environment['server_value'];
        } else {
            unset($_SERVER['APP_NAME']);
        }

        putenv($environment['process_value'] === false
            ? 'APP_NAME'
            : 'APP_NAME=' . $environment['process_value']);
        configCacheRemoveDirectory($project);
    }
});

it('uses ArrayKit native compiled cache for single mode', function (): void {
    $project = configCacheProject([
        'config/app.php' => <<<'PHP'
<?php

return [
    'name' => 'single',
    'config_cache' => ['type' => 'single'],
];
PHP,
    ]);

    try {
        $loader = new ConfigLoader();
        $config = $loader->load(['base_path' => $project]);
        $loader->writeCache($config, $project . '/bootstrap/cache/config');

        $cacheDirectory = $project . '/bootstrap/cache/config';
        $compiledFile = $cacheDirectory . '/config.php';
        $manifestFile = $cacheDirectory . '/__manifest.php';
        $manifest = \Infocyph\foundationReadPhpFixtureArray($manifestFile);
        $native = new ArrayKitConfig();

        expect($native->loadCache($compiledFile))->toBeTrue()
            ->and($native->get('app.name'))->toBe('single')
            ->and($manifest['_type'] ?? null)->toBe(ConfigLoader::TYPE_SINGLE)
            ->and($manifest['_file'] ?? null)->toBe('config.php')
            ->and($manifest)->not->toHaveKey('_data')
            ->and((($__f158_compiledMode = fileperms($compiledFile)) === false ? throw new \RuntimeException('Unable to read compiled file permissions.') : $__f158_compiledMode) & 0777)->toBe(0640);

        unlink($project . '/config/app.php');

        $cached = $loader->load(['base_path' => $project]);

        expect($cached->get('app.name'))->toBe('single')
            ->and($cached->isCompiled())->toBeTrue()
            ->and($manifestFile)->toBeFile()
            ->and($compiledFile)->toBeFile()
            ->and(configCacheNamespaceArtifact($cacheDirectory, 'app'))->not->toBeFile()
            ->and(configCacheFlatIndexArtifact($cacheDirectory))->not->toBeFile();
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('cleans native config artifacts when switching cache modes', function (): void {
    $project = configCacheProject([
        'config/app.php' => <<<'PHP'
<?php

return [
    'name' => 'switchable',
    'config_cache' => ['type' => 'sharded'],
];
PHP,
    ]);

    try {
        $loader = new ConfigLoader();
        $config = $loader->load(['base_path' => $project]);
        $directory = $project . '/bootstrap/cache/config';

        $loader->writeCache($config, $directory, ConfigLoader::TYPE_SHARDED);
        expect(configCacheNamespaceArtifact($directory, 'app'))->toBeFile()
            ->and(configCacheFlatIndexArtifact($directory))->toBeFile()
            ->and($directory . '/config.php')->not->toBeFile();

        $loader->writeCache($config, $directory, ConfigLoader::TYPE_SINGLE);
        expect($directory . '/config.php')->toBeFile()
            ->and(configCacheNamespaceArtifact($directory, 'app'))->not->toBeFile()
            ->and(configCacheFlatIndexArtifact($directory))->not->toBeFile();

        $loader->writeCache($config, $directory, ConfigLoader::TYPE_SHARDED);
        expect(configCacheNamespaceArtifact($directory, 'app'))->toBeFile()
            ->and(configCacheFlatIndexArtifact($directory))->toBeFile()
            ->and(configCacheNamespaceArtifact($directory, 'config'))->not->toBeFile()
            ->and(configCacheNamespaceArtifact($directory, '__manifest'))->not->toBeFile()
            ->and($directory . '/config.php')->not->toBeFile();
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('falls back to source config when the ArrayKit single cache is corrupt', function (): void {
    $project = configCacheProject([
        'config/app.php' => <<<'PHP'
<?php

return [
    'name' => 'source',
    'config_cache' => ['type' => 'single'],
];
PHP,
    ]);

    try {
        $loader = new ConfigLoader();
        $config = $loader->load(['base_path' => $project]);
        $directory = $project . '/bootstrap/cache/config';
        $loader->writeCache($config, $directory);

        file_put_contents($directory . '/config.php', "<?php\n\nreturn 'corrupt';\n");

        $cached = $loader->load(['base_path' => $project]);

        expect($cached->get('app.name'))->toBe('source')
            ->and($cached->isCompiled())->toBeFalse();
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('lets ArrayKit materialize delayed values for both native config cache layouts', function (): void {
    $environmentKey = 'FOUNDATION_NATIVE_CONFIG_CACHE_TEST';
    $previous = getenv($environmentKey);
    putenv($environmentKey . '=from-environment');

    try {
        foreach ([ConfigLoader::TYPE_SINGLE, ConfigLoader::TYPE_SHARDED] as $type) {
            $project = configCacheProject([
                'config/app.php' => <<<'PHP'
<?php

use Infocyph\ArrayKit\Config\Support\Environment;

return [
    'name' => Environment::ref('FOUNDATION_NATIVE_CONFIG_CACHE_TEST', 'fallback'),
    'computed' => static fn(): string => 'from-closure',
];
PHP,
            ]);

            try {
                $loader = new ConfigLoader();
                $config = $loader->load([
                    'base_path' => $project,
                    '_config_cache' => false,
                ]);
                $directory = $project . '/bootstrap/cache/config';
                $loader->writeCache($config, $directory, $type);

                unlink($project . '/config/app.php');

                $cached = $loader->load(['base_path' => $project]);

                expect($cached->isCompiled())->toBeTrue()
                    ->and($cached->get('app.name'))->toBe('from-environment')
                    ->and($cached->get('app.computed'))->toBe('from-closure');

                if ($type === ConfigLoader::TYPE_SINGLE) {
                    expect($directory . '/config.php')->toBeFile();
                } else {
                    expect(configCacheNamespaceArtifact($directory, 'app'))->toBeFile()
                        ->and(configCacheFlatIndexArtifact($directory))->toBeFile();
                }
            } finally {
                configCacheRemoveDirectory($project);
            }
        }
    } finally {
        putenv($previous === false
            ? $environmentKey
            : $environmentKey . '=' . $previous);
    }
});

it('rejects config cache values outside the ArrayKit materialization contract', function (): void {
    $project = configCacheProject([]);
    $loader = new ConfigLoader();
    $directory = $project . '/bootstrap/cache/config';
    $resource = fopen('php://memory', 'rb');
    if ($resource === false) {
        throw new RuntimeException('Unable to create config cache resource fixture.');
    }

    try {
        expect(fn() => $loader->writeCache(
            new ConfigRepository(['app' => ['invalid' => new stdClass()]]),
            $directory,
            ConfigLoader::TYPE_SINGLE,
            $project,
        ))->toThrow(RuntimeException::class, 'stdClass values are not exportable')
            ->and(fn() => $loader->writeCache(
                new ConfigRepository(['app' => ['invalid' => $resource]]),
                $directory,
                ConfigLoader::TYPE_SHARDED,
                $project,
            ))->toThrow(RuntimeException::class, 'resource (stream) values are not exportable');
    } finally {
        fclose($resource);
        configCacheRemoveDirectory($project);
    }
});

it('falls back to source config when the cache manifest is invalid', function (): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'source'];\n",
        'bootstrap/cache/config/__manifest.php' => "<?php\n\nreturn ['_format' => 99];\n",
    ]);

    try {
        $config = (new ConfigLoader())->load(['base_path' => $project]);

        expect($config->get('app.name'))->toBe('source');
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('compiles provider discovery into the configuration cache', function (): void {
    $project = configCacheProject([
        'bootstrap/providers.php' => sprintf(
            "<?php\n\nreturn ['common' => [%s::class], 'web' => [], 'cli' => [], 'worker' => [], 'scheduler' => []];\n",
            CacheServiceProvider::class,
        ),
    ]);

    try {
        $application = Foundation::cli([
            'base_path' => $project,
            '_config_cache' => false,
        ]);
        $manager = new ConfigCacheManager($application);

        expect($manager->write('bootstrap/cache/config', ConfigLoader::TYPE_SHARDED))
            ->toBe(ConfigLoader::TYPE_SHARDED);

        unlink($project . '/bootstrap/providers.php');

        $cached = Foundation::cli(['base_path' => $project]);

        expect($cached->config()->isCompiled())->toBeTrue()
            ->and($cached->config()->get('providers.common'))->toBe([CacheServiceProvider::class])
            ->and($cached->has(CacheManager::class))->toBeTrue();
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('rejects an unsupported provider group during cache publication without replacing a valid cache', function (string $type): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'original'];\n",
    ]);

    try {
        $application = Foundation::cli(['base_path' => $project, '_config_cache' => false]);
        $manager = new ConfigCacheManager($application);
        expect($manager->write('bootstrap/cache/config', $type))->toBe($type);
        file_put_contents($project . '/config/providers.php', "<?php\n\nreturn ['unexpected' => []];\n");

        expect(fn() => $manager->write('bootstrap/cache/config', $type))
            ->toThrow(RuntimeException::class, 'unsupported group "unexpected"');
        $cached = new ConfigLoader()->load(['base_path' => $project]);
        expect($cached->isCompiled())->toBeTrue()
            ->and($cached->get('app.name'))->toBe('original');
    } finally {
        configCacheRemoveDirectory($project);
    }
})->with([ConfigLoader::TYPE_SINGLE, ConfigLoader::TYPE_SHARDED]);

it('publishes a replacement configuration cache and removes the previous generation only after success', function (): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'first'];\n",
    ]);

    try {
        $application = Foundation::cli(['base_path' => $project, '_config_cache' => false]);
        $manager = new ConfigCacheManager($application);
        $manager->write('bootstrap/cache/config', ConfigLoader::TYPE_SHARDED);
        file_put_contents($project . '/config/app.php', "<?php\n\nreturn ['name' => 'second'];\n");
        $manager->write('bootstrap/cache/config', ConfigLoader::TYPE_SHARDED);

        $cached = new ConfigLoader()->load(['base_path' => $project]);

        expect($cached->get('app.name'))->toBe('second')
            ->and(glob($project . '/bootstrap/cache/config.previous.*'))->toBe([])
            ->and(glob($project . '/bootstrap/cache/config.building.*'))->toBe([]);
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('rejects a linked configuration cache publication root without replacing the link', function (): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'source'];\n",
        'outside/sentinel' => 'external data',
    ]);
    $cache = $project . '/bootstrap/cache/config';
    mkdir(dirname($cache), 0700, true);
    symlink($project . '/outside', $cache);

    try {
        $application = Foundation::cli(['base_path' => $project, '_config_cache' => false]);
        $manager = new ConfigCacheManager($application);

        expect(fn() => $manager->write('bootstrap/cache/config', ConfigLoader::TYPE_SHARDED))
            ->toThrow(RuntimeException::class, 'symbolic link')
            ->and(is_link($cache))->toBeTrue()
            ->and(file_get_contents($project . '/outside/sentinel'))->toBe('external data')
            ->and(glob($cache . '.previous.*'))->toBe([])
            ->and(glob($cache . '.building.*'))->toBe([]);
    } finally {
        if (is_link($cache)) {
            unlink($cache);
        }
        configCacheRemoveDirectory($project);
    }
});

it('recovers or retains the previous cache when publication warnings become exceptions', function (bool $blockRestore): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'source'];\n",
        'previous/sentinel' => 'previous generation',
    ]);
    $directory = $project . '/previous';
    $backup = $project . '/backup';
    $staging = $project . '/missing-stage';

    try {
        $application = Foundation::cli(['base_path' => $project, '_config_cache' => false]);
        $manager = new ConfigCacheManager($application);
        $publish = new ReflectionMethod($manager, 'publish');
        $warnings = 0;
        set_error_handler(static function (int $severity, string $message) use ($blockRestore, $directory, &$warnings): never {
            ++$warnings;
            if ($blockRestore && $warnings === 1) {
                mkdir($directory, 0700);
                file_put_contents($directory . '/blocker', 'another writer');
            }

            throw new ErrorException($message, 0, $severity);
        }, E_WARNING);
        try {
            expect(fn(): mixed => $publish->invoke($manager, $directory, $staging, $backup))
                ->toThrow(RuntimeException::class, $blockRestore ? 'previous cache retained at' : 'Unable to publish config cache');
        } finally {
            restore_error_handler();
        }

        expect($warnings)->toBe($blockRestore ? 2 : 1)
            ->and(file_get_contents(($blockRestore ? $backup : $directory) . '/sentinel'))->toBe('previous generation');
        if ($blockRestore) {
            expect(file_get_contents($directory . '/blocker'))->toBe('another writer');
        } else {
            expect($backup)->not->toBeDirectory();
        }
    } finally {
        configCacheRemoveDirectory($project);
    }
})->with([false, true]);

it('serializes configuration publication and clearing against a stable sibling lock', function (): void {
    $project = configCacheProject([
        'config/app.php' => "<?php\n\nreturn ['name' => 'first'];\n",
    ]);
    $directory = $project . '/bootstrap/cache/config';

    try {
        $manager = new ConfigCacheManager(Foundation::cli(['base_path' => $project, '_config_cache' => false]));
        $manager->write();
        $handle = fopen($directory . '.lock', 'c+');
        if (!is_resource($handle)) {
            throw new RuntimeException('Unable to open the test cache lock.');
        }

        try {
            expect(flock($handle, LOCK_EX | LOCK_NB))->toBeTrue();
            file_put_contents($project . '/config/app.php', "<?php\n\nreturn ['name' => 'second'];\n");
            expect(fn() => $manager->write())->toThrow(RuntimeException::class, 'in progress')
                ->and(fn() => $manager->clear())->toThrow(RuntimeException::class, 'in progress');
            expect((new ConfigLoader())->load(['base_path' => $project])->get('app.name'))->toBe('first')
                ->and(glob($directory . '.building.*'))->toBe([]);
        } finally {
            fclose($handle);
        }

        $manager->write();
        expect((new ConfigLoader())->load(['base_path' => $project])->get('app.name'))->toBe('second')
            ->and($manager->clear())->toBeTrue()
            ->and($directory . '.lock')->toBeFile();
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('keeps production requirements limited to the Foundation runtime core', function (): void {
    $composerSource = file_get_contents(dirname(__DIR__, 2) . '/composer.json');
    if (!is_string($composerSource)) {
        throw new \RuntimeException('Cannot inspect project Composer manifest.');
    }
    $composer = json_decode($composerSource, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($composer)) {
        throw new \UnexpectedValueException('Composer manifest must be a JSON object.');
    }

    expect($composer['require'])->toBe([
        'php' => '^8.4',
        'ext-filter' => '*',
        'composer-runtime-api' => '^2.0',
        'infocyph/arraykit' => '^5.4.0',
        'infocyph/cachelayer' => '^4.2',
        'infocyph/intermix' => '^11.3',
        'infocyph/runwire' => '^4.1.1',
        'infocyph/uid' => '^6.0.2',
        'infocyph/webrick' => '^6.2',
        'psr/cache' => '^3.0',
        'psr/clock' => '^1.0',
        'psr/container' => '^2.0',
        'psr/event-dispatcher' => '^1.0',
        'psr/log' => '^3.0.2',
        'psr/simple-cache' => '^3.0',
    ]);
    if (!is_array($composer['require-dev'] ?? null) || !is_array($composer['suggest'] ?? null)) {
        throw new \UnexpectedValueException('Foundation Composer dev requirements and suggestions must be arrays.');
    }
    expect($composer['minimum-stability'] ?? null)->toBe('stable')
        ->and($composer['require-dev'])->not->toHaveKey('infocyph/cachelayer')
        ->and($composer['require-dev']['infocyph/dblayer'] ?? null)->toBe('^6.41.1')
        ->and($composer['require-dev']['infocyph/epicrypt'] ?? null)->toBe('^3.4')
        ->and($composer['require-dev']['infocyph/omnibus'] ?? null)->toBe('^4.1')
        ->and($composer['require-dev']['infocyph/otp'] ?? null)->toBe('^7.1')
        ->and($composer['require-dev']['infocyph/pathwise'] ?? null)->toBe('^4.3')
        ->and($composer['require-dev']['infocyph/reqshield'] ?? null)->toBe('^3.4')
        ->and($composer['require-dev']['infocyph/talkingbytes'] ?? null)->toBe('^2.4')
        ->and(array_keys($composer['suggest']))->toContain(
            'ext-curl',
            'ext-memcached',
            'ext-openssl',
            'ext-pcntl',
            'ext-pdo',
            'ext-posix',
            'ext-redis',
            'ext-sodium',
            'ext-tokenizer',
            'infocyph/dblayer',
            'infocyph/epicrypt',
            'infocyph/omnibus',
            'infocyph/otp',
            'infocyph/pathwise',
            'infocyph/reqshield',
            'infocyph/talkingbytes',
            'web-auth/webauthn-lib',
        );
});

function configCacheActiveDirectory(string $directory): string
{
    $directory = rtrim($directory, DIRECTORY_SEPARATOR);
    $pointer = $directory . DIRECTORY_SEPARATOR . '.arraykit-generation';
    if (!is_file($pointer) || !is_readable($pointer)) {
        return $directory;
    }

    $generation = trim((string) file_get_contents($pointer));
    if (preg_match('/^\\.arraykit-gen-[a-f0-9]+$/', $generation) !== 1) {
        return $directory;
    }

    $active = $directory . DIRECTORY_SEPARATOR . $generation;

    return is_dir($active) ? $active : $directory;
}

function configCacheFlatIndexArtifact(string $directory): string
{
    $active = configCacheActiveDirectory($directory);
    return $active . DIRECTORY_SEPARATOR . '.arraykit-flat.php';
}

function configCacheNamespaceArtifact(string $directory, string $namespace): string
{
    return configCacheActiveDirectory($directory)
        . DIRECTORY_SEPARATOR
        . $namespace
        . '.php';
}

/**
 * @param array<string, string> $files
 */
function configCacheProject(array $files): string
{
    $root = sys_get_temp_dir() . '/foundation-config-cache-' . bin2hex(random_bytes(5));

    foreach ($files as $path => $contents) {
        $target = $root . DIRECTORY_SEPARATOR . $path;
        $directory = dirname($target);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($target, $contents);
    }

    return $root;
}

function configCacheRemoveDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $items = scandir($directory);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            configCacheRemoveDirectory($path);

            continue;
        }

        unlink($path);
    }

    rmdir($directory);
}

it('preserves root scalar null and deferred values in sharded compiled configuration', function (): void {
    $project = configCacheProject([]);
    $loader = new ConfigLoader();
    $directory = $project . '/bootstrap/cache/config';

    try {
        $config = $loader->load([
            'base_path' => $project,
            '_config_cache' => false,
            'root_flag' => false,
            'root_null' => null,
            'root_number' => 17,
            'root_deferred' => static fn(): string => 'materialized',
        ]);
        $loader->writeCache($config, $directory, ConfigLoader::TYPE_SHARDED);
        $cached = $loader->load(['base_path' => $project, 'root_number' => 19]);
        expect($cached->isCompiled())->toBeTrue()
            ->and($cached->get('root_flag', true))->toBeFalse()
            ->and($cached->get('root_null', 'missing'))->toBeNull()
            ->and($cached->get('root_number'))->toBe(19)
            ->and($cached->get('root_deferred'))->toBe('materialized')
            ->and($cached->all())->toHaveKey('root_flag');

        expect(fn() => $loader->writeCache(
            new ConfigRepository(['__manifest' => ['unsafe' => true]]),
            $directory,
            ConfigLoader::TYPE_SHARDED,
            $project,
        ))->toThrow(InvalidArgumentException::class, 'use single mode');
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('removes obsolete namespaces from a complete native generation without deleting older generations', function (): void {
    $project = configCacheProject(['config/app.php' => "<?php return ['name' => 'source'];"]);
    $loader = new ConfigLoader();
    $directory = $project . '/bootstrap/cache/config';

    try {
        $loader->writeCache(new ConfigRepository([
            'app' => ['name' => 'first'],
            'obsolete' => ['marker' => 'retired'],
        ]), $directory, ConfigLoader::TYPE_SHARDED, $project);
        $oldDirectory = configCacheActiveDirectory($directory);
        $old = $loader->load(['base_path' => $project]);
        expect($old->get('app.name'))->toBe('first')
            ->and($oldDirectory . '/obsolete.php')->toBeFile();

        $loader->writeCache(new ConfigRepository([
            'app' => ['name' => 'second'],
        ]), $directory, ConfigLoader::TYPE_SHARDED, $project);
        $current = $loader->load(['base_path' => $project]);
        expect($current->isCompiled())->toBeTrue()
            ->and($current->get('app.name'))->toBe('second')
            ->and($current->get('obsolete.marker', 'missing'))->toBe('missing')
            ->and(configCacheNamespaceArtifact($directory, 'obsolete'))->not->toBeFile()
            ->and($oldDirectory . '/obsolete.php')->toBeFile()
            ->and($old->get('obsolete.marker'))->toBe('retired');
    } finally {
        configCacheRemoveDirectory($project);
    }
});

it('refuses a non-file native generation pointer before replacing configuration artifacts', function (string $type): void {
    $project = configCacheProject(['config/app.php' => "<?php return ['name' => 'source'];"]);
    $directory = $project . '/bootstrap/cache/config';
    $pointer = $directory . '/.arraykit-generation';
    mkdir($pointer, 0700, true);
    file_put_contents($directory . '/config.php', "<?php return ['previous' => true];");

    try {
        expect(fn() => new ConfigLoader()->writeCache(
            new ConfigRepository(['app' => ['name' => 'candidate']]),
            $directory,
            $type,
            $project,
        ))->toThrow(RuntimeException::class, 'generation pointer must be a regular file');
        expect(is_dir($pointer))->toBeTrue()
            ->and(file_get_contents($directory . '/config.php'))->toBe("<?php return ['previous' => true];")
            ->and($directory . '/__manifest.php')->not->toBeFile();
    } finally {
        configCacheRemoveDirectory($project);
    }
})->with([ConfigLoader::TYPE_SINGLE, ConfigLoader::TYPE_SHARDED]);

it('resolves custom source and cache paths consistently for relative and absolute configuration', function (bool $absolute): void {
    $project = configCacheProject([
        'settings/app.php' => "<?php\n\nreturn ['name' => 'custom-source'];\n",
    ]);

    try {
        $config = new ConfigLoader()->load([
            'base_path' => $project,
            'paths' => ['config' => $absolute ? $project . '/settings/' : 'settings/'],
            '_config_cache' => $absolute ? $project . '/custom-cache/' : 'custom-cache/',
        ]);
        $config->warmLazyCache();
        expect($config->get('app.name'))->toBe('custom-source')
            ->and($config->cacheDirectory())->toBe($project . '/custom-cache')
            ->and(configCacheNamespaceArtifact($project . '/custom-cache', 'app'))->toBeFile();
    } finally {
        configCacheRemoveDirectory($project);
    }
})->with([false, true]);

it('rejects keyed or duplicate namespace lists in a compiled configuration manifest', function (array $namespaces): void {
    $project = configCacheProject(['config/app.php' => "<?php return ['name' => 'source'];"]);
    $directory = $project . '/bootstrap/cache/config';
    try {
        $loader = new ConfigLoader();
        $source = $loader->load(['base_path' => $project, '_config_cache' => false]);
        $loader->writeCache($source, $directory, ConfigLoader::TYPE_SHARDED, $project);
        $path = $directory . '/__manifest.php';
        $manifest = \Infocyph\foundationReadPhpFixtureArray($path);
        $manifest['_namespaces'] = $namespaces;
        file_put_contents($path, '<?php return ' . var_export($manifest, true) . ';');
        $loaded = $loader->load(['base_path' => $project]);
        expect($loaded->isCompiled())->toBeFalse();
    } finally {
        configCacheRemoveDirectory($project);
    }
})->with([[['unexpected' => 'app']], [['app', 'app']]]);
