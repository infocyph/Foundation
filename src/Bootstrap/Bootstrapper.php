<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Bootstrap;

use Composer\InstalledVersions;
use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ProviderFileLoader;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProviderInterface;
use Infocyph\Foundation\Application\ServiceRegistry;
use Infocyph\Foundation\Auth\AuthServiceProvider;
use Infocyph\Foundation\Cache\CacheServiceProvider;
use Infocyph\Foundation\Communication\CommunicationServiceProvider;
use Infocyph\Foundation\Database\DatabaseServiceProvider;
use Infocyph\Foundation\Exception\BootstrapException;
use Infocyph\Foundation\Filesystem\FilesystemServiceProvider;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Filesystem\PathServiceProvider;
use Infocyph\Foundation\Http\HttpServiceProvider;
use Infocyph\Foundation\Http\JsonDispatch\JsonDispatchServiceProvider;
use Infocyph\Foundation\Logging\LoggingServiceProvider;
use Infocyph\Foundation\Messaging\MessagingServiceProvider;
use Infocyph\Foundation\Module\ModuleArchitectureCatalog;
use Infocyph\Foundation\Module\ModuleFeatureCapabilityPolicy;
use Infocyph\Foundation\Notifications\NotificationServiceProvider;
use Infocyph\Foundation\Routing\RouteFileLoader;
use Infocyph\Foundation\Routing\RoutingServiceProvider;
use Infocyph\Foundation\Security\SecurityServiceProvider;
use Infocyph\Foundation\Session\SessionServiceProvider;
use Infocyph\Foundation\Validation\ValidationServiceProvider;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Router\Definition\Registrar;

final class Bootstrapper
{
    /** @var list<class-string<ServiceProviderInterface>> */
    private const array OPTIONAL_BUILT_INS = [
        AuthServiceProvider::class,
        DatabaseServiceProvider::class,
        CacheServiceProvider::class,
        SecurityServiceProvider::class,
        FilesystemServiceProvider::class,
        ValidationServiceProvider::class,
        CommunicationServiceProvider::class,
        NotificationServiceProvider::class,
        SessionServiceProvider::class,
        MessagingServiceProvider::class,
    ];

    /** @var array<class-string<ServiceProviderInterface>, string> */
    private const array OPTIONAL_CAPABILITIES = [
        AuthServiceProvider::class => 'auth',
        DatabaseServiceProvider::class => 'database',
        CacheServiceProvider::class => 'cache',
        SecurityServiceProvider::class => 'security',
        FilesystemServiceProvider::class => 'filesystem',
        ValidationServiceProvider::class => 'validation',
        CommunicationServiceProvider::class => 'communication',
        NotificationServiceProvider::class => 'notifications',
        SessionServiceProvider::class => 'session',
        MessagingServiceProvider::class => 'messaging',
    ];

    private const array PROVIDER_GROUPS = ['common', 'web', 'cli', 'worker', 'scheduler'];

    /** @var list<class-string<ServiceProviderInterface>> */
    private const array WEB_BUILT_INS = [
        LoggingServiceProvider::class,
        JsonDispatchServiceProvider::class,
        RoutingServiceProvider::class,
        HttpServiceProvider::class,
    ];

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function boot(Application $app): void
    {
        $app->providers()->boot($app);

        if ($app->runningInWeb() && $app->has(RouteFileLoader::class)) {
            $app->make(RouteFileLoader::class)->load($app->make(Registrar::class));
        }
    }

    /**
     * @throws \Infocyph\Foundation\Exception\BootstrapException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function compose(
        ContainerBuilder $builder,
        FoundationBuildContext $context,
        ?ServiceRegistry $registry = null,
    ): ServiceRegistry {
        $registry ??= new ServiceRegistry();
        $registry->add(new PathServiceProvider());

        $this->assertSelectedFeaturePackages($context);
        $this->registerOptionalProviders($context, $registry);

        if ($context->runtimeMode === RuntimeMode::Web) {
            foreach (self::WEB_BUILT_INS as $provider) {
                $registry->add($this->instantiateProvider($provider));
            }
        }

        foreach ($this->configuredProviders($context) as $provider) {
            $registry->add($provider);
        }
        foreach ($this->providerFileProviders($context) as $provider) {
            $registry->add($provider);
        }

        $this->contribute($builder, $context, $registry);

        return $registry;
    }

    /**
     * @throws \LogicException
     */
    public function contribute(
        ContainerBuilder $builder,
        FoundationBuildContext $context,
        ServiceRegistry $registry,
    ): void {
        $registry->contribute($builder, $context);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\BootstrapException
     */
    private function assertProviderGroup(int|string $group, mixed $entries): void
    {
        if (!is_string($group) || !in_array($group, self::PROVIDER_GROUPS, true)) {
            throw new BootstrapException(sprintf(
                'Configured providers contain unsupported group "%s".',
                (string) $group,
            ));
        }
        if (!is_array($entries)) {
            throw new BootstrapException(sprintf(
                'Configured provider group "%s" must be a provider list.',
                $group,
            ));
        }
    }

    /**
     * Selected optional features must fail before providers contribute a partial graph.
     * Composer owns installation; Foundation reports the exact feature and package.
     *
     * @throws \LogicException
     */
    private function assertSelectedFeaturePackages(FoundationBuildContext $context): void
    {
        if ($context->featureSelections === null) {
            return;
        }

        $catalog = new ModuleArchitectureCatalog();
        foreach ($context->featureSelections as $id => $selected) {
            if (!$selected) {
                continue;
            }

            foreach ($catalog->resolve($id)['definition']['packages'] as $package => $constraint) {
                if (!InstalledVersions::isInstalled($package)) {
                    throw new \LogicException(sprintf(
                        'Selected feature %s requires package %s (%s); install it before compiling the Foundation runtime.',
                        $id,
                        $package,
                        $constraint,
                    ));
                }
            }
        }
    }

    /**
     * @return list<ServiceProviderInterface>
     * @throws \Infocyph\Foundation\Exception\BootstrapException
     */
    private function configuredProviders(FoundationBuildContext $context): array
    {
        $configured = $context->config['providers'] ?? [];
        if (!is_array($configured)) {
            throw new BootstrapException('Configured providers must be a grouped provider array.');
        }
        if ($configured !== [] && array_is_list($configured)) {
            throw new BootstrapException(
                'Configured providers must define common, web, cli, worker, and scheduler provider groups.',
            );
        }

        foreach ($configured as $group => $entries) {
            $this->assertProviderGroup($group, $entries);
        }

        $providers = [];
        foreach (['common', $context->runtimeMode->value] as $group) {
            $entries = $configured[$group] ?? [];
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $provider) {
                $instance = $this->instantiateProvider($provider);
                $providers[$instance::class] = $instance;
            }
        }

        return array_values($providers);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\BootstrapException
     */
    private function instantiateProvider(mixed $provider): ServiceProviderInterface
    {
        if ($provider instanceof ServiceProviderInterface) {
            return $provider;
        }
        if (!is_string($provider) || $provider === '' || !class_exists($provider)) {
            throw new BootstrapException('Configured provider must be an existing non-empty class name.');
        }
        if (!is_a($provider, ServiceProviderInterface::class, true)) {
            throw new BootstrapException(sprintf(
                'Configured provider "%s" must implement %s.',
                $provider,
                ServiceProviderInterface::class,
            ));
        }

        return new $provider();
    }

    /** @param array<string, mixed> $config */
    private function providerBasePath(array $config): string
    {
        $app = is_array($config['app'] ?? null) ? $config['app'] : [];
        $basePath = $app['base_path'] ?? null;

        return is_string($basePath) && $basePath !== ''
            ? rtrim($basePath, DIRECTORY_SEPARATOR)
            : (getcwd() ?: dirname(__DIR__, 2));
    }

    /** @param class-string<ServiceProviderInterface> $provider */
    private function providerDependencyAvailable(string $provider): bool
    {
        $dependency = match ($provider) {
            CommunicationServiceProvider::class => \Infocyph\TalkingBytes\Http\HttpClient::class,
            DatabaseServiceProvider::class => \Infocyph\DBLayer\Connection\Connection::class,
            FilesystemServiceProvider::class => \Infocyph\Pathwise\PathwiseFacade::class,
            MessagingServiceProvider::class => \Infocyph\Omnibus\MessageBus::class,
            SecurityServiceProvider::class => \Infocyph\Epicrypt\Crypto\AeadCipher::class,
            ValidationServiceProvider::class => \Infocyph\ReqShield\Validator::class,
            default => null,
        };

        return $dependency === null || class_exists($dependency);
    }

    /**
     * @return list<ServiceProviderInterface>
     * @throws \Infocyph\Foundation\Exception\BootstrapException
     * @throws \RuntimeException
     */
    private function providerFileProviders(FoundationBuildContext $context): array
    {
        if ($context->compiledConfig) {
            return [];
        }

        $loader = new ProviderFileLoader(new PathManager(
            $this->providerBasePath($context->config),
            $this->providerPaths($context->config),
        ));
        $providers = [];
        foreach ($loader->providers($context->runtimeMode) as $provider) {
            $instance = $this->instantiateProvider($provider);
            $providers[$instance::class] = $instance;
        }

        return array_values($providers);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string>
     */
    private function providerPaths(array $config): array
    {
        $paths = is_array($config['paths'] ?? null) ? $config['paths'] : [];
        $normalized = [];
        foreach ($paths as $key => $path) {
            if (is_string($key) && is_string($path) && $path !== '') {
                $normalized[$key] = $path;
            }
        }

        return $normalized;
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\BootstrapException
     */
    private function registerOptionalProviders(FoundationBuildContext $context, ServiceRegistry $registry): void
    {
        foreach (self::OPTIONAL_BUILT_INS as $provider) {
            $capability = self::OPTIONAL_CAPABILITIES[$provider];
            if (!$context->permitsCapability($capability)) {
                continue;
            }
            if (!$this->providerDependencyAvailable($provider)) {
                if ($context->featureSelections !== null && ModuleFeatureCapabilityPolicy::owner($capability) !== null) {
                    throw new \LogicException(sprintf('Selected feature provider %s is unavailable.', $capability));
                }

                continue;
            }
            $registry->add($this->instantiateProvider($provider));
        }
    }
}
