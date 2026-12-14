<?php

declare(strict_types=1);

use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Module\ModuleFeatureCommandSnapshot;
use Infocyph\Foundation\Module\ModuleFeaturePlanner;

function foundationB6Project(): string
{
    $path = sys_get_temp_dir() . '/foundation-b6-catalog-' . bin2hex(random_bytes(5));
    mkdir($path . '/vendor/composer', 0775, true);
    mkdir($path . '/config', 0775, true);
    file_put_contents($path . '/composer.json', json_encode([
        'name' => 'test/application',
        'require' => ['infocyph/dblayer' => '^6.41.1'],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($path . '/vendor/composer/installed.json', json_encode([
        'packages' => [
            ['name' => 'infocyph/dblayer', 'version' => '6.41.1.0', 'pretty_version' => '6.41.1'],
        ],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($path . '/config/database.php', "<?php return [];\n");

    return $path;
}

/** @throws \UnexpectedValueException */
function foundationB6Clean(string $path): void
{
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if (!$file instanceof \SplFileInfo) {
            throw new \UnexpectedValueException('Expected a filesystem iterator entry.');
        }

        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
}

it('reads a fresh root Composer and selected-feature project snapshot for the v2 planner', function (): void {
    $path = foundationB6Project();
    try {
        $app = Foundation::cli([
            'base_path' => $path,
            '_config_cache' => false,
            'modules' => ['features' => ['data.filesystem' => false, 'data.database' => true]],
        ]);
        $state = new ModuleFeatureCommandSnapshot($app)->capture();
        $plan = new ModuleFeaturePlanner()->plan('install', ['data.database'], $state);

        expect($state['composer_fingerprint'] ?? '')->toMatch('/^[a-f0-9]{64}$/D')
            ->and($state['configuration_fingerprint'] ?? '')->toMatch('/^[a-f0-9]{64}$/D')
            ->and($state['activation_fingerprint'] ?? '')->toMatch('/^[a-f0-9]{64}$/D')
            ->and($state['root_known'])->toBeTrue()
            ->and($state['root_requirements'])->toBe(['infocyph/dblayer' => '^6.41.1'])
            ->and($state['installed']['infocyph/dblayer'] ?? null)->toBe('6.41.1.0')
            ->and($state['enabled'])->toBe(['data.database'])
            ->and($state['selected_features'] ?? null)->toBe(['data.database', 'data.filesystem'])
            ->and($state['published_configs'] ?? null)->toBe(['database.php'])
            ->and($plan['effects']['require'])->toBe([])
            ->and($plan['applicable'])->toBeTrue();
    } finally {
        foundationB6Clean($path);
    }
});

it('fails closed on unsafe or missing root ownership rather than guessing direct Composer state', function (): void {
    $path = foundationB6Project();
    try {
        unlink($path . '/composer.json');
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $snapshot = new ModuleFeatureCommandSnapshot($app)->capture();

        expect($snapshot['root_known'])->toBeFalse()
            ->and($snapshot['root_requirements'])->toBe([])
            ->and(new ModuleFeaturePlanner()->plan('install', ['data.database'], $snapshot)['applicable'])->toBeFalse();
    } finally {
        foundationB6Clean($path);
    }
});


it('preserves explicitly configured disabled feature ownership for shared package removal', function (): void {
    $path = foundationB6Project();
    try {
        $app = Foundation::cli([
            'base_path' => $path,
            '_config_cache' => false,
            'modules' => ['features' => [
                'security.mfa' => false,
                'security.passkey' => false,
            ]],
        ]);
        $snapshot = new ModuleFeatureCommandSnapshot($app)->capture();
        expect($snapshot['enabled'])->toBe([])
            ->and($snapshot['selected_features'] ?? null)->toBe(['security.mfa', 'security.passkey']);
    } finally {
        foundationB6Clean($path);
    }
});

it('accepts real short installed Composer versions without false incompatibility', function (): void {
    $path = foundationB6Project();
    try {
        $manifest = $path . '/vendor/composer/installed.json';
        file_put_contents($manifest, json_encode(['packages' => [[
            'name' => 'infocyph/dblayer', 'version_normalized' => '6.41.1.0',
            'version' => '6.41.1', 'pretty_version' => '6.41.1',
        ]]], JSON_THROW_ON_ERROR));
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $snapshot = new ModuleFeatureCommandSnapshot($app)->capture();
        expect($snapshot['installed']['infocyph/dblayer'])->toBe('6.41.1.0')
            ->and((new ModuleFeaturePlanner()->plan('install', ['data.database'], $snapshot))['applicable'])->toBeTrue();

        file_put_contents($manifest, json_encode(['packages' => [[
            'name' => 'infocyph/dblayer', 'pretty_version' => '6.41.1',
        ]]], JSON_THROW_ON_ERROR));
        $fallback = new ModuleFeatureCommandSnapshot($app)->capture();
        expect($fallback['installed']['infocyph/dblayer'])->toBe('6.41.1')
            ->and((new ModuleFeaturePlanner()->plan('install', ['data.database'], $fallback))['applicable'])->toBeTrue();
    } finally {
        foundationB6Clean($path);
    }
});

it('rejects Composer metadata changed after the v2 plan before locked activation', function (): void {
    $path = foundationB6Project();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $snapshot = new ModuleFeatureCommandSnapshot($app)->capture();
        $activation = new \Infocyph\Foundation\Module\ModuleActivationManager($app);
        $manifest = $path . '/vendor/composer/installed.json';
        $contents = file_get_contents($manifest);
        if ($contents === false) {
            throw new \RuntimeException('Unable to read installed Composer metadata.');
        }
        file_put_contents($manifest, str_replace('6.41.1.0', '6.41.2.0', $contents));

        expect(fn() => $activation->applyFeatures('enable', ['data.database'], $snapshot))
            ->toThrow(RuntimeException::class, 'Composer metadata changed')
            ->and(is_file($path . '/config/modules.php'))->toBeFalse();
    } finally {
        foundationB6Clean($path);
    }
});

it('reloads changed application policy and rejects a plan captured before that change', function (): void {
    $path = foundationB6Project();
    try {
        file_put_contents($path . '/config/auth.php', "<?php return ['drivers' => ['passwords' => 'native']];\n");
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $snapshots = new ModuleFeatureCommandSnapshot($app);
        $old = $snapshots->capture();
        file_put_contents($path . '/config/auth.php', "<?php return ['drivers' => ['passwords' => 'security']];\n");

        $current = $snapshots->capture();
        if (!is_array($current['config']['auth'] ?? null)
        || !is_array($current['config']['auth']['drivers'] ?? null)) {
            throw new \UnexpectedValueException('Expected a structured module configuration snapshot.');
        }
        expect(fn() => $snapshots->assertCurrent($old))->toThrow(RuntimeException::class, 'Feature configuration changed')
            ->and($current['config']['auth']['drivers']['passwords'])->toBe('security');
    } finally {
        foundationB6Clean($path);
    }
});

it('accepts a fresh project without a configuration directory when capturing the module plan', function (): void {
    $path = foundationB6Project();
    try {
        unlink($path . '/config/database.php');
        rmdir($path . '/config');
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $snapshot = new ModuleFeatureCommandSnapshot($app)->capture();

        expect($snapshot['root_known'])->toBeTrue()
            ->and($snapshot['configuration_fingerprint'] ?? '')->toBe(hash('sha3-256', serialize([])))
            ->and($snapshot['activation_fingerprint'] ?? '')->toBe(hash('sha3-256', serialize(null)));
    } finally {
        foundationB6Clean($path);
    }
});

it('projects application capability restrictions into fresh feature plans without requiring existing activation', function (bool $override): void {
    $path = foundationB6Project();
    try {
        $app = Foundation::cli([
            'base_path' => $path,
            '_config_cache' => false,
            'app' => ['capabilities' => ['auth']],
            'modules' => ['features' => ['data.database' => false], 'capabilities' => ['database' => $override]],
        ]);
        $snapshot = new ModuleFeatureCommandSnapshot($app)->capture();
        $plan = new ModuleFeaturePlanner()->plan('enable', ['data.database'], $snapshot);
        expect($snapshot['enabled'])->toBe([])
            ->and($plan['states']['data.database']['allowed'])->toBe($override)
            ->and($plan['applicable'])->toBe($override);
    } finally {
        foundationB6Clean($path);
    }
})->with([false, true]);

it('rejects malformed root ownership rather than interpreting it as an empty manifest', function (string $manifest): void {
    $path = foundationB6Project();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        file_put_contents($path . '/composer.json', $manifest);
        $snapshot = new ModuleFeatureCommandSnapshot($app)->capture();
        expect($snapshot['root_known'])->toBeFalse()
            ->and(new ModuleFeaturePlanner()->plan('install', ['data.database'], $snapshot)['applicable'])->toBeFalse();
    } finally {
        foundationB6Clean($path);
    }
})->with(['[]', '{"require":null}', '{"require":["^6.41.1"]}', '{"require":{"infocyph/dblayer":false}}']);
