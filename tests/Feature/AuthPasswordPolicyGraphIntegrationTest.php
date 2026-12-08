<?php

declare(strict_types=1);

use Infocyph\Foundation\Auth\Contract\Security\PasswordHasherInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordPolicyInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerifierInterface;
use Infocyph\Foundation\Auth\Support\BaselinePasswordPolicy;
use Infocyph\Foundation\Foundation;

it('registers configured password policy without resolving a development container during contribution', function (): void {
    $app = Foundation::cli([
        'app' => ['capabilities' => ['auth']],
        'auth' => [
            'password_policy' => [
                'min_length' => 14,
                'max_length' => 16,
            ],
        ],
    ]);

    $policy = $app->make(PasswordPolicyInterface::class);
    expect($policy)->toBeInstanceOf(BaselinePasswordPolicy::class)
        ->and($policy->validate('abcdefghijklm')->valid)->toBeFalse()
        ->and($policy->validate('abcdefghijklmn')->valid)->toBeTrue()
        ->and($policy->validate('abcdefghijklmnopq')->valid)->toBeFalse();
});

it('shares the native password adapter and preserves verification and rehash behavior', function (): void {
    $app = Foundation::cli([
        'app' => ['capabilities' => ['auth']],
        'auth' => ['drivers' => ['passwords' => 'native']],
    ]);
    $hasher = $app->make(PasswordHasherInterface::class);
    $verifier = $app->make(PasswordVerifierInterface::class);
    $password = 'correct horse battery staple';
    $hash = $hasher->hash($password);
    $legacy = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    $verified = $verifier->verify($password, $legacy);

    expect($verifier)->toBe($hasher)
        ->and($verifier->verify($password, $hash)->verified)->toBeTrue()
        ->and($verifier->verify('wrong password', $hash)->verified)->toBeFalse()
        ->and($verified->verified)->toBeTrue()
        ->and($verified->needsRehash)->toBeTrue()
        ->and($verified->rehash)->toBeString();
    expect(password_verify($password, $verified->rehash ?? ''))->toBeTrue();
});
