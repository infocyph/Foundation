<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authorization\Permission\Permission;
use Infocyph\Foundation\Auth\Authorization\Permission\PermissionAssignmentStoreInterface;
use Infocyph\Foundation\Auth\Authorization\Permission\PermissionStoreInterface;

final class InMemoryPermissionStore implements PermissionAssignmentStoreInterface, PermissionStoreInterface
{
    /**
     * @var array<string, array<array-key, string>>
     */
    private array $accountPermissions = [];

    /**
     * @var array<string, Permission>
     */
    private array $permissions = [];

    /**
     * @var array<string, array<array-key, string>>
     */
    private array $rolePermissions = [];

    #[\Override]
    public function assignPermissionToAccount(string $accountId, string $permissionId): void
    {
        $this->assign($this->accountPermissions, $accountId, $permissionId);
    }

    #[\Override]
    public function assignPermissionToRole(string $roleId, string $permissionId): void
    {
        $this->assign($this->rolePermissions, $roleId, $permissionId);
    }

    #[\Override]
    public function permissionsForAccount(string $accountId): array
    {
        return $this->resolve($this->accountPermissions[$accountId] ?? []);
    }

    #[\Override]
    public function permissionsForRoles(array $roleIds): array
    {
        $ids = [];

        foreach (array_unique($roleIds, SORT_STRING) as $roleId) {
            foreach ($this->rolePermissions[$roleId] ?? [] as $permissionId) {
                $ids[$permissionId] = $permissionId;
            }
        }

        return $this->resolve($ids);
    }

    #[\Override]
    public function revokePermissionFromAccount(string $accountId, string $permissionId): void
    {
        $this->revoke($this->accountPermissions, $accountId, $permissionId);
    }

    #[\Override]
    public function revokePermissionFromRole(string $roleId, string $permissionId): void
    {
        $this->revoke($this->rolePermissions, $roleId, $permissionId);
    }

    #[\Override]
    public function save(Permission $permission): void
    {
        $this->permissions[$permission->id] = $permission;
    }

    /**
     * @param array<string, array<array-key, string>> $bucket
     */
    private function assign(array &$bucket, string $key, string $permissionId): void
    {
        $bucket[$key][$permissionId] = $permissionId;
    }

    /**
     * @param array<array-key, string> $ids
     * @return list<Permission>
     */
    private function resolve(array $ids): array
    {
        $permissions = [];

        foreach ($ids as $id) {
            if (isset($this->permissions[$id])) {
                $permissions[$id] = $this->permissions[$id];
            }
        }

        return array_values($permissions);
    }

    /**
     * @param array<string, array<array-key, string>> $bucket
     */
    private function revoke(array &$bucket, string $key, string $permissionId): void
    {
        unset($bucket[$key][$permissionId]);
        if (($bucket[$key] ?? []) === []) {
            unset($bucket[$key]);
        }
    }
}
