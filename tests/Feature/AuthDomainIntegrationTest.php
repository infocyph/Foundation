<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\AccessTokenClaims;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord;
use Infocyph\Foundation\Auth\Authorization\Decision\AuthorizationDecision;
use Infocyph\Foundation\Auth\Authorization\Gate\Ability;
use Infocyph\Foundation\Auth\Authorization\Gate\PermissionAuthorizer;
use Infocyph\Foundation\Auth\Authorization\Grant\GrantResolver;
use Infocyph\Foundation\Auth\Authorization\Permission\Permission;
use Infocyph\Foundation\Auth\Authorization\Role\Role;
use Infocyph\Foundation\Auth\Authorization\Role\RoleStoreInterface;
use Infocyph\Foundation\Auth\AuthServices;
use Infocyph\Foundation\Auth\Contract\Notification\AuthNotifierInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Device\DeviceRecord;
use Infocyph\Foundation\Auth\Http\AuthActions;
use Infocyph\Foundation\Auth\Mfa\MfaChallenge;
use Infocyph\Foundation\Auth\Mfa\MfaFactor;
use Infocyph\Foundation\Auth\Mfa\MfaFactorType;
use Infocyph\Foundation\Auth\Passkey\PasskeyAuthenticationResult;
use Infocyph\Foundation\Auth\Passkey\PasskeyChallenge;
use Infocyph\Foundation\Auth\Passkey\PasskeyRegistrationResult;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Support\CollectingAuthNotifier;
use Infocyph\Foundation\Auth\Support\InMemoryAuditEventStore;
use Infocyph\Foundation\Auth\Support\InMemoryGrantStore;
use Infocyph\Foundation\Auth\Support\InMemoryPermissionStore;
use Infocyph\Foundation\Foundation;
use LogicException;

/**
 * @throws \Exception
 * @throws \LogicException
 * @throws \Psr\Cache\InvalidArgumentException
 * @throws \Throwable
 */
function foundationAuthApplication(): Application
{
    return Foundation::web([
        'app' => [
            'base_path' => sys_get_temp_dir(),
        ],
        'router' => [
            'files' => [],
        ],
    ]);
}

it('composes the complete credential and token lifecycle without eager sibling services', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $actions = $app->make(AuthActions::class);
        $hasher = $services->passwordHasher();
        $created = $services->accounts()->create(
            'person@example.test',
            $hasher->hash('initial-secret'),
            ['tenant' => 'alpha'],
            AccountStatus::PENDING_VERIFICATION,
        );
        $account = $created->account;

        \PHPUnit\Framework\Assert::assertInstanceOf(Account::class, $account);

        expect($actions->login([
            'identifier' => 'person@example.test',
            'password' => 'wrong-secret',
        ])->failed())->toBeTrue();

        $verification = $services->emailVerification()->issue(
            $account->id(),
            $account->identifier(),
        );
        \PHPUnit\Framework\Assert::assertNotNull($verification->token);
        expect($services->emailVerification()->verify($verification->token)->verified())->toBeTrue();

        $login = $actions->login([
            'identifier' => 'person@example.test',
            'password' => 'initial-secret',
            'context' => ['device_id' => 'device-1'],
        ]);
        $session = $login->session;

        expect($login->authenticated())->toBeTrue()
            ->and($session)->not->toBeNull();
        \PHPUnit\Framework\Assert::assertInstanceOf(AuthSession::class, $session);

        $sessionStore = $app->make(SessionStoreInterface::class);
        $rotated = $services->sessions()->rotate($session->id);

        expect($sessionStore->find($session->id))->toBeNull()
            ->and($sessionStore->find($rotated->id))->not->toBeNull()
            ->and($services->passwordChanges()->changeWithPlainPassword(
                $account->id(),
                'initial-secret',
                'changed-secret',
                $hasher,
                $services->passwordPolicy(),
            )->successful())->toBeTrue()
            ->and($actions->login([
                'identifier' => 'person@example.test',
                'password' => 'changed-secret',
            ])->authenticated())->toBeTrue();

        $services->principals()->set($login->principal);
        expect($actions->logout($rotated->id)->loggedOut)->toBeTrue()
            ->and($services->principals()->get())->toBeNull()
            ->and($sessionStore->find($rotated->id))->toBeNull();

        $reset = $services->passwordResets()->issue($account->id());
        $otherReset = $services->passwordResets()->issue($account->id(), ['security_epoch' => 999]);
        \PHPUnit\Framework\Assert::assertNotNull($reset->token);
        \PHPUnit\Framework\Assert::assertNotNull($otherReset->token);
        expect($services->passwordResets()->completeWithPlainPassword(
            $reset->token,
            'reset-secret',
            $hasher,
            $services->passwordPolicy(),
        )->completed())->toBeTrue()
            ->and($services->passwordResets()->complete(
                $reset->token,
                $hasher->hash('replayed-secret'),
            )->failed())->toBeTrue()
            ->and($services->passwordResets()->complete($otherReset->token, $hasher->hash('stale-reset'))->code)->toBe('reset_request_stale');

        $passwordless = $services->passwordless()->issue($account->identifier());
        \PHPUnit\Framework\Assert::assertNotNull($passwordless->token);
        expect($services->passwordless()->verify($passwordless->token)->successful())->toBeTrue();

        $freshAccount = $services->accountProvider()->findById($account->id());
        \PHPUnit\Framework\Assert::assertNotNull($freshAccount);
        $remember = $services->rememberMe()->issue($freshAccount, 'device-1');
        \PHPUnit\Framework\Assert::assertNotNull($remember->token);
        expect($services->rememberMe()->verify($remember->token->value)->verified())->toBeTrue();

        $now = time();
        $access = $services->tokens()->issueAccessToken(new AccessTokenClaims(
            subjectId: $account->id(),
            actorId: null,
            issuedAt: $now,
            expiresAt: $now + 300,
            securityEpoch: $freshAccount->securityEpoch(),
            scopes: ['profile.read'],
        ));
        $refresh = $services->tokens()->issueRefreshToken($freshAccount, 'web', 'device-1');

        \PHPUnit\Framework\Assert::assertNotNull($access->token);
        expect($services->tokens()->verifyAccessToken($access->token)->successful())->toBeTrue()
            ->and($refresh->token)->not->toBeNull()
            ->and($refresh->refreshToken)->not->toBeNull()
            ->and($services->tokens()->verifyRefreshToken($refresh->token ?? '')->successful())->toBeTrue();

        $refreshRecord = $refresh->refreshToken;
        if (!$refreshRecord instanceof RefreshTokenRecord) {
            throw new LogicException('Expected a refresh token record.');
        }
        $rotation = $services->tokens()->rotateRefreshToken($refreshRecord);

        expect($rotation->successful())->toBeTrue()
            ->and($services->tokens()->verifyRefreshToken($refresh->token ?? '')->failed())->toBeTrue()
            ->and($services->tokens()->verifyRefreshToken($rotation->token ?? '')->successful())->toBeTrue()
            ->and($services->tokens()->revokeRefreshFamily($refreshRecord->familyId)->successful())->toBeTrue()
            ->and($services->tokens()->rotateRefreshToken($rotation->record ?? $refreshRecord)->failed())->toBeTrue()
            ->and($services->tokens()->verifyRefreshToken($rotation->token ?? '')->failed())->toBeTrue();

        $notifier = $app->make(AuthNotifierInterface::class);
        if (!$notifier instanceof CollectingAuthNotifier) {
            throw new LogicException('Expected the collecting authentication notifier.');
        }
        expect($notifier->notifications())->not->toBeEmpty();
    });
});

it('preserves fixed-window failure budgets across successful login and supports explicit unlock', function (): void {
    $app = foundationAuthApplication();
    $services = $app->make(AuthServices::class);
    $account = $services->accounts()->create(
        'locked@example.test',
        $services->passwordHasher()->hash('correct-secret'),
    )->account;
    if (!$account instanceof Account) {
        throw new LogicException('Expected an account.');
    }

    for ($attempt = 0; $attempt < 4; ++$attempt) {
        $services->authenticator()->login(new \Infocyph\Foundation\Auth\Authentication\Login\LoginRequest(
            $account->identifier(),
            'wrong-secret',
        ));
    }

    expect($services->lockouts()->isLocked($account->id()))->toBeFalse()
        ->and($services->lockouts()->recordMfaFailure($account->id())->attempts)->toBe(1)
        ->and($services->authenticator()->login(new \Infocyph\Foundation\Auth\Authentication\Login\LoginRequest(
            $account->identifier(),
            'correct-secret',
        ))->authenticated())->toBeTrue()
        ->and($services->lockouts()->recordMfaFailure($account->id())->attempts)->toBe(2);
    $services->authenticator()->login(new \Infocyph\Foundation\Auth\Authentication\Login\LoginRequest(
        $account->identifier(),
        'wrong-secret',
    ));

    expect($services->lockouts()->isLocked($account->id()))->toBeTrue()
        ->and($services->authenticator()->login(new \Infocyph\Foundation\Auth\Authentication\Login\LoginRequest(
            $account->identifier(),
            'correct-secret',
        ))->authenticated())->toBeFalse()
        ->and($services->lockouts()->unlock($account->id())->successful())->toBeTrue()
        ->and($services->authenticator()->login(new \Infocyph\Foundation\Auth\Authentication\Login\LoginRequest(
            $account->identifier(),
            'correct-secret',
        ))->authenticated())->toBeTrue()
        ->and($services->lockouts()->recordLoginFailure($account->id())->attempts)->toBe(1)
        ->and($services->lockouts()->recordMfaFailure($account->id())->attempts)->toBe(1);
});

it('composes permissions roles grants gates and denial auditing', function (): void {
    $app = foundationAuthApplication();
    $services = $app->make(AuthServices::class);
    $created = $services->accounts()->create('authorizer@example.test');
    $account = $created->account;

    \PHPUnit\Framework\Assert::assertNotNull($account);
    if (!$account instanceof Account) {
        throw new LogicException('Expected an account.');
    }

    $principal = new Principal($account->id(), accountId: $account->id());
    $read = $services->permissions()->create('invoice.read');
    $write = $services->permissions()->create('invoice.write');
    $role = $services->roles()->create('billing');

    $services->permissions()->assignToAccount($account->id(), $read->id);
    $services->permissions()->assignToRole($role->id, $write->id);
    $services->roles()->assign($account->id(), $role->id);

    expect($services->authorizer()->can($principal, 'invoice.read')->allowed)->toBeTrue()
        ->and($services->authorizer()->can($principal, 'invoice.write')->allowed)->toBeTrue()
        ->and($services->authorizer()->can($principal, 'invoice.delete')->allowed)->toBeFalse();

    $services->delegation()->grant($principal->id(), 'invoice.delete');
    expect($services->authorizer()->can($principal, 'invoice.delete')->allowed)->toBeTrue();

    $services->gate()->define(
        'invoice.approve',
        static fn(): AuthorizationDecision => AuthorizationDecision::allow('explicit_gate'),
    );
    expect($services->authorizer()->can($principal, 'invoice.approve')->code)->toBe('explicit_gate');

    $audit = $app->make(AuditEventStoreInterface::class);
    if (!$audit instanceof InMemoryAuditEventStore) {
        throw new LogicException('Expected the in-memory audit event store.');
    }
    expect($audit->events())->not->toBeEmpty();
});

it('refuses forged audit identity in denied authorization delegation and unsuccessful login', function (): void {
    $app = foundationAuthApplication();
    $services = $app->make(AuthServices::class);
    $account = $services->accounts()->create('provenance@example.test')->account;
    \PHPUnit\Framework\Assert::assertNotNull($account);
    if (!$account instanceof Account) {
        throw new LogicException('Expected a stored account.');
    }

    $principal = new Principal($account->id(), accountId: $account->id(), metadata: [
        'session_id' => 'principal-supplied-session',
        'device_id' => 'principal-supplied-device',
    ]);
    $context = ['session_id' => 'injected-session', 'device_id' => 'injected-device'];

    expect($services->authorizer()->can($principal, 'invoice.not-allowed', context: $context)->allowed)->toBeFalse();
    $grant = $services->delegation()->grant($principal->id(), 'invoice.read', metadata: $context);
    \PHPUnit\Framework\Assert::assertNotNull($grant->grant);
    $services->delegation()->revoke($grant->grant->id, $principal->id(), $context);
    expect($app->make(AuthActions::class)->login([
        'identifier' => 'missing-provenance@example.test',
        'password' => 'invalid',
        'context' => $context,
    ])->failed())->toBeTrue();

    $audit = $app->make(AuditEventStoreInterface::class);
    \PHPUnit\Framework\Assert::assertInstanceOf(InMemoryAuditEventStore::class, $audit);

    $types = [
        AuthEventType::AUTHORIZATION_DENIED,
        AuthEventType::DELEGATED_ACCESS_GRANTED,
        AuthEventType::DELEGATED_ACCESS_REVOKED,
        AuthEventType::LOGIN_FAILURE,
    ];
    $events = array_values(array_filter(
        $audit->events(),
        static fn($event): bool => in_array($event->type, $types, true),
    ));
    expect($events)->toHaveCount(4);
    foreach ($events as $event) {
        expect($event->sessionId)->toBeNull()
            ->and($event->deviceId)->toBeNull()
            ->and($event->metadata['session_id'])->toBe('injected-session')
            ->and($event->metadata['device_id'])->toBe('injected-device');
    }
});

it('composes MFA passkeys devices impersonation and step-up state', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $created = $services->accounts()->create('secure@example.test');
        $target = $created->account;

        \PHPUnit\Framework\Assert::assertNotNull($target);
        if (!$target instanceof Account) {
            throw new LogicException('Expected an account.');
        }

        $device = $services->devices()->register($target->id(), 'Laptop', 'fingerprint')->device;
        \PHPUnit\Framework\Assert::assertNotNull($device);

        expect($services->devices()->trust($device->id)->successful())->toBeTrue()
            ->and($services->devices()->touch($device->id)->successful())->toBeTrue()
            ->and($services->devices()->listForAccount($target->id()))->toHaveCount(1);

        $enrollment = $services->mfa()->enrollFactor(
            $target->id(),
            MfaFactorType::TOTP,
            'Primary',
            enabled: true,
        );
        $mfaSession = $services->sessions()->create($target);
        $otherSession = $services->sessions()->create($target);
        $challenge = $services->mfa()->issueChallenge($target->id(), factorId: $enrollment->factor?->id, session: $mfaSession);

        expect($enrollment->successful())->toBeTrue()
            ->and($challenge->challenge)->not->toBeNull();
        if (!$enrollment->factor instanceof MfaFactor || !$challenge->challenge instanceof MfaChallenge) {
            throw new LogicException('Expected MFA enrollment and challenge state.');
        }

        expect($services->mfa()->verifyChallenge($challenge->challenge->id, '000000', session: $otherSession)->successful())->toBeFalse()
            ->and($services->mfa()->verifyChallenge($challenge->challenge->id, '000000')->successful())->toBeFalse()
            ->and($services->mfa()->isSatisfied($otherSession))->toBeFalse();
        $verified = $services->mfa()->verifyChallenge($challenge->challenge->id, '000000', ['session_id' => $otherSession->id], $mfaSession);
        expect($verified->successful())->toBeTrue()
            ->and($verified->accountId)->toBe($target->id())
            ->and($verified->securityEpoch)->toBe($target->securityEpoch())
            ->and($services->mfa()->isSatisfied($mfaSession))->toBeTrue()
            ->and($services->mfa()->isSatisfied($otherSession))->toBeFalse()
            ->and($services->mfa()->verifyRecoveryCode(
                $target->id(),
                $enrollment->recoveryCodes[0] ?? '',
            )->successful())->toBeTrue()
            ->and($services->mfa()->verifyRecoveryCode(
                $target->id(),
                $enrollment->recoveryCodes[0] ?? '',
            )->successful())->toBeFalse();

        $registration = $services->passkeys()->startRegistration($target);
        if (!$registration->challenge instanceof PasskeyChallenge) {
            throw new LogicException('Expected a passkey registration challenge.');
        }
        $registered = $services->passkeys()->finishRegistration(new PasskeyRegistrationResult(
            challengeId: $registration->challenge->id,
            accountId: $target->id(),
            credentialId: 'credential-1',
            publicKey: 'public-key',
            transports: ['internal'],
        ), $target);
        $authentication = $services->passkeys()->startAuthentication($target->id());
        if (!$authentication->challenge instanceof PasskeyChallenge) {
            throw new LogicException('Expected a passkey authentication challenge.');
        }

        expect($registered->successful())->toBeTrue()
            ->and($services->passkeys()->finishAuthentication(new PasskeyAuthenticationResult(
                challengeId: $authentication->challenge->id,
                credentialId: 'credential-1',
                clientData: 'client-data',
                authenticatorData: 'authenticator-data',
                signature: 'signature',
            ))->successful())->toBeTrue();

        $operator = $services->accounts()->create('operator@example.test')->account;
        if (!$operator instanceof Account) {
            throw new LogicException('Expected operator account.');
        }
        $actor = $services->sessions()->create($operator);
        $impersonation = $services->impersonation()->startImpersonation($actor, $target);
        expect($impersonation->successful())->toBeTrue();
        if ($impersonation->principal === null || $impersonation->session === null) {
            throw new LogicException('Expected an impersonation session.');
        }

        $stopped = $services->impersonation()->stopImpersonation($impersonation->session, ['security_epoch' => 999, 'auth_time' => 999]);
        expect($impersonation->principal->accountId())->toBe($target->id())
            ->and($services->impersonation()->resumeImpersonation($impersonation->session)->successful())->toBeTrue()
            ->and($stopped->principal?->id())->toBe($operator->id())
            ->and($stopped->principal?->metadata()['security_epoch'] ?? null)->toBe($operator->securityEpoch())
            ->and($stopped->principal?->metadata()['auth_time'] ?? null)->toBe($actor->recentAuthAt);
        $services->sessions()->revoke($actor->id);
        expect($services->impersonation()->resumeImpersonation($impersonation->session)->successful())->toBeFalse()
            ->and($services->impersonation()->stopImpersonation($impersonation->session)->successful())->toBeFalse()
            ->and($services->impersonation()->startImpersonation($actor, $target)->successful())->toBeFalse();

        $oldSession = new AuthSession(
            id: 'old-session',
            accountId: $target->id(),
            deviceId: $device->id,
            createdAt: time() - 3600,
            lastSeenAt: time() - 3600,
            expiresAt: time() + 3600,
            recentAuthAt: time() - 3600,
            securityEpoch: $target->securityEpoch(),
        );
        $app->make(\Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface::class)->create($oldSession);
        expect($services->stepUp()->requiresStepUp($oldSession, 'invoice.approve'))->toBeTrue();

        $services->stepUp()->markSatisfied(
            $oldSession,
            'invoice.approve',
        );
        expect($services->stepUp()->requiresStepUp($oldSession, 'invoice.approve'))->toBeFalse()
            ->and($services->devices()->revoke($device->id)->successful())->toBeTrue();

        $staleChallenge = $services->mfa()->issueChallenge($target->id(), session: $mfaSession)->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($staleChallenge);
        $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class)->updatePasswordHash($target->id(), 'reset');
        expect($services->mfa()->verifyChallenge($staleChallenge->id, '000000', session: $mfaSession)->successful())->toBeFalse()
            ->and($services->mfa()->isSatisfied($mfaSession))->toBeFalse();
        $freshAccount = $services->accountProvider()->findById($target->id());
        \PHPUnit\Framework\Assert::assertNotNull($freshAccount);
        $freshSession = $services->sessions()->create($freshAccount);
        expect($services->mfa()->isSatisfied($freshSession))->toBeFalse();
        $freshChallenge = $services->mfa()->issueChallenge($target->id(), session: $freshSession)->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($freshChallenge);
        expect($services->mfa()->verifyChallenge($freshChallenge->id, '000000', session: $freshSession)->securityEpoch)->toBe($freshAccount->securityEpoch())
            ->and($services->mfa()->isSatisfied($freshSession))->toBeTrue();
    });
});

it('enforces the shared MFA failure budget before accepting fresh challenge or recovery evidence', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('mfa-lockout@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $mfa = $services->mfa();
        $factor = $mfa->enrollFactor($account->id(), MfaFactorType::TOTP, 'Primary', enabled: true, recoveryCodeCount: 1);
        expect($factor->successful())->toBeTrue()
            ->and($factor->recoveryCodes)->toHaveCount(1);
        $session = $services->sessions()->create($account);
        $challenge = $mfa->issueChallenge($account->id(), context: ['code' => 'incorrect'], session: $session)->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($challenge);
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            expect($mfa->verifyChallenge($challenge->id, 'incorrect', session: $session)->successful())->toBeFalse();
        }
        expect($services->lockouts()->isLocked($account->id()))->toBeFalse()
            ->and($mfa->verifyRecoveryCode($account->id(), 'incorrect', session: $session)->code)->toBe('account_locked')
            ->and($services->lockouts()->isLocked($account->id()))->toBeTrue()
            ->and($mfa->issueChallenge($account->id(), session: $session)->successful())->toBeFalse()
            ->and($mfa->verifyChallenge($challenge->id, '000000', session: $session)->successful())->toBeFalse()
            ->and($mfa->verifyRecoveryCode($account->id(), $factor->recoveryCodes[0], session: $session)->successful())->toBeFalse()
            ->and($mfa->isSatisfied($session))->toBeFalse();
        $services->lockouts()->unlock($account->id());
        expect($mfa->verifyRecoveryCode($account->id(), $factor->recoveryCodes[0], session: $session)->successful())->toBeTrue()
            ->and($mfa->isSatisfied($session))->toBeTrue();
    });
});

it('keeps direct permissions and delegated resource grants isolated across principals and revocations', function (): void {
    $services = foundationAuthApplication()->make(AuthServices::class);
    $alpha = $services->accounts()->create('scoped-alpha@example.test', metadata: ['tenant' => 'alpha'])->account;
    $beta = $services->accounts()->create('scoped-beta@example.test', metadata: ['tenant' => 'beta'])->account;
    if (!$alpha instanceof Account || !$beta instanceof Account) {
        throw new LogicException('Expected both tenant account fixtures.');
    }

    $alphaPrincipal = new Principal($alpha->id(), accountId: $alpha->id(), metadata: ['tenant' => 'alpha']);
    $betaPrincipal = new Principal($beta->id(), accountId: $beta->id(), metadata: ['tenant' => 'beta']);
    $permission = $services->permissions()->create('invoice.view');
    $services->permissions()->assignToAccount($alpha->id(), $permission->id);
    $grant = $services->delegation()->grant(
        $alphaPrincipal->id(),
        'invoice.approve',
        resourceType: 'invoice',
        resourceId: 'alpha-invoice-1',
    );
    if ($grant->grant === null) {
        throw new LogicException('Expected a resource-scoped delegated grant.');
    }

    $owned = ['type' => 'invoice', 'id' => 'alpha-invoice-1'];
    $foreign = ['type' => 'invoice', 'id' => 'beta-invoice-1'];
    $wrongType = ['type' => 'document', 'id' => 'alpha-invoice-1'];
    $authorizer = $services->authorizer();

    expect($authorizer->can($alphaPrincipal, 'invoice.view')->allowed)->toBeTrue()
        ->and($authorizer->can($betaPrincipal, 'invoice.view')->allowed)->toBeFalse()
        ->and($authorizer->can($alphaPrincipal, 'invoice.approve', $owned)->allowed)->toBeTrue()
        ->and($authorizer->can($betaPrincipal, 'invoice.approve', $owned)->allowed)->toBeFalse()
        ->and($authorizer->can($alphaPrincipal, 'invoice.approve', $foreign)->allowed)->toBeFalse()
        ->and($authorizer->can($alphaPrincipal, 'invoice.approve', $wrongType)->allowed)->toBeFalse();

    $services->delegation()->revoke($grant->grant->id, $alphaPrincipal->id());
    expect($authorizer->can($alphaPrincipal, 'invoice.approve', $owned)->allowed)->toBeFalse();

    $services->delegation()->grant(
        $alphaPrincipal->id(),
        'invoice.approve',
        resourceType: 'invoice',
        resourceId: 'alpha-invoice-1',
        expiresAt: time() - 1,
    );
    expect($authorizer->can($alphaPrincipal, 'invoice.approve', $owned)->allowed)->toBeFalse()
        ->and($authorizer->can($alphaPrincipal, 'invoice.view')->allowed)->toBeTrue();
});

it('does not extend rejected sessions for suspended locked or disabled accounts', function (): void {
    $app = foundationAuthApplication();
    $services = $app->make(AuthServices::class);
    $account = $services->accounts()->create('session-status@example.test')->account;
    if (!$account instanceof Account) {
        throw new LogicException('Expected the session account.');
    }

    $sessions = $app->make(SessionStoreInterface::class);
    $issuedAt = time() - 120;
    $session = new AuthSession(
        id: 'suspended-account-session',
        accountId: $account->id(),
        deviceId: 'device-1',
        createdAt: $issuedAt,
        lastSeenAt: $issuedAt,
        expiresAt: time() + 3600,
        securityEpoch: $account->securityEpoch(),
    );
    $sessions->create($session);
    $resolver = new \Infocyph\Foundation\Http\Resolver\SessionPrincipalResolver(
        new \Infocyph\Foundation\Config\ConfigRepository([]),
        new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([
            SessionStoreInterface::class => $sessions,
            \Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface::class => $services->accountProvider(),
            \Infocyph\Foundation\Auth\Contract\Clock\ClockInterface::class => new \Infocyph\Foundation\Auth\Support\SystemClock(),
        ]),
    );
    $request = \Infocyph\Webrick\Request\Request::fake(
        headers: ['X-Session-Id' => $session->id],
    );

    $services->accounts()->suspend($account->id());
    expect($resolver->resolve($request))->toBeNull()
        ->and($sessions->find($session->id)?->lastSeenAt)->toBe($issuedAt);

    $services->accounts()->unlock($account->id());
    expect($resolver->resolve($request))->toBeNull()
        ->and($sessions->find($session->id)?->lastSeenAt)->toBe($issuedAt);

    $fresh = $services->accountProvider()->findById($account->id());
    \PHPUnit\Framework\Assert::assertNotNull($fresh);
    $current = $services->sessions()->create($fresh, 'device-1');
    $currentRequest = \Infocyph\Webrick\Request\Request::fake(headers: ['X-Session-Id' => $current->id]);
    expect($resolver->resolve($currentRequest)?->accountId())->toBe($account->id());

    $services->accounts()->lock($account->id());
    expect($resolver->resolve($currentRequest))->toBeNull()
        ->and($resolver->resolve($request))->toBeNull()
        ->and($sessions->find($session->id)?->lastSeenAt)->toBe($issuedAt);

    $services->accounts()->disable($account->id());
    expect($resolver->resolve($currentRequest))->toBeNull()
        ->and($sessions->find($session->id)?->lastSeenAt)->toBe($issuedAt);
});

it('queries role permissions only when current direct permissions cannot grant the ability', function (): void {
    $permissions = new InMemoryPermissionStore();
    $permissions->save(new Permission('direct', 'reports:read'));
    $permissions->save(new Permission('role', 'reports:approve'));
    $permissions->assignPermissionToAccount('alpha', 'direct');
    $permissions->assignPermissionToRole('reader', 'role');
    $roles = new class implements RoleStoreInterface {
        public int $reads = 0;

        #[\Override]
        public function rolesForAccount(string $accountId): array
        {
            ++$this->reads;

            return $accountId === 'alpha' ? [new Role('reader', 'reader')] : [];
        }
    };
    $authorizer = new PermissionAuthorizer(
        $permissions,
        $roles,
        new GrantResolver(new InMemoryGrantStore()),
    );
    $principal = new Principal('alpha', accountId: 'alpha');

    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeTrue()
        ->and($roles->reads)->toBe(0);

    expect($authorizer->can($principal, 'reports:approve')->allowed)->toBeTrue()
        ->and($roles->reads)->toBe(1);

    $permissions->revokePermissionFromAccount('alpha', 'direct');
    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeFalse()
        ->and($roles->reads)->toBe(2);

    $permissions->revokePermissionFromRole('reader', 'role');
    expect($authorizer->can($principal, 'reports:approve')->allowed)->toBeFalse()
        ->and($authorizer->can(new Principal('beta', accountId: 'beta'), 'reports:read')->allowed)->toBeFalse();
});

it('rechecks direct and role permissions after revocation with the same authorizer instance', function (): void {
    $services = foundationAuthApplication()->make(AuthServices::class);
    $account = $services->accounts()->create('permission-revoke@example.test')->account;
    if (!$account instanceof Account) {
        throw new LogicException('Expected an authorization account.');
    }

    $principal = new Principal($account->id(), accountId: $account->id());
    $permission = $services->permissions()->create('reports:read');
    $role = $services->roles()->create('reports-reader');
    $services->permissions()->assignToRole($role->id, $permission->id);
    $services->roles()->assign($account->id(), $role->id);
    $authorizer = $services->authorizer();

    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeTrue();
    $services->permissions()->revokeFromRole($role->id, $permission->id);
    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeFalse();

    $services->permissions()->assignToRole($role->id, $permission->id);
    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeTrue();
    $services->roles()->revoke($account->id(), $role->id);
    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeFalse();

    $services->permissions()->assignToAccount($account->id(), $permission->id);
    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeTrue();
    $services->permissions()->revokeFromAccount($account->id(), $permission->id);
    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeFalse();
});

it('applies tenant denial before a broad permission can authorize a foreign resource', function (): void {
    $services = foundationAuthApplication()->make(AuthServices::class);
    $account = $services->accounts()->create('tenant-guard@example.test')->account;
    if (!$account instanceof Account) {
        throw new LogicException('Expected an account.');
    }

    $principal = new Principal(
        $account->id(),
        accountId: $account->id(),
        metadata: ['tenant' => 'alpha'],
    );
    $permission = $services->permissions()->create('invoice:*');
    $services->permissions()->assignToAccount($account->id(), $permission->id);
    $services->gate()->before(
        static function (
            \Infocyph\Foundation\Auth\Principal\PrincipalInterface $actor,
            string $ability,
            mixed $resource,
            array $context,
        ): ?AuthorizationDecision {
            unset($context);
            if ($ability !== 'invoice:approve') {
                return null;
            }

            $tenant = is_array($resource) ? ($resource['tenant'] ?? null) : null;
            if (!is_string($tenant) || $tenant !== ($actor->metadata()['tenant'] ?? null)) {
                return AuthorizationDecision::deny('tenant_mismatch');
            }

            return null;
        },
    );
    $authorizer = $services->authorizer();

    expect($authorizer->can($principal, 'invoice:approve', [
        'tenant' => 'alpha',
        'id' => 'invoice-1',
    ])->allowed)->toBeTrue()
        ->and($authorizer->can($principal, 'invoice:approve', [
            'tenant' => 'beta',
            'id' => 'invoice-2',
        ])->code)->toBe('tenant_mismatch')
        ->and($authorizer->can($principal, 'invoice:approve', [
            'id' => 'invoice-3',
        ])->allowed)->toBeFalse();
});

it('keeps account session revocation isolated and never retrusts a revoked device', function (): void {
    $app = foundationAuthApplication();
    $services = $app->make(AuthServices::class);
    $first = $services->accounts()->create('session-revoke-alpha@example.test')->account;
    $second = $services->accounts()->create('session-revoke-beta@example.test')->account;
    if (!$first instanceof Account || !$second instanceof Account) {
        throw new LogicException('Expected distinct account fixtures.');
    }

    $sessions = $app->make(SessionStoreInterface::class);
    $keep = $services->sessions()->create($first, 'device-keep');
    $revoke = $services->sessions()->create($first, 'device-revoke');
    $foreign = $services->sessions()->create($second, 'device-foreign');

    $services->sessions()->revokeAllForAccount($first->id(), $keep->id);
    expect($sessions->find($revoke->id))->toBeNull()
        ->and($sessions->find($keep->id))->not->toBeNull()
        ->and($sessions->find($foreign->id))->not->toBeNull();

    $services->sessions()->revokeAllForAccount($first->id());
    expect($sessions->find($keep->id))->toBeNull()
        ->and($sessions->find($foreign->id))->not->toBeNull();

    $registered = $services->devices()->register($second->id(), 'Laptop', 'fingerprint')->device;
    if (!$registered instanceof DeviceRecord) {
        throw new LogicException('Expected a registered device.');
    }
    expect($services->devices()->trust($registered->id)->code)->toBe('device_trusted')
        ->and($services->devices()->revoke($registered->id)->code)->toBe('device_revoked')
        ->and($services->devices()->trust($registered->id)->successful())->toBeFalse()
        ->and($services->devices()->touch($registered->id)->successful())->toBeFalse();

    $stored = $services->devices()->listForAccount($second->id());
    expect($stored)->toHaveCount(1)
        ->and($stored[0]->isRevoked())->toBeTrue()
        ->and($stored[0]->trusted)->toBeFalse();
});

it('matches exact and colon-delimited wildcard abilities without widening other patterns', function (): void {
    $ability = new Ability('reports:read');

    expect($ability->accepts('*'))->toBeTrue()
        ->and($ability->accepts('reports:read'))->toBeTrue()
        ->and($ability->accepts('reports:*'))->toBeTrue()
        ->and($ability->accepts('report:*'))->toBeFalse()
        ->and($ability->accepts('reports*'))->toBeFalse()
        ->and($ability->accepts('reports:write'))->toBeFalse()
        ->and($ability->accepts('Reports:*'))->toBeFalse()
        ->and(new Ability('reports')->accepts('reports:*'))->toBeFalse();
});

it('rejects malformed and wildcard requests before any gate or permission can grant them', function (): void {
    $permissions = new InMemoryPermissionStore();
    $permissions->save(new Permission('wildcard', '*'));
    $permissions->assignPermissionToAccount('alpha', 'wildcard');
    $authorizer = new PermissionAuthorizer(
        $permissions,
        new \Infocyph\Foundation\Auth\Support\InMemoryRoleStore(),
        new GrantResolver(new InMemoryGrantStore()),
        allowGuests: true,
    );
    $gate = new \Infocyph\Foundation\Auth\Authorization\Gate\Gate(fallback: $authorizer);
    $gate->before(static fn(): bool => true);
    $principal = new Principal('alpha', accountId: 'alpha');

    foreach (['', '*', 'reports:*', 'reports:', ':read', 'reports::read', 'reports read', "reports\nread", str_repeat('x', 256)] as $invalid) {
        expect(new Ability($invalid)->accepts('*'))->toBeFalse()
            ->and($authorizer->can($principal, $invalid)->code)->toBe('invalid_ability')
            ->and($gate->can($principal, $invalid)->code)->toBe('invalid_ability');
    }

    expect($authorizer->can($principal, 'reports:read')->allowed)->toBeTrue()
        ->and($gate->can($principal, 'invoice.read')->allowed)->toBeTrue();
});

it('does not replace a newer in-memory account credential from a stale password snapshot', function (): void {
    $accounts = new \Infocyph\Foundation\Auth\Support\InMemoryAccountStore();
    $accounts->save(new Account('owner', 'owner@example.test', passwordHash: 'original'));
    expect($accounts->compareAndSwapPasswordHash('OWNER', 'original', 'wrong', 1))->toBeFalse()
        ->and($accounts->compareAndSwapPasswordHash('owner', 'original', 'changed', 1))->toBeTrue()
        ->and($accounts->compareAndSwapPasswordHash('owner', 'original', 'stale', 1))->toBeFalse();
    $accounts->updatePasswordHash('owner', 'reset');
    expect($accounts->compareAndSwapPasswordHash('owner', 'changed', 'rehash', 2))->toBeFalse()
        ->and($accounts->findById('owner')?->passwordHash())->toBe('reset');
});

it('commits a login session only against the current verified account snapshot', function (): void {
    $accounts = new \Infocyph\Foundation\Auth\Support\InMemoryAccountStore();
    $sessions = new \Infocyph\Foundation\Auth\Support\InMemorySessionStore();
    $locks = new \Infocyph\Foundation\Auth\Support\InMemoryLockoutStore();
    $expected = new Account('owner', 'owner@example.test', passwordHash: 'verified');
    $accounts->save($expected);
    $session = new AuthSession('session', 'owner', null, 100, 100, 200, securityEpoch: 1);
    $accounts->updateStatus('owner', AccountStatus::DISABLED);
    expect($accounts->commitLogin($expected, $session, $sessions, $locks))->toBeFalse()
        ->and($sessions->find('session'))->toBeNull();
    $accounts->updateStatus('owner', AccountStatus::ACTIVE);
    $accounts->updatePasswordHash('owner', 'reset');
    expect($accounts->commitLogin($expected, $session, $sessions, $locks))->toBeFalse()
        ->and($sessions->find('session'))->toBeNull();
    $accounts->updatePasswordHash('owner', 'verified');
    expect($accounts->commitLogin($expected, $session, $sessions, $locks))->toBeFalse();
    $expected = $accounts->findById('owner');
    \PHPUnit\Framework\Assert::assertNotNull($expected);
    expect($expected->securityEpoch())->toBe(5);
    $session = new AuthSession('session', 'owner', null, 100, 100, 200, securityEpoch: $expected->securityEpoch());
    $occupied = new AuthSession('session', 'other-owner', null, 100, 100, 200);
    $sessions->create($occupied);
    expect($accounts->commitLogin($expected, $session, $sessions, $locks, 'rehash'))->toBeFalse()
        ->and($accounts->findById('owner')?->passwordHash())->toBe('verified')
        ->and($sessions->find('session'))->toBe($occupied);
    $sessions->revoke('session');
    $locks->lock('owner', \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_LOGIN_ATTEMPTS);
    expect($accounts->commitLogin($expected, $session, $sessions, $locks, 'rehash'))->toBeFalse()
        ->and($sessions->find('session'))->toBeNull()
        ->and($accounts->findById('owner')?->passwordHash())->toBe('verified');
    $locks->unlock('owner');
    expect($accounts->commitLogin($expected, $session, $sessions, $locks, 'rehash'))->toBeTrue()
        ->and($sessions->find('session'))->toBe($session)
        ->and($accounts->findById('owner')?->passwordHash())->toBe('rehash')
        ->and($accounts->findById('owner')?->securityEpoch())->toBe(5);
});

it('rejects a password login when the same authoritative manager locks the account during verification', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('lock-during-verify@example.test', 'original')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $lockouts = $services->lockouts();
        $verifier = new readonly class ($lockouts, $account->id()) implements \Infocyph\Foundation\Auth\Contract\Security\PasswordVerifierInterface {
            public function __construct(
                private \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutManager $lockouts,
                private string $accountId,
            ) {}

            /** @throws \InvalidArgumentException */
            #[\Override]
            public function verify(string $plainPassword, string $storedHash): \Infocyph\Foundation\Auth\Contract\Security\PasswordVerificationResult
            {
                \PHPUnit\Framework\Assert::assertSame('correct', $plainPassword);
                \PHPUnit\Framework\Assert::assertSame('original', $storedHash);
                $this->lockouts->lock($this->accountId, \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_LOGIN_ATTEMPTS);

                return new \Infocyph\Foundation\Auth\Contract\Security\PasswordVerificationResult(true, true, 'rehash');
            }
        };
        $authenticator = new \Infocyph\Foundation\Auth\Authentication\Login\Authenticator(
            $services->accountProvider(),
            $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class),
            $verifier,
            $services->sessions(),
            $app->make(\Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface::class),
            $app->make(AuditEventStoreInterface::class),
            $lockouts,
        );
        $result = $authenticator->login(new \Infocyph\Foundation\Auth\Authentication\Login\LoginRequest($account->identifier(), 'correct'));
        expect($result->authenticated())->toBeFalse()
            ->and($result->session)->toBeNull()
            ->and($lockouts->isLocked($account->id()))->toBeTrue()
            ->and($services->accountProvider()->findById($account->id())?->passwordHash())->toBe('original')
            ->and($services->accountProvider()->findById($account->id())?->securityEpoch())->toBe(1);
    });
});

it('claims account identities without overwriting an existing credential', function (): void {
    $accounts = new \Infocyph\Foundation\Auth\Support\InMemoryAccountStore();
    expect($accounts->createIfAbsent(new Account('owner', 'owner@example.test', passwordHash: 'original')))->toBeTrue()
        ->and($accounts->createIfAbsent(new Account('owner', 'other@example.test', passwordHash: 'overwrite')))->toBeFalse()
        ->and($accounts->createIfAbsent(new Account('other', 'owner@example.test')))->toBeFalse()
        ->and($accounts->findById('owner')?->passwordHash())->toBe('original')
        ->and($accounts->findById('other'))->toBeNull();
});

it('rejects a targeted passkey assertion after account epoch changes without changing credential usage', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('passkey-epoch@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $store = $app->make(\Infocyph\Foundation\Auth\Passkey\PasskeyCredentialStoreInterface::class);
        $store->save(new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('key', $account->id(), 'opaque', null, 'public-key', 0, [], time()));
        $challenge = $services->passkeys()->startAuthentication($account->id())->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($challenge);
        $owner = $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class);
        $owner->updatePasswordHash($account->id(), 'reset');
        $stale = $services->passkeys()->finishAuthentication(new PasskeyAuthenticationResult($challenge->id, 'opaque', '', '', ''));
        expect($stale->successful())->toBeFalse()
            ->and($store->findByCredentialId('opaque')?->revision)->toBe(0);
        $locked = $services->passkeys()->startAuthentication($account->id())->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($locked);
        $services->lockouts()->lock($account->id(), \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::ADMINISTRATIVE);
        expect($services->passkeys()->finishAuthentication(new PasskeyAuthenticationResult($locked->id, 'opaque', '', '', ''))->successful())->toBeFalse()
            ->and($store->findByCredentialId('opaque')?->revision)->toBe(0);
        $services->lockouts()->unlock($account->id());
        $fresh = $services->passkeys()->startAuthentication($account->id())->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($fresh);
        $verified = $services->passkeys()->finishAuthentication(new PasskeyAuthenticationResult($fresh->id, 'opaque', '', '', ''));
        expect($verified->successful())->toBeTrue()
            ->and($verified->verification?->securityEpoch)->toBe(2)
            ->and($store->findByCredentialId('opaque')?->revision)->toBe(1);
    });
});

it('requires the original authorized account epoch for passkey registration', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('registration-epoch@example.test')->account;
        $other = $services->accounts()->create('registration-other@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        \PHPUnit\Framework\Assert::assertNotNull($other);
        $actions = $app->make(\Infocyph\Foundation\Auth\Http\AuthActions::class);
        $manager = $services->passkeys();
        $store = $app->make(\Infocyph\Foundation\Auth\Passkey\PasskeyCredentialStoreInterface::class);
        expect($actions->startPasskeyRegistration(['account_id' => $other->id()], $account)->successful())->toBeFalse()
            ->and($actions->finishPasskeyRegistration(['account_id' => $other->id()], $account)->successful())->toBeFalse();
        $started = $manager->startRegistration($account)->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($started);
        $result = new PasskeyRegistrationResult($started->id, $account->id(), 'stale-registration', 'public-key');
        expect($manager->finishRegistration($result, $other)->successful())->toBeFalse();
        $owner = $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class);
        $owner->updatePasswordHash($account->id(), 'reset');
        expect($manager->startRegistration($account)->successful())->toBeFalse()
            ->and($manager->finishRegistration($result, $account)->successful())->toBeFalse();
        $fresh = $services->accountProvider()->findById($account->id());
        \PHPUnit\Framework\Assert::assertNotNull($fresh);
        expect(fn() => $manager->finishRegistration($result, $fresh))->toThrow(\RuntimeException::class)
            ->and($store->findByCredentialId('stale-registration'))->toBeNull();
        $challenge = $manager->startRegistration($fresh)->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($challenge);
        $registered = $manager->finishRegistration(new PasskeyRegistrationResult($challenge->id, $fresh->id(), 'fresh-registration', 'public-key'), $fresh);
        expect($registered->successful())->toBeTrue()
            ->and($store->findByCredentialId('fresh-registration')?->accountId)->toBe($fresh->id());
    });
});

it('enforces signed application access-token epochs at manager and HTTP bearer acceptance', function (string $driver): void {
    $app = Foundation::web([
        'auth' => ['drivers' => ['tokens' => $driver]],
        'security' => ['jwt' => ['issuer' => 'access-epoch.test', 'audience' => 'access-epoch.test']],
    ]);
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('access-subject@example.test')->account;
        $actor = $services->accounts()->create('access-actor@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        \PHPUnit\Framework\Assert::assertNotNull($actor);
        $manager = $services->tokens();
        $raw = $app->make(\Infocyph\Foundation\Auth\Contract\Security\AccessTokenServiceInterface::class);
        $resolver = new \Infocyph\Foundation\Http\Resolver\BearerTokenPrincipalResolver(
            new \Infocyph\Foundation\Config\ConfigRepository(),
            new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([
                \Infocyph\Foundation\Auth\Contract\Security\AccessTokenServiceInterface::class => $raw,
                \Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface::class => $services->accountProvider(),
            ]),
        );
        $request = static fn(string $token): \Infocyph\Webrick\Request\Request
            => \Infocyph\Webrick\Request\Request::fake(headers: ['Authorization' => 'Bearer ' . $token]);
        $now = time();
        $claims = new AccessTokenClaims($account->id(), null, $now, $now + 300, $account->securityEpoch(), metadata: ['security_epoch' => 999]);
        $delegated = new AccessTokenClaims($account->id(), $actor->id(), $now, $now + 300, $account->securityEpoch(), actorSecurityEpoch: $actor->securityEpoch());
        $plain = $manager->issueAccessToken($claims)->token ?? '';
        $acting = $manager->issueAccessToken($delegated)->token ?? '';
        expect($plain)->not->toBe('')
            ->and($acting)->not->toBe('')
            ->and($manager->verifyAccessToken($plain)->verification?->claims['security_epoch'])->toBe(1)
            ->and($resolver->resolve($request($plain))?->accountId())->toBe($account->id())
            ->and($manager->verifyAccessToken($acting)->successful())->toBeTrue()
            ->and($resolver->resolve($request($acting)))->not->toBeNull();

        $owner = $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class);
        $owner->updatePasswordHash($actor->id(), 'actor-reset');
        expect($manager->verifyAccessToken($acting)->failed())->toBeTrue()
            ->and($resolver->resolve($request($acting)))->toBeNull()
            ->and($manager->issueAccessToken($delegated)->failed())->toBeTrue()
            ->and($manager->verifyAccessToken($plain)->successful())->toBeTrue();

        $owner->updatePasswordHash($account->id(), 'subject-reset');
        expect($manager->verifyAccessToken($plain)->failed())->toBeTrue()
            ->and($resolver->resolve($request($plain)))->toBeNull()
            ->and($manager->issueAccessToken($claims)->failed())->toBeTrue()
            ->and($raw->verify($plain)->verified)->toBeTrue();

        $unbound = $raw->issue(new AccessTokenClaims($account->id(), null, $now, $now + 300, 0));
        expect($manager->verifyAccessToken($unbound)->failed())->toBeTrue()
            ->and($resolver->resolve($request($unbound)))->toBeNull();

        $fresh = $services->accountProvider()->findById($account->id());
        \PHPUnit\Framework\Assert::assertNotNull($fresh);
        $freshToken = $manager->issueAccessToken(new AccessTokenClaims($fresh->id(), null, $now, $now + 300, $fresh->securityEpoch()))->token ?? '';
        expect($manager->verifyAccessToken($freshToken)->successful())->toBeTrue()
            ->and($resolver->resolve($request($freshToken)))->not->toBeNull();
        $owner->updateStatus($fresh->id(), AccountStatus::DISABLED);
        expect($resolver->resolve($request($freshToken)))->toBeNull();
        $owner->updateStatus($fresh->id(), AccountStatus::ACTIVE);
        expect($manager->verifyAccessToken($freshToken)->failed())->toBeTrue()
            ->and($resolver->resolve($request($freshToken)))->toBeNull();
    });
})->with(['simple', 'security']);

it('clears all failure budgets before recording a successful unlock audit', function (): void {
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    $audit = new InMemoryAuditEventStore();
    $manager = new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutManager(
        new \Infocyph\Foundation\Auth\Support\InMemoryLockoutStore($clock),
        $audit,
        new \Infocyph\Foundation\Auth\Adapter\Uid\UidAuthIdGenerator(new \Infocyph\Foundation\Config\ConfigRepository()),
        new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(2, 2, 2),
        $clock,
    );
    expect($manager->recordLoginFailure('owner')->attempts)->toBe(1)
        ->and($manager->recordMfaFailure('owner')->attempts)->toBe(1)
        ->and($manager->recordPasskeyFailure('owner')->attempts)->toBe(1)
        ->and($manager->recordLoginFailure('owner')->attempts)->toBe(2)
        ->and($manager->isLocked('owner'))->toBeTrue();
    expect($manager->unlock('owner')->successful())->toBeTrue()
        ->and($manager->isLocked('owner'))->toBeFalse()
        ->and($audit->events())->toHaveCount(2)
        ->and($manager->recordLoginFailure('owner')->attempts)->toBe(1)
        ->and($manager->recordMfaFailure('owner')->attempts)->toBe(1)
        ->and($manager->recordPasskeyFailure('owner')->attempts)->toBe(1);
});

it('rejects invalid lockout policy and deadlines before recording a restriction', function (): void {
    expect(fn() => new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(maxLoginFailures: 0))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(maxMfaFailures: -1))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(maxPasskeyFailures: 0))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(windowSeconds: 0))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(lockSeconds: 0))->toThrow(\InvalidArgumentException::class);
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    $locks = new \Infocyph\Foundation\Auth\Support\InMemoryLockoutStore($clock);
    $audit = new InMemoryAuditEventStore();
    $manager = new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutManager(
        $locks,
        $audit,
        new \Infocyph\Foundation\Auth\Adapter\Uid\UidAuthIdGenerator(new \Infocyph\Foundation\Config\ConfigRepository()),
        clock: $clock,
    );
    $manual = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::ADMINISTRATIVE;
    $automatic = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_LOGIN_ATTEMPTS;
    expect(fn() => $manager->lock('owner', $manual, 100))->toThrow(\InvalidArgumentException::class)
        ->and($manager->isLocked('owner'))->toBeFalse()
        ->and($audit->events())->toBe([]);
    $manager->lock('owner', $manual, 2000);
    $effective = $manager->lock('owner', $automatic);
    expect($effective->reason)->toBe($manual)
        ->and($effective->lockedUntil)->toBe(2000)
        ->and($audit->events()[1]->metadata ?? [])->toMatchArray(['reason' => $automatic->value, 'effective_reason' => $manual->value, 'until' => 2000]);
    $clock->set(PHP_INT_MAX - 1);
    expect(fn() => $manager->lock('other', $manual))->toThrow(\InvalidArgumentException::class)
        ->and($manager->isLocked('other'))->toBeFalse()
        ->and($audit->events())->toHaveCount(2);
});

it('returns the actual threshold attempt count and effective restriction together', function (): void {
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    $audit = new InMemoryAuditEventStore();
    $manager = new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutManager(
        new \Infocyph\Foundation\Auth\Support\InMemoryLockoutStore($clock),
        $audit,
        new \Infocyph\Foundation\Auth\Adapter\Uid\UidAuthIdGenerator(new \Infocyph\Foundation\Config\ConfigRepository()),
        new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(maxLoginFailures: 2),
        $clock,
    );
    $manual = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::ADMINISTRATIVE;
    $manager->lock('owner', $manual, 2000);
    expect($manager->recordLoginFailure('owner')->attempts)->toBe(1);
    $result = $manager->recordLoginFailure('owner', ['attempts' => 999]);
    expect($result->status)->toBe(\Infocyph\Foundation\Auth\Authentication\Lockout\LockoutStatus::LOCKED)
        ->and($result->attempts)->toBe(2)
        ->and($result->reason)->toBe($manual)
        ->and($result->lockedUntil)->toBe(2000)
        ->and($result->context['attempts'])->toBe(2)
        ->and($audit->events()[1]->metadata['attempts'] ?? null)->toBe(2);
});

it('rejects an outstanding MFA challenge after its factor is removed', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('removed-mfa@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $mfa = $services->mfa();
        $factor = $mfa->enrollFactor($account->id(), MfaFactorType::TOTP, 'Primary', enabled: true)->factor;
        \PHPUnit\Framework\Assert::assertNotNull($factor);
        $session = $services->sessions()->create($account);
        $challenge = $mfa->issueChallenge($account->id(), factorId: $factor->id, session: $session)->challenge;
        \PHPUnit\Framework\Assert::assertNotNull($challenge);
        expect($mfa->removeFactor($account->id(), $factor->id)->successful())->toBeTrue()
            ->and($mfa->verifyChallenge($challenge->id, '000000', session: $session)->successful())->toBeFalse()
            ->and($mfa->isSatisfied($session))->toBeFalse();
    });
});

it('rejects ambiguous passkey revocation across internal and opaque credential identities', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('passkey-ambiguous@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $store = $app->make(\Infocyph\Foundation\Auth\Passkey\PasskeyCredentialStoreInterface::class);
        $store->save(new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('collision', $account->id(), 'first-opaque', null, 'key', 0, [], 100));
        $store->save(new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('second-internal', $account->id(), 'collision', null, 'key', 0, [], 100));

        expect(fn() => $services->passkeys()->revokeCredential($account->id(), 'collision'))->toThrow(\InvalidArgumentException::class)
            ->and($store->findForAccount($account->id()))->toHaveCount(2);
        $services->passkeys()->revokeCredential($account->id(), 'first-opaque');
        expect($store->findByCredentialId('first-opaque'))->toBeNull()
            ->and($store->findByCredentialId('collision'))->not->toBeNull();
    });
});

it('does not activate a revised MFA factor using a stale enrollment snapshot', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('mfa-enrollment-cas@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $mfa = $services->mfa();
        $factor = $mfa->enrollFactor($account->id(), MfaFactorType::TOTP, 'Primary')->factor;
        \PHPUnit\Framework\Assert::assertNotNull($factor);
        $store = $app->make(\Infocyph\Foundation\Auth\Mfa\MfaFactorCompareAndSwapStoreInterface::class);
        $updated = $factor->withMetadata(['changed' => true]);
        expect($store->compareAndSwap($factor, $updated))->toBeTrue()
            ->and($mfa->activateFactor($account->id(), $factor->id, expectedRevision: $factor->revision)->successful())->toBeFalse()
            ->and($store->findFactor($account->id(), $factor->id)?->enabled)->toBeFalse()
            ->and($mfa->activateFactor($account->id(), $factor->id, expectedRevision: $updated->revision)->successful())->toBeTrue();
        $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class)->updatePasswordHash($account->id(), 'reset');
        expect($mfa->activateFactor($account->id(), $factor->id, expectedEpoch: $account->securityEpoch())->successful())->toBeFalse();
    });
});

it('rejects invalid MFA enrollment arguments before changing factor or recovery state', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('mfa-preflight@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $mfa = $services->mfa();
        $store = $app->make(\Infocyph\Foundation\Auth\Mfa\MfaFactorCompareAndSwapStoreInterface::class);
        $enrolled = $mfa->enrollFactor($account->id(), MfaFactorType::TOTP, 'Primary', enabled: true, recoveryCodeCount: 1);
        expect($enrolled->successful())->toBeTrue()
            ->and($enrolled->recoveryCodes)->toHaveCount(1);
        $before = $store->findForAccount($account->id());
        expect(fn() => $mfa->enrollFactor($account->id(), MfaFactorType::TOTP, 'Oversized', recoveryCodeCount: 101))->toThrow(\InvalidArgumentException::class)
            ->and(fn() => $mfa->enrollFactor('', MfaFactorType::TOTP, 'No owner'))->toThrow(\InvalidArgumentException::class)
            ->and($store->findForAccount($account->id()))->toEqual($before)
            ->and($mfa->verifyRecoveryCode($account->id(), $enrolled->recoveryCodes[0])->successful())->toBeTrue();
    });
});

it('rejects MFA enrollment for missing or ineligible accounts without persisting factors', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $mfa = $app->make(AuthServices::class)->mfa();
        $accounts = $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class);
        $factors = $app->make(\Infocyph\Foundation\Auth\Mfa\MfaFactorCompareAndSwapStoreInterface::class);
        $accounts->save(new Account('disabled-mfa', 'disabled-mfa@example.test', AccountStatus::DISABLED));
        $accounts->save(new Account('required-mfa', 'required-mfa@example.test', AccountStatus::MFA_ENROLLMENT_REQUIRED));
        foreach (['missing-mfa', 'disabled-mfa'] as $id) {
            expect($mfa->enrollFactor($id, MfaFactorType::TOTP, 'Primary')->successful())->toBeFalse()
                ->and($factors->findForAccount($id))->toBe([]);
        }
        $required = $mfa->enrollFactor('required-mfa', MfaFactorType::TOTP, 'Required', recoveryCodeCount: 1);
        expect($required->successful())->toBeTrue();
        \PHPUnit\Framework\Assert::assertNotNull($required->factor);
        $activated = $mfa->activateFactor('required-mfa', $required->factor->id);
        expect($activated->successful())->toBeTrue();
        \PHPUnit\Framework\Assert::assertNotNull($activated->factor);
        $provider = $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface::class);
        expect($provider->findById('required-mfa')?->status())->toBe(AccountStatus::MFA_ENROLLMENT_REQUIRED)
            ->and($mfa->regenerateRecoveryCodes('required-mfa', $activated->factor->id, 1, 1)->successful())->toBeFalse()
            ->and($mfa->regenerateRecoveryCodes('required-mfa', $activated->factor->id, 1, 1, completeRequiredEnrollment: true)->successful())->toBeFalse();
        $completed = $mfa->regenerateRecoveryCodes('required-mfa', $activated->factor->id, 1, 1, $activated->factor->revision, true);
        expect($completed->successful())->toBeTrue()
            ->and($provider->findById('required-mfa')?->status())->toBe(AccountStatus::ACTIVE)
            ->and($provider->findById('required-mfa')?->securityEpoch())->toBe(2)
            ->and($mfa->verifyRecoveryCode('required-mfa', $required->recoveryCodes[0])->successful())->toBeFalse()
            ->and($mfa->verifyRecoveryCode('required-mfa', $completed->recoveryCodes[0])->successful())->toBeTrue();

        $inactive = new MfaFactor('inactive-factor', 'disabled-mfa', MfaFactorType::TOTP->value, 'Primary', false, 100);
        $factors->save($inactive);
        expect($mfa->activateFactor('disabled-mfa', $inactive->id)->successful())->toBeFalse()
            ->and($factors->findFactor('disabled-mfa', $inactive->id))->toEqual($inactive);
    });
});

it('revokes only the exact opaque passkey identity at the low-level store boundary', function (): void {
    $store = new \Infocyph\Foundation\Auth\Support\InMemoryPasskeyCredentialStore();
    $store->save(new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('collision', 'owner', 'first-opaque', null, 'key', 0, [], 100));
    $store->save(new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('second-internal', 'other', 'collision', null, 'key', 0, [], 100));
    $store->revoke('second-internal');
    expect($store->findByCredentialId('collision'))->not->toBeNull();
    $store->revoke('collision');
    expect($store->findByCredentialId('collision'))->toBeNull()
        ->and($store->findByCredentialId('first-opaque'))->not->toBeNull();
});

it('regenerates recovery codes only for an active account at the expected security epoch', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('recovery-regeneration@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $mfa = $services->mfa();
        $enrollment = $mfa->enrollFactor($account->id(), MfaFactorType::TOTP, 'Primary', enabled: true, recoveryCodeCount: 1);
        \PHPUnit\Framework\Assert::assertNotNull($enrollment->factor);
        $owner = $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class);
        $owner->updatePasswordHash($account->id(), 'reset');
        expect($mfa->regenerateRecoveryCodes($account->id(), $enrollment->factor->id, $account->securityEpoch(), 1)->successful())->toBeFalse();
        $fresh = $services->accountProvider()->findById($account->id());
        \PHPUnit\Framework\Assert::assertNotNull($fresh);
        $new = $mfa->regenerateRecoveryCodes($fresh->id(), $enrollment->factor->id, $fresh->securityEpoch(), 1);
        expect($new->successful())->toBeTrue()
            ->and($new->recoveryCodes)->toHaveCount(1)
            ->and($mfa->verifyRecoveryCode($fresh->id(), $enrollment->recoveryCodes[0])->successful())->toBeFalse()
            ->and($mfa->verifyRecoveryCode($fresh->id(), $new->recoveryCodes[0])->successful())->toBeTrue();
    });
});

it('rejects exhausted passkey revisions without wrapping or mutating the stored credential', function (): void {
    $store = new \Infocyph\Foundation\Auth\Support\InMemoryPasskeyCredentialStore();
    $credential = new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('exhausted', 'owner', 'opaque-exhausted', null, 'key', 0, [], 100, revision: PHP_INT_MAX);
    $candidate = new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('exhausted', 'owner', 'opaque-exhausted', null, 'key', 1, [], 100, revision: PHP_INT_MAX);
    $store->save($credential);
    expect($candidate->isSuccessorOf($credential))->toBeFalse()
        ->and($store->compareAndSwap($credential, $candidate))->toBeFalse()
        ->and(fn() => $credential->used(1, 101))->toThrow(\OverflowException::class)
        ->and(fn() => $store->revoke($credential->credentialId))->toThrow(\OverflowException::class)
        ->and($store->findByCredentialId($credential->credentialId))->toBe($credential);
});

it('refuses malformed passkey state at the in-memory persistence boundary', function (): void {
    $store = new \Infocyph\Foundation\Auth\Support\InMemoryPasskeyCredentialStore();
    $credential = new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('valid', 'owner', 'opaque-valid', null, '', 0, [], 100);
    $invalid = new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('invalid', 'owner', 'opaque-invalid', null, '', -1, [], 100);
    expect($store->compareAndSwap(null, $invalid))->toBeFalse()
        ->and(fn() => $store->save($invalid))->toThrow(LogicException::class)
        ->and($store->compareAndSwap(null, $credential))->toBeTrue()
        ->and($store->compareAndSwap($credential, $credential->used(-1, 101)))->toBeFalse()
        ->and($store->compareAndSwap($credential, $credential->used(1, -1)))->toBeFalse()
        ->and($store->findByCredentialId('opaque-valid'))->toBe($credential);
});

it('enforces explicit all-of route requirements without changing existing any-of aliases', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $principals = $app->make(\Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext::class);
        $principals->set(new Principal('alpha', accountId: 'alpha'));
        $permissions = $services->permissions();
        $roles = $services->roles();
        $read = $permissions->create('reports:read');
        $write = $permissions->create('reports:write');
        $reader = $roles->create('reader');
        $writer = $roles->create('writer');
        $permissions->assignToAccount('alpha', $read->id);
        $roles->assign('alpha', $reader->id);
        $request = \Infocyph\Webrick\Request\Request::fake();
        $next = static fn(): \Infocyph\Webrick\Response\Response => \Infocyph\Webrick\Response\Response::plaintext('ok');
        $responses = new \Infocyph\Foundation\Http\Response\AuthResponseFactory();
        $exceptions = new \Infocyph\Foundation\Http\Response\AuthExceptionMapper($responses);
        $authorizer = $services->authorizer();
        $any = \Infocyph\Foundation\Routing\RouteMiddlewareRuntimeResolver::permission('reports:read', 'reports:write');
        $all = \Infocyph\Foundation\Routing\RouteMiddlewareRuntimeResolver::permissionAll('reports:read', 'reports:write');
        $anyRole = \Infocyph\Foundation\Routing\RouteMiddlewareRuntimeResolver::role('reader', 'writer');
        $allRoles = \Infocyph\Foundation\Routing\RouteMiddlewareRuntimeResolver::roleAll('reader', 'writer');
        expect($any($request, $next, $principals, $authorizer, $exceptions, $responses)->getStatusCode())->toBe(200)
            ->and($all($request, $next, $principals, $authorizer, $exceptions, $responses)->getStatusCode())->toBe(403)
            ->and($anyRole($request, $next, $principals, $roles, $responses)->getStatusCode())->toBe(200)
            ->and($allRoles($request, $next, $principals, $roles, $responses)->getStatusCode())->toBe(403);
        $permissions->assignToAccount('alpha', $write->id);
        $roles->assign('alpha', $writer->id);
        expect($all($request, $next, $principals, $authorizer, $exceptions, $responses)->getStatusCode())->toBe(200)
            ->and($allRoles($request, $next, $principals, $roles, $responses)->getStatusCode())->toBe(200)
            ->and(\Infocyph\Foundation\Routing\RouteMiddlewareRuntimeResolver::permissionAll()($request, $next, $principals, $authorizer, $exceptions, $responses)->getStatusCode())->toBe(403)
            ->and(\Infocyph\Foundation\Routing\RouteMiddlewareRuntimeResolver::roleAll()($request, $next, $principals, $roles, $responses)->getStatusCode())->toBe(403);
        $permissions->revokeFromAccount('alpha', $write->id);
        $roles->revoke('alpha', $writer->id);
        expect($all($request, $next, $principals, $authorizer, $exceptions, $responses)->getStatusCode())->toBe(403)
            ->and($allRoles($request, $next, $principals, $roles, $responses)->getStatusCode())->toBe(403);
    });
});

it('denies missing and malformed required policy route resources before invoking an allowing gate', function (): void {
    $app = foundationAuthApplication();
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $principals = $app->make(\Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext::class);
        $principals->set(new Principal('alpha', accountId: 'alpha'));
        $gate = new \Infocyph\Foundation\Auth\Authorization\Gate\Gate();
        $gate->before(static fn(): bool => true);
        $responses = new \Infocyph\Foundation\Http\Response\AuthResponseFactory();
        $exceptions = new \Infocyph\Foundation\Http\Response\AuthExceptionMapper($responses);
        $policy = \Infocyph\Foundation\Routing\RouteMiddlewareRuntimeResolver::policy('reports:read', 'id');
        $next = static fn(): \Infocyph\Webrick\Response\Response => \Infocyph\Webrick\Response\Response::plaintext('ok');
        $request = \Infocyph\Webrick\Request\Request::fake();
        foreach ([[], ['id' => null], ['id' => ''], ['id' => []], ['id' => true]] as $params) {
            expect($policy($request->withAttribute('route.params', $params), $next, $principals, $gate, $exceptions, $responses)->getStatusCode())->toBe(403);
        }
        foreach ([0, '01', 'report-a'] as $id) {
            expect($policy($request->withAttribute('route.params', ['id' => $id]), $next, $principals, $gate, $exceptions, $responses)->getStatusCode())->toBe(200);
        }
    });
});

it('keeps typed route resource identities exact for delegated authorization', function (): void {
    $services = foundationAuthApplication()->make(AuthServices::class);
    $principal = new Principal('alpha', accountId: 'alpha');
    $services->delegation()->grant('alpha', 'reports:read', resourceId: '1');
    $authorizer = $services->authorizer();

    expect($authorizer->can($principal, 'reports:read', 1)->allowed)->toBeTrue()
        ->and($authorizer->can($principal, 'reports:read', '1')->allowed)->toBeTrue()
        ->and($authorizer->can($principal, 'reports:read', ['id' => 1])->allowed)->toBeTrue()
        ->and($authorizer->can($principal, 'reports:read', '01')->allowed)->toBeFalse()
        ->and($authorizer->can($principal, 'reports:read', true)->allowed)->toBeFalse()
        ->and($authorizer->can($principal, 'reports:read', 1.0)->allowed)->toBeFalse()
        ->and($authorizer->can($principal, 'reports:read', '')->allowed)->toBeFalse()
        ->and(Ability::from('reports:read', 0)->resourceId)->toBe('0');
});

it('validates permission catalog patterns and concrete gate declarations before registration', function (): void {
    $services = foundationAuthApplication()->make(AuthServices::class);
    $permissions = $services->permissions();
    $gate = $services->gate();

    foreach (['', ':*', 'reports*', 'reports:*:read', 'reports::read', ' reports:read', str_repeat('x', 256), str_repeat('x', 254) . ':*'] as $invalid) {
        expect(fn() => $permissions->create($invalid))->toThrow(\InvalidArgumentException::class)
            ->and(fn() => $gate->define($invalid, static fn(): bool => true))->toThrow(\InvalidArgumentException::class);
    }
    foreach (['*', 'reports:*'] as $pattern) {
        expect($permissions->create($pattern)->name)->toBe($pattern)
            ->and(fn() => $gate->define($pattern, static fn(): bool => true))->toThrow(\InvalidArgumentException::class);
    }
    expect($permissions->create('reports:read')->name)->toBe('reports:read')
        ->and($gate->define('reports:read', static fn(): bool => true)->can(new Principal('alpha', accountId: 'alpha'), 'reports:read')->allowed)->toBeTrue();
});

it('rejects malformed delegation inputs before persistence', function (): void {
    $delegation = foundationAuthApplication()->make(AuthServices::class)->delegation();

    expect(fn() => $delegation->grant('', 'reports:read'))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => $delegation->grant('alpha', 'reports:*:read'))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => $delegation->grant('alpha', 'reports:read', resourceType: ''))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => $delegation->grant('alpha', 'reports:read', resourceId: ''))->toThrow(\InvalidArgumentException::class)
        ->and($delegation->listForPrincipal('alpha')->grants)->toBe([])
        ->and($delegation->grant('alpha', 'reports:*', resourceId: '0')->successful())->toBeTrue()
        ->and($delegation->listForPrincipal('alpha')->grants)->toHaveCount(1);
});
