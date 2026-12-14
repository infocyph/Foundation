<?php

declare(strict_types=1);

use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Module\ModuleFeatureLifecycleExecutor;
use Infocyph\Foundation\Module\ModuleFeatureSchemaExecutor;

/**
 * @throws \RuntimeException
 * @throws \UnexpectedValueException
 */
function moduleB3Dir(): string
{
    $path = sys_get_temp_dir() . '/foundation-b3-' . bin2hex(random_bytes(7));
    if (!mkdir($path . '/bin', 0700, true)) {
        throw new RuntimeException('Unable to create the Composer fixture directory.');
    }
    $manifest = '{"name":"test/app","require":{}}';
    if (file_put_contents($path . '/composer.json', $manifest) !== strlen($manifest)) {
        moduleB3Cleanup($path);
        throw new RuntimeException('Unable to write the Composer fixture manifest.');
    }

    return $path;
}

/**
 * @return array{
 *   root_known:bool,
 *   root_requirements:array<string,string>,
 *   installed:array<string,string>,
 *   enabled:list<string>,
 *   selected_features:list<string>,
 *   config:array<string,mixed>,
 *   extensions:list<string>,
 *   published_configs:list<string>
 * }
 */
function moduleB3Context(): array
{
    return [
        'root_known' => true, 'root_requirements' => [], 'installed' => [],
        'enabled' => [], 'selected_features' => [], 'config' => [],
        'extensions' => ['pdo', 'fileinfo', 'hash', 'mbstring', 'ctype'],
        'published_configs' => [],
    ];
}

/** @throws \UnexpectedValueException */
function moduleB3Cleanup(string $path): void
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

/**
 * @return Closure():void
 * @throws \RuntimeException
 */
function moduleB3ComposerStub(string $path): Closure
{
    $stub = <<<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);
file_put_contents(getenv('FOUNDATION_B3_LOG'), json_encode(array_slice($argv, 1)) . "\n", FILE_APPEND);
exit((int) (getenv('FOUNDATION_B3_EXIT') ?: 0));
PHP;
    $executable = $path . '/bin/composer';
    if (file_put_contents($executable, $stub) !== strlen($stub) || !chmod($executable, 0700)) {
        throw new RuntimeException('Unable to create the fake Composer executable.');
    }
    $oldPath = getenv('PATH');
    $oldLog = getenv('FOUNDATION_B3_LOG');
    $oldExit = getenv('FOUNDATION_B3_EXIT');
    $restore = static function () use ($oldPath, $oldLog, $oldExit): void {
        is_string($oldPath) ? putenv('PATH=' . $oldPath) : putenv('PATH');
        is_string($oldLog) ? putenv('FOUNDATION_B3_LOG=' . $oldLog) : putenv('FOUNDATION_B3_LOG');
        is_string($oldExit) ? putenv('FOUNDATION_B3_EXIT=' . $oldExit) : putenv('FOUNDATION_B3_EXIT');
    };

    if (!putenv('PATH=' . $path . '/bin' . PATH_SEPARATOR . (is_string($oldPath) ? $oldPath : ''))
        || !putenv('FOUNDATION_B3_LOG=' . $path . '/commands.jsonl')
        || !putenv('FOUNDATION_B3_EXIT=0')) {
        $restore();
        throw new RuntimeException('Unable to configure the fake Composer environment.');
    }

    return $restore;
}

it('runs only dry-run planning and never writes Composer, config or schema', function (): void {
    $path = moduleB3Dir();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        $result = $runner->apply('install', ['execution.messaging'], moduleB3Context(), dryRun: true);
        expect($result['status'])->toBe('planned')
            ->and($result['phases'][0]['name'])->toBe('plan')
            ->and($path . '/config')->not->toBeDirectory()
            ->and($path . '/commands.jsonl')->not->toBeFile();
    } finally {
        moduleB3Cleanup($path);
    }
});

it('stops after a failed Composer phase and reports deterministic repair steps', function (): void {
    $path = moduleB3Dir();
    $restore = moduleB3ComposerStub($path);
    try {
        putenv('FOUNDATION_B3_EXIT=17');
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        $result = $runner->apply('install', ['data.filesystem'], moduleB3Context(), static fn(): array => moduleB3Context());
        expect($result['status'])->toBe('partial')
            ->and($result['phases'][0]['status'])->toBe('failed')
            ->and($result['phases'][0]['name'])->toBe('composer')
            ->and($result['recovery'])->toContain('repair')
            ->and($path . '/config')->not->toBeDirectory();
    } finally {
        $restore();
        moduleB3Cleanup($path);
    }
});

it('halts when a successful Composer command has not reconciled live root state', function (): void {
    $path = moduleB3Dir();
    $restore = moduleB3ComposerStub($path);
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        $result = $runner->apply('repair', ['data.filesystem'], moduleB3Context(), static fn(): array => moduleB3Context());
        expect($result['status'])->toBe('partial')
            ->and($result['phases'][1]['name'])->toBe('reconcile')
            ->and($result['recovery'])->toContain('repair')
            ->and($path . '/config')->not->toBeDirectory();
    } finally {
        $restore();
        moduleB3Cleanup($path);
    }
});

it('can repeat repair after Composer resolution without re-installing direct packages', function (): void {
    $path = moduleB3Dir();
    $restore = moduleB3ComposerStub($path);
    $context = moduleB3Context();
    $context['root_requirements'] = ['infocyph/pathwise' => '^4.3'];
    $context['installed'] = ['infocyph/pathwise' => '4.3'];
    file_put_contents($path . '/composer.json', '{"name":"test/app","require":{"infocyph/pathwise":"^4.3"}}');
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        $result = $runner->apply('repair', ['data.filesystem'], $context, static fn(): array => $context);
        expect($result['status'])->toBe('complete')
            ->and(array_column($result['phases'], 'name'))->toBe(['composer', 'config', 'schema'])
            ->and($path . '/config/filesystem.php')->toBeFile()
            ->and($path . '/commands.jsonl')->not->toBeFile();
        $again = $runner->apply('repair', ['data.filesystem'], $context, static fn(): array => $context);
        expect($again['status'])->toBe('complete');
    } finally {
        $restore();
        moduleB3Cleanup($path);
    }
});

it('blocks unknown ownership on removal and retains all database and configuration state', function (): void {
    $path = moduleB3Dir();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        $context = moduleB3Context();
        unset($context['selected_features']);
        expect(fn() => $runner->apply('remove', ['security.mfa'], $context))
            ->toThrow(RuntimeException::class, 'Selected feature ownership is unknown')
            ->and(fn() => $runner->apply('remove', ['security.mfa'], $context, dryRun: true))
            ->toThrow(RuntimeException::class, 'Selected feature ownership is unknown');
        $context['selected_features'] = ['security.passkey'];
        $result = $runner->apply('remove', ['security.mfa'], $context);
        expect($result['status'])->toBe('complete')
            ->and($path . '/config')->not->toBeDirectory();
    } finally {
        moduleB3Cleanup($path);
    }
});

it('never runs unrelated Core schema or optional messaging schema without durable selection', function (): void {
    $path = moduleB3Dir();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $schema = new ModuleFeatureSchemaExecutor($app);
        $context = moduleB3Context();
        expect($schema->install(['data.filesystem'], $context))->toBe([])
            ->and($schema->install(['execution.messaging'], $context))->toBe([]);
        $context['config'] = ['messaging' => ['durable' => ['enabled' => true]]];
        expect(fn() => $schema->install(['execution.messaging'], $context))
            ->toThrow(RuntimeException::class, 'Install direct required package');
    } finally {
        moduleB3Cleanup($path);
    }
});

it('removes only unshared feature packages and never deletes persisted application data', function (): void {
    $path = moduleB3Dir();
    $restore = moduleB3ComposerStub($path);
    $context = moduleB3Context();
    $context['root_requirements'] = [
        'infocyph/otp' => '^7.1',
        'web-auth/webauthn-lib' => '^5.3.18',
    ];
    $context['installed'] = [
        'infocyph/otp' => '7.1',
        'web-auth/webauthn-lib' => '5.3.18',
    ];
    $context['selected_features'] = ['security.mfa', 'security.passkey'];
    file_put_contents($path . '/composer.json', json_encode([
        'name' => 'test/app', 'require' => $context['root_requirements'],
    ], JSON_THROW_ON_ERROR));
    $data = $path . '/existing-messages.sqlite';
    file_put_contents($data, 'keep-data');

    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $result = new ModuleFeatureLifecycleExecutor($app)->apply('remove', ['security.passkey'], $context);
        $commands = file($path . '/commands.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($commands) || !isset($commands[0])) {
            throw new \RuntimeException('Expected a recorded Composer lifecycle command.');
        }

        expect($result['status'])->toBe('complete')
            ->and($result['phases'][0]['name'])->toBe('composer')
            ->and($result['phases'][0]['detail'])->toContain('schemas and data retained')
            ->and(json_decode($commands[0], true))->toBe([
                'remove', 'web-auth/webauthn-lib', '--with-all-dependencies', '--no-interaction',
            ])
            ->and(file_get_contents($data))->toBe('keep-data')
            ->and($path . '/config')->not->toBeDirectory();
    } finally {
        $restore();
        moduleB3Cleanup($path);
    }
});

it('never permits Core or QA features to enter the optional lifecycle', function (): void {
    $path = moduleB3Dir();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        expect(fn() => $runner->apply('remove', ['core.auth'], moduleB3Context()))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn() => $runner->apply('install', ['qa.phpforge'], moduleB3Context(), dryRun: true))
            ->toThrow(InvalidArgumentException::class);
    } finally {
        moduleB3Cleanup($path);
    }
});

it('recovers a partially failed config phase with a repeatable repair', function (): void {
    $path = moduleB3Dir();
    $context = moduleB3Context();
    $context['root_requirements'] = ['infocyph/pathwise' => '^4.3'];
    $context['installed'] = ['infocyph/pathwise' => '4.3'];
    file_put_contents($path . '/composer.json', '{"name":"test/app","require":{"infocyph/pathwise":"^4.3"}}');

    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        file_put_contents($path . '/config', 'not a directory');

        $first = $runner->apply('repair', ['data.filesystem'], $context, static fn(): array => $context);
        expect($first['status'])->toBe('partial')
            ->and(array_column($first['phases'], 'name'))->toBe(['composer', 'reconcile'])
            ->and($first['recovery'])->toContain('repair')
            ->and(file_get_contents($path . '/config'))->toBe('not a directory');

        unlink($path . '/config');
        $second = $runner->apply('repair', ['data.filesystem'], $context, static fn(): array => $context);
        expect($second['status'])->toBe('complete')
            ->and($path . '/config/filesystem.php')->toBeFile()
            ->and($path . '/commands.jsonl')->not->toBeFile();
    } finally {
        moduleB3Cleanup($path);
    }
});

it('plans install and explicit activation without running Composer or writing configuration', function (): void {
    $path = moduleB3Dir();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        $result = $runner->apply('install', ['data.database', 'data.filesystem'], moduleB3Context(), dryRun: true, enable: true);
        expect($result['status'])->toBe('planned')
            ->and($result['phases'][0]['detail'])->toContain('activation requested')
            ->and($path . '/config')->not->toBeDirectory()
            ->and($path . '/commands.jsonl')->not->toBeFile();
        $context = moduleB3Context();
        $context['config'] = ['messaging' => ['durable' => ['enabled' => true]]];
        expect(fn() => $runner->apply('install', ['execution.messaging'], $context, dryRun: true, enable: true))->toThrow(RuntimeException::class, 'Select or enable prerequisite')
            ->and(fn() => $runner->apply('repair', ['data.database'], $context, enable: true))->toThrow(InvalidArgumentException::class);
    } finally {
        moduleB3Cleanup($path);
    }
});

it('reports a post-install activation failure without compensating installed packages or configuration', function (): void {
    $path = moduleB3Dir();
    $context = moduleB3Context();
    $context['root_requirements'] = ['infocyph/pathwise' => '^4.3'];
    $context['installed'] = ['infocyph/pathwise' => '4.3'];
    file_put_contents($path . '/composer.json', '{"name":"test/app","require":{"infocyph/pathwise":"^4.3"}}');
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $runner = new ModuleFeatureLifecycleExecutor($app);
        $calls = 0;
        $refresh = static function () use (&$calls, $context): array {
            if (++$calls === 3) {
                throw new RuntimeException('Activation snapshot changed.');
            }
            return $context;
        };
        $result = $runner->apply('install', ['data.filesystem'], $context, $refresh, enable: true);
        expect($result['status'])->toBe('partial')
            ->and(array_column($result['phases'], 'name'))->toBe(['composer', 'config', 'schema', 'activation'])
            ->and($result['phases'][3]['status'])->toBe('failed')
            ->and($result['recovery'])->toContain('re-plan and enable')
            ->and($path . '/config/filesystem.php')->toBeFile()
            ->and($path . '/config/modules.php')->not->toBeFile()
            ->and($path . '/commands.jsonl')->not->toBeFile();
    } finally {
        moduleB3Cleanup($path);
    }
});

it('uses one deduplicated Composer invocation for bulk install and preserves no-dev mode', function (): void {
    $path = moduleB3Dir();
    $restore = moduleB3ComposerStub($path);
    try {
        mkdir($path . '/vendor/composer', 0775, true);
        file_put_contents($path . '/vendor/composer/installed.json', '{"dev":false,"packages":[]}');
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $context = moduleB3Context();
        $result = new ModuleFeatureLifecycleExecutor($app)->apply('install', ['security.mfa', 'security.passkey'], $context, static fn(): array => $context);
        $commands = file($path . '/commands.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        \PHPUnit\Framework\Assert::assertIsArray($commands);
        expect($commands)->toHaveCount(1)
            ->and(json_decode($commands[0], true, flags: JSON_THROW_ON_ERROR))->toBe([
                'require', 'infocyph/otp:^7.1', 'web-auth/webauthn-lib:^5.3.18',
                '--with-all-dependencies', '--no-interaction', '--update-no-dev',
            ])
            ->and($result['status'])->toBe('partial')
            ->and($path . '/config/modules.php')->not->toBeFile();
    } finally {
        $restore();
        moduleB3Cleanup($path);
    }
});

it('rejects stale schema phase snapshots before resolving the database', function (): void {
    $path = moduleB3Dir();
    try {
        $app = Foundation::cli(['base_path' => $path, '_config_cache' => false]);
        $context = moduleB3Context();
        $context['config'] = ['messaging' => ['durable' => ['enabled' => true]]];
        $context['root_requirements'] = ['infocyph/omnibus' => '^4.1', 'infocyph/dblayer' => '^6.41.1'];
        $context['installed'] = ['infocyph/omnibus' => '4.1', 'infocyph/dblayer' => '6.41.1'];
        $context['composer_fingerprint'] = str_repeat('0', 64);
        expect(fn() => new ModuleFeatureSchemaExecutor($app)->install(['execution.messaging'], $context))
            ->toThrow(RuntimeException::class, 'Composer metadata changed');
    } finally {
        moduleB3Cleanup($path);
    }
});
