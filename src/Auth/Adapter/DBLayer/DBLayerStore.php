<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DBLayerFactory;
use Psr\Container\ContainerInterface;

abstract readonly class DBLayerStore
{
    public function __construct(
        protected ContainerInterface $services,
        protected AuthTables $tables,
        protected ?string $connection = null,
    ) {}

    /**
     * @param list<mixed> $bindings
     * @return list<array<string, mixed>>
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    protected function all(string $sql, array $bindings = []): array
    {
        return array_values($this->connection()->select($sql, $bindings));
    }

    /**
     * @template TResult
     * @param callable(array<string, mixed>): TResult $mapper
     * @param list<mixed> $bindings
     * @return list<TResult>
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    protected function allMapped(string $sql, callable $mapper, array $bindings = []): array
    {
        return array_map($mapper, $this->all($sql, $bindings));
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    protected function connection(): Connection
    {
        $database = $this->services->get(DBLayerFactory::class);
        if (!$database instanceof DBLayerFactory) {
            throw new \LogicException('Auth DBLayerFactory binding is invalid.');
        }

        return $database->connection($this->connection);
    }

    /**
     * @param list<mixed> $bindings
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    protected function deleteWhere(string $table, string $where, array $bindings = []): void
    {
        $this->query($table)->whereRaw($where, $bindings)->delete();
    }

    /**
     * Execute intentionally raw SQL that is not a generic CRUD operation.
     *
     * @param list<mixed> $bindings
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    protected function execute(string $sql, array $bindings = []): void
    {
        $this->connection()->statement($sql, $bindings);
    }

    /**
     * @param list<mixed> $bindings
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    protected function exists(string $sql, array $bindings = []): bool
    {
        return $this->first($sql, $bindings) !== null;
    }

    /**
     * @param list<mixed> $bindings
     * @return array<string, mixed>|null
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    protected function first(string $sql, array $bindings = []): ?array
    {
        return $this->all($sql, $bindings)[0] ?? null;
    }

    /**
     * @template TResult
     * @param callable(array<string, mixed>): TResult $mapper
     * @param list<mixed> $bindings
     * @return TResult|null
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    protected function firstMapped(string $sql, callable $mapper, array $bindings = []): mixed
    {
        $row = $this->first($sql, $bindings);

        return $row === null ? null : $mapper($row);
    }

    /**
     * @param array<string, mixed> $record
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    protected function insertRecord(string $table, array $record): void
    {
        if (!$this->query($table)->insert($record)) {
            throw new \RuntimeException('Required authentication record was not inserted.');
        }
    }

    protected function int(mixed $value, int $default = 0): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    protected function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     */
    protected function query(string $table): QueryBuilder
    {
        return $this->connection()->table($this->table($table));
    }

    protected function string(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : $default;
    }

    protected function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @throws \RuntimeException
     */
    protected function table(string $name): string
    {
        if (!method_exists($this->tables, $name)) {
            throw new \RuntimeException(sprintf('Unknown auth table "%s".', $name));
        }

        $table = $this->tables->{$name}();

        if (!is_string($table) || $table === '') {
            throw new \RuntimeException(sprintf('Auth table "%s" resolved to an invalid name.', $name));
        }

        return $table;
    }

    protected function truthy(mixed $value): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value) => $value !== 0,
            is_string($value) => in_array(strtolower($value), ['1', 'true', 'yes'], true),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $values
     * @param list<mixed> $bindings
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    protected function updateWhere(string $table, array $values, string $where, array $bindings = []): void
    {
        $this->query($table)->whereRaw($where, $bindings)->update($values);
    }

    /**
     * @param array<string, mixed> $record
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    protected function upsertRecord(string $table, string $keyColumn, array $record): void
    {
        if ($keyColumn === '' || !array_key_exists($keyColumn, $record)) {
            throw new \InvalidArgumentException(sprintf(
                'Record for table "%s" must include key column "%s".',
                $table,
                $keyColumn,
            ));
        }

        $connection = $this->connection();
        $tableName = $this->table($table);
        $updates = $record;
        unset($updates[$keyColumn]);

        // MySQL-family UPSERT cannot restrict conflicts to the supplied key.
        if (in_array($table, ['accounts', 'roles', 'permissions', 'passkeyCredentials', 'rememberTokens', 'refreshTokens', 'oauthClients', 'oauthConsents'], true)
            && in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->transaction(static function (Connection $transaction) use ($tableName, $keyColumn, $record, $updates): void {
                $identity = $record[$keyColumn];
                $query = $transaction->table($tableName)->where($keyColumn, '=', $identity);
                if ($query->update($updates) > 0 || $query->exists()) {
                    return;
                }

                if (!$transaction->table($tableName)->insertIfAbsent($record, [$keyColumn])) {
                    $transaction->table($tableName)->where($keyColumn, '=', $identity)->update($updates);
                }
            });

            return;
        }

        $connection->table($tableName)->upsert($record, [$keyColumn], array_keys($updates));
    }
}
