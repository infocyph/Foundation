<?php

declare(strict_types=1);

use Infocyph\Foundation\Auth\Mfa\MfaChallenge;
use Infocyph\Foundation\Auth\Support\SimpleMfaVerifier;

it('uses only the configured development MFA code and never challenge metadata', function (): void {
    $verifier = new SimpleMfaVerifier('123456');
    $default = new MfaChallenge('challenge', 'account', 'factor', 'login', 100, 200);
    $custom = new MfaChallenge('challenge', 'account', 'factor', 'login', 100, 200, ['code' => '654321']);
    $invalid = new MfaChallenge('challenge', 'account', 'factor', 'login', 100, 200, ['code' => 123456]);

    $success = $verifier->verify($default, '123456');
    expect($success->verified)->toBeTrue()
        ->and($success->reason)->toBeNull()
        ->and($success->factorId)->toBe('factor');

    $failure = $verifier->verify($default, '123457');
    expect($failure->verified)->toBeFalse()
        ->and($failure->reason)->toBe('invalid_mfa_code')
        ->and($verifier->verify($custom, '654321')->verified)->toBeFalse()
        ->and($verifier->verify($custom, '123456')->verified)->toBeTrue()
        ->and($verifier->verify($invalid, '123456')->verified)->toBeTrue();
});
