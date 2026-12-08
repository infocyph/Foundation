<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Session;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Logging\ExceptionReporter;
use Infocyph\Foundation\Session\Middleware\CsrfMiddleware;
use Infocyph\Foundation\Session\Middleware\SessionMiddleware;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Psr\Container\ContainerInterface;

/**
 * Built-in application service provider, selected through Foundation composition.
 *
 * @api
 */
final class SessionServiceProvider extends ServiceProvider
{
    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        $session = $context->config['session'] ?? null;
        $session = is_array($session) ? $session : [];
        $driver = $session['driver'] ?? null;
        $driver = is_string($driver) ? $driver : 'file';
        $lock = $session['lock'] ?? null;
        $lock = is_array($lock) ? $lock : [];

        $this->registerCore($builder);
        $this->registerStore($builder, $context, $driver);
        $this->registerManager($builder, $context, ($lock['enabled'] ?? false) === true);
        $this->registerMiddleware($builder, $context);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerCore(ContainerBuilder $builder): void
    {
        $builder->factory(SessionConfig::class, FactoryDefinition::staticFactory(
            self::class,
            'config',
            [new ServiceReference(ConfigRepository::class), new ServiceReference(PathManager::class)],
        ));
        $builder->factory(
            SessionExecutionState::class,
            FactoryDefinition::construct(SessionExecutionState::class),
            LifetimeEnum::Scoped,
        );

    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    private function registerManager(ContainerBuilder $builder, FoundationBuildContext $context, bool $lockEnabled): void
    {
        if ($lockEnabled) {
            if (!$context->permitsCapability('cache')) {
                throw new \LogicException('Session locking requires the Foundation cache capability.');
            }
            $builder->factory(SessionManager::class, FactoryDefinition::staticFactory(
                self::class,
                'lockedManager',
                [
                    new ServiceReference(SessionConfig::class),
                    new ServiceReference(SessionStoreFactory::class),
                    new ServiceReference(ContainerInterface::class),
                ],
            ));

            return;
        }

        $builder->factory(SessionManager::class, FactoryDefinition::staticFactory(
            self::class,
            'manager',
            [
                new ServiceReference(SessionConfig::class),
                new ServiceReference(SessionStoreFactory::class),
                new ServiceReference(ContainerInterface::class),
            ],
        ));
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerMiddleware(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        $builder->factory(
            BrowserSession::class,
            FactoryDefinition::staticFactory(
                self::class,
                'current',
                [new ServiceReference(SessionManager::class)],
            ),
            LifetimeEnum::Scoped,
        );
        $builder->alias('foundation.session', SessionManager::class);
        if ($context->runtimeMode !== RuntimeMode::Web) {
            return;
        }

        $builder->factory(SessionMiddleware::class, FactoryDefinition::construct(
            SessionMiddleware::class,
            [
                new ServiceReference(SessionManager::class),
                new ServiceReference(SessionConfig::class),
                new ServiceReference(ExceptionReporter::class),
            ],
        ));
        $builder->factory(CsrfMiddleware::class, FactoryDefinition::construct(
            CsrfMiddleware::class,
            [new ServiceReference(SessionConfig::class)],
        ));
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    private function registerStore(ContainerBuilder $builder, FoundationBuildContext $context, string $driver): void
    {
        if ($driver === 'cache' && !$context->permitsCapability('cache')) {
            throw new \LogicException('Cache-backed sessions require the Foundation cache capability.');
        }
        if ($driver === 'database' && (!$context->permitsCapability('database') || !class_exists(Connection::class))) {
            throw new \LogicException('Database-backed sessions require the Foundation database capability.');
        }

        $builder->factory(SessionStoreFactory::class, FactoryDefinition::construct(
            SessionStoreFactory::class,
            [new ServiceReference(SessionConfig::class), new ServiceReference(ContainerInterface::class)],
        ));

        if ($context->permitsCapability('database') && class_exists(Connection::class)) {
            $builder->factory(SessionDatabaseSchema::class, FactoryDefinition::construct(
                SessionDatabaseSchema::class,
                [new ServiceReference(SessionConfig::class), new ServiceReference(DBLayerFactory::class)],
            ));
        }
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     */
    public static function config(ConfigRepository $config, PathManager $paths): SessionConfig
    {
        $session = SessionConfig::fromRepository($config, $paths->sessions());
        new SessionTopologyGuard($config)->assert($session);

        return $session;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public static function current(SessionManager $sessions): BrowserSession
    {
        return $sessions->current();
    }

    public static function lockedManager(
        SessionConfig $config,
        SessionStoreFactory $stores,
        ContainerInterface $container,
    ): SessionManager {
        return new SessionManager(
            $config,
            static fn(): SessionStoreInterface => $stores->make(),
            static function () use ($container, $config) {
                $cache = $container->get(CacheManager::class);
                if (!$cache instanceof CacheManager) {
                    throw new \LogicException('CacheManager binding is invalid.');
                }

                return $cache->lock($config->lockStore);
            },
            $container,
        );
    }

    public static function manager(
        SessionConfig $config,
        SessionStoreFactory $stores,
        ContainerInterface $container,
    ): SessionManager {
        return new SessionManager(
            $config,
            static fn(): SessionStoreInterface => $stores->make(),
            static fn() => null,
            $container,
        );
    }
}
