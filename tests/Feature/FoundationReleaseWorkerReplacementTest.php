<?php

declare(strict_types=1);

namespace Infocyph;

use Closure;
use FilesystemIterator;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Operations\RuntimeProcessRegistry;
use Infocyph\Foundation\Release\ActiveGeneration;
use Infocyph\Foundation\Release\FoundationReleaseBootstrap;
use Infocyph\Foundation\Release\FoundationReleaseCompiler;
use Infocyph\Foundation\Release\FoundationReleaseRuntime;
use Infocyph\Foundation\Runtime\ExecutionId;
use Infocyph\Foundation\Tests\Fixtures\ProbeInput;
use Infocyph\Foundation\Worker\WorkerManager;
use Infocyph\Foundation\Worker\WorkerProvider;
use Infocyph\Foundation\Worker\WorkerRuntime;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;

final class FoundationReleaseReplacementWorker implements WorkerProvider
{
    public static ?Closure $activateReplacement = null;

    public static bool $continuedAfterHeartbeat = false;

    /** @var list<string> */
    public static array $executionIds = [];

    public static int $runs = 0;

    public static bool $stopObserved = false;
    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \Infocyph\Foundation\Worker\WorkerRestartRequested
     * @throws \LogicException
     * @throws \Throwable
     * @throws \InvalidArgumentException
     */

    #[\Override]
    public function run(WorkerRuntime $runtime): int
    {
        self::$runs++;
        $runtime->execute(static function (ExecutionId $executionId): void {
            self::$executionIds[] = (string) $executionId;
        }, executionId: new ExecutionId('release-worker-a-item'));

        $activateReplacement = self::$activateReplacement
            ?? throw new RuntimeException('Replacement generation callback is unavailable.');
        $activateReplacement();
        self::$stopObserved = $runtime->stopRequested();
        $runtime->heartbeat();
        self::$continuedAfterHeartbeat = true;

        return 17;
    }
}

/**
 * Runtime entry point discovered through native provider, route or benchmark metadata.
 *
 * @api
 */
final class FoundationReleaseReplacementProvider extends ServiceProvider
{
    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        if ($context->runtimeMode !== RuntimeMode::Worker) {
            return;
        }

        $builder->factory(
            FoundationReleaseReplacementWorker::class,
            FactoryDefinition::construct(FoundationReleaseReplacementWorker::class),
        );
    }
}

beforeEach(function (): void {
    FoundationReleaseReplacementWorker::$activateReplacement = null;
    FoundationReleaseReplacementWorker::$continuedAfterHeartbeat = false;
    FoundationReleaseReplacementWorker::$runs = 0;
    FoundationReleaseReplacementWorker::$stopObserved = false;
    FoundationReleaseReplacementWorker::$executionIds = [];
});

it('gracefully replaces a release worker when the active Foundation generation changes', function (): void {
    $project = foundationReleaseReplacementProject();
    $releaseRoot = $project . '/storage/releases';
    $config = foundationReleaseReplacementConfig($project);
    $compiler = new FoundationReleaseCompiler();

    try {
        $releaseA = $compiler->buildAndActivate(
            $config,
            $releaseRoot,
            capabilities: [
                'web' => [],
                'cli' => [],
                'worker' => [],
                'scheduler' => [],
            ],
            generation: 'release-worker-a',
        );
        $trustedA = hash_file('sha256', ProbeInput::path($releaseA['manifest']));
        \PHPUnit\Framework\Assert::assertIsString($trustedA);
        expect($trustedA)->toMatch('/^[a-f0-9]{64}$/D');

        $runtime = new FoundationReleaseRuntime()->nonWebPrevalidated(
            $config,
            RuntimeMode::Worker,
            $releaseRoot,
            $trustedA,
        );
        $loaded = $runtime->application->loadedReleaseGeneration();
        \PHPUnit\Framework\Assert::assertNotNull($loaded);
        expect($loaded->generation)->toBe('release-worker-a')
            ->and($loaded->releaseRoot)->toBe($releaseRoot)
            ->and($loaded->trustedFoundationManifestSha256)->toBe($trustedA);

        FoundationReleaseReplacementWorker::$activateReplacement = static function () use (
            $compiler,
            $config,
            $releaseRoot,
        ): void {
            $compiler->buildAndActivate(
                $config,
                $releaseRoot,
                capabilities: [
                    'web' => [],
                    'cli' => [],
                    'worker' => [],
                    'scheduler' => [],
                ],
                generation: 'release-worker-b',
            );
        };

        expect((new WorkerManager($runtime->application))->run('generation-aware'))->toBe(0)
            ->and(FoundationReleaseReplacementWorker::$runs)->toBe(1)
            ->and(FoundationReleaseReplacementWorker::$executionIds)->toBe(['release-worker-a-item'])
            ->and(FoundationReleaseReplacementWorker::$stopObserved)->toBeTrue()
            ->and(FoundationReleaseReplacementWorker::$continuedAfterHeartbeat)->toBeFalse()
            ->and(new ActiveGeneration()->current($releaseRoot)['generation'])->toBe('release-worker-b')
            ->and($runtime->application->loadedReleaseGeneration()?->generation)->toBe('release-worker-a')
            ->and((new RuntimeProcessRegistry($runtime->application))->all('worker', 'generation-aware'))->toBe([]);
    } finally {
        FoundationReleaseReplacementWorker::$activateReplacement = null;
        foundationResetWebrickProductionRegistries();
        foundationReleaseReplacementRemove($project);
    }
});

it('keeps an unbooted release-selected pool supervisor generation-aware', function (): void {
    $project = foundationReleaseReplacementProject();
    $releaseRoot = $project . '/storage/releases';
    $config = foundationReleaseReplacementConfig($project);
    $compiler = new FoundationReleaseCompiler();
    $previousRoot = getenv(FoundationReleaseBootstrap::RELEASE_ROOT_ENV);
    $previousSha256 = getenv(FoundationReleaseBootstrap::MANIFEST_SHA256_ENV);

    try {
        $releaseA = $compiler->buildAndActivate(
            $config,
            $releaseRoot,
            capabilities: [
                'web' => [],
                'cli' => [],
                'worker' => [],
                'scheduler' => [],
            ],
            generation: 'pool-supervisor-a',
        );
        $trustedA = hash_file('sha256', ProbeInput::path($releaseA['manifest']));
        \PHPUnit\Framework\Assert::assertIsString($trustedA);
        expect($trustedA)->toMatch('/^[a-f0-9]{64}$/D');

        foundationReleaseReplacementSetEnvironment(FoundationReleaseBootstrap::RELEASE_ROOT_ENV, $releaseRoot);
        foundationReleaseReplacementSetEnvironment(FoundationReleaseBootstrap::MANIFEST_SHA256_ENV, $trustedA);

        $supervisor = Foundation::worker($config);
        $method = new ReflectionMethod(WorkerManager::class, 'generationStopRequested');
        $watch = $method->invoke(new WorkerManager($supervisor));
        \PHPUnit\Framework\Assert::assertInstanceOf(Closure::class, $watch);
        expect($supervisor->booted())->toBeFalse();

        expect($watch())->toBeFalse();

        $compiler->buildAndActivate(
            $config,
            $releaseRoot,
            capabilities: [
                'web' => [],
                'cli' => [],
                'worker' => [],
                'scheduler' => [],
            ],
            generation: 'pool-supervisor-b',
        );

        expect($watch())->toBeTrue()
            ->and($supervisor->booted())->toBeFalse()
            ->and(fn(): mixed => $method->invoke(new WorkerManager($supervisor)))
            ->toThrow(
                RuntimeException::class,
                'Trusted Foundation generation manifest does not match the active release selected for the worker supervisor.',
            );
    } finally {
        foundationReleaseReplacementSetEnvironment(
            FoundationReleaseBootstrap::RELEASE_ROOT_ENV,
            is_string($previousRoot) ? $previousRoot : null,
        );
        foundationReleaseReplacementSetEnvironment(
            FoundationReleaseBootstrap::MANIFEST_SHA256_ENV,
            is_string($previousSha256) ? $previousSha256 : null,
        );
        foundationResetWebrickProductionRegistries();
        foundationReleaseReplacementRemove($project);
    }
});

/**
 * @return array<string,mixed>
 * @throws \InvalidArgumentException
 */
function foundationReleaseReplacementConfig(string $project): array
{
    $tokenEnvironment = 'FOUNDATION_TEST_RELEASE_WORKER_TOKEN_SECRET';
    foundationReleaseReplacementSetEnvironment($tokenEnvironment, bin2hex(random_bytes(32)));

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
                'rp_id' => 'release-worker.test',
                'origin' => 'https://release-worker.test',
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
                'primary' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                ],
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
            'lock' => [
                'driver' => 'redis',
                'store' => 'auth-state',
            ],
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
                'issuer' => 'release-worker.test',
                'audience' => 'release-worker-clients',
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
        'operations' => [
            'runtime_control' => [
                'driver' => 'file',
                'path' => $project . '/storage/framework/runtime-control.json',
            ],
            'runtime_registry' => [
                'path' => $project . '/storage/framework/runtime',
                'visibility' => 'host',
                'stale_seconds' => 30,
            ],
        ],
    ];
}

function foundationReleaseReplacementProject(): string
{
    $project = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'foundation-release-worker-replacement-' . bin2hex(random_bytes(5));
    mkdir($project . '/bootstrap', 0777, true);
    mkdir($project . '/routes', 0777, true);
    mkdir($project . '/storage/framework', 0777, true);

    file_put_contents(
        $project . '/bootstrap/providers.php',
        "<?php\n\ndeclare(strict_types=1);\n\nreturn ['common' => [\\Infocyph\\FoundationReleaseReplacementProvider::class]];\n",
    );
    file_put_contents(
        $project . '/routes/workers.php',
        "<?php\n\ndeclare(strict_types=1);\n\nreturn ['generation-aware' => \\Infocyph\\FoundationReleaseReplacementWorker::class];\n",
    );
    file_put_contents($project . '/routes/web.php', "<?php\n\ndeclare(strict_types=1);\n");

    return $project;
}

/** @throws \UnexpectedValueException */
function foundationReleaseReplacementRemove(string $directory): void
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

        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}

/** @throws \InvalidArgumentException */
function foundationReleaseReplacementSetEnvironment(string $name, ?string $value): void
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
