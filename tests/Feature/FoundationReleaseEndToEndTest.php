<?php

declare(strict_types=1);

namespace Infocyph;

use FilesystemIterator;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Command\CommandContext;
use Infocyph\Foundation\Command\CommandDefinition;
use Infocyph\Foundation\Command\CommandDispatcher;
use Infocyph\Foundation\Command\CommandHandlerInterface;
use Infocyph\Foundation\Command\CommandIO;
use Infocyph\Foundation\Command\CommandRegistry;
use Infocyph\Foundation\Command\ExitCode;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Release\ActiveGeneration;
use Infocyph\Foundation\Release\FoundationReleaseBootstrap;
use Infocyph\Foundation\Release\FoundationReleaseCompiler;
use Infocyph\Foundation\Release\FoundationReleaseRuntime;
use Infocyph\Foundation\Runtime\ExecutionId;
use Infocyph\Foundation\Scheduling\SchedulerRuntime;
use Infocyph\Foundation\Tests\Fixtures\EnvironmentSecretStageObserver;
use Infocyph\Foundation\Tests\Fixtures\ProbeInput;
use Infocyph\Foundation\Worker\WorkerManager;
use Infocyph\Foundation\Worker\WorkerProvider;
use Infocyph\Foundation\Worker\WorkerRuntime;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use RuntimeException;

require_once dirname(__DIR__) . '/Fixtures/EnvironmentSecretStageObserver.php';
require_once dirname(__DIR__) . '/Fixtures/environment_secret_stage_hooks.php';

final readonly class FoundationPhase8ReleaseProbe
{
    public function __construct(public RuntimeMode $runtime) {}
}

final class FoundationPhase8ReleaseScopedProbe
{
    private static int $next = 0;

    public readonly int $sequence;

    /** @api Constructed by native container definitions and compiled runtimes. */
    public function __construct()
    {
        self::$next++;
        $this->sequence = self::$next;
    }
}

final readonly class FoundationPhase8ReleaseCliCommand implements CommandHandlerInterface
{
    public function __construct(private FoundationPhase8ReleaseProbe $probe) {}

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    #[\Override]
    public static function define(CommandDefinition $command): void
    {
        $command->name('phase8:cli')->runtime(RuntimeMode::Cli);
    }

    #[\Override]
    public function run(CommandContext $context): int
    {
        $context->io()->info($this->probe->runtime->value);

        return ExitCode::SUCCESS;
    }
}

final readonly class FoundationPhase8ReleaseSchedulerCommand implements CommandHandlerInterface
{
    public function __construct(private FoundationPhase8ReleaseProbe $probe) {}

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    #[\Override]
    public static function define(CommandDefinition $command): void
    {
        $command->name('phase8:scheduler')->runtime(RuntimeMode::Scheduler);
    }

    #[\Override]
    public function run(CommandContext $context): int
    {
        $context->io()->info($this->probe->runtime->value);

        return ExitCode::SUCCESS;
    }
}

final class FoundationPhase8ReleaseWorkerProvider implements WorkerProvider
{
    public static ?RuntimeMode $observedRuntime = null;

    public function __construct(private readonly FoundationPhase8ReleaseProbe $probe) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \Infocyph\Foundation\Worker\WorkerRestartRequested
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function run(WorkerRuntime $runtime): int
    {
        self::$observedRuntime = $this->probe->runtime;
        $runtime->execute(static fn(): null => null);

        return 0;
    }
}

final class FoundationPhase8ReleaseIO implements CommandIO
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<string> */
    public array $lines = [];

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function choice(string $question, array $choices, ?string $default = null): never
    {
        unset($question, $choices, $default);

        throw new LogicException('Choice input is not expected in release runtime tests.');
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
        $this->lines[] = $message;
    }

    #[\Override]
    public function interactive(): bool
    {
        return false;
    }

    #[\Override]
    public function json(mixed $value): void
    {
        $this->lines[] = json_encode($value, JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function machineReadable(): bool
    {
        return false;
    }

    #[\Override]
    public function note(string $message): void
    {
        $this->lines[] = $message;
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function password(string $question): never
    {
        unset($question);

        throw new LogicException('Password input is not expected in release runtime tests.');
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

        throw new LogicException('Text input is not expected in release runtime tests.');
    }

    #[\Override]
    public function success(string $message): void
    {
        $this->lines[] = $message;
    }

    #[\Override]
    public function table(array $headers, array $rows): void
    {
        unset($headers, $rows);
    }

    #[\Override]
    public function warning(string $message): void
    {
        $this->lines[] = $message;
    }

    #[\Override]
    public function write(string $message): void
    {
        $this->lines[] = $message;
    }

    #[\Override]
    public function writeln(string $message = ''): void
    {
        $this->lines[] = $message;
    }
}

/**
 * Runtime entry point discovered through native provider, route or benchmark metadata.
 *
 * @api
 */
final class FoundationPhase8ReleaseProvider extends ServiceProvider
{
    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        unset($context);
        $builder->factory(
            FoundationPhase8ReleaseProbe::class,
            FactoryDefinition::construct(
                FoundationPhase8ReleaseProbe::class,
                [new ServiceReference(RuntimeMode::class)],
            ),
        );
        $builder->factory(
            FoundationPhase8ReleaseScopedProbe::class,
            FactoryDefinition::construct(FoundationPhase8ReleaseScopedProbe::class),
            LifetimeEnum::Scoped,
        );
        foreach ([
            FoundationPhase8ReleaseCliCommand::class,
            FoundationPhase8ReleaseSchedulerCommand::class,
            FoundationPhase8ReleaseWorkerProvider::class,
        ] as $service) {
            $builder->factory(
                $service,
                FactoryDefinition::construct(
                    $service,
                    [new ServiceReference(FoundationPhase8ReleaseProbe::class)],
                ),
            );
        }
    }
}

/**
 * Runtime entry point discovered through native provider, route or benchmark metadata.
 *
 * @api
 */
final class FoundationPhase8ReleaseWebHandler
{
    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __invoke(): Response
    {
        return Response::json(['generation' => 'phase8-e2e']);
    }
}

it('keeps generated configuration inside private staging and a restricted published generation', function (): void {
    $project = foundationPhase8ReleaseProject();
    $releaseRoot = $project . '/storage/releases';
    $config = foundationPhase8ReleaseConfig($project);
    $config['app'] = [
        ...\foundationStringMap($config['app'] ?? null),
        'release_secret_marker' => 'private-generation-test-secret',
    ];
    $previousUmask = umask(0000);

    try {
        EnvironmentSecretStageObserver::$active = true;
        EnvironmentSecretStageObserver::$configDirectoryMode = null;
        new FoundationReleaseCompiler()->buildAndActivate(
            $config,
            $releaseRoot,
            capabilities: ['web' => [], 'cli' => [], 'worker' => [], 'scheduler' => []],
            generation: 'private-generation',
        );
        $generation = $releaseRoot . '/generations/private-generation';
        $mode = fileperms($generation);
        \PHPUnit\Framework\Assert::assertIsInt($mode);
        $artifact = file_get_contents($generation . '/cli/container.php');
        \PHPUnit\Framework\Assert::assertIsString($artifact);
        expect(EnvironmentSecretStageObserver::$configDirectoryMode)->toBe(0700)
            ->and($mode & 0777)->toBe(0750)
            ->and($artifact)->toContain('private-generation-test-secret');
    } finally {
        EnvironmentSecretStageObserver::$active = false;
        EnvironmentSecretStageObserver::$configDirectoryMode = null;
        EnvironmentSecretStageObserver::$modeAtFirstWrite = null;
        EnvironmentSecretStageObserver::$writes = 0;
        umask($previousUmask);
        \foundationResetWebrickProductionRegistries();
        foundationPhase8ReleaseRemove($project);
    }
});

it('builds activates and boots all four runtimes from one immutable Foundation generation', function (): void {
    $project = foundationPhase8ReleaseProject();
    $releaseRoot = $project . '/storage/releases';
    $config = foundationPhase8ReleaseConfig($project);

    try {
        $release = new FoundationReleaseCompiler()->buildAndActivate(
            $config,
            $releaseRoot,
            capabilities: [
                'web' => [],
                'cli' => [],
                'worker' => [],
                'scheduler' => [],
            ],
            generation: 'phase8-e2e',
        );

        $generation = $releaseRoot . '/generations/phase8-e2e';
        $foundationManifest = \Infocyph\foundationReadPhpFixtureArray($generation . '/foundation.php');
        \PHPUnit\Framework\Assert::assertIsArray(($foundationManifest['worker'] ?? null));
        expect($release['generation'])->toBe('phase8-e2e')
            ->and(new ActiveGeneration()->current($releaseRoot)['generation'])->toBe('phase8-e2e')
            ->and(is_file($generation . '/foundation.php'))->toBeTrue()
            ->and(is_file($generation . '/web/release.json'))->toBeTrue()
            ->and(is_file($generation . '/web/container.php'))->toBeTrue()
            ->and(is_file($generation . '/web/router.php'))->toBeTrue()
            ->and(is_file($generation . '/worker/providers.php'))->toBeTrue()
            ->and($foundationManifest['worker']['provider_topology'] ?? null)->toBe('worker/providers.php')
            ->and($foundationManifest['worker']['provider_topology_sha256'] ?? null)->toMatch('/^[a-f0-9]{64}$/D');

        foreach (['web', 'cli', 'worker', 'scheduler'] as $runtime) {
            $pointer = $generation . '/' . $runtime . '/container.php';
            $target = realpath($pointer);
            \PHPUnit\Framework\Assert::assertIsString($target);
            expect(is_link($pointer))->toBeTrue()
                ->and(is_file($pointer))->toBeTrue()
                ->and(readlink($pointer))->toStartWith('container.php.builds/')
                ->and(is_file(dirname($target) . '/manifest.json'))->toBeTrue();

            if ($runtime !== 'web') {
                expect(is_file($pointer . '.foundation.json'))->toBeTrue();
            }
        }

        $trustedFoundationSha256 = hash_file('sha256', ProbeInput::path($release['manifest']));
        \PHPUnit\Framework\Assert::assertIsString($trustedFoundationSha256);
        expect($trustedFoundationSha256)->toMatch('/^[a-f0-9]{64}$/D');

        $sourceWorkerSupervisor = Foundation::worker($config);
        expect($sourceWorkerSupervisor->booted())->toBeFalse();

        file_put_contents(
            $project . '/routes/web.php',
            "<?php\n\nthrow new RuntimeException('active release rediscovered source routes');\n",
        );
        $loader = new FoundationReleaseRuntime();
        $web = $loader->webPrevalidated($config, $releaseRoot, $trustedFoundationSha256);
        $response = $web->kernel->handle(Request::fake(
            headers: ['Host' => 'phase8.test'],
            uri: 'https://phase8.test/phase8',
        ));
        expect($response->getStatusCode())->toBe(200)
            ->and((string) $response->getBody())->toBe('{"generation":"phase8-e2e"}');

        foundationResetWebrickProductionRegistries();
        $bootstrap = new FoundationReleaseBootstrap($releaseRoot, $trustedFoundationSha256);
        $hostRuntime = \Infocyph\Runwire\RuntimeContext::standalone();
        $host = $bootstrap->create($hostRuntime);
        $hostRequest = \Infocyph\Runwire\RequestContext::create($hostRuntime);
        $writer = new \Infocyph\Foundation\Tests\Fixtures\RunwireCollectingWriter();
        $host->start();

        try {
            $host->handle(new \Infocyph\Runwire\Http\HttpRequest(
                method: 'GET',
                target: '/phase8',
                version: \Infocyph\Runwire\Http\Enum\ProtocolVersion::HTTP_1_1,
                headers: \Infocyph\Runwire\Http\Headers::fromArray(['Host' => 'phase8.test']),
                body: new \Infocyph\Foundation\Tests\Fixtures\RunwireEmptyBody(),
                context: $hostRequest,
            ), $writer, completeResponse: true);
            expect($writer->status)->toBe(200)
                ->and($writer->endCalls)->toBe(1)
                ->and($writer->body)->toBe('{"generation":"phase8-e2e"}')
                ->and($hostRequest->completed())->toBeTrue();
        } finally {
            $host->drain();
            $host->shutdown();
        }
        expect(fn() => new FoundationReleaseBootstrap($releaseRoot, str_repeat('0', 64))->create($hostRuntime))
            ->toThrow(RuntimeException::class);

        file_put_contents(
            $project . '/bootstrap/providers.php',
            "<?php\n\nthrow new RuntimeException('active release rediscovered source providers');\n",
        );
        file_put_contents(
            $project . '/routes/workers.php',
            "<?php\n\nthrow new RuntimeException('active release rediscovered source worker topology');\n",
        );

        $cli = $loader->nonWebPrevalidated($config, RuntimeMode::Cli, $releaseRoot, $trustedFoundationSha256);
        $worker = $loader->nonWebPrevalidated($config, RuntimeMode::Worker, $releaseRoot, $trustedFoundationSha256);
        $scheduler = $loader->nonWebPrevalidated($config, RuntimeMode::Scheduler, $releaseRoot, $trustedFoundationSha256);

        expect($cli->application->runtimeMode())->toBe(RuntimeMode::Cli)
            ->and($worker->application->runtimeMode())->toBe(RuntimeMode::Worker)
            ->and($scheduler->application->runtimeMode())->toBe(RuntimeMode::Scheduler)
            ->and($cli->application->make(FoundationPhase8ReleaseProbe::class)->runtime)->toBe(RuntimeMode::Cli)
            ->and($worker->application->make(FoundationPhase8ReleaseProbe::class)->runtime)->toBe(RuntimeMode::Worker)
            ->and($scheduler->application->make(FoundationPhase8ReleaseProbe::class)->runtime)->toBe(RuntimeMode::Scheduler);

        $cliResult = $cli->application->execution()->run(
            static fn(ExecutionId $id): array => [
                (string) $id,
                $cli->application->make(FoundationPhase8ReleaseScopedProbe::class)->sequence,
            ],
            executionId: new ExecutionId('phase8-cli'),
        );
        $workerResult = new WorkerRuntime($worker->application)->execute(
            static fn(ExecutionId $id): array => [
                (string) $id,
                $worker->application->make(FoundationPhase8ReleaseScopedProbe::class)->sequence,
            ],
            executionId: new ExecutionId('phase8-worker'),
        );
        $schedulerResult = new SchedulerRuntime($scheduler->application)->execute(
            static fn(ExecutionId $id): array => [
                (string) $id,
                $scheduler->application->make(FoundationPhase8ReleaseScopedProbe::class)->sequence,
            ],
            executionId: new ExecutionId('phase8-scheduler'),
        );

        expect($cliResult[0])->toBe('phase8-cli')
            ->and($workerResult[0])->toBe('phase8-worker')
            ->and($schedulerResult[0])->toBe('phase8-scheduler')
            ->and(count(array_unique([$cliResult[1], $workerResult[1], $schedulerResult[1]])))->toBe(3);

        $bootstrap = new FoundationReleaseBootstrap($releaseRoot, $trustedFoundationSha256);
        $dispatcher = new CommandDispatcher(
            ['base_path' => $project],
            new CommandRegistry([
                FoundationPhase8ReleaseCliCommand::class,
                FoundationPhase8ReleaseSchedulerCommand::class,
            ]),
            'Foundation Phase 8',
            $bootstrap,
        );
        $cliIo = new FoundationPhase8ReleaseIO();
        $schedulerIo = new FoundationPhase8ReleaseIO();
        expect($dispatcher->run(['infbyte', 'phase8:cli'], $cliIo))->toBe(ExitCode::SUCCESS)
            ->and($cliIo->lines)->toContain('cli')
            ->and($dispatcher->run(['infbyte', 'phase8:scheduler'], $schedulerIo))->toBe(ExitCode::SUCCESS)
            ->and($schedulerIo->lines)->toContain('scheduler');

        $envIo = new FoundationPhase8ReleaseIO();
        expect($dispatcher->run(['infbyte', 'phase8:cli', '--env=staging'], $envIo))->toBe(ExitCode::FAILURE)
            ->and(implode("\n", $envIo->errors))->toContain('do not support the --env override');

        $previousRoot = getenv(FoundationReleaseBootstrap::RELEASE_ROOT_ENV);
        $previousSha256 = getenv(FoundationReleaseBootstrap::MANIFEST_SHA256_ENV);
        FoundationPhase8ReleaseWorkerProvider::$observedRuntime = null;

        try {
            foundationPhase8ReleaseSetEnvironment(FoundationReleaseBootstrap::RELEASE_ROOT_ENV, $releaseRoot);
            foundationPhase8ReleaseSetEnvironment(
                FoundationReleaseBootstrap::MANIFEST_SHA256_ENV,
                $trustedFoundationSha256,
            );
            expect(new WorkerManager($sourceWorkerSupervisor)->run('phase8-provider'))->toBe(0)
                ->and(FoundationPhase8ReleaseWorkerProvider::$observedRuntime)->toBe(RuntimeMode::Worker)
                ->and($sourceWorkerSupervisor->booted())->toBeFalse();
        } finally {
            foundationPhase8ReleaseSetEnvironment(
                FoundationReleaseBootstrap::RELEASE_ROOT_ENV,
                is_string($previousRoot) ? $previousRoot : null,
            );
            foundationPhase8ReleaseSetEnvironment(
                FoundationReleaseBootstrap::MANIFEST_SHA256_ENV,
                is_string($previousSha256) ? $previousSha256 : null,
            );
        }
    } finally {
        foundationResetWebrickProductionRegistries();
        foundationPhase8ReleaseRemove($project);
    }
});

it('rehearses a trusted four-mode generated-release rollback without losing retained authentication data', function (): void {
    $project = foundationPhase8ReleaseProject();
    $releaseRoot = $project . '/storage/releases';
    $config = foundationPhase8ReleaseConfig($project);
    \PHPUnit\Framework\Assert::assertIsArray(($config['database'] ?? null));
    \PHPUnit\Framework\Assert::assertIsArray(($config['database']['connections'] ?? null));

    $config['database']['connections']['primary'] = [
        'driver' => 'sqlite',
        'database' => $project . '/storage/retained-auth.sqlite',
    ];
    $connection = new \Infocyph\DBLayer\Connection\Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray($config['database']['connections']['primary']),
    );
    $tables = new \Infocyph\Foundation\Database\AuthSchema\AuthTables();
    $now = time();

    try {
        (new \Infocyph\DBLayer\Migration\MigrationRunner(
            $connection,
            [new \Infocyph\Foundation\Database\AuthSchema\AuthSchema($tables)],
        ))->run();

        $passwordHash = password_hash('retained-release-password', PASSWORD_BCRYPT);
        $connection->table($tables->accounts())->insert([
            'id' => 'retained-owner',
            'identifier' => 'retained@example.test',
            'status' => 'active',
            'password_hash' => $passwordHash,
            'metadata' => '{"release":"before"}',
        ]);
        $connection->table($tables->sessions())->insert([
            'id' => 'retained-session',
            'account_id' => 'retained-owner',
            'device_id' => null,
            'created_at' => $now,
            'last_seen_at' => $now,
            'expires_at' => $now + 3600,
            'recent_auth_at' => $now,
            'metadata' => '{"bound":"retained-owner"}',
        ]);
        $connection->table($tables->refreshTokens())->insert([
            'id' => 'retained-refresh',
            'account_id' => 'retained-owner',
            'client_id' => 'release-consumer',
            'device_id' => null,
            'token_hash' => hash('sha3-256', 'retained-release-token'),
            'family_id' => 'retained-family',
            'issued_at' => $now,
            'expires_at' => $now + 3600,
            'rotated_at' => null,
            'revoked_at' => null,
            'metadata' => null,
        ]);

        $compiler = new FoundationReleaseCompiler();
        $capabilities = ['web' => [], 'cli' => [], 'worker' => [], 'scheduler' => []];
        $previous = $compiler->buildAndActivate(
            $config,
            $releaseRoot,
            capabilities: $capabilities,
            generation: 'retained-before',
        );
        $candidate = $compiler->buildAndActivate(
            $config,
            $releaseRoot,
            capabilities: $capabilities,
            generation: 'retained-candidate',
        );
        $active = new ActiveGeneration();
        $expectedFingerprint = \Infocyph\Foundation\Release\FoundationReleaseManifest::dependencyFingerprint();

        foreach ([
            ['retained-candidate', $candidate, $previous],
            ['retained-before', $previous, $candidate],
            ['retained-candidate', $candidate, $previous],
        ] as [$generationName, $selected, $rejected]) {
            $active->activate($releaseRoot, $generationName);
            expect($active->current($releaseRoot)['generation'])->toBe($generationName)
                ->and($selected['release']['dependency_fingerprint'])->toBe($expectedFingerprint)
                ->and($selected['manifest_sha256'])->toMatch('/^[a-f0-9]{64}$/D');

            foreach (['web', 'cli', 'worker', 'scheduler'] as $mode) {
                $container = $releaseRoot . '/generations/' . $generationName . '/' . $mode . '/container.php';
                expect(is_file($container))->toBeTrue()
                    ->and(is_link($container))->toBeTrue();
            }

            $loader = new FoundationReleaseRuntime();
            foundationResetWebrickProductionRegistries();
            $web = $loader->webPrevalidated(
                $config,
                $releaseRoot,
                $selected['manifest_sha256'],
            );
            $response = $web->kernel->handle(Request::fake(
                headers: ['Host' => 'phase8.test'],
                uri: 'https://phase8.test/phase8',
            ));
            expect($response->getStatusCode())->toBe(200)
                ->and((string) $response->getBody())->toBe('{"generation":"phase8-e2e"}');

            foreach ([RuntimeMode::Cli, RuntimeMode::Worker, RuntimeMode::Scheduler] as $mode) {
                $runtime = $loader->nonWebPrevalidated(
                    $config,
                    $mode,
                    $releaseRoot,
                    $selected['manifest_sha256'],
                );
                expect($runtime->application->runtimeMode())->toBe($mode);
            }

            expect(fn() => $loader->trustedActiveManifest(
                $releaseRoot,
                $rejected['manifest_sha256'],
            ))->toThrow(RuntimeException::class);

            $stored = $connection->select(
                'SELECT password_hash FROM ' . $tables->accounts() . ' WHERE id = ?',
                ['retained-owner'],
            );
            expect($stored)->toHaveCount(1)
                ->and(password_verify('retained-release-password', foundationFixtureString($stored[0]['password_hash'])))->toBeTrue()
                ->and($connection->table($tables->sessions())->count())->toBe(1)
                ->and($connection->table($tables->refreshTokens())->count())->toBe(1);
        }
    } finally {
        $connection->disconnect();
        foundationResetWebrickProductionRegistries();
        foundationPhase8ReleaseRemove($project);
    }
});

it('publishes and boots every production matcher from its native Webrick cache', function (): void {
    $cases = [
        'fused' => [
            'class' => FusedMatcher::class,
            'path' => 'web/router-cache/fused.php',
            'type' => 'file',
        ],
        'generated' => [
            'class' => GeneratedMatcher::class,
            'path' => 'web/router-cache/generated.php',
            'type' => 'file',
        ],
        'sharded' => [
            'class' => ShardedMatcher::class,
            'path' => 'web/router-shards',
            'type' => 'directory',
        ],
    ];

    foreach ($cases as $name => $case) {
        $project = foundationPhase8ReleaseProject();
        $releaseRoot = $project . '/storage/releases';
        $config = foundationPhase8ReleaseConfig($project);
        \PHPUnit\Framework\Assert::assertIsArray(($config['router'] ?? null));
        $config['router']['matcher'] = $name;

        try {
            $release = new FoundationReleaseCompiler()->buildAndActivate(
                $config,
                $releaseRoot,
                capabilities: [
                    'web' => [],
                    'cli' => [],
                    'worker' => [],
                    'scheduler' => [],
                ],
                generation: 'phase8-' . $name,
            );

            $generation = $releaseRoot . '/generations/phase8-' . $name;
            $manifest = \Infocyph\foundationReadPhpFixtureArray($generation . '/foundation.php');
            \PHPUnit\Framework\Assert::assertIsArray(($manifest['web'] ?? null));
            $cachePath = $manifest['web']['matcher_cache_path'] ?? null;
            $absoluteCachePath = $generation . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, foundationFixtureString($cachePath));

            expect($cachePath)->toBe($case['path'])
                ->and(array_key_exists('matcher_cache_sha256', $manifest['web']))->toBeFalse();

            if ($case['type'] === 'directory') {
                expect(is_dir($absoluteCachePath))->toBeTrue()
                    ->and(is_file($absoluteCachePath . '/__manifest.php'))->toBeTrue()
                    ->and(is_link($absoluteCachePath . '/__current'))->toBeTrue();
            } else {
                expect(is_file($absoluteCachePath))->toBeTrue();
            }

            $trustedSha256 = hash_file('sha256', ProbeInput::path($release['manifest']));
            if (!is_string($trustedSha256)) {
                throw new RuntimeException('Unable to hash Foundation matcher manifest.');
            }

            $runtime = new FoundationReleaseRuntime()->webPrevalidated(
                $config,
                $releaseRoot,
                $trustedSha256,
            );
            $reflection = new ReflectionProperty($runtime->kernel, 'matcher');
            $matcher = $reflection->getValue($runtime->kernel);

            \PHPUnit\Framework\Assert::assertInstanceOf($case['class'], $matcher);
            expect($matcher->canBootFromCache())->toBeTrue();

            $response = $runtime->kernel->handle(Request::fake(
                headers: ['Host' => 'phase8.test'],
                uri: 'https://phase8.test/phase8',
            ));
            expect($response->getStatusCode())->toBe(200)
                ->and((string) $response->getBody())->toBe('{"generation":"phase8-e2e"}');
        } finally {
            foundationResetWebrickProductionRegistries();
            foundationPhase8ReleaseRemove($project);
        }
    }
});

it('lets Webrick validate route shards lazily on native access', function (): void {
    $project = foundationPhase8ReleaseProject();
    $releaseRoot = $project . '/storage/releases';
    $config = foundationPhase8ReleaseConfig($project);
    \PHPUnit\Framework\Assert::assertIsArray(($config['router'] ?? null));
    $config['router']['matcher'] = 'sharded';

    try {
        $release = new FoundationReleaseCompiler()->buildAndActivate(
            $config,
            $releaseRoot,
            capabilities: [
                'web' => [],
                'cli' => [],
                'worker' => [],
                'scheduler' => [],
            ],
            generation: 'phase8-sharded-tamper',
        );
        $generation = $releaseRoot . '/generations/phase8-sharded-tamper';
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $generation . '/web/router-shards',
                FilesystemIterator::SKIP_DOTS,
            ),
        );
        $tampered = 0;
        foreach ($files as $file) {
            \PHPUnit\Framework\Assert::assertInstanceOf(\SplFileInfo::class, $file);
            if (!$file->isFile()
                || !str_ends_with($file->getFilename(), '.php')
                || str_starts_with($file->getFilename(), '__')
            ) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            if (!is_string($source)) {
                throw new RuntimeException('Unable to read generated route shard.');
            }
            $count = 0;
            $source = preg_replace_callback(
                "/('_hash'\\s*=>\\s*)'[^']+'/",
                static fn(array $match): string => $match[1] . "'" . str_repeat('0', 32) . "'",
                $source,
                1,
                $count,
            );
            if (!is_string($source) || $count !== 1) {
                continue;
            }
            file_put_contents($file->getPathname(), $source);
            $tampered++;
        }
        expect($tampered)->toBeGreaterThan(0);

        $trustedSha256 = hash_file('sha256', ProbeInput::path($release['manifest']));
        if (!is_string($trustedSha256)) {
            throw new RuntimeException('Unable to hash sharded Foundation manifest.');
        }

        $runtime = new FoundationReleaseRuntime()->webPrevalidated(
            $config,
            $releaseRoot,
            $trustedSha256,
        );
        $reflection = new ReflectionProperty($runtime->kernel, 'matcher');
        $matcher = $reflection->getValue($runtime->kernel);

        \PHPUnit\Framework\Assert::assertInstanceOf(ShardedMatcher::class, $matcher);
        expect($matcher->canBootFromCache())->toBeTrue()
            ->and(fn(): mixed => $matcher->matchCompiled('GET', 'phase8.test', '/phase8'))
            ->toThrow(RuntimeException::class, 'hash mismatch');
    } finally {
        foundationResetWebrickProductionRegistries();
        foundationPhase8ReleaseRemove($project);
    }
});

it('keeps worker run dispatcher parents unbooted before pooled-worker validation', function (): void {
    $project = foundationPhase8ReleaseProject();
    $config = foundationPhase8ReleaseConfig($project);
    $config['messaging'] = [
        'consumer' => ['transport' => 'memory'],
        'workers' => [
            'parallel' => [
                'transport' => 'memory',
                'queue' => 'default',
                'pool' => [
                    'enabled' => true,
                    'concurrency' => 2,
                ],
            ],
        ],
    ];
    $io = new FoundationPhase8ReleaseIO();

    try {
        $exit = new CommandDispatcher($config, new CommandRegistry())
            ->run(['infbyte', 'worker:run', 'parallel'], $io);
        $errors = implode("\n", $io->errors);

        expect($exit)->toBe(ExitCode::FAILURE)
            ->and($errors)->not->toContain('fork before booting the parent Foundation application')
            ->and($errors)->toContain('process-local');
    } finally {
        foundationPhase8ReleaseRemove($project);
    }
});

/**
 * @return array<string,mixed>
 * @throws \InvalidArgumentException
 */
function foundationPhase8ReleaseConfig(string $project): array
{
    $tokenEnvironment = 'FOUNDATION_TEST_PHASE8_TOKEN_SECRET';
    foundationPhase8ReleaseSetEnvironment($tokenEnvironment, bin2hex(random_bytes(32)));

    return [
        'app' => [
            'base_path' => $project,
            'env' => 'production',
            'debug' => false,
            'topology' => 'single_node',
        ],
        '_config_cache' => false,
        'auth' => [
            'token_secret_environment' => $tokenEnvironment,
            'drivers' => [
                'cache' => 'cache',
                'mfa' => 'otp',
                'notifications' => 'talkingbytes',
                'passkey' => 'webauthn',
                'passwords' => 'security',
                'storage' => 'database',
                'tokens' => 'security',
            ],
            'password_policy' => [
                'min_length' => 12,
                'max_length' => 1024,
            ],
            'otp' => [
                'replay' => ['store' => 'auth-state'],
            ],
            'webauthn' => [
                'rp_id' => 'phase8.test',
                'origin' => 'https://phase8.test',
                'attestation' => 'none',
                'user_verification' => 'required',
                'resident_key' => 'preferred',
                'algorithms' => ['ES256', 'RS256'],
                'transports' => ['internal', 'hybrid'],
            ],
        ],
        'database' => [
            'default' => 'primary',
            'connections' => [
                'primary' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
        'cache' => [
            'default' => 'auth-state',
            'default_counter' => 'auth-lockouts',
            'stores' => [
                'auth-state' => [
                    'driver' => 'redis',
                    'fail_open' => false,
                    'security' => [
                        'integrity_key' => str_repeat('f', 64),
                    ],
                    'serialization' => [
                        'allow_object_payloads' => false,
                    ],
                ],
            ],
            'counters' => [
                'auth-lockouts' => ['driver' => 'redis'],
            ],
            'lock' => ['driver' => 'redis', 'store' => 'auth-state'],
        ],
        'notifications' => [
            'auth' => ['sender' => 'auth'],
            'email' => [
                'default_sender' => 'auth',
                'senders' => [
                    'auth' => ['transport' => 'log'],
                ],
                'transports' => [
                    'log' => ['driver' => 'log'],
                ],
            ],
        ],
        'security' => [
            'jwt' => [
                'algorithm' => 'HS256',
                'issuer' => 'phase8.test',
                'audience' => 'phase8-clients',
                'maximum_lifetime_seconds' => 3600,
                'leeway_seconds' => 30,
            ],
        ],
        'communication' => [
            'webhooks' => [
                'inbound' => [
                    'default' => [
                        'replay' => [
                            'enabled' => true,
                            'store' => 'auth-state',
                        ],
                    ],
                ],
            ],
        ],
        'router' => [
            'files' => ['web.php'],
            'matcher' => 'fused',
            'middleware' => [
                'globals' => [
                    'pre' => [],
                    'post' => [],
                ],
            ],
        ],
    ];
}

function foundationPhase8ReleaseProject(): string
{
    $project = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'foundation-phase8-release-' . bin2hex(random_bytes(5));
    mkdir($project . '/bootstrap', 0777, true);
    mkdir($project . '/routes', 0777, true);
    mkdir($project . '/storage', 0777, true);

    file_put_contents(
        $project . '/bootstrap/providers.php',
        "<?php\n\ndeclare(strict_types=1);\n\nreturn ['common' => [\\Infocyph\\FoundationPhase8ReleaseProvider::class]];\n",
    );
    file_put_contents(
        $project . '/routes/workers.php',
        "<?php\n\ndeclare(strict_types=1);\n\nreturn ['phase8-provider' => \\Infocyph\\FoundationPhase8ReleaseWorkerProvider::class];\n",
    );
    file_put_contents(
        $project . '/routes/web.php',
        <<<'PHP'
<?php

declare(strict_types=1);

use Infocyph\Webrick\Router\Facade\Router;

Router::get('/phase8', \Infocyph\FoundationPhase8ReleaseWebHandler::class, ['name' => 'phase8.show']);
PHP,
    );

    return $project;
}

/** @throws \UnexpectedValueException */
function foundationPhase8ReleaseRemove(string $directory): void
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

        $file->isLink() || !$file->isDir()
            ? unlink($file->getPathname())
            : rmdir($file->getPathname());
    }
    rmdir($directory);
}

it('uses only process environment to select a trusted release generation', function (): void {
    $rootName = FoundationReleaseBootstrap::RELEASE_ROOT_ENV;
    $digestName = FoundationReleaseBootstrap::MANIFEST_SHA256_ENV;
    $previous = [];

    foreach ([$rootName, $digestName] as $name) {
        $previous[$name] = [
            'process' => getenv($name),
            'envExists' => array_key_exists($name, $_ENV),
            'env' => $_ENV[$name] ?? null,
            'serverExists' => array_key_exists($name, $_SERVER),
            'server' => $_SERVER[$name] ?? null,
        ];
    }

    try {
        putenv($rootName);
        putenv($digestName);
        $_ENV[$rootName] = '/request-controlled/one';
        $_SERVER[$rootName] = '/request-controlled/two';
        $_ENV[$digestName] = str_repeat('a', 64);
        $_SERVER[$digestName] = str_repeat('b', 64);

        expect(FoundationReleaseBootstrap::fromEnvironment())->toBeNull();

        $trustedRoot = sys_get_temp_dir() . '/foundation-process-root-' . bin2hex(random_bytes(6));
        $trustedDigest = str_repeat('c', 64);
        putenv($rootName . '=' . $trustedRoot);
        putenv($digestName . '=' . $trustedDigest);

        $config = ['app' => ['release_root' => $trustedRoot]];
        expect(fn() => FoundationReleaseBootstrap::fromEnvironment())
            ->toThrow(\InvalidArgumentException::class, 'does not match the authorized app.release_root');
        $bootstrap = FoundationReleaseBootstrap::fromEnvironment($config);
        if (!$bootstrap instanceof FoundationReleaseBootstrap) {
            throw new \RuntimeException('Expected trusted release bootstrap from process environment.');
        }
        expect($bootstrap->releaseRoot)->toBe($trustedRoot)
            ->and($bootstrap->trustedFoundationManifestSha256)->toBe($trustedDigest);

        putenv($rootName . '=release builds/current');
        $relativeConfig = ['app' => ['base_path' => $trustedRoot, 'release_root' => 'release builds/current']];
        expect(FoundationReleaseBootstrap::resolveReleaseRoot($relativeConfig))
            ->toBe($trustedRoot . DIRECTORY_SEPARATOR . 'release builds/current')
            ->and(fn() => FoundationReleaseBootstrap::resolveReleaseRoot(['base_path' => $trustedRoot]))
            ->toThrow(\InvalidArgumentException::class, 'does not match the authorized app.release_root');

        putenv($rootName . '=' . $trustedRoot . '/storage/releases');
        expect(FoundationReleaseBootstrap::resolveReleaseRoot(['base_path' => $trustedRoot]))
            ->toBe($trustedRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'releases');

        putenv($rootName . '=' . $trustedRoot . '/storage/../outside');
        expect(fn() => FoundationReleaseBootstrap::resolveReleaseRoot(['base_path' => $trustedRoot]))
            ->toThrow(\InvalidArgumentException::class, 'does not match the authorized app.release_root');

        foreach (['php://filter', 'https://example.test/releases', '  php:filter', '  //server/share', '//server/share', '\\\\server\\share', "release\nroot", "release\n", "\trelease"] as $invalidRoot) {
            putenv($rootName . '=' . $invalidRoot);
            expect(fn() => FoundationReleaseBootstrap::resolveReleaseRoot())
                ->toThrow(\InvalidArgumentException::class, 'local filesystem path')
                ->and(fn() => new FoundationReleaseBootstrap($invalidRoot, $trustedDigest))
                ->toThrow(\InvalidArgumentException::class, 'local filesystem path');
        }

        putenv($rootName);
        expect(FoundationReleaseBootstrap::resolveReleaseRoot($relativeConfig))
            ->toBe($trustedRoot . DIRECTORY_SEPARATOR . 'release builds/current')
            ->and(fn() => FoundationReleaseBootstrap::resolveReleaseRoot(['app' => ['release_root' => 123]]))
            ->toThrow(\InvalidArgumentException::class)
            ->and(fn() => FoundationReleaseBootstrap::resolveReleaseRoot(['app' => ['release_root' => 'php://memory']]))
            ->toThrow(\InvalidArgumentException::class, 'local filesystem path');
        expect(FoundationReleaseBootstrap::resolveReleaseRoot(['base_path' => 'relative-app']))
            ->toBe('relative-app' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'releases')
            ->and(fn() => FoundationReleaseBootstrap::resolveReleaseRoot(['base_path' => 'php://filter']))
            ->toThrow(\InvalidArgumentException::class, 'local filesystem path');
    } finally {
        foreach ($previous as $name => $state) {
            putenv($state['process'] === false ? $name : $name . '=' . $state['process']);
            if ($state['envExists']) {
                $_ENV[$name] = $state['env'];
            } else {
                unset($_ENV[$name]);
            }
            if ($state['serverExists']) {
                $_SERVER[$name] = $state['server'];
            } else {
                unset($_SERVER[$name]);
            }
        }
    }
});

/** @throws \InvalidArgumentException */
function foundationPhase8ReleaseSetEnvironment(string $name, ?string $value): void
{
    if ($name === '') {
        throw new \InvalidArgumentException('Environment keys must not be empty.');
    }
    if ($value === null) {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);

        return;
    }

    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
    putenv($name . '=' . $value);
}
