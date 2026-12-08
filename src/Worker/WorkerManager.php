<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Worker;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Messaging\OmnibusWorkerFactory;
use Infocyph\Foundation\Operations\RuntimeControl;
use Infocyph\Foundation\Operations\RuntimeProcessRegistry;
use Infocyph\Foundation\Release\ActiveGeneration;
use Infocyph\Foundation\Release\FoundationReleaseBootstrap;
use Infocyph\Foundation\Runtime\CleanupGuard;
use Infocyph\Foundation\Runtime\LoadedReleaseGeneration;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\Omnibus\Consumer\RunwireWorkerPoolBackend;
use Infocyph\Omnibus\Consumer\Worker;
use Infocyph\Omnibus\Consumer\WorkerLifecycle;
use Infocyph\Omnibus\Consumer\WorkerPool;

/** @api */
final readonly class WorkerManager
{
    public function __construct(private Application $application) {}

    /**
     * @return array<string, array<string, mixed>>
     * @throws \UnexpectedValueException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function all(string $routes = 'routes/workers.php'): array
    {
        $providers = $this->providerDefinitions($routes);
        $messaging = $this->messagingDefinitions();
        $this->assertDistinctNames($providers, $messaging);

        $workers = [];
        foreach ($providers as $name => $definition) {
            $workers[$name] = [
                'type' => 'provider',
                'provider' => $definition['provider'],
                'singleton' => $definition['singleton'],
                'lock_lease_seconds' => $definition['lock_lease_seconds'],
            ];
        }
        foreach ($messaging as $name => $definition) {
            $pool = ValueNormalizer::associativeArray($definition['pool'] ?? []);
            $workers[$name] = [
                'type' => 'messaging',
                'transport' => ValueNormalizer::string(
                    $definition['transport'] ?? null,
                    ValueNormalizer::string(
                        $this->application->config()->get('messaging.consumer.transport'),
                        'memory',
                    ),
                ),
                'queue' => ValueNormalizer::string($definition['queue'] ?? null, 'default'),
                'pool' => ValueNormalizer::bool($pool['enabled'] ?? null, false),
                'concurrency' => ValueNormalizer::int($pool['concurrency'] ?? null, 2),
            ];
        }

        return $workers;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function run(string $name, string $routes = 'routes/workers.php'): ?int
    {
        if (!$this->application->runningInWorker()) {
            throw new \LogicException('Workers must run from a Foundation worker runtime.');
        }

        $messaging = $this->messagingDefinitions();
        $release = $this->application->loadedReleaseGeneration() === null
            ? FoundationReleaseBootstrap::fromEnvironment($this->application->config()->all())
            : null;
        if ($release !== null && !$this->pooledMessagingWorker($messaging[$name] ?? null)) {
            return new self($release->nonWeb(
                $this->application->config()->all(),
                RuntimeMode::Worker,
            ))->run($name, $routes);
        }

        $providers = $this->providerDefinitions($routes, $release);
        $this->assertDistinctNames($providers, $messaging);
        if (!isset($providers[$name]) && !isset($messaging[$name])) {
            throw new \InvalidArgumentException(sprintf('Worker "%s" is not defined.', $name));
        }

        $control = new RuntimeControl($this->application);
        $runtimeToken = $control->token('runtime');
        $workerToken = $control->token('worker');
        $namedToken = $control->token('worker', $name);
        $generationStopRequested = $this->generationStopRequested();
        $stopRequested = static fn(): bool => $control->changed('runtime', null, $runtimeToken)
            || $control->changed('worker', null, $workerToken)
            || $control->changed('worker', $name, $namedToken)
            || $generationStopRequested();

        $registry = new RuntimeProcessRegistry($this->application);
        $process = $registry->register('worker', $name);
        $heartbeat = static function () use ($registry, &$process): void {
            $process = $registry->heartbeat($process);
        };
        $primaryFailure = null;

        try {
            if (isset($providers[$name])) {
                return $this->runProvider($name, $providers[$name], $stopRequested, $heartbeat);
            }

            return $this->runMessaging($name, $messaging[$name], $stopRequested, $heartbeat);
        } catch (WorkerRestartRequested) {
            return 0;
        } catch (\Throwable $exception) {
            $primaryFailure = $exception;

            throw $exception;
        } finally {
            CleanupGuard::run(
                $primaryFailure,
                static fn() => $registry->unregister($process),
            );
        }
    }

    /**
     * @param array<string, array<string, mixed>> $providers
     * @param array<string, array<string, mixed>> $messaging
     * @throws \UnexpectedValueException
     */
    private function assertDistinctNames(array $providers, array $messaging): void
    {
        $collision = array_key_first(array_intersect_key($providers, $messaging));
        if (is_string($collision)) {
            throw new \UnexpectedValueException(sprintf(
                'Worker "%s" is defined as both a provider worker and a messaging worker.',
                $collision,
            ));
        }
    }

    /**
     * @param array<string, mixed> $config
     * @throws \LogicException
     */
    private function assertForkSafeConfig(array $config): void
    {
        $this->assertForkSafeValue($config, 'config');
    }

    /**
     * @throws \LogicException
     */
    private function assertForkSafeValue(mixed $value, string $path): void
    {
        if ($value === null || is_scalar($value)) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $this->assertForkSafeValue($child, $path . '.' . $key);
            }

            return;
        }

        throw new \LogicException(sprintf(
            'Pooled workers require scalar/array configuration; %s contains %s. Use class names and declarative configuration before forking.',
            $path,
            get_debug_type($value),
        ));
    }

    /**
     * @throws \Exception
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function assertPoolParentClean(): void
    {
        if ($this->application->booted()) {
            throw new \LogicException('Pooled workers must fork before booting the parent Foundation application.');
        }

        $container = $this->application->container();
        if (!$container->has(\Infocyph\Foundation\Runtime\ForkSafetyTracker::class)) {
            throw new \LogicException('Pooled workers require a monitored, fresh development runtime before forking.');
        }
        $tracker = $container->get(\Infocyph\Foundation\Runtime\ForkSafetyTracker::class);
        if (!$tracker instanceof \Infocyph\Foundation\Runtime\ForkSafetyTracker) {
            throw new \LogicException('Foundation pooled-worker resolution tracker binding is invalid.');
        }

        $resolved = $tracker->firstResolvedService();
        if ($resolved !== null) {
            throw new \LogicException(sprintf(
                'Pooled workers must fork before resolving process-bound service "%s".',
                $resolved,
            ));
        }

        $db = \Infocyph\DBLayer\DB::class;
        if (class_exists($db, false) && $db::getConnections() !== []) {
            throw new \LogicException(
                'Pooled workers must fork before opening DBLayer connections in the parent process.',
            );
        }
    }

    /**
     * @return \Closure():bool
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function generationStopRequested(): \Closure
    {
        $loaded = $this->application->loadedReleaseGeneration();
        if ($loaded !== null) {
            return $this->watchGeneration($loaded->releaseRoot, $loaded->generation);
        }

        $bootstrap = FoundationReleaseBootstrap::fromEnvironment($this->application->config()->all());
        if ($bootstrap === null) {
            return static fn(): bool => false;
        }
        $selected = $this->selectedGeneration($bootstrap);

        return $this->watchGeneration($selected->releaseRoot, $selected->generation);
    }

    /**
     * @return array<string, array<string, mixed>>
     * @throws \UnexpectedValueException
     */
    private function messagingDefinitions(): array
    {
        $configured = $this->application->config()->get('messaging.workers', []);
        if (!is_array($configured)) {
            throw new \UnexpectedValueException('messaging.workers must be an associative worker map.');
        }

        $workers = [];
        foreach ($configured as $name => $definition) {
            if (!is_string($name) || $name === '' || !is_array($definition)) {
                throw new \UnexpectedValueException(
                    'messaging.workers must map non-empty worker names to configuration arrays.',
                );
            }
            $workers[$name] = ValueNormalizer::associativeArray($definition);
        }

        return $workers;
    }

    private function messagingLifecycle(callable $heartbeat, callable $stopRequested): WorkerLifecycle
    {
        return new readonly class ($heartbeat, $stopRequested) implements WorkerLifecycle {
            private \Closure $heartbeatCallback;

            private \Closure $stopCallback;

            public function __construct(callable $heartbeat, callable $stopRequested)
            {
                $this->heartbeatCallback = \Closure::fromCallable($heartbeat);
                $this->stopCallback = \Closure::fromCallable($stopRequested);
            }

            #[\Override]
            public function heartbeat(): void
            {
                ($this->heartbeatCallback)();
            }

            #[\Override]
            public function stopRequested(): bool
            {
                return (bool) ($this->stopCallback)();
            }
        };
    }

    /** @param array<string,mixed>|null $definition */
    private function pooledMessagingWorker(?array $definition): bool
    {
        if ($definition === null) {
            return false;
        }

        $pool = ValueNormalizer::associativeArray($definition['pool'] ?? []);

        return ValueNormalizer::bool($pool['enabled'] ?? null, false);
    }

    /**
     * @return array<string, array{provider:class-string<WorkerProvider>,singleton:bool,lock_wait_seconds:float,lock_lease_seconds:float}>
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     */
    private function providerDefinitions(
        string $routes,
        ?FoundationReleaseBootstrap $bootstrap = null,
    ): array {
        $loaded = $this->application->loadedReleaseGeneration();
        if ($loaded !== null) {
            return new WorkerTopology()->loadGeneration($loaded);
        }
        if ($bootstrap !== null) {
            return new WorkerTopology()->loadGeneration($this->selectedGeneration($bootstrap));
        }

        $routePath = preg_match('/^(?:[A-Z]:[\\\\\/]|\\\\\\\\|\/)/i', $routes) === 1
            ? $routes
            : $this->application->basePath(trim($routes, DIRECTORY_SEPARATOR));

        return new WorkerTopology()->source(
            $routePath,
            $this->application->config()->get('worker.lock_wait_seconds'),
            $this->application->config()->get('worker.lock_lease_seconds'),
        );
    }

    /**
     * @param array<string, mixed> $definition
     * @param callable():bool $stopRequested
     * @param callable():void $processHeartbeat
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \LogicException
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    private function runMessaging(
        string $name,
        array $definition,
        callable $stopRequested,
        callable $processHeartbeat,
    ): int {
        if (!class_exists(Worker::class) || !interface_exists(WorkerLifecycle::class)) {
            throw new \LogicException('Messaging workers require infocyph/omnibus ^4.1.');
        }

        $configuredPool = ValueNormalizer::associativeArray($definition['pool'] ?? []);
        if (ValueNormalizer::bool($configuredPool['enabled'] ?? null, false)) {
            $this->assertPoolParentClean();
        }

        $factory = $this->application->make(OmnibusWorkerFactory::class);
        $factory->options($name);
        $pool = $factory->pool($name);

        $lifecycle = $this->messagingLifecycle($processHeartbeat, $stopRequested);
        if (!$pool['enabled']) {
            $this->application->boot();
            $factory->make($name, $lifecycle)->run();

            return 0;
        }

        if (!class_exists(WorkerPool::class)) {
            throw new \LogicException('Pooled messaging workers require an Omnibus release that provides WorkerPool.');
        }

        $transport = $factory->transport($name);
        if ($transport === 'memory') {
            throw new \LogicException('Pooled workers cannot use Omnibus memory transport because it is process-local.');
        }
        if ($transport === 'sync') {
            throw new \LogicException('Pooled workers require a receiving transport; sync cannot receive messages.');
        }

        $config = $this->application->config()->all();
        $this->assertForkSafeConfig($config);

        $workerPool = new WorkerPool(
            workerFactory: static function (int $_slot) use ($config, $name): Worker {
                unset($_slot);
                $release = FoundationReleaseBootstrap::fromEnvironment($config);
                $child = $release?->nonWeb($config, RuntimeMode::Worker)
                    ?? Foundation::worker($config);
                $child->boot();

                return $child->make(OmnibusWorkerFactory::class)->make($name);
            },
            concurrency: $pool['concurrency'],
            maximumRestarts: $pool['maximum_restarts'],
            restartBackoffSeconds: $pool['restart_backoff_seconds'],
            shutdownGraceSeconds: $pool['shutdown_grace_seconds'],
            backend: new RunwireWorkerPoolBackend(),
            lifecycle: $lifecycle,
        );
        $workerPool->run();

        return 0;
    }

    /**
     * @param array{provider:class-string<WorkerProvider>,singleton:bool,lock_wait_seconds:float,lock_lease_seconds:float} $definition
     * @param callable():bool $stopRequested
     * @param callable():void $processHeartbeat
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \Throwable
     */
    private function runProvider(
        string $name,
        array $definition,
        callable $stopRequested,
        callable $processHeartbeat,
    ): ?int {
        $app = $this->application->boot();
        $provider = $app->make($definition['provider']);

        if (!$definition['singleton']) {
            return $provider->run(new WorkerRuntime(
                $app,
                \Closure::fromCallable($processHeartbeat),
                \Closure::fromCallable($stopRequested),
            ));
        }

        $lock = $app->make(CacheManager::class)->lock();
        $handle = $lock->acquire(
            'foundation:worker:' . $name,
            $definition['lock_wait_seconds'],
            $definition['lock_lease_seconds'],
        );
        if ($handle === null) {
            return null;
        }

        $heartbeat = static function () use ($lock, $handle, $definition, $name, $processHeartbeat): void {
            $processHeartbeat();
            if (!$lock->refresh($handle, $definition['lock_lease_seconds'])) {
                throw new \RuntimeException(sprintf(
                    'Singleton worker "%s" lost its CacheLayer lock lease.',
                    $name,
                ));
            }
        };
        $primaryFailure = null;

        try {
            return $provider->run(new WorkerRuntime(
                $app,
                $heartbeat(...),
                \Closure::fromCallable($stopRequested),
            ));
        } catch (\Throwable $exception) {
            $primaryFailure = $exception;

            throw $exception;
        } finally {
            CleanupGuard::run(
                $primaryFailure,
                static fn() => $lock->release($handle),
            );
        }
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function selectedGeneration(FoundationReleaseBootstrap $bootstrap): LoadedReleaseGeneration
    {
        $current = new ActiveGeneration()->current($bootstrap->releaseRoot);
        $manifestSha256 = hash_file('sha256', $current['manifest']);
        if (!is_string($manifestSha256)
            || !hash_equals($bootstrap->trustedFoundationManifestSha256, $manifestSha256)
        ) {
            throw new \RuntimeException(
                'Trusted Foundation generation manifest does not match the active release selected for the worker supervisor.',
            );
        }

        return new LoadedReleaseGeneration(
            $bootstrap->releaseRoot,
            $current['generation'],
            $bootstrap->trustedFoundationManifestSha256,
        );
    }

    /** @return \Closure():bool */
    private function watchGeneration(string $releaseRoot, string $generation): \Closure
    {
        $active = new ActiveGeneration();

        return static function () use ($active, $releaseRoot, $generation): bool {
            try {
                return $active->replacementRequired($releaseRoot, $generation);
            } catch (\Throwable) {
                // A release-selected process must not keep consuming work when its
                // deployment coordination pointer disappears or becomes corrupt.
                return true;
            }
        };
    }
}
