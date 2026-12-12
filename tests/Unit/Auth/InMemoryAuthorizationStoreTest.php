<?php

declare(strict_types=1);

use Infocyph\Foundation\Auth\Authorization\Permission\Permission;
use Infocyph\Foundation\Auth\Authorization\Role\Role;
use Infocyph\Foundation\Auth\Support\InMemoryPermissionStore;
use Infocyph\Foundation\Auth\Support\InMemoryRoleStore;

it('preserves permission assignment order, string identities and role deduplication', function (): void {
    $store = new InMemoryPermissionStore();
    $first = new Permission('1', 'first');
    $second = new Permission('01', 'second');
    $store->save($first);
    $store->save($second);
    $store->assignPermissionToAccount('account', '1');
    $store->assignPermissionToAccount('account', '01');
    $store->assignPermissionToAccount('account', '1');
    $store->assignPermissionToRole('role-a', '1');
    $store->assignPermissionToRole('role-b', '01');
    $store->assignPermissionToRole('role-b', '1');
    $store->assignPermissionToRole('01', '01');
    $store->assignPermissionToRole('1', '1');

    expect($store->permissionsForAccount('account'))->toBe([$first, $second])
        ->and($store->permissionsForRoles(['role-a', 'role-b', 'role-a']))->toBe([$first, $second])
        ->and($store->permissionsForRoles(['01', '1', '01']))->toBe([$second, $first])
        ->and($store->permissionsForRoles(array_fill(0, 2200, 'role-a')))->toBe([$first])
        ->and($store->permissionsForAccount('other'))->toBe([]);

    $store->revokePermissionFromAccount('missing', '1');
    $store->revokePermissionFromAccount('account', '1');
    $store->assignPermissionToAccount('account', '1');
    $store->revokePermissionFromRole('role-a', '1');

    expect($store->permissionsForAccount('account'))->toBe([$second, $first])
        ->and($store->permissionsForRoles(['role-a']))->toBe([])
        ->and($store->permissionsForRoles(['role-b']))->toBe([$second, $first]);
});

it('preserves role assignment order and idempotent revocation', function (): void {
    $store = new InMemoryRoleStore();
    $first = new Role('1', 'first');
    $second = new Role('01', 'second');
    $store->save($first);
    $store->save($second);
    $store->assignRole('account', '1');
    $store->assignRole('account', '01');
    $store->assignRole('account', '1');

    expect($store->rolesForAccount('account'))->toBe([$first, $second])
        ->and($store->rolesForAccount('other'))->toBe([]);

    $store->revokeRole('missing', '1');
    $store->revokeRole('account', '1');
    $store->assignRole('account', '1');

    expect($store->rolesForAccount('account'))->toBe([$second, $first]);

    $store->revokeRole('account', '01');
    $store->revokeRole('account', '1');
    $store->revokeRole('account', '1');

    expect($store->rolesForAccount('account'))->toBe([]);
});
