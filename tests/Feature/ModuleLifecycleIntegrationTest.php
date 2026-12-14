<?php

declare(strict_types=1);

namespace Infocyph;

use Closure;
use FilesystemIterator;
use Infocyph\DBLayer\DB;
use Infocyph\Foundation\Command\CommandDispatcher;
use Infocyph\Foundation\Command\CommandIO;
use Infocyph\Foundation\Command\ExitCode;
use LogicException;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class FoundationModuleLifecycleIO implements CommandIO
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<mixed> */
    public array $payloads = [];

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function choice(string $question, array $choices, ?string $default = null): never
    {
        unset($question, $choices, $default);

        throw new LogicException('Choice input is not expected in module lifecycle tests.');
    }

    #[\Override]
    public function confirm(string $question, bool $default = false): bool
    {
        unset($question, $default);

        return false;
    }

    #[\Override]
    public function error(string $message): void
    {
        $this->errors[] = $message;
    }

    #[\Override]
    public function info(string $message): void
    {
        unset($message);
    }

    #[\Override]
    public function interactive(): bool
    {
        return false;
    }

    #[\Override]
    public function json(mixed $value): void
    {
        $this->payloads[] = $value;
    }

    public function lastPayload(): mixed
    {
        return $this->payloads === [] ? null : $this->payloads[array_key_last($this->payloads)];
    }

    #[\Override]
    public function machineReadable(): bool
    {
        return true;
    }

    #[\Override]
    public function note(string $message): void
    {
        unset($message);
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function password(string $question): never
    {
        unset($question);

        throw new LogicException('Password input is not expected in module lifecycle tests.');
    }

    #[\Override]
    public function quiet(): bool
    {
        return false;
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function read(string $question, ?string $default = null): never
    {
        unset($question, $default);

        throw new LogicException('Text input is not expected in module lifecycle tests.');
    }

    #[\Override]
    public function success(string $message): void
    {
        unset($message);
    }

    #[\Override]
    public function table(array $headers, array $rows): void
    {
        unset($headers, $rows);
    }

    #[\Override]
    public function warning(string $message): void
    {
        unset($message);
    }

    #[\Override]
    public function write(string $message): void
    {
        unset($message);
    }

    #[\Override]
    public function writeln(string $message = ''): void
    {
        unset($message);
    }
}

it('publishes the three-group eight-feature public command inventory in version two', function (): void {
    $path = moduleLifecycleBasePath('public-inventory');

    try {
        $dispatcher = moduleLifecycleDispatcher($path);
        $io = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:list'], $io))->toBe(ExitCode::SUCCESS);

        $payload = $io->lastPayload();
        if (!is_array($payload) || !is_array($payload['modules'] ?? null)) {
            throw new \UnexpectedValueException('Module inventory response requires an array of modules.');
        }
        foreach ($payload['modules'] as $module) {
            if (!is_array($module) || !is_array($module['features'] ?? null)) {
                throw new \UnexpectedValueException('Each inventory module must contain a feature list.');
            }
        }
        expect($payload['schema_version'])->toBe(2)
            ->and(array_column($payload['modules'], 'name'))->toBe(['data', 'security', 'execution'])
            ->and(array_merge(...array_column($payload['modules'], 'features')))->toBe([
                'data.database', 'data.filesystem', 'security.crypto', 'security.validation',
                'security.mfa', 'security.passkey',
                'execution.messaging', 'execution.communication',
            ]);

        $details = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:show', 'data'], $details))->toBe(ExitCode::SUCCESS);
        $detailPayload = $details->lastPayload();
        if (!is_array($detailPayload) || !is_array($detailPayload['states'] ?? null)) {
            throw new \UnexpectedValueException('Module detail response must contain a state map.');
        }
        expect($detailPayload['module'])->toBe('data')
            ->and($detailPayload['schema_version'])->toBe(2)
            ->and(array_keys($detailPayload['states']))->toBe(['data.database', 'data.filesystem']);
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});

it('rejects invalid optional selectors before every planning or lifecycle mutation', function (): void {
    $path = moduleLifecycleBasePath('qualified-only');
    moduleLifecycleWriteComposer($path, []);

    try {
        $dispatcher = moduleLifecycleDispatcher($path);
        foreach ([
            ['module:install', 'unknown'],
            ['module:enable', 'security.unknown'],
            ['module:plan', 'execution.unknown'],
            ['module:schema:install', 'all'],
            ['module:remove', 'core.auth'],
            ['module:config:publish', 'qa.phpforge'],
            ['module:schema:install', 'session'],
            ['module:install', 'auth'],
        ] as [$command, $name]) {
            $io = new FoundationModuleLifecycleIO();
            expect(moduleLifecycleRun($dispatcher, ['infbyte', $command, $name], $io))
                ->toBe(ExitCode::FAILURE)
                ->and($io->errors)->not->toBeEmpty();
        }
        expect($path . '/config/modules.php')->not->toBeFile()
            ->and($path . '/commands.jsonl')->not->toBeFile();
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});

it('plans optional specialist packages and conditional dependencies without activation', function (): void {
    $path = moduleLifecycleBasePath('v2-plan');
    moduleLifecycleWriteComposer($path, []);

    try {
        $dispatcher = moduleLifecycleDispatcher($path, [
            'messaging' => ['durable' => ['enabled' => true]],
        ]);
        $io = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:plan', 'execution.messaging'], $io))
            ->toBe(ExitCode::SUCCESS);
        $plan = $io->lastPayload();
        \PHPUnit\Framework\Assert::assertIsArray($plan);
        \PHPUnit\Framework\Assert::assertIsArray(($plan['effects'] ?? null));
        expect($plan['schema_version'])->toBe(2)
            ->and($plan['requested'])->toBe(['execution.messaging'])
            ->and($plan['required'])->toBe(['data.database', 'execution.messaging'])
            ->and($plan['effects']['require'])->toBe([
                'infocyph/dblayer' => '^6.41.1',
                'infocyph/omnibus' => '^4.1',
            ])
            ->and($plan['effects']['activate'])->toBe([]);
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});

it('executes v2 installation dry runs and preserves Composer and activation state', function (): void {
    $path = moduleLifecycleBasePath('dry-run-v2');
    moduleLifecycleWriteComposer($path, []);

    try {
        $dispatcher = moduleLifecycleDispatcher($path);
        $io = new FoundationModuleLifecycleIO();
        $status = moduleLifecycleRun($dispatcher, [
            'infbyte', 'module:install', 'data', '--feature=filesystem', '--dry-run',
        ], $io);
        $payload = foundationStringMap($io->lastPayload());
        expect($status)->toBe(ExitCode::SUCCESS)
            ->and($payload['schema_version'])->toBe(2)
            ->and($payload['status'])->toBe('planned')
            ->and($payload['features'])->toBe(['data.filesystem'])
            ->and($path . '/config/modules.php')->not->toBeFile()
            ->and($path . '/commands.jsonl')->not->toBeFile();
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});

it('expands mixed CLI bulk selectors and rejects conflicts without mutation', function (): void {
    $path = moduleLifecycleBasePath('bulk-v2');
    moduleLifecycleWriteComposer($path, []);
    try {
        $dispatcher = moduleLifecycleDispatcher($path);
        $io = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:install', 'data', 'data.filesystem', '--dry-run', '--enable'], $io))->toBe(ExitCode::SUCCESS)
            ->and(foundationStringMap($io->lastPayload())['features'])->toBe(['data.database', 'data.filesystem']);
        $show = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:show', 'all'], $show))->toBe(ExitCode::SUCCESS);
        $payload = foundationStringMap($show->lastPayload());
        expect($payload['module'])->toBeNull()
            ->and($payload['selectors'])->toBe(['all'])
            ->and($payload['features'])->toHaveCount(8);
        $doctor = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:doctor', 'execution', 'data.database'], $doctor))->toBe(ExitCode::SUCCESS)
            ->and(foundationStringMap($doctor->lastPayload())['features'])->toBe(['data.database', 'execution.messaging', 'execution.communication']);
        $invalid = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:install', 'all', 'unknown', '--dry-run'], $invalid))->toBe(ExitCode::FAILURE);
        $conflict = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:plan', 'data', 'security', '--feature=database'], $conflict))->toBe(ExitCode::FAILURE)
            ->and($path . '/config/modules.php')->not->toBeFile()
            ->and($path . '/commands.jsonl')->not->toBeFile();
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});

it('rejects enablement before the selected package is installed', function (): void {
    $path = moduleLifecycleBasePath('activation-v2');
    moduleLifecycleWriteComposer($path, []);

    try {
        $io = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun(moduleLifecycleDispatcher($path), [
            'infbyte', 'module:enable', 'data.database',
        ], $io))->toBe(ExitCode::FAILURE)
            ->and(implode(' ', $io->errors))->toContain('Install required package infocyph/dblayer')
            ->and($path . '/config/modules.php')->not->toBeFile();
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});

it('keeps schema sync empty without selected specialist ownership', function (): void {
    $path = moduleLifecycleBasePath('core-only-schema');
    moduleLifecycleWriteComposer($path, []);

    try {
        $io = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun(moduleLifecycleDispatcher($path), [
            'infbyte', 'module:schema:sync',
        ], $io))->toBe(ExitCode::SUCCESS)
            ->and($io->lastPayload())->toBe(['schema_version' => 2, 'schemas' => []]);
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});

function moduleLifecycleBasePath(string $name): string
{
    $basePath = sys_get_temp_dir() . '/foundation-module-lifecycle-' . $name . '-' . bin2hex(random_bytes(5));
    mkdir($basePath, 0775, true);

    return $basePath;
}

/**
 * @param array<string,mixed> $config
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \UnexpectedValueException
 */
function moduleLifecycleDispatcher(string $basePath, array $config = []): CommandDispatcher
{
    $baseConfig = [
        'base_path' => $basePath,
        '_config_cache' => false,
        'app' => [
            'base_path' => $basePath,
            'env' => 'testing',
        ],
    ];

    return CommandDispatcher::project(
        foundationStringMap(array_replace_recursive($baseConfig, $config)),
        manifestPath: $basePath . '/bootstrap/cache/commands.php',
        routesPath: $basePath . '/routes/console.php',
    );
}

/** @return array{Closure():void,string} */
function moduleLifecycleComposerStub(string $basePath): array
{
    $binPath = $basePath . '/bin';
    $commandLog = $basePath . '/commands.jsonl';
    $composerPath = $binPath . '/composer';
    $originalPath = getenv('PATH');
    $originalLog = getenv('FOUNDATION_MODULE_COMMAND_LOG');
    mkdir($binPath, 0775, true);
    file_put_contents($composerPath, <<<'PHP'
#!/usr/bin/env php
<?php

declare(strict_types=1);

$log = getenv('FOUNDATION_MODULE_COMMAND_LOG');
if (!is_string($log) || $log === '') {
    exit(2);
}
file_put_contents(
    $log,
    json_encode(array_slice($argv, 1), JSON_THROW_ON_ERROR) . PHP_EOL,
    FILE_APPEND,
);
PHP);
    chmod($composerPath, 0755);
    putenv('PATH=' . $binPath . PATH_SEPARATOR . (is_string($originalPath) ? $originalPath : ''));
    putenv('FOUNDATION_MODULE_COMMAND_LOG=' . $commandLog);

    $restore = static function () use ($originalPath, $originalLog): void {
        is_string($originalPath) ? putenv('PATH=' . $originalPath) : putenv('PATH');
        is_string($originalLog)
            ? putenv('FOUNDATION_MODULE_COMMAND_LOG=' . $originalLog)
            : putenv('FOUNDATION_MODULE_COMMAND_LOG');
    };

    return [$restore, $commandLog];
}

/** @return list<list<string>> */
function moduleLifecycleCommands(string $commandLog): array
{
    return array_map(
        static function (string $command): array {
            $decoded = json_decode($command, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || array_any($decoded, static fn(mixed $value): bool => !is_string($value))) {
                throw new RuntimeException('Invalid module lifecycle command log entry.');
            }

            return \Infocyph\Foundation\Tests\Fixtures\ProbeInput::arguments($decoded);
        },
        (($commands = file($commandLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) === false
            ? throw new RuntimeException('Unable to read module lifecycle command log.')
            : $commands),
    );
}

/** @param array<string,string> $requirements */
function moduleLifecycleWriteComposer(string $basePath, array $requirements): void
{
    file_put_contents($basePath . '/composer.json', json_encode([
        'name' => 'example/application',
        'require' => $requirements,
    ], JSON_THROW_ON_ERROR));
}

/**
 * @param list<string> $argv
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \UnexpectedValueException
 */
function moduleLifecycleRun(
    CommandDispatcher $dispatcher,
    array $argv,
    FoundationModuleLifecycleIO $io,
): int {
    try {
        return $dispatcher->run($argv, $io);
    } finally {
        DB::purge();
    }
}

/**
 * @throws \RuntimeException
 */
function moduleLifecycleScalar(string $databasePath, string $sql): mixed
{
    $statement = new PDO('sqlite:' . $databasePath)->query($sql);
    if ($statement === false) {
        throw new RuntimeException('Unable to execute module lifecycle scalar query.');
    }

    return $statement->fetchColumn();
}

/**
 * @throws \RuntimeException
 */
function moduleLifecycleTableExists(string $databasePath, string $table): bool
{
    if (!is_file($databasePath)) {
        return false;
    }
    $statement = new PDO('sqlite:' . $databasePath)->prepare(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1",
    );
    if ($statement === false) {
        throw new RuntimeException('Unable to prepare module lifecycle table probe.');
    }
    $statement->execute([$table]);

    return $statement->fetchColumn() !== false;
}

/** @throws \UnexpectedValueException */
function moduleLifecycleRemoveDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if (!$file instanceof \SplFileInfo) {
            throw new \UnexpectedValueException('Expected a filesystem iterator entry.');
        }

        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}

it('preserves a compiled release generation when disabling an already disabled feature', function (): void {
    $path = moduleLifecycleBasePath('no-op-invalidation');
    moduleLifecycleWriteComposer($path, []);
    mkdir($path . '/config', 0775, true);
    file_put_contents($path . '/config/modules.php', "<?php return ['features' => ['data.database' => false]];\n");
    $generation = $path . '/storage/releases/generations/unchanged';
    mkdir($generation, 0775, true);
    file_put_contents($generation . '/marker.txt', 'retain');

    try {
        $dispatcher = moduleLifecycleDispatcher($path, [
            'modules' => ['features' => ['data.database' => false]],
        ]);
        $io = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:disable', 'data.database'], $io))
            ->toBe(ExitCode::SUCCESS)
            ->and($generation . '/marker.txt')->toBeFile()
            ->and(file_get_contents($generation . '/marker.txt'))->toBe('retain');

        $again = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun($dispatcher, ['infbyte', 'module:disable', 'data.database'], $again))
            ->toBe(ExitCode::SUCCESS)
            ->and($generation . '/marker.txt')->toBeFile();
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});

it('activates installed bulk features once and invalidates only a changed release', function (): void {
    $path = moduleLifecycleBasePath('bulk-enable-release');
    moduleLifecycleWriteComposer($path, ['infocyph/dblayer' => '^6.41.1', 'infocyph/pathwise' => '^4.3']);
    mkdir($path . '/vendor/composer', 0775, true);
    file_put_contents($path . '/vendor/composer/installed.json', '{"packages":[{"name":"infocyph/dblayer","version":"6.41.1"},{"name":"infocyph/pathwise","version":"4.3"}]}');
    $generation = $path . '/storage/releases/generations/unchanged';
    mkdir($generation, 0775, true);
    \Infocyph\Foundation\Runtime\ReleaseGenerationLease::initialize($generation);
    file_put_contents($generation . '/marker.txt', 'old');
    try {
        $dispatcher = moduleLifecycleDispatcher($path);
        $io = new FoundationModuleLifecycleIO();
        $status = moduleLifecycleRun($dispatcher, ['infbyte', 'module:install', 'data', '--enable'], $io);
        \PHPUnit\Framework\Assert::assertSame(ExitCode::SUCCESS, $status, json_encode([$io->errors, $io->lastPayload()], JSON_THROW_ON_ERROR));
        expect(foundationStringMap($io->lastPayload())['status'])->toBe('complete')
            ->and($path . '/config/modules.php')->toBeFile()
            ->and($generation . '/marker.txt')->not->toBeFile();
        $config = new \Infocyph\Foundation\Config\ConfigLoader()->load([
            'app' => ['base_path' => $path, 'load_env' => false],
            '_config_cache' => false,
        ]);
        expect($config->get('modules.features'))->toBe(['data.database' => true, 'data.filesystem' => true])
            ->and($path . '/commands.jsonl')->not->toBeFile();
        mkdir($generation, 0775, true);
        \Infocyph\Foundation\Runtime\ReleaseGenerationLease::initialize($generation);
        file_put_contents($generation . '/marker.txt', 'retain');
        $again = new FoundationModuleLifecycleIO();
        expect(moduleLifecycleRun(moduleLifecycleDispatcher($path), ['infbyte', 'module:install', 'data', '--enable'], $again))->toBe(ExitCode::SUCCESS)
            ->and(file_get_contents($generation . '/marker.txt'))->toBe('retain');
    } finally {
        moduleLifecycleRemoveDirectory($path);
    }
});
