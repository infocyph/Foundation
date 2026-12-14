<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Support\ValueNormalizer;
use Psr\Container\ContainerInterface;

abstract readonly class DBLayerStore
{
    public function __construct(
        protected ContainerInterface $services,
        protected AuthTables $tables,
        protected ?string $connection = null,
    ) {}

    /** @throws \Throwable */
    protected function accountConnection(AccountProviderInterface $accounts): Connection
    {
        $connection = $this->connection();
        if (!$accounts instanceof DBLayerAccountStore || $accounts->connection() !== $connection || $accounts->table('accounts') !== $this->table('accounts')) {
            throw new \LogicException('Account and credential persistence must share the transaction.');
        }

        return $connection;
    }

    /**
     * @return array<string, mixed>|null
     * @throws \Throwable
     */
    protected function boundOAuthAuthorizationRow(string $authorizationId): ?array
    {
        $row = $this->query('oauthAuthorizations')->as('g')
            ->joinAs($this->table('accounts'), 'a', 'g.account_id', '=', 'a.id')
            ->addSelect('g.*')
            ->addSelectAs('a.id', 'epoch_account_id')
            ->addSelectAs('a.security_epoch', 'current_security_epoch')
            ->addSelectAs('a.status', 'epoch_account_status')
            ->where('g.id', '=', $authorizationId)
            ->first();
        if (
            $row === null || ($row['id'] ?? null) !== $authorizationId
            || ($row['account_id'] ?? null) !== ($row['epoch_account_id'] ?? null)
            || ($row['epoch_account_status'] ?? null) !== AccountStatus::ACTIVE->value
        ) {
            return null;
        }

        $securityEpoch = $this->epoch($row['security_epoch'] ?? null);
        if ($securityEpoch < 1 || $securityEpoch !== $this->epoch($row['current_security_epoch'] ?? null)) {
            return null;
        }

        return $row;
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

    protected function epoch(mixed $value): int
    {
        return ValueNormalizer::unsignedInt($value) ?? 0;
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
     * SQLite has no SELECT FOR UPDATE. Acquire the writer reservation before
     * reading the account in a fresh mutation transaction, without advancing
     * its credential epoch. Other engines retain their native row locks.
     *
     * @throws \Throwable
     */
    protected function lockAccountWrites(Connection $connection, string $accountId): void
    {
        if ($connection->getDriverName() === 'sqlite') {
            $connection->execute(
                sprintf('UPDATE %s SET security_epoch = security_epoch WHERE id = ?', AuthTables::physicalName($connection, $this->table('accounts'))),
                [$accountId],
            );
        }
    }

    /** @throws \Throwable */
    protected function lockEligibleAccount(Connection $connection, string $accountId, int $securityEpoch): bool
    {
        $this->lockAccountWrites($connection, $accountId);
        $row = $this->mutationQuery($connection->table($this->table('accounts'))
            ->where('id', '=', $accountId))->first();

        return $row !== null && ($row['id'] ?? null) === $accountId
            && ($row['status'] ?? null) === AccountStatus::ACTIVE->value
            && $securityEpoch > 0
            && $this->epoch($row['security_epoch'] ?? null) === $securityEpoch;
    }

    /**
     * Lock account before authorization, then recheck the pretransaction binding.
     *
     * @param array<string,mixed>|null $expected
     * @return array<string, mixed>|null
     * @throws \Throwable
     */
    protected function lockOAuthAuthorization(Connection $connection, string $authorizationId, ?array $expected): ?array
    {
        if ($expected === null || ($expected['id'] ?? null) !== $authorizationId) {
            return null;
        }

        $accountId = $this->string($expected['account_id'] ?? null);
        $epoch = $this->epoch($expected['security_epoch'] ?? null);
        if ($accountId === '' || $epoch < 1 || !$this->lockEligibleAccount($connection, $accountId, $epoch)) {
            return null;
        }

        $row = $this->mutationQuery($connection->table($this->table('oauthAuthorizations'))->where('id', '=', $authorizationId))->first();
        if (
            $row === null || ($row['id'] ?? null) !== $authorizationId
            || ($row['account_id'] ?? null) !== $accountId || $this->epoch($row['security_epoch'] ?? null) !== $epoch
            || ($row['revoked_at'] ?? null) !== null
        ) {
            return null;
        }

        return $row;
    }

    /**
     * Native row locks on network engines; SQLite reserves its database
     * writer inside the owning mutation transaction before reading.
     *
     * @throws \Throwable
     */
    protected function mutationQuery(QueryBuilder $query): QueryBuilder
    {
        $connection = $query->getConnection();
        if ($connection->getDriverName() !== 'sqlite') {
            return $query->lockForUpdate();
        }
        if ($connection->transactionLevel() < 1) {
            throw new \LogicException('SQLite authentication mutation requires an owning transaction.');
        }

        $table = $query->getComponents()['from'] ?? null;
        if (!is_string($table) || $table === '') {
            throw new \LogicException('SQLite authentication mutation requires a concrete table.');
        }

        // A zero-row DELETE reserves the database writer without changing
        // rows or firing row triggers, including in isolated OAuth schemas.
        $connection->execute(sprintf('DELETE FROM %s WHERE 0 = 1', AuthTables::physicalName($connection, $table)));

        return $query;
    }

    /**
     * Read the immutable owner and epoch before opening the mutation transaction.
     * @return array<string,mixed>|null
     * @throws \Throwable
     */
    protected function oauthAuthorizationBinding(string $authorizationId): ?array
    {
        return $this->query('oauthAuthorizations')->addSelect('id')->addSelect('account_id')->addSelect('security_epoch')
            ->where('id', '=', $authorizationId)->first();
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

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T|null
     */
    protected function recordResult(mixed $result, string $type): ?object
    {
        return $result instanceof $type ? $result : null;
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
        if ($keyColumn === '' || !is_string($record[$keyColumn] ?? null)) {
            throw new \InvalidArgumentException(sprintf(
                'Record for table "%s" must include string identity column "%s".',
                $table,
                $keyColumn,
            ));
        }

        $identity = $record[$keyColumn];
        $tableName = $this->table($table);
        $updates = $record;
        unset($updates[$keyColumn]);

        $this->connection()->transaction(function (Connection $connection) use ($tableName, $keyColumn, $record, $updates, $identity): void {
            if ($connection->table($tableName)->insertIfAbsentAny($record)) {
                return;
            }

            $query = $connection->table($tableName)->where($keyColumn, '=', $identity);
            $row = $this->mutationQuery($query->cloneBuilder()->addSelectAs($keyColumn, 'record_identity'))->first();
            if ($row === null || ($row['record_identity'] ?? null) !== $identity) {
                throw new \RuntimeException('Authentication record conflicts with a different exact identity.');
            }

            $query->update($updates);
        }, 3);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $required
     * @param list<string> $nullable
     */
    protected function validUnsignedFields(array $row, array $required, array $nullable = []): bool
    {
        foreach ($required as $field) {
            if (ValueNormalizer::unsignedInt($row[$field] ?? null) === null) {
                return false;
            }
        }

        return array_all($nullable, static fn(string $field): bool => ($row[$field] ?? null) === null || ValueNormalizer::unsignedInt($row[$field]) !== null);
    }
}
