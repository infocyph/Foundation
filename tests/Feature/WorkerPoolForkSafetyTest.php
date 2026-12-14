<?php

declare(strict_types=1);

use Infocyph\DBLayer\DB;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Process\ProcessOptions;
use Infocyph\Foundation\Process\ProcessRunner;
use Infocyph\Foundation\Worker\WorkerManager;
use Infocyph\Omnibus\Consumer\NativeWorkerPoolBackend;
use Infocyph\Omnibus\Consumer\RunwireWorkerPoolBackend;
use Infocyph\Omnibus\Consumer\WorkerPool;
use Infocyph\Omnibus\Consumer\WorkerPoolBackend;
use Infocyph\TalkingBytes\Http\HttpClient;

it('rejects a parent cache manager that may retain backend resources before pool fork', function (): void {
    $app = Foundation::worker([
        'cache' => [
            'default' => 'memory',
            'stores' => [
                'memory' => ['driver' => 'memory'],
            ],
        ],
        'messaging' => [
            'workers' => [
                'parallel' => [
                    'transport' => 'shared',
                    'queue' => 'default',
                    'pool' => [
                        'enabled' => true,
                        'concurrency' => 2,
                    ],
                ],
            ],
        ],
    ]);

    $app->make(CacheManager::class)->store();

    expect(fn() => new WorkerManager($app)->run('parallel'))
        ->toThrow(LogicException::class, CacheManager::class);
});

it('rejects an opened DBLayer parent connection before pool fork', function (): void {
    $basePath = foundationForkSafetyDirectory('database');
    if (class_exists(DB::class)) {
        DB::purge();
    }

    try {
        $app = Foundation::worker([
            'app' => ['base_path' => $basePath],
            'database' => [
                'default' => 'testing',
                'connections' => [
                    'testing' => [
                        'driver' => 'sqlite',
                        'database' => ':memory:',
                    ],
                ],
            ],
            'messaging' => foundationForkSafetyMessagingConfig(),
        ]);
        // The fork guard must detect DBLayer's real process-wide facade registry.
        // Execution-owned DBLayerFactory::connection() correctly requires a scope.
        DB::addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ], 'testing')->statement('SELECT 1');

        expect(fn() => new WorkerManager($app)->run('parallel'))
            ->toThrow(LogicException::class, 'DBLayer connections');
    } finally {
        if (class_exists(DB::class)) {
            DB::purge();
        }
        foundationForkSafetyRemove($basePath);
    }
});

it('rejects a resolved TalkingBytes HTTP client before pool fork', function (): void {
    $basePath = foundationForkSafetyDirectory('http');

    try {
        $app = Foundation::worker([
            'app' => ['base_path' => $basePath],
            'messaging' => foundationForkSafetyMessagingConfig(),
        ]);
        $app->execution()->run(static function () use ($app): void {
            expect($app->make(HttpClient::class))->toBe($app->make(HttpClient::class));

            // Resolving a scoped client still makes the parent unsafe to fork.
            expect(fn() => new WorkerManager($app)->run('parallel'))
                ->toThrow(LogicException::class, HttpClient::class);
        });
    } finally {
        foundationForkSafetyRemove($basePath);
    }
});

it('forks initializes terminates and reaps an Omnibus worker child without skipped coverage', function (WorkerPoolBackend $backend): void {
    $requiredFunctions = [
        'pcntl_async_signals',
        'pcntl_fork',
        'pcntl_get_last_error',
        'pcntl_signal',
        'pcntl_signal_get_handler',
        'pcntl_sigprocmask',
        'pcntl_wait',
        'pcntl_waitpid',
        'posix_kill',
    ];
    foreach ($requiredFunctions as $function) {
        expect(function_exists($function))->toBeTrue(sprintf('%s must be available for WorkerPool CI coverage.', $function));
    }
    expect(defined('SIGTERM'))->toBeTrue()
        ->and(defined('SIGINT'))->toBeTrue();

    $parentPid = getmypid();
    \PHPUnit\Framework\Assert::assertIsInt($parentPid);
    $marker = tempnam(sys_get_temp_dir(), 'foundation-worker-pool-');
    \PHPUnit\Framework\Assert::assertIsString($marker);
    $terminate = constant('SIGTERM');
    $interrupt = constant('SIGINT');
    $previousTerminate = pcntl_signal_get_handler($terminate);
    $previousInterrupt = pcntl_signal_get_handler($interrupt);

    try {
        $pool = new WorkerPool(
            workerFactory: static function (int $slot) use ($parentPid, $marker, $terminate): never {
                $childPid = getmypid();
                if (!is_int($childPid)) {
                    throw new RuntimeException('Unable to resolve child PID.');
                }
                file_put_contents(
                    $marker,
                    json_encode(
                        ['parent' => $parentPid, 'child' => $childPid, 'slot' => $slot],
                        JSON_THROW_ON_ERROR,
                    ),
                    LOCK_EX,
                );
                if (!posix_kill($parentPid, $terminate)) {
                    throw new RuntimeException('Unable to request parent WorkerPool shutdown.');
                }

                usleep(250_000);

                throw new RuntimeException('WorkerPool child should have been terminated by the parent.');
            },
            concurrency: 1,
            maximumRestarts: 0,
            restartBackoffSeconds: 0.0,
            shutdownGraceSeconds: 1.0,
            backend: $backend,
        );
        $pool->run();

        $payload = file_get_contents($marker);
        if ($payload === false) {
            throw new RuntimeException('Unable to read the WorkerPool child probe marker.');
        }
        $decoded = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        \PHPUnit\Framework\Assert::assertIsArray($decoded);
        expect($decoded['parent'] ?? null)->toBe($parentPid)
            ->and($decoded['child'] ?? null)->toBeInt()
            ->and($decoded['child'] ?? null)->not->toBe($parentPid)
            ->and($decoded['slot'] ?? null)->toBe(0)
            ->and(pcntl_signal_get_handler($terminate))->toBe($previousTerminate)
            ->and(pcntl_signal_get_handler($interrupt))->toBe($previousInterrupt);

        $childPid = $decoded['child'] ?? null;
        if (!is_int($childPid)) {
            throw new RuntimeException('WorkerPool child PID was not recorded.');
        }
        $status = 0;
        expect(pcntl_waitpid($childPid, $status, WNOHANG))->toBe(-1);
    } finally {
        if (is_file($marker)) {
            unlink($marker);
        }
    }
})->with([
    'standalone native' => fn(): WorkerPoolBackend => new NativeWorkerPoolBackend(),
    'Runwire managed' => fn(): WorkerPoolBackend => new RunwireWorkerPoolBackend(),
]);

it('runs a durable Foundation managed pool across child recycling and drains on runtime control', function (): void {
    $root = foundationForkSafetyDirectory('managed-delivery');

    try {
        $runner = new ProcessRunner();
        $options = new ProcessOptions(timeoutSeconds: 25.0, maxOutputBytes: 65_536, handleSignals: false);
        foreach (['seed', 'run'] as $phase) {
            $result = $runner->run(
                [PHP_BINARY, dirname(__DIR__) . '/Fixtures/ManagedWorkerPoolProbe.php', $root, $phase],
                $options,
            );
            expect(ProcessRunner::exitCode($result))->toBe(0, $result->stderr . $result->stdout);
        }

        $lines = file($root . '/deliveries.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        \PHPUnit\Framework\Assert::assertIsArray($lines);
        expect($lines)->toHaveCount(2);
        $first = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $second = json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR);
        \PHPUnit\Framework\Assert::assertIsArray($first);
        \PHPUnit\Framework\Assert::assertIsArray($second);
        expect($first['value'] ?? null)->toBe('first')
            ->and($second['value'] ?? null)->toBe('second')
            ->and($first['pid'] ?? null)->toBeInt()
            ->and($second['pid'] ?? null)->toBeInt()
            ->and($first['pid'] ?? null)->not->toBe($second['pid'] ?? null);

        $database = new PDO('sqlite:' . $root . '/queue.sqlite');
        foreach (['SELECT COUNT(*) FROM omnibus_messages', 'SELECT COUNT(*) FROM omnibus_failures'] as $sql) {
            $statement = $database->query($sql);
            \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $statement);
            expect($statement->fetchColumn())->toEqual(0);
        }
        expect(glob($root . '/registry/*.json'))->toBe([]);
        unset($database);
    } finally {
        foundationForkSafetyRemove($root);
    }
});

/** @return array<string,mixed> */
function foundationForkSafetyMessagingConfig(): array
{
    return [
        'workers' => [
            'parallel' => [
                'transport' => 'shared',
                'queue' => 'default',
                'pool' => [
                    'enabled' => true,
                    'concurrency' => 2,
                ],
            ],
        ],
    ];
}

function foundationForkSafetyDirectory(string $suffix): string
{
    $directory = sys_get_temp_dir() . '/foundation-fork-safety-' . $suffix . '-' . bin2hex(random_bytes(5));
    mkdir($directory . '/storage', 0775, true);

    return $directory;
}

function foundationForkSafetyRemove(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        \PHPUnit\Framework\Assert::assertInstanceOf(\SplFileInfo::class, $file);
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}
