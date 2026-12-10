<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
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

        $this->query($table)->insertIfAbsent($identity + ['created_at' => $this->now()], $columns);
    }

    protected function now(): int
    {
        return $this->clock->now();
    }

    /**
     * @param array<non-empty-string, string> $identity
     * @throws \Throwable
     */
    protected function revokeAssignment(string $table, array $identity): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($table, $identity): void {
            $query = $connection->table($this->table($table));
            foreach ($identity as $column => $value) {
                $query->where($column, '=', $value);
            }

            $row = $query->cloneBuilder()->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            foreach ($identity as $column => $value) {
                if (($row[$column] ?? null) !== $value) {
                    return;
                }
            }

            $query->delete();
        }, 3);
    }
}
