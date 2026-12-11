<?php

declare(strict_types=1);

use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Module\ModuleFeatureConfigPublisher;

function featureConfigBasePath(): string
{
    $path = sys_get_temp_dir() . '/foundation-feature-config-' . bin2hex(random_bytes(6));
    mkdir($path, 0775, true);

    return $path;
}

/**
 * @return array{
 *   root_known:bool,
 *   root_requirements:array<string,string>,
 *   installed:array<string,string>,
 *   enabled:list<string>,
 *   config:array<string,mixed>,
 *   extensions:list<string>,
 *   published_configs:list<string>
 * }
 */
function featureConfigContext(): array
{
    return [
        'root_known' => true,
        'root_requirements' => [],
        'installed' => [],
        'enabled' => [],
        'config' => [],
        'extensions' => ['pdo', 'fileinfo', 'hash', 'mbstring', 'ctype'],
        'published_configs' => [],
    ];
}

/** @throws \UnexpectedValueException */
function featureConfigCleanup(string $path): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
        if (!$file instanceof \SplFileInfo) {
            throw new \UnexpectedValueException('Expected a filesystem iterator entry.');
        }

        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
}

it('publishes only selected feature config without enabling siblings', function (): void {
    $path = featureConfigBasePath();

    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $publisher = new ModuleFeatureConfigPublisher($app);
        $result = $publisher->publish(['execution.communication'], featureConfigContext());

        expect($result['planned'])->toBe(['communication.php'])
            ->and($result['published'])->toBe([$path . '/config/communication.php'])
            ->and($result['existing'])->toBe([])
            ->and($path . '/config/communication.php')->toBeFile()
            ->and($path . '/config/messaging.php')->not->toBeFile()
            ->and($path . '/config/modules.php')->not->toBeFile();
    } finally {
        featureConfigCleanup($path);
    }
});

it('includes conditional prerequisites while retaining application-owned config', function (): void {
    $path = featureConfigBasePath();
    mkdir($path . '/config');
    $applicationOwned = "<?php\nreturn ['owned' => true];\n";
    file_put_contents($path . '/config/database.php', $applicationOwned);
    $context = featureConfigContext();
    $context['config'] = ['messaging' => ['durable' => ['enabled' => true]]];

    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $publisher = new ModuleFeatureConfigPublisher($app);
        $result = $publisher->publish(['execution.messaging'], $context);

        expect($result['planned'])->toBe(['database.php', 'messaging.php'])
            ->and($result['published'])->toBe([$path . '/config/messaging.php'])
            ->and($result['existing'])->toBe([$path . '/config/database.php'])
            ->and(file_get_contents($path . '/config/database.php'))->toBe($applicationOwned)
            ->and($path . '/config/messaging.php')->toBeFile();
    } finally {
        featureConfigCleanup($path);
    }
});

it('plans configuration without disk mutations in dry-run mode', function (): void {
    $path = featureConfigBasePath();

    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $publisher = new ModuleFeatureConfigPublisher($app);
        $result = $publisher->publish(['data.database'], featureConfigContext(), true);

        expect($result)->toBe(['planned' => ['database.php'], 'published' => [], 'existing' => []])
            ->and($path . '/config')->not->toBeDirectory();
    } finally {
        featureConfigCleanup($path);
    }
});

it('rejects missing platform prerequisites without creating config', function (): void {
    $path = featureConfigBasePath();
    $context = featureConfigContext();
    $context['extensions'] = [];

    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $publisher = new ModuleFeatureConfigPublisher($app);

        expect(fn() => $publisher->publish(['data.database'], $context))
            ->toThrow(RuntimeException::class, 'Extension pdo is required')
            ->and($path . '/config')->not->toBeDirectory();
    } finally {
        featureConfigCleanup($path);
    }
});

it('rejects symbolic-linked project config directories without writing outside application root', function (): void {
    $path = featureConfigBasePath();
    $outside = sys_get_temp_dir() . '/foundation-config-outside-' . bin2hex(random_bytes(6));
    mkdir($outside, 0775, true);
    symlink($outside, $path . '/config');

    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $publisher = new ModuleFeatureConfigPublisher($app);
        expect(fn() => $publisher->publish(['execution.communication'], featureConfigContext()))
            ->toThrow(RuntimeException::class, 'Refusing symbolic-linked project config directory.')
            ->and($outside . '/communication.php')->not->toBeFile();
    } finally {
        featureConfigCleanup($path);
        rmdir($outside);
    }
});

it('refuses stale configuration publication snapshots before writing templates', function (): void {
    $path = featureConfigBasePath();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $context = featureConfigContext();
        $context['configuration_fingerprint'] = str_repeat('0', 64);
        $context['activation_fingerprint'] = str_repeat('0', 64);
        expect(fn() => new ModuleFeatureConfigPublisher($app)->publish(['data.database'], $context))
            ->toThrow(RuntimeException::class, 'Feature configuration changed')
            ->and($path . '/config')->not->toBeDirectory();
    } finally {
        featureConfigCleanup($path);
    }
});
