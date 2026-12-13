<?php

declare(strict_types=1);

use Infocyph\Foundation\Command\CommandDispatcher;
use Infocyph\Foundation\Command\CommandIO;
use Infocyph\Foundation\Command\ExitCode;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Operations\ExecutionHistory;
use Infocyph\Foundation\Operations\RuntimeControl;
use Infocyph\Foundation\Operations\RuntimeProcessRegistry;

final class FoundationOperationsReleaseIO implements CommandIO
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<array<array-key,mixed>> */
    public array $json = [];

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function choice(string $question, array $choices, ?string $default = null): string
    {
        throw new LogicException('Choice input is not expected in this test IO.');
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
    public function info(string $message): void {}

    #[\Override]
    public function interactive(): bool
    {
        return false;
    }

    /** @param array<array-key, mixed> $value */
    #[\Override]
    public function json(array $value): void
    {
        $this->json[] = $value;
    }

    #[\Override]
    public function machineReadable(): bool
    {
        return true;
    }

    #[\Override]
    public function note(string $message): void {}

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function password(string $question): string
    {
        throw new LogicException('Password input is not expected in this test IO.');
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
    public function read(string $question, ?string $default = null): string
    {
        throw new LogicException('Text input is not expected in this test IO.');
    }

    #[\Override]
    public function success(string $message): void {}

    #[\Override]
    public function table(array $headers, array $rows): void {}

    #[\Override]
    public function warning(string $message): void {}

    #[\Override]
    public function write(string $message): void {}

    #[\Override]
    public function writeln(string $message = ''): void {}
}

it('closes maintenance runtime control and process registry operations through real commands', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-operations-' . bin2hex(random_bytes(6));
    mkdir($basePath . '/routes', 0775, true);

    $config = [
        'base_path' => $basePath,
        'app' => [
            'base_path' => $basePath,
            'env' => 'testing',
        ],
        'messaging' => [
            'workers' => [
                'jobs' => [
                    'transport' => 'memory',
                    'queue' => 'jobs',
                ],
            ],
        ],
        'operations' => [
            'runtime_registry' => [
                'path' => 'storage/framework/runtime',
                'visibility' => 'host',
                'stale_seconds' => 1,
            ],
            'runtime_control' => [
                'driver' => 'file',
                'path' => 'storage/framework/runtime-control.json',
            ],
            'maintenance' => [
                'driver' => 'file',
                'path' => 'storage/framework/maintenance.json',
            ],
        ],
    ];

    $dispatcher = CommandDispatcher::project(
        $config,
        manifestPath: $basePath . '/bootstrap/cache/commands.php',
        routesPath: $basePath . '/routes/console.php',
    );
    $registryApp = Foundation::cli($config);
    $registry = new RuntimeProcessRegistry($registryApp);
    $control = new RuntimeControl($registryApp);

    try {
        $initialMaintenance = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'maintenance:status']),
        );
        expect($initialMaintenance['enabled'] ?? null)->toBeFalse()
            ->and($initialMaintenance['driver'] ?? null)->toBe('file');

        $enabled = foundationOperationsPayload(foundationOperationsRun($dispatcher, [
            'infbyte',
            'maintenance:enable',
            '--retry=120',
            '--message=Deploying',
        ]));
        expect($enabled['enabled'] ?? null)->toBeTrue()
            ->and($enabled['retry_after'] ?? null)->toBe(120)
            ->and($enabled['message'] ?? null)->toBe('Deploying')
            ->and($enabled['driver'] ?? null)->toBe('file');

        $enabledStatus = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'maintenance:status']),
        );
        expect($enabledStatus['enabled'] ?? null)->toBeTrue()
            ->and($enabledStatus['retry_after'] ?? null)->toBe(120)
            ->and($enabledStatus['message'] ?? null)->toBe('Deploying');

        $disabled = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'maintenance:disable']),
        );
        $disabledAgain = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'maintenance:disable']),
        );
        expect($disabled)->toBe(['enabled' => false, 'changed' => true])
            ->and($disabledAgain)->toBe(['enabled' => false, 'changed' => false]);

        $runtimeBaseline = $control->token('runtime');
        $runtimeReload = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'runtime:reload']),
        );
        expect($runtimeReload['scope'] ?? null)->toBe('runtime')
            ->and($runtimeReload['token'] ?? null)->toBeString()->not->toBe($runtimeBaseline)
            ->and($control->token('runtime'))->toBe($runtimeReload['token']);

        $scheduleBaseline = $control->token('schedule');
        $scheduleInterrupt = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'schedule:interrupt']),
        );
        expect($scheduleInterrupt['scope'] ?? null)->toBe('schedule')
            ->and($scheduleInterrupt['token'] ?? null)->toBeString()->not->toBe($scheduleBaseline)
            ->and($control->token('schedule'))->toBe($scheduleInterrupt['token']);

        $workerBaseline = $control->token('worker');
        $allWorkerRestart = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'worker:restart']),
        );
        expect($allWorkerRestart['scope'] ?? null)->toBe('worker')
            ->and(array_key_exists('worker', $allWorkerRestart))->toBeTrue()
            ->and($allWorkerRestart['worker'])->toBeNull()
            ->and($allWorkerRestart['token'] ?? null)->toBeString()->not->toBe($workerBaseline)
            ->and($control->token('worker'))->toBe($allWorkerRestart['token']);

        $namedBaseline = $control->token('worker', 'jobs');
        $namedRestart = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'worker:restart', 'jobs']),
        );
        expect($namedRestart['scope'] ?? null)->toBe('worker')
            ->and($namedRestart['worker'] ?? null)->toBe('jobs')
            ->and($namedRestart['token'] ?? null)->toBeString()->not->toBe($namedBaseline)
            ->and($control->token('worker', 'jobs'))->toBe($namedRestart['token']);

        $record = $registry->register('worker', 'jobs');
        $activeStatus = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'worker:status', 'jobs']),
        );
        if (!is_array($activeStatus['configured'] ?? null)) {
            throw new \UnexpectedValueException('Worker status must provide a structured configuration.');
        }
        if (!is_array($activeStatus['configured']['jobs'] ?? null)
            || !is_array($activeStatus['processes'] ?? null)
            || !is_array($activeStatus['processes'][0] ?? null)) {
            throw new \UnexpectedValueException('Worker status must contain configured job and process records.');
        }
        expect($activeStatus['worker'] ?? null)->toBe('jobs')
            ->and($activeStatus['registry_visibility'] ?? null)->toBe('host')
            ->and($activeStatus['configured']['jobs']['type'] ?? null)->toBe('messaging')
            ->and($activeStatus['processes'])->toHaveCount(1)
            ->and($activeStatus['processes'][0]['id'] ?? null)->toBe($record['id'])
            ->and($activeStatus['processes'][0]['running'] ?? null)->toBeTrue();

        foundationOperationsMakeStale($basePath, $record);
        $staleStatus = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'worker:status', 'jobs']),
        );
        \PHPUnit\Framework\Assert::assertIsArray(($staleStatus['processes'] ?? null));
        \PHPUnit\Framework\Assert::assertIsArray(($staleStatus['processes'][0] ?? null));

        expect($staleStatus['processes'])->toHaveCount(1)
            ->and($staleStatus['processes'][0]['id'] ?? null)->toBe($record['id'])
            ->and($staleStatus['processes'][0]['running'] ?? null)->toBeFalse();

        $registry->unregister($record);
        $cleanStatus = foundationOperationsPayload(
            foundationOperationsRun($dispatcher, ['infbyte', 'worker:status', 'jobs']),
        );
        expect($cleanStatus['processes'] ?? null)->toBe([])
            ->and($registry->all('worker', 'jobs'))->toBe([]);
    } finally {
        foundationOperationsRemove($basePath);
    }
});

it('confines registry record identifiers to canonical native UUIDs and ignores mismatched filenames', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-runtime-registry-' . bin2hex(random_bytes(6));
    $directory = $basePath . '/storage/framework/runtime';
    mkdir($directory, 0775, true);
    $registry = new RuntimeProcessRegistry(Foundation::cli([
        'app' => ['base_path' => $basePath, 'env' => 'testing'],
        'operations' => ['runtime_registry' => ['path' => $directory]],
    ]));
    $outside = dirname($directory) . '/outside.json';
    file_put_contents($outside, 'unchanged');

    try {
        $record = $registry->register('worker', 'jobs');
        $invalid = ['id' => '../outside'] + $record;
        expect(fn() => $registry->heartbeat($invalid))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $registry->unregister($invalid))->toThrow(InvalidArgumentException::class)
            ->and(file_get_contents($outside))->toBe('unchanged');

        $duplicate = $directory . '/' . \Infocyph\UID\Id::uuid7() . '.json';
        file_put_contents($duplicate, json_encode($record, JSON_THROW_ON_ERROR));
        expect($registry->all('worker', 'jobs'))->toHaveCount(1);
        $registry->unregister($record);
        expect($registry->all('worker', 'jobs'))->toBe([]);
    } finally {
        foundationOperationsRemove($basePath);
    }
});

/**
 * @param array{id:string,kind:string,name:string,pid:int,started_at:string,heartbeat_at:string,host:string,running:true} $record
 * @throws \RuntimeException
 */
function foundationOperationsMakeStale(string $basePath, array $record): void
{
    $path = $basePath . '/storage/framework/runtime/' . $record['id'] . '.json';
    $record['heartbeat_at'] = '2000-01-01T00:00:00+00:00';
    unset($record['running']);
    $payload = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    if (file_put_contents($path, $payload, LOCK_EX) === false) {
        throw new RuntimeException('Unable to age the runtime registry fixture.');
    }
}

/**
 * @return array<string, mixed>
 * @throws \RuntimeException
 */
function foundationOperationsPayload(FoundationOperationsReleaseIO $io): array
{
    $payload = $io->json[0] ?? null;
    if (!is_array($payload)) {
        throw new RuntimeException('Operations command did not emit a machine-readable payload.');
    }

    return foundationStringMap($payload);
}

/**
 * @param list<string> $argv
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \RuntimeException
 */
function foundationOperationsRun(CommandDispatcher $dispatcher, array $argv): FoundationOperationsReleaseIO
{
    $io = new FoundationOperationsReleaseIO();
    $exit = $dispatcher->run($argv, $io);
    if ($exit !== ExitCode::SUCCESS) {
        throw new RuntimeException(sprintf(
            '%s failed with exit %d: %s',
            $argv[1] ?? 'command',
            $exit,
            implode('; ', $io->errors),
        ));
    }

    return $io;
}

/** @throws \UnexpectedValueException */
function foundationOperationsRemove(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    foreach (((array) scandir($directory)) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (!is_string($entry)) {
            throw new \UnexpectedValueException('Directory listing contains an invalid entry.');
        }

        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($path) && !is_link($path)) {
            foundationOperationsRemove($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}


it('retains bounded newest history records across rotations and filters', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-history-ring-' . bin2hex(random_bytes(6));
    mkdir($basePath, 0775, true);

    try {
        $app = Foundation::cli([
            'base_path' => $basePath,
            '_config_cache' => false,
            'operations' => [
                'history' => ['enabled' => true, 'path' => 'history.jsonl', 'retained_files' => 2],
            ],
        ])->boot();
        $history = new ExecutionHistory($app);
        $path = $history->path();
        for ($file = 2; $file >= 0; --$file) {
            $payload = '';
            for ($offset = 1; $offset <= 5; ++$offset) {
                $id = (2 - $file) * 5 + $offset;
                $payload .= json_encode([
                    'execution_id' => (string) $id,
                    'kind' => $id % 2 === 0 ? 'worker' : 'command',
                    'name' => 'jobs',
                ], JSON_THROW_ON_ERROR) . "\n";
            }
            file_put_contents($file === 0 ? $path : $path . '.' . $file, $payload);
        }

        expect(array_column($history->recent(4), 'execution_id'))->toBe(['15', '14', '13', '12'])
            ->and(array_column($history->recent(3, 'worker', 'jobs'), 'execution_id'))->toBe(['14', '12', '10'])
            ->and(array_column($history->recent(20, 'worker'), 'execution_id'))->toBe(['14', '12', '10', '8', '6', '4', '2'])
            ->and($history->latest('worker')['execution_id'] ?? null)->toBe('14')
            ->and($history->recent(1, 'unknown'))->toBe([]);
    } finally {
        foundationOperationsRemove($basePath);
    }
});

it('preserves corrupt runtime-control state instead of replacing it with a new signal', function (string $contents): void {
    $basePath = sys_get_temp_dir() . '/foundation-runtime-corrupt-' . bin2hex(random_bytes(6));
    mkdir($basePath, 0775, true);
    $path = $basePath . '/control.json';

    try {
        $app = Foundation::cli([
            'base_path' => $basePath,
            '_config_cache' => false,
            'operations' => ['runtime_control' => ['driver' => 'file', 'path' => $path]],
        ])->boot();
        $control = new RuntimeControl($app);
        expect($control->token('runtime'))->toBe('');
        file_put_contents($path, $contents);
        expect(fn() => $control->token('runtime'))->toThrow(RuntimeException::class, 'Runtime-control state is corrupt')
            ->and(fn() => $control->signal('runtime'))->toThrow(RuntimeException::class, 'Runtime-control state is corrupt')
            ->and(file_get_contents($path))->toBe($contents);
    } finally {
        foundationOperationsRemove($basePath);
    }
})->with([
    '',
    'null',
    '42',
    '[1]',
    '{"runtime":false}',
    '{"runtime":{"token":"present"}}',
    '{"invalid":{"token":"present","signaled_at":"now"}}',
    '{"runtime":{"token":"","signaled_at":"now"}}',
]);

it('bounds runtime-control file reads without replacing oversized state', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-runtime-budget-' . bin2hex(random_bytes(6));
    mkdir($basePath, 0775, true);
    $path = $basePath . '/control.json';
    $contents = str_repeat(' ', 1_048_577);

    try {
        $app = Foundation::cli([
            'base_path' => $basePath,
            '_config_cache' => false,
            'operations' => ['runtime_control' => ['driver' => 'file', 'path' => $path]],
        ])->boot();
        $control = new RuntimeControl($app);
        file_put_contents($path, $contents);
        expect(fn() => $control->status())->toThrow(RuntimeException::class, 'Runtime-control state exceeds the file size limit.')
            ->and(fn() => $control->signal('runtime'))->toThrow(RuntimeException::class, 'Runtime-control state exceeds the file size limit.')
            ->and(file_get_contents($path))->toBe($contents);
    } finally {
        foundationOperationsRemove($basePath);
    }
});
