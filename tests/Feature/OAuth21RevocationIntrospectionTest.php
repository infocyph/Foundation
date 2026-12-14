<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException;
use Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthClientAuthentication;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientAuthenticationMethod;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientType;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthGrantType;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Tests\Fixtures\OAuth21FlowFixture;

it('transitions access and refresh introspection from active to inactive through durable revocation', function (): void {
    $fixture = new OAuth21FlowFixture();
    $redirectUri = 'https://introspection.example.test/callback';
    $audience = 'https://api.example.test';
    $verifier = str_repeat('i', 64);

    try {
        $registration = $fixture->clients->register(
            OAuthClientType::Confidential,
            [OAuthGrantType::AuthorizationCode, OAuthGrantType::RefreshToken],
            [$redirectUri],
            ['profile.read'],
            [$audience],
        );
        $request = $fixture->requests->validate([
            'client_id' => $registration->client->clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'code_challenge' => OAuth21FlowFixture::pkceChallenge($verifier),
            'code_challenge_method' => 'S256',
            'scope' => 'profile.read',
            'audience' => $audience,
        ]);
        $principal = new Principal('account-1', accountId: 'account-1', metadata: ['security_epoch' => 1]);
        $fixture->consents->grant($principal, $request);
        $code = $fixture->codes->issue($request, $principal);
        $authentication = new OAuthClientAuthentication(
            OAuthClientAuthenticationMethod::ClientSecretBasic,
            $registration->client->clientId,
            $registration->secret,
        );
        $issued = $fixture->tokens->exchange([
            'grant_type' => OAuthGrantType::AuthorizationCode->value,
            'code' => $code->code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ], $authentication);
        expect($issued->refreshToken)->not->toBeNull();

        $activeAccess = $fixture->introspection->introspect($issued->accessToken, $authentication);
        $activeRefresh = $fixture->introspection->introspect((string) $issued->refreshToken, $authentication);
        expect($activeAccess->active)->toBeTrue()
            ->and($activeAccess->tokenType)->toBe('Bearer')
            ->and($activeRefresh->active)->toBeTrue()
            ->and($activeRefresh->tokenType)->toBe('refresh_token');

        $fixture->revocation->revoke($issued->accessToken, $authentication, 'access_token');
        expect($fixture->introspection->introspect($issued->accessToken, $authentication)->active)->toBeFalse();

        $fixture->revocation->revoke((string) $issued->refreshToken, $authentication, 'refresh_token');
        expect($fixture->introspection->introspect((string) $issued->refreshToken, $authentication)->active)->toBeFalse();
    } finally {
        $fixture->close();
    }
});

it('invalidates account OAuth grants across all application acceptance boundaries', function (string $mutation): void {
    $fixture = new OAuth21FlowFixture();
    $redirectUri = 'https://epoch.example.test/callback';
    $audience = 'https://api.example.test';
    $verifier = str_repeat('e', 64);

    try {
        $registration = $fixture->clients->register(
            OAuthClientType::Confidential,
            [OAuthGrantType::AuthorizationCode, OAuthGrantType::RefreshToken],
            [$redirectUri],
            ['profile.read'],
            [$audience],
        );
        $request = $fixture->requests->validate([
            'client_id' => $registration->client->clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'code_challenge' => OAuth21FlowFixture::pkceChallenge($verifier),
            'code_challenge_method' => 'S256',
            'scope' => 'profile.read',
            'audience' => $audience,
        ]);
        $authentication = new OAuthClientAuthentication(
            OAuthClientAuthenticationMethod::ClientSecretBasic,
            $registration->client->clientId,
            $registration->secret,
        );
        $principal = new Principal('account-1', accountId: 'account-1', metadata: ['security_epoch' => 1]);
        $fixture->consents->grant($principal, $request);
        $code = $fixture->codes->issue($request, $principal);
        $outstanding = $fixture->codes->issue($request, $principal);
        $exchange = static fn(string $value): array => [
            'grant_type' => OAuthGrantType::AuthorizationCode->value,
            'code' => $value,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ];
        $issued = $fixture->tokens->exchange($exchange($code->code), $authentication);
        $refresh = $issued->refreshToken;
        \PHPUnit\Framework\Assert::assertNotNull($refresh);

        expect($code->authorization->securityEpoch)->toBe(1)
            ->and($fixture->accessValidator->verify($issued->accessToken, $audience)->account?->securityEpoch())->toBe(1)
            ->and($fixture->introspection->introspect($issued->accessToken, $authentication)->active)->toBeTrue()
            ->and($fixture->introspection->introspect($refresh, $authentication)->active)->toBeTrue();

        $accounts = $fixture->accounts;
        \PHPUnit\Framework\Assert::assertInstanceOf(AccountStoreInterface::class, $accounts);
        if ($mutation === 'password-reset') {
            $accounts->updatePasswordHash('account-1', 'reset');
        } else {
            $accounts->updateStatus('account-1', AccountStatus::DISABLED);
            expect($fixture->introspection->introspect($issued->accessToken, $authentication)->active)->toBeFalse()
                ->and($fixture->introspection->introspect($refresh, $authentication)->active)->toBeFalse();
            $accounts->updateStatus('account-1', AccountStatus::ACTIVE);
        }

        expect($fixture->epicryptAuthorizations->find($code->authorization->id))->toBeNull()
            ->and($fixture->introspection->introspect($issued->accessToken, $authentication)->active)->toBeFalse()
            ->and($fixture->introspection->introspect($refresh, $authentication)->active)->toBeFalse()
            ->and(fn() => $fixture->accessValidator->verify($issued->accessToken, $audience))->toThrow(OAuthTokenException::class)
            ->and(fn() => $fixture->codes->issue($request, $principal))->toThrow(OAuthProtocolException::class, 'login_required')
            ->and(fn() => $fixture->codes->issue($request, new Principal('account-1', accountId: 'account-1')))->toThrow(OAuthProtocolException::class, 'login_required')
            ->and(fn() => $fixture->tokens->exchange($exchange($outstanding->code), $authentication))->toThrow(OAuthProtocolException::class, 'invalid_grant')
            ->and(fn() => $fixture->tokens->exchange([
                'grant_type' => OAuthGrantType::RefreshToken->value,
                'refresh_token' => $refresh,
            ], $authentication))->toThrow(OAuthProtocolException::class, 'invalid_grant');

        $current = $accounts->findById('account-1');
        \PHPUnit\Framework\Assert::assertNotNull($current);
        $fresh = $fixture->codes->issue($request, new Principal(
            'account-1',
            accountId: 'account-1',
            metadata: ['security_epoch' => $current->securityEpoch()],
        ));
        $freshTokens = $fixture->tokens->exchange($exchange($fresh->code), $authentication);
        expect($fixture->accessValidator->verify($freshTokens->accessToken, $audience)->account?->securityEpoch())->toBe($current->securityEpoch())
            ->and($fixture->introspection->introspect($freshTokens->accessToken, $authentication)->active)->toBeTrue()
            ->and($fixture->introspection->introspect($issued->accessToken, $authentication)->active)->toBeFalse();
    } finally {
        $fixture->close();
    }
})->with(['password-reset', 'disable-reactivate']);
