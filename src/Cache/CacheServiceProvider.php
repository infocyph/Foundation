<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Cache;

use Infocyph\CacheLayer\Cache\AuthenticationStateCacheInterface;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\CacheLayer\Counter\AtomicCounterStoreInterface;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\Webrick\Interop\CacheLayer\AtomicCounterAdapter;
use Infocyph\Webrick\Middleware\Throttle\AtomicCounterInterface as WebrickAtomicCounterInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface as SimpleCacheInterface;

/**
 * Built-in application service provider, selected through Foundation composition.
 *
 * @api
 */
final class CacheServiceProvider extends ServiceProvider
{
    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        $hasDatabase = $context->permitsCapability('database') && class_exists(Connection::class);
        $builder->factory(CacheLayerFactory::class, FactoryDefinition::staticFactory(
            self::class,
            $hasDatabase ? 'layerFactory' : 'layerFactoryWithoutDatabase',
            $hasDatabase
                ? [
                    new ServiceReference(ConfigRepository::class),
                    new ServiceReference(PathManager::class),
                    new ServiceReference(ContainerInterface::class),
                ]
                : [
                    new ServiceReference(ConfigRepository::class),
                    new ServiceReference(PathManager::class),
                ],
        ));
        $builder->factory(CacheManager::class, FactoryDefinition::staticFactory(
            self::class,
            $hasDatabase ? 'manager' : 'managerWithoutDatabase',
            $hasDatabase
                ? [
                    new ServiceReference(CacheLayerFactory::class),
                    new ServiceReference(ContainerInterface::class),
                    new ServiceReference(ConfigRepository::class),
                    new ServiceReference(PathManager::class),
                ]
                : [new ServiceReference(CacheLayerFactory::class)],
        ));
        $builder->factory(CacheInterface::class, FactoryDefinition::staticFactory(
            self::class,
            'store',
            [new ServiceReference(CacheManager::class)],
        ));

        $builder->alias(Cache::class, CacheInterface::class);
        $builder->alias(AuthenticationStateCacheInterface::class, CacheInterface::class);
        $builder->alias(SimpleCacheInterface::class, CacheInterface::class);
        $builder->alias(CacheItemPoolInterface::class, CacheInterface::class);
        $builder->factory(LockProviderInterface::class, FactoryDefinition::staticFactory(
            self::class,
            'lock',
            [new ServiceReference(CacheManager::class)],
        ));

        // CacheLayer memoizers are explicit process-local utilities. Foundation
        // deliberately does not promote their global instance() state into the
        // application graph where it could be mistaken for execution-local state.

        $cache = is_array($context->config['cache'] ?? null) ? $context->config['cache'] : [];
        $counter = $cache['default_counter'] ?? null;
        if (is_string($counter) && $counter !== '') {
            $builder->factory(AtomicCounterStoreInterface::class, FactoryDefinition::staticFactory(
                self::class,
                'counters',
                [new ServiceReference(CacheLayerFactory::class), $counter],
            ));
            if ($context->runtimeMode === RuntimeMode::Web) {
                $builder->factory(WebrickAtomicCounterInterface::class, FactoryDefinition::construct(
                    AtomicCounterAdapter::class,
                    [new ServiceReference(AtomicCounterStoreInterface::class)],
                ));
            }
        }

        $builder->alias('foundation.cache', CacheInterface::class);
    }

    /** @throws \Infocyph\Foundation\Exception\ConfigurationException */
    public static function counters(CacheLayerFactory $factory, string $name): AtomicCounterStoreInterface
    {
        return $factory->counters($name);
    }

    public static function layerFactory(
        ConfigRepository $config,
        PathManager $paths,
        ContainerInterface $container,
    ): CacheLayerFactory {
        return new CacheLayerFactory(
            config: $config,
            paths: $paths,
            database: static fn(?string $name = null) => self::database($container)->infrastructureConnection($name),
        );
    }

    public static function layerFactoryWithoutDatabase(
        ConfigRepository $config,
        PathManager $paths,
    ): CacheLayerFactory {
        return new CacheLayerFactory(
            config: $config,
            paths: $paths,
            database: static function (?string $name = null): never {
                unset($name);

                throw new \LogicException(
                    'The selected cache topology requires the Foundation database capability.',
                );
            },
        );
    }

    public static function lock(CacheManager $manager): LockProviderInterface
    {
        return $manager->lock();
    }

    public static function manager(
        CacheLayerFactory $factory,
        ContainerInterface $container,
        ConfigRepository $config,
        PathManager $paths,
    ): CacheManager {
        return new CacheManager(
            factory: $factory,
            database: static fn(?string $name = null) => self::database($container)->connection($name),
            transactionalFactory: new CacheLayerFactory(
                config: $config,
                paths: $paths,
                database: static fn(?string $name = null) => self::database($container)->connection($name),
            ),
        );
    }

    public static function managerWithoutDatabase(CacheLayerFactory $factory): CacheManager
    {
        return new CacheManager(
            factory: $factory,
            database: static function (?string $name = null): never {
                unset($name);

                throw new \LogicException(
                    'Transactional cache invalidation requires the Foundation database capability.',
                );
            },
        );
    }

    public static function store(CacheManager $manager): CacheInterface
    {
        return $manager->store();
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    private static function database(ContainerInterface $container): DBLayerFactory
    {
        $database = $container->get(DBLayerFactory::class);
        if (!$database instanceof DBLayerFactory) {
            throw new \LogicException('DBLayerFactory binding is invalid.');
        }

        return $database;
    }
}
