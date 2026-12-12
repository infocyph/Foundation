<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Validation;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\ReqShield\Bridge\DBLayerDatabaseProvider;
use Infocyph\ReqShield\Contracts\DatabaseProvider;
use Infocyph\ReqShield\Exceptions\InvalidSchemaException;
use Infocyph\ReqShield\Schema\SchemaRegistry;
use Infocyph\ReqShield\Validator;
use Psr\Container\ContainerInterface;

/**
 * Built-in application service provider, selected through Foundation composition.
 *
 * @api
 */
final class ValidationServiceProvider extends ServiceProvider
{
    /**
     * @throws \InvalidArgumentException
     */
    public static function databaseProvider(
        ContainerInterface $container,
        ?string $connection,
    ): DBLayerDatabaseProvider {
        return new DBLayerDatabaseProvider(
            static function () use ($container, $connection) {
                $database = $container->get(DBLayerFactory::class);
                if (!$database instanceof DBLayerFactory) {
                    throw new \LogicException('DBLayerFactory binding is invalid.');
                }

                return $database->connection($connection);
            },
        );
    }

    /**
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     * @throws \Infocyph\ReqShield\Exceptions\FrozenSchemaRegistryException
     */
    public static function schemaRegistry(ConfigRepository $config): SchemaRegistry
    {
        $registry = new SchemaRegistry(AuthRequestSchemas::all());

        self::applySchemas($registry, $config->get('validation.schemas', []));
        self::applyExtensions($registry, $config->get('validation.extend', []));

        return $registry->freeze();
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        if (!class_exists(Validator::class)) {
            throw new \LogicException(
                'Foundation validation services require infocyph/reqshield; run "php infbyte module:install security.validation".',
            );
        }

        $validation = is_array($context->config['validation'] ?? null) ? $context->config['validation'] : [];
        $connection = $validation['database_connection'] ?? null;
        $connection = is_string($connection) && $connection !== '' ? $connection : null;
        $hasDatabase = $context->permitsCapability('database') && class_exists(Connection::class);

        $builder->factory(SchemaRegistry::class, FactoryDefinition::staticFactory(
            self::class,
            'schemaRegistry',
            [new ServiceReference(ConfigRepository::class)],
        ));

        if ($hasDatabase) {
            $builder->factory(DBLayerDatabaseProvider::class, FactoryDefinition::staticFactory(
                self::class,
                'databaseProvider',
                [new ServiceReference(ContainerInterface::class), $connection],
            ));
            $builder->alias(DatabaseProvider::class, DBLayerDatabaseProvider::class);
        }

        $builder->factory(ValidatorFactory::class, FactoryDefinition::construct(
            ValidatorFactory::class,
            [
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(SchemaRegistry::class),
                $hasDatabase ? new ServiceReference(DatabaseProvider::class) : null,
            ],
        ));
        $builder->alias('foundation.validator', ValidatorFactory::class);
    }

    /**
     * @throws \Infocyph\ReqShield\Exceptions\FrozenSchemaRegistryException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     */
    private static function applyExtensions(SchemaRegistry $registry, mixed $schemas): void
    {
        foreach (self::schemaMap($schemas) as $name => $schema) {
            $registry->extend($name, $schema);
        }
    }

    /**
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     * @throws \Infocyph\ReqShield\Exceptions\FrozenSchemaRegistryException
     */
    private static function applySchemas(SchemaRegistry $registry, mixed $schemas): void
    {
        foreach (self::schemaMap($schemas) as $name => $schema) {
            if ($registry->has($name)) {
                $registry->replace($name, $schema);

                continue;
            }

            $registry->define($name, $schema);
        }
    }

    /**
     * @return array<string, array<int|string, mixed>>
     * @throws InvalidSchemaException
     */
    private static function schemaMap(mixed $schemas): array
    {
        if (!is_array($schemas)) {
            throw InvalidSchemaException::forField('schema', 'Configured schemas must map names to rule arrays.');
        }

        $normalized = [];
        $seen = [];
        foreach ($schemas as $name => $schema) {
            if (!is_string($name) || trim($name) === '' || !is_array($schema)) {
                throw InvalidSchemaException::forField('schema', 'Configured schemas must map non-empty names to rule arrays.');
            }
            $key = trim($name);
            if (isset($seen[$key])) {
                throw InvalidSchemaException::forField('schema', 'Duplicate configured schema name: ' . $key);
            }
            $seen[$key] = true;
            $normalized[$name] = $schema;
        }

        return $normalized;
    }
}
