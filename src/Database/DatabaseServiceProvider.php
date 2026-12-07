<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthMfaRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthPasskeyRecordSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthPasskeyRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthPersonalAccessTokenSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchemaInstaller;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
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
final class DatabaseServiceProvider extends ServiceProvider
{
    /**
     * One native exportable InterMix recipe for a Foundation execution-owned DBLayer connection.
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public static function scopedConnection(DBLayerFactory $factory): Connection
    {
        return $factory->connection();
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        if (!class_exists(Connection::class)) {
            throw new \LogicException(
                'Foundation database services require infocyph/dblayer; run "php infbyte module:install data.database".',
            );
        }

        $auth = is_array($context->config['auth'] ?? null) ? $context->config['auth'] : [];
        $oauth = is_array($auth['oauth'] ?? null) ? $auth['oauth'] : [];
        $oauthEnabled = ($oauth['enabled'] ?? false) === true;
        $personalAccess = is_array($auth['personal_access_tokens'] ?? null)
            ? $auth['personal_access_tokens']
            : [];
        $personalAccessEnabled = ($personalAccess['enabled'] ?? false) === true;

        $builder->factory(DatabaseConnectionResolver::class, FactoryDefinition::construct(
            DatabaseConnectionResolver::class,
            [new ServiceReference(ConfigRepository::class)],
        ));
        $builder->factory(DBLayerFactory::class, FactoryDefinition::construct(DBLayerFactory::class, [
            new ServiceReference(DatabaseConnectionResolver::class),
            new ServiceReference(ContainerInterface::class),
        ]));
        $builder->factory(
            Connection::class,
            FactoryDefinition::staticFactory(
                self::class,
                'scopedConnection',
                [new ServiceReference(DBLayerFactory::class)],
            ),
            LifetimeEnum::Scoped,
        );

        $builder->factory(AuthTables::class, FactoryDefinition::construct(AuthTables::class));
        $builder->factory(AuthSchema::class, FactoryDefinition::construct(
            AuthSchema::class,
            [new ServiceReference(AuthTables::class)],
        ));
        $builder->factory(AuthMfaRevisionSchema::class, FactoryDefinition::construct(
            AuthMfaRevisionSchema::class,
            [new ServiceReference(AuthTables::class)],
        ));
        $builder->factory(AuthPasskeyRevisionSchema::class, FactoryDefinition::construct(
            AuthPasskeyRevisionSchema::class,
            [new ServiceReference(AuthTables::class)],
        ));
        $builder->factory(AuthPasskeyRecordSchema::class, FactoryDefinition::construct(
            AuthPasskeyRecordSchema::class,
            [new ServiceReference(AuthTables::class)],
        ));
        if ($oauthEnabled) {
            $builder->factory(AuthOAuthRevisionSchema::class, FactoryDefinition::construct(
                AuthOAuthRevisionSchema::class,
                [new ServiceReference(AuthTables::class)],
            ));
        }
        if ($personalAccessEnabled) {
            $builder->factory(AuthPersonalAccessTokenSchema::class, FactoryDefinition::construct(
                AuthPersonalAccessTokenSchema::class,
                [new ServiceReference(AuthTables::class)],
            ));
        }
        $builder->factory(AuthSchemaInstaller::class, FactoryDefinition::construct(
            AuthSchemaInstaller::class,
            [
                new ServiceReference(DBLayerFactory::class),
                new ServiceReference(AuthSchema::class),
                new ServiceReference(AuthMfaRevisionSchema::class),
                new ServiceReference(AuthPasskeyRevisionSchema::class),
                new ServiceReference(AuthPasskeyRecordSchema::class),
                new ServiceReference(AuthTables::class),
                $oauthEnabled ? new ServiceReference(AuthOAuthRevisionSchema::class) : null,
                $oauthEnabled,
                $personalAccessEnabled ? new ServiceReference(AuthPersonalAccessTokenSchema::class) : null,
                $personalAccessEnabled,
            ],
        ));

        $builder->factory(DatabaseMigrationManager::class, FactoryDefinition::construct(
            DatabaseMigrationManager::class,
            [
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(DBLayerFactory::class),
                new ServiceReference(ContainerInterface::class),
                $context->permitsCapability('cache')
                    ? new ServiceReference(CacheManager::class)
                    : null,
            ],
        ));
        $builder->alias('foundation.db', Connection::class);
    }
}
