<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Psr\Container\ContainerInterface;

abstract readonly class ClockedDBLayerStore extends DBLayerStore
{
    public function __construct(
        ContainerInterface $services,
        AuthTables $tables,
        protected ClockInterface $clock,
        ?string $connection = null,
    ) {
        parent::__construct($services, $tables, $connection);
    }

    /**
     * Insert a unique assignment without changing the original identity or timestamp.
     *
     * @param array<string, string> $identity
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    protected function insertAssignment(string $table, array $identity): void
    {
        $columns = match ($table) {
            'accountRoles' => ['account_id', 'role_id'],
            'accountPermissions' => ['account_id', 'permission_id'],
            'rolePermissions' => ['role_id', 'permission_id'],
            default => throw new \LogicException('Unknown authorization assignment table.'),
        };
        if (array_keys($identity) !== $columns) {
            throw new \LogicException('Invalid authorization assignment columns.');
        }

        $connection = $this->connection();
        $tableName = $this->table($table);
        $record = $identity + ['created_at' => $this->now()];

        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            // DBLayer 6.2 requires a nonempty UPSERT update list on MySQL-family
            // drivers. A self-assignment preserves both existing key spellings
            // (including collations that compare case-insensitively) and time.
            $connection->statement(sprintf(
                'INSERT INTO %s (%s, created_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE created_at = created_at',
                $tableName,
                implode(', ', $columns),
            ), array_values($record));

            return;
        }

        $connection->table($tableName)->upsert($record, $columns, []);
    }

    protected function now(): int
    {
        return $this->clock->now();
    }
}
