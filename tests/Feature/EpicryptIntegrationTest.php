<?php

declare(strict_types=1);

use Infocyph\Epicrypt\Password\PasswordHasher;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptPasswordHasher;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\AccessTokenClaims;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\TokenAuthManager;
use Infocyph\Foundation\Auth\AuthServices;
use Infocyph\Foundation\Auth\Contract\Security\PasswordHasherInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerifierInterface;
use Infocyph\Foundation\Foundation;

it('uses Epicrypt for configured Foundation password security', function (): void {
    $app = Foundation::web([
        'auth' => [
            'drivers' => [
                'passwords' => 'security',
            ],
        ],
    ]);

    $services = $app->make(AuthServices::class);
    $hash = $services->passwordHasher()->hash('MyStrongPassword!2026');
    $verification = $app->make(PasswordVerifierInterface::class)->verify('MyStrongPassword!2026', $hash);

    expect($hash)->not->toBe('')
        ->and($services->passwordHasher())->toBe($app->make(PasswordHasherInterface::class))
        ->and($app->make(PasswordVerifierInterface::class))->toBe($services->passwordHasher())
        ->and($verification->verified)->toBeTrue();
});

it('uses Epicrypt for configured Foundation token security', function (): void {
    $environment = 'FOUNDATION_TEST_EPICRYPT_TOKEN_SECRET_' . strtoupper(bin2hex(random_bytes(8)));
    $secret = str_repeat('k', 64);
    $_ENV[$environment] = $secret;

    try {
        $app = Foundation::web([
            'auth' => [
                'drivers' => [
                    'tokens' => 'security',
                ],
                'token_secret_environment' => $environment,
            ],
            'security' => [
                'jwt' => [
                    'issuer' => 'foundation-test',
                    'audience' => 'foundation-test-api',
                    'maximum_lifetime_seconds' => 3600,
                    'leeway_seconds' => 0,
                ],
            ],
        ]);

        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('access-token-owner@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $now = time();
        $issued = $services->tokens()->issueAccessToken(new AccessTokenClaims(
            subjectId: $account->id(),
            actorId: null,
            issuedAt: $now,
            expiresAt: $now + 300,
            securityEpoch: $account->securityEpoch(),
            scopes: ['profile.read'],
        ));

        expect($services->tokens())->toBe($app->make(TokenAuthManager::class))
            ->and($issued->token)->not->toBeNull()
            ->and($services->tokens()->verifyAccessToken($issued->token ?? '')->successful())->toBeTrue();
    } finally {
        unset($_ENV[$environment]);
    }
});


it('preserves legacy password verification and rehash signals through the Foundation adapter', function (): void {
    $verifier = new EpicryptPasswordHasher(new PasswordHasher());
    $password = 'correct horse battery staple';

    $bcrypt = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
    $bcryptResult = $verifier->verify($password, $bcrypt);
    expect($bcryptResult->verified)->toBeTrue()
        ->and($bcryptResult->needsRehash)->toBeTrue()
        ->and($bcryptResult->rehash)->toStartWith('$argon2id$');

    if (defined('PASSWORD_ARGON2I') || in_array('argon2i', password_algos(), true)) {
        $algorithm = defined('PASSWORD_ARGON2I') ? constant('PASSWORD_ARGON2I') : 'argon2i';
        $argon2i = password_hash($password, $algorithm);
        $argonResult = $verifier->verify($password, $argon2i);

        expect($argonResult->verified)->toBeTrue()
            ->and($argonResult->needsRehash)->toBeTrue()
            ->and($argonResult->rehash)->toStartWith('$argon2id$');
    }
});
