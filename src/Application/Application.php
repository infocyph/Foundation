<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Application;

use Infocyph\Foundation\Bootstrap\Bootstrapper;
use Infocyph\Foundation\Config\ConfigLoader;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Container\DevelopmentRuntimeBindings;
use Infocyph\Foundation\Container\FoundationGraph;
use Infocyph\Foundation\Exception\ServiceResolutionException;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Runtime\ExecutionScope;
use Infocyph\Foundation\Runtime\LoadedReleaseGeneration;
use Infocyph\InterMix\DI\Container;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Psr\Container\ContainerInterface;

/**
 * Published Foundation application lifecycle and container entrypoint.
 *
 * @api
 */
final class Application
{
    private bool $booted = false;

    private ?LoadedReleaseGeneration $loadedReleaseGeneration = null;

    /** @var array<string, object>|null */
    private ?array $testingOverrides = null;

    public function __construct(
        private readonly ConfigRepository $config,
        private readonly ContainerInterface $container,
        private readonly ServiceRegistry $providers,
        private readonly Bootstrapper $bootstrapper,
        private readonly RuntimeMode $runtimeMode,
    ) {}

    /**
     * @param array<string, mixed> $config
     * @throws \Exception
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public static function create(array $config, RuntimeMode $runtimeMode): self
    {
        $sourceConfig = new ConfigLoader()->load($config);
        $context = FoundationBuildContext::fromConfig($sourceConfig, $runtimeMode);
        $builder = FoundationGraph::compose($context);
        $bootstrapper = new Bootstrapper();
        $providers = new ServiceRegistry();
        $bootstrapper->compose($builder, $context, $providers);

        $bindings = DevelopmentRuntimeBindings::register($builder);
        $container = $builder->build();
        $runtimeConfig = $container->get(ConfigRepository::class);
        if (!$runtimeConfig instanceof ConfigRepository) {
            throw new \LogicException('Foundation graph did not produce a ConfigRepository.');
        }
        $app = new self(
            config: $runtimeConfig,
            container: $container,
            providers: $providers,
            bootstrapper: $bootstrapper,
            runtimeMode: $runtimeMode,
        );
        $bindings->attach($app);

        return $app;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function appPath(string $path = ''): string
    {
        return $this->paths()->app($path);
    }

    /**
     * @throws \LogicException
     */
    public function attachLoadedReleaseGeneration(LoadedReleaseGeneration $release): self
    {
        $current = $this->loadedReleaseGeneration;
        if ($current !== null
            && ($current->releaseRoot !== $release->releaseRoot
                || $current->generation !== $release->generation
                || $current->trustedFoundationManifestSha256 !== $release->trustedFoundationManifestSha256)
        ) {
            throw new \LogicException('A Foundation process cannot change its loaded release generation in place.');
        }

        $this->loadedReleaseGeneration = $release;

        return $this;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @psalm-taint-specialize
     */
    public function basePath(string $path = ''): string
    {
        return $this->paths()->base($path);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function boot(): self
    {
        if (!$this->booted) {
            $this->bootstrapper->boot($this);
            $this->booted = true;
        }

        return $this;
    }

    public function booted(): bool
    {
        return $this->booted;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function bootstrapPath(string $path = ''): string
    {
        return $this->paths()->bootstrap($path);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function cachePath(string $path = ''): string
    {
        return $this->paths()->cache($path);
    }

    public function config(): ConfigRepository
    {
        return $this->config;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function configPath(string $path = ''): string
    {
        return $this->paths()->config($path);
    }

    /**
     * Mutable container access is development-only.
     * @throws \LogicException
     */
    public function container(): Container
    {
        if (!$this->container instanceof Container) {
            throw new \LogicException(
                'The mutable InterMix development container is unavailable in generated production runtime.',
            );
        }

        return $this->container;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function databasePath(string $path = ''): string
    {
        return $this->paths()->database($path);
    }

    public function environment(): ?string
    {
        $environment = $this->config->get('app.env');

        return is_string($environment) && $environment !== '' ? $environment : null;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function execution(): ExecutionScope
    {
        return $this->make(ExecutionScope::class);
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \RuntimeException
     */
    public function handle(Request $request): Response
    {
        return $this->http()->handle($request);
    }

    public function has(string $id): bool
    {
        return $this->container->has($id);
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \RuntimeException
     */
    public function http(): RouterKernel
    {
        if (!$this->runningInWeb()) {
            throw new \LogicException(sprintf(
                'The HTTP kernel is unavailable in the %s runtime.',
                $this->runtimeMode->value,
            ));
        }

        return $this->boot()->make(RouterKernel::class);
    }

    public function isProduction(): bool
    {
        return $this->config->isProduction();
    }

    public function loadedReleaseGeneration(): ?LoadedReleaseGeneration
    {
        return $this->loadedReleaseGeneration;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function logsPath(string $path = ''): string
    {
        return $this->paths()->logs($path);
    }

    /**
     * @template T of object
     * @param string|class-string<T> $id
     * @return ($id is class-string<T> ? (T is \Infocyph\Runwire\RequestContext|\Infocyph\Runwire\Coroutine\CoroutineScope ? T|null : T) : mixed)
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function make(string $id): mixed
    {
        try {
            if ($this->testingOverrides !== null && isset($this->testingOverrides[$id])) {
                return $this->testingOverrides[$id];
            }

            if (
                !$this->container->has($id)
                && $this->container instanceof \Infocyph\InterMix\DI\RuntimeContainerInterface
                && class_exists($id)
            ) {
                return $this->container->make($id);
            }

            return $this->container->get($id);
        } catch (\Throwable $exception) {
            $message = sprintf('Unable to resolve service "%s".', $id);
            if ($exception->getMessage() !== '') {
                $message .= ' ' . $exception->getMessage();
            }

            throw new ServiceResolutionException($message, previous: $exception);
        }
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function paths(): PathManager
    {
        return $this->make(PathManager::class);
    }

    public function providers(): ServiceRegistry
    {
        return $this->providers;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function publicPath(string $path = ''): string
    {
        return $this->paths()->public($path);
    }

    /**
     * Supply an application-local fake without mutating the immutable InterMix runtime.
     * TestKit owns this restricted boundary; compiled and production runtimes reject it.
     *
     * @internal
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function replaceForTesting(string $id, object $service): void
    {
        if ($this->config->isProduction() || $this->loadedReleaseGeneration !== null) {
            throw new \LogicException('Test service replacements require a non-production, non-compiled application.');
        }
        if ((class_exists($id) || interface_exists($id)) && !$service instanceof $id) {
            throw new \InvalidArgumentException(sprintf('Test replacement for "%s" has an incompatible type.', $id));
        }

        $this->testingOverrides[$id] = $service;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function resourcesPath(string $path = ''): string
    {
        return $this->paths()->resources($path);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function routesPath(string $path = ''): string
    {
        return $this->paths()->routes($path);
    }

    public function runningInCli(): bool
    {
        return $this->runtimeMode === RuntimeMode::Cli;
    }

    public function runningInScheduler(): bool
    {
        return $this->runtimeMode === RuntimeMode::Scheduler;
    }

    public function runningInWeb(): bool
    {
        return $this->runtimeMode === RuntimeMode::Web;
    }

    public function runningInWorker(): bool
    {
        return $this->runtimeMode === RuntimeMode::Worker;
    }

    public function runtime(): ContainerInterface
    {
        return $this->container;
    }

    public function runtimeMode(): RuntimeMode
    {
        return $this->runtimeMode;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function sessionsPath(string $path = ''): string
    {
        return $this->paths()->sessions($path);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function storagePath(string $path = ''): string
    {
        return $this->paths()->storage($path);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function uploadsPath(string $path = ''): string
    {
        return $this->paths()->uploads($path);
    }
}
