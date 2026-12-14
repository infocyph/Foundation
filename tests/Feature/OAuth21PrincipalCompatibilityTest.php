<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authorization\Decision\AuthorizationDecision;
use Infocyph\Foundation\Auth\Authorization\Gate\AuthorizerInterface;
use Infocyph\Foundation\Auth\Authorization\Role\Role;
use Infocyph\Foundation\Auth\Authorization\Role\RoleAssignmentStoreInterface;
use Infocyph\Foundation\Auth\Authorization\Role\RoleManager;
use Infocyph\Foundation\Auth\Authorization\Role\RoleStoreInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalType;
use Infocyph\Foundation\Http\Middleware\AuthMiddleware;
use Infocyph\Foundation\Http\Middleware\MfaRequiredMiddleware;
use Infocyph\Foundation\Http\Middleware\PermissionMiddleware;
use Infocyph\Foundation\Http\Middleware\PolicyMiddleware;
use Infocyph\Foundation\Http\Middleware\RecentAuthMiddleware;
use Infocyph\Foundation\Http\Middleware\RoleMiddleware;
use Infocyph\Foundation\Http\Middleware\VerifiedMiddleware;
use Infocyph\Foundation\Http\Response\AuthExceptionMapper;
use Infocyph\Foundation\Http\Response\AuthResponseFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

it('uses ordinary account semantics for OAuth bearer principals across existing middleware', function (): void {
    $context = new CurrentPrincipalContext(RuntimeStateContainer::principal());
    $principal = new Principal(
        id: 'account-1',
        type: PrincipalType::ACCOUNT,
        accountId: 'account-1',
        metadata: [
            'auth_via' => 'oauth_bearer',
            'oauth_client_id' => 'oc_client',
            'oauth_scopes' => ['profile.read'],
            'oauth_audiences' => ['https://api.example.test'],
        ],
    );
    $context->set($principal);
    $responses = new AuthResponseFactory();
    $exceptions = new AuthExceptionMapper($responses);
    $accounts = new class implements AccountProviderInterface {
        #[\Override]
        public function findById(string $id): AccountInterface
        {
            return oauth21CompatibilityAccount($id);
        }

        #[\Override]
        public function findByIdentifier(string $identifier): ?AccountInterface
        {
            unset($identifier);

            return null;
        }
    };
    $authorizer = new class implements AuthorizerInterface {
        public ?PrincipalInterface $seen = null;

        #[\Override]
        public function authorize(PrincipalInterface $principal, string $ability, mixed $resource = null, array $context = []): void
        {
            unset($ability, $resource, $context);
            $this->seen = $principal;
        }

        #[\Override]
        public function can(PrincipalInterface $principal, string $ability, mixed $resource = null, array $context = []): AuthorizationDecision
        {
            unset($ability, $resource, $context);
            $this->seen = $principal;

            return AuthorizationDecision::allow();
        }
    };
    $roles = new RoleManager(
        new class implements RoleStoreInterface {
            #[\Override]
            public function rolesForAccount(string $accountId): array
            {
                unset($accountId);

                return [new Role('role-1', 'admin')];
            }
        },
        new class implements RoleAssignmentStoreInterface {
            #[\Override]
            public function assignRole(string $accountId, string $roleId): void
            {
                unset($accountId, $roleId);
            }

            #[\Override]
            public function revokeRole(string $accountId, string $roleId): void
            {
                unset($accountId, $roleId);
            }

            #[\Override]
            public function save(Role $role): void
            {
                unset($role);
            }
        },
        oauth21CompatibilityIds(),
    );
    $next = static function (Request $request): Response {
        unset($request);

        return Response::plaintext('ok', 200);
    };
    $request = Request::fake();

    expect((new AuthMiddleware($context, $responses))($request, $next)->getStatusCode())->toBe(200)
        ->and((new VerifiedMiddleware($context, $accounts, $responses))($request, $next)->getStatusCode())->toBe(200)
        ->and((new RoleMiddleware($context, $roles, $responses, ['admin']))($request, $next)->getStatusCode())->toBe(200)
        ->and((new PermissionMiddleware($context, $authorizer, $exceptions, $responses, ['profile.read']))($request, $next)->getStatusCode())->toBe(200)
        ->and($authorizer->seen)->toBe($principal)
        ->and((new PolicyMiddleware($context, $authorizer, $exceptions, $responses, 'profile.read'))($request, $next)->getStatusCode())->toBe(200)
        ->and($authorizer->seen)->toBe($principal);
});

it('rejects verification evidence from a different account identity', function (): void {
    $context = new CurrentPrincipalContext(RuntimeStateContainer::principal());
    $context->set(new Principal('account-1', accountId: 'account-1'));
    $accounts = new class implements AccountProviderInterface {
        #[\Override]
        public function findById(string $id): AccountInterface
        {
            return oauth21CompatibilityAccount(strtoupper($id));
        }

        #[\Override]
        public function findByIdentifier(string $identifier): ?AccountInterface
        {
            unset($identifier);

            return null;
        }
    };

    $middleware = new VerifiedMiddleware($context, $accounts, new AuthResponseFactory());
    $next = static function (Request $request): Response {
        unset($request);

        return Response::plaintext('ok', 200);
    };

    expect($middleware(Request::fake(), $next)->getStatusCode())->toBe(403);
});

it('does not give OAuth account principals alternate MFA or recent-auth semantics', function (): void {
    $context = new CurrentPrincipalContext(RuntimeStateContainer::principal());
    $context->set(new Principal(
        id: 'account-1',
        type: PrincipalType::ACCOUNT,
        accountId: 'account-1',
        metadata: ['auth_via' => 'oauth_bearer', 'oauth_client_id' => 'oc_client'],
    ));
    $responses = new AuthResponseFactory();
    $next = static function (Request $request): Response {
        unset($request);

        return Response::plaintext('ok', 200);
    };
    $request = Request::fake();

    expect((new MfaRequiredMiddleware($context, $responses))($request, $next)->getStatusCode())->toBe(403)
        ->and((new RecentAuthMiddleware($context, $responses))($request, $next)->getStatusCode())->toBe(403);

    $satisfied = $request
        ->withAttribute('auth.mfa_satisfied', true)
        ->withAttribute('auth.recent_auth', true);

    expect((new MfaRequiredMiddleware($context, $responses))($satisfied, $next)->getStatusCode())->toBe(200)
        ->and((new RecentAuthMiddleware($context, $responses))($satisfied, $next)->getStatusCode())->toBe(200);
});

it('keeps account-only middleware account-only for OAuth service principals', function (): void {
    $context = new CurrentPrincipalContext(RuntimeStateContainer::principal());
    $context->set(new Principal(
        id: 'oc_service',
        type: PrincipalType::SERVICE,
        accountId: null,
        metadata: ['auth_via' => 'oauth_bearer', 'oauth_client_id' => 'oc_service'],
    ));
    $responses = new AuthResponseFactory();
    $accounts = new class implements AccountProviderInterface {
        #[\Override]
        public function findById(string $id): AccountInterface
        {
            return oauth21CompatibilityAccount($id);
        }

        #[\Override]
        public function findByIdentifier(string $identifier): ?AccountInterface
        {
            unset($identifier);

            return null;
        }
    };
    $roles = new RoleManager(
        new class implements RoleStoreInterface {
            #[\Override]
            public function rolesForAccount(string $accountId): array
            {
                unset($accountId);

                return [];
            }
        },
        new class implements RoleAssignmentStoreInterface {
            #[\Override]
            public function assignRole(string $accountId, string $roleId): void
            {
                unset($accountId, $roleId);
            }

            #[\Override]
            public function revokeRole(string $accountId, string $roleId): void
            {
                unset($accountId, $roleId);
            }

            #[\Override]
            public function save(Role $role): void
            {
                unset($role);
            }
        },
        oauth21CompatibilityIds(),
    );
    $next = static function (Request $request): Response {
        unset($request);

        return Response::plaintext('ok', 200);
    };
    $request = Request::fake();

    expect((new AuthMiddleware($context, $responses))($request, $next)->getStatusCode())->toBe(200)
        ->and((new VerifiedMiddleware($context, $accounts, $responses))($request, $next)->getStatusCode())->toBe(401)
        ->and((new RoleMiddleware($context, $roles, $responses, ['admin']))($request, $next)->getStatusCode())->toBe(401);
});

function oauth21CompatibilityAccount(string $id): AccountInterface
{
    return new readonly class ($id) implements AccountInterface {
        public function __construct(private string $id) {}

        #[\Override]
        public function id(): string
        {
            return $this->id;
        }

        #[\Override]
        public function identifier(): string
        {
            return $this->id . '@example.test';
        }

        #[\Override]
        public function metadata(): array
        {
            return ['verified_email' => $this->identifier(), 'verified_at' => 1];
        }

        #[\Override]
        public function passwordHash(): ?string
        {
            return null;
        }

        #[\Override]
        public function securityEpoch(): int
        {
            return 1;
        }

        #[\Override]
        public function status(): AccountStatus
        {
            return AccountStatus::ACTIVE;
        }
    };
}

function oauth21CompatibilityIds(): AuthIdGeneratorInterface
{
    return new class implements AuthIdGeneratorInterface {
        #[\Override]
        public function accountId(): string
        {
            return 'account-id';
        }

        #[\Override]
        public function auditEventId(): string
        {
            return 'audit-id';
        }

        #[\Override]
        public function challengeId(): string
        {
            return 'challenge-id';
        }

        #[\Override]
        public function correlationId(): string
        {
            return 'correlation-id';
        }

        #[\Override]
        public function credentialId(): string
        {
            return 'credential-id';
        }

        #[\Override]
        public function deviceId(): string
        {
            return 'device-id';
        }

        #[\Override]
        public function grantId(): string
        {
            return 'grant-id';
        }

        #[\Override]
        public function permissionId(): string
        {
            return 'permission-id';
        }

        #[\Override]
        public function roleId(): string
        {
            return 'role-id';
        }

        #[\Override]
        public function sessionId(): string
        {
            return 'session-id';
        }
    };
}
