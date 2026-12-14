<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authorization\Gate;

use Infocyph\Foundation\Auth\Authorization\Decision\AuthorizationDecision;
use Infocyph\Foundation\Auth\Authorization\Grant\GrantResolver;
use Infocyph\Foundation\Auth\Authorization\Permission\Permission;
use Infocyph\Foundation\Auth\Authorization\Permission\PermissionStoreInterface;
use Infocyph\Foundation\Auth\Authorization\Role\Role;
use Infocyph\Foundation\Auth\Authorization\Role\RoleStoreInterface;
use Infocyph\Foundation\Auth\Exception\AuthorizationException;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;

final readonly class PermissionAuthorizer implements AuthorizerInterface
{
    public function __construct(
        private PermissionStoreInterface $permissions,
        private RoleStoreInterface $roles,
        private GrantResolver $grants,
        private bool $allowGuests = false,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Auth\Exception\AuthorizationException
     */
    #[\Override]
    public function authorize(
        PrincipalInterface $principal,
        string $ability,
        mixed $resource = null,
        array $context = [],
    ): void {
        $decision = $this->can($principal, $ability, $resource, $context);

        if (!$decision->allowed) {
            throw new AuthorizationException($decision->reason ?? 'Authorization failed.', $decision->code);
        }
    }

    #[\Override]
    public function can(
        PrincipalInterface $principal,
        string $ability,
        mixed $resource = null,
        array $context = [],
    ): AuthorizationDecision {
        if (!Ability::isConcrete($ability)) {
            return AuthorizationDecision::deny('invalid_ability', 'A concrete authorization ability is required.', $context);
        }

        $accountId = $principal->accountId();
        if ($accountId === null) {
            return $this->allowGuests
                ? AuthorizationDecision::allow('guest_allowed')
                : AuthorizationDecision::deny('guest_forbidden', 'Guest principals cannot access this ability.', $context);
        }

        $requestedAbility = Ability::from($ability, $resource, $context);

        foreach ($this->directAndRolePermissions($accountId) as $permission) {
            if ($requestedAbility->accepts($permission->name)) {
                return AuthorizationDecision::allow('permission_granted', context: ['permission' => $permission->name] + $context);
            }
        }

        $grantMatches = $this->grants->forPrincipal($principal->id(), $requestedAbility);

        if ($grantMatches !== []) {
            return AuthorizationDecision::allow('grant_granted', context: ['grant_count' => count($grantMatches)] + $context);
        }

        return AuthorizationDecision::deny('permission_denied', 'No matching permission or grant was found.', $context);
    }

    /**
     * @return iterable<Permission>
     */
    private function directAndRolePermissions(string $accountId): iterable
    {
        yield from $this->permissions->permissionsForAccount($accountId);
        $roleIds = array_map(static fn(Role $role): string => $role->id, $this->roles->rolesForAccount($accountId));
        if ($roleIds !== []) {
            yield from $this->permissions->permissionsForRoles($roleIds);
        }
    }
}
