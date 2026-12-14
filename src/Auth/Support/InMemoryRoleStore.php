<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authorization\Role\Role;
use Infocyph\Foundation\Auth\Authorization\Role\RoleAssignmentStoreInterface;
use Infocyph\Foundation\Auth\Authorization\Role\RoleStoreInterface;

final class InMemoryRoleStore implements RoleAssignmentStoreInterface, RoleStoreInterface
{
    /**
     * @var array<string, array<array-key, string>>
     */
    private array $accountRoles = [];

    /**
     * @var array<string, Role>
     */
    private array $roles = [];

    #[\Override]
    public function assignRole(string $accountId, string $roleId): void
    {
        $this->accountRoles[$accountId][$roleId] = $roleId;
    }

    #[\Override]
    public function revokeRole(string $accountId, string $roleId): void
    {
        unset($this->accountRoles[$accountId][$roleId]);
        if (($this->accountRoles[$accountId] ?? []) === []) {
            unset($this->accountRoles[$accountId]);
        }
    }

    #[\Override]
    public function rolesForAccount(string $accountId): array
    {
        $roles = [];

        foreach ($this->accountRoles[$accountId] ?? [] as $roleId) {
            if (isset($this->roles[$roleId])) {
                $roles[] = $this->roles[$roleId];
            }
        }

        return $roles;
    }

    #[\Override]
    public function save(Role $role): void
    {
        $this->roles[$role->id] = $role;
    }
}
