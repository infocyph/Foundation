<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\Foundation\Auth\Authorization\Role\Role;
use Infocyph\Foundation\Auth\Authorization\Role\RoleAssignmentStoreInterface;
use Infocyph\Foundation\Auth\Authorization\Role\RoleStoreInterface;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;

final readonly class DBLayerRoleStore extends ClockedDBLayerStore implements RoleAssignmentStoreInterface, RoleStoreInterface
{
    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function assignRole(string $accountId, string $roleId): void
    {
        $this->insertAssignment('accountRoles', ['account_id' => $accountId, 'role_id' => $roleId]);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function revokeRole(string $accountId, string $roleId): void
    {
        $this->revokeAssignment('accountRoles', ['account_id' => $accountId, 'role_id' => $roleId]);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function rolesForAccount(string $accountId): array
    {
        $connection = $this->connection();
        $rows = array_values($connection->select(
            sprintf('SELECT r.*, ar.account_id AS assigned_account, ar.role_id AS assigned_role FROM %s r INNER JOIN %s ar ON ar.role_id = r.id WHERE ar.account_id = ?', AuthTables::physicalName($connection, $this->tables->roles()), AuthTables::physicalName($connection, $this->tables->accountRoles())),
            [$accountId],
        ));
        $roles = [];
        foreach ($rows as $row) {
            if (($row['assigned_account'] ?? null) === $accountId && ($row['assigned_role'] ?? null) === ($row['id'] ?? null)) {
                $roles[] = $this->mapRole($row);
            }
        }

        return $roles;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function save(Role $role): void
    {
        $this->upsertRecord('roles', 'id', [
            'id' => $role->id,
            'name' => $role->name,
            'metadata' => DBLayerJson::encode($role->metadata),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRole(array $row): Role
    {
        return new Role(
            id: $this->string($row['id'] ?? ''),
            name: $this->string($row['name'] ?? ''),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }
}
