<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\Foundation\Auth\Authorization\Permission\Permission;
use Infocyph\Foundation\Auth\Authorization\Permission\PermissionAssignmentStoreInterface;
use Infocyph\Foundation\Auth\Authorization\Permission\PermissionStoreInterface;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;

final readonly class DBLayerPermissionStore extends ClockedDBLayerStore implements PermissionAssignmentStoreInterface, PermissionStoreInterface
{
    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function assignPermissionToAccount(string $accountId, string $permissionId): void
    {
        $this->insertAssignment('accountPermissions', ['account_id' => $accountId, 'permission_id' => $permissionId]);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function assignPermissionToRole(string $roleId, string $permissionId): void
    {
        $this->insertAssignment('rolePermissions', ['role_id' => $roleId, 'permission_id' => $permissionId]);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function permissionsForAccount(string $accountId): array
    {
        $connection = $this->connection();
        $rows = array_values($connection->select(
            sprintf('SELECT p.*, ap.account_id AS assigned_owner, ap.permission_id AS assigned_permission FROM %s p INNER JOIN %s ap ON ap.permission_id = p.id WHERE ap.account_id = ?', AuthTables::physicalName($connection, $this->tables->permissions()), AuthTables::physicalName($connection, $this->tables->accountPermissions())),
            [$accountId],
        ));

        return $this->mapAssignments($rows, [$accountId]);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function permissionsForRoles(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $roleIds = array_values(array_unique($roleIds, SORT_STRING));
        $placeholders = implode(', ', array_fill(0, count($roleIds), '?'));

        $connection = $this->connection();
        $rows = array_values($connection->select(
            sprintf('SELECT p.*, rp.role_id AS assigned_owner, rp.permission_id AS assigned_permission FROM %s p INNER JOIN %s rp ON rp.permission_id = p.id WHERE rp.role_id IN (%s)', AuthTables::physicalName($connection, $this->tables->permissions()), AuthTables::physicalName($connection, $this->tables->rolePermissions()), $placeholders),
            $roleIds,
        ));

        return $this->mapAssignments($rows, $roleIds);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function revokePermissionFromAccount(string $accountId, string $permissionId): void
    {
        $this->revokeAssignment('accountPermissions', ['account_id' => $accountId, 'permission_id' => $permissionId]);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function revokePermissionFromRole(string $roleId, string $permissionId): void
    {
        $this->revokeAssignment('rolePermissions', ['role_id' => $roleId, 'permission_id' => $permissionId]);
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
    public function save(Permission $permission): void
    {
        $this->upsertRecord('permissions', 'id', [
            'id' => $permission->id,
            'name' => $permission->name,
            'metadata' => DBLayerJson::encode($permission->metadata),
        ]);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<string> $owners
     * @return list<Permission>
     */
    private function mapAssignments(array $rows, array $owners): array
    {
        $ownerSet = array_fill_keys($owners, true);
        $permissions = [];
        foreach ($rows as $row) {
            $owner = $row['assigned_owner'] ?? null;
            $id = $this->string($row['id'] ?? null);
            if ($id !== '' && ($row['assigned_permission'] ?? null) === $id && is_string($owner) && isset($ownerSet[$owner]) && !isset($permissions[$id])) {
                $permissions[$id] = $this->mapPermission($row);
            }
        }

        return array_values($permissions);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapPermission(array $row): Permission
    {
        return new Permission(
            id: $this->string($row['id'] ?? ''),
            name: $this->string($row['name'] ?? ''),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }
}
