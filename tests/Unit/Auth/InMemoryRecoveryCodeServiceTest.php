<?php

declare(strict_types=1);

use Infocyph\Foundation\Auth\Support\InMemoryRecoveryCodeService;

it('keeps optional-package-free recovery codes single-use and isolated without retaining plaintext', function (): void {
    $service = new InMemoryRecoveryCodeService();
    expect($service->verify('alpha', 'unknown')->verified)->toBeFalse();

    $codes = $service->generate('alpha', 3);
    expect($codes)->toHaveCount(3)
        ->and(array_unique($codes))->toHaveCount(3);

    foreach ($codes as $code) {
        expect($code)->toMatch('/^[A-F0-9]{10}$/')
            ->and(serialize($service))->not->toContain($code)
            ->and($service->verify('beta', $code)->verified)->toBeFalse();
    }

    expect($service->verify('alpha', $codes[0])->verified)->toBeTrue()
        ->and($service->verify('alpha', $codes[0])->verified)->toBeFalse();

    $replacement = $service->generate('alpha', 1);
    expect($service->verify('alpha', $codes[1])->verified)->toBeFalse()
        ->and($service->verify('alpha', $replacement[0])->verified)->toBeTrue();
});

it('bounds recovery fallback issuance and preserves the previous generation after rejection', function (): void {
    $service = new InMemoryRecoveryCodeService();
    $codes = $service->generate('alpha');
    expect($codes)->toHaveCount(10)
        ->and(fn() => $service->generate('alpha', 101))->toThrow(InvalidArgumentException::class)
        ->and($service->verify('alpha', str_repeat('A', 1000))->verified)->toBeFalse()
        ->and($service->verify('alpha', $codes[0])->verified)->toBeTrue();
});

it('does not accept a recovery code from a different account security epoch', function (): void {
    $service = new InMemoryRecoveryCodeService();
    $code = $service->generate('owner', 1, 1)[0];
    expect($service->verify('owner', $code, 2)->verified)->toBeFalse()
        ->and($service->verify('owner', $code, 0)->verified)->toBeFalse()
        ->and($service->verify('owner', $code, 1)->verified)->toBeTrue();
});

it('preserves the newest recovery generation after stale issuance even when exhausted', function (): void {
    $service = new InMemoryRecoveryCodeService();
    $fresh = $service->generate('owner', 1, 2)[0];
    expect(fn() => $service->generate('owner', 1, 1))->toThrow(RuntimeException::class, 'older account epoch')
        ->and($service->verify('owner', $fresh, 2)->verified)->toBeTrue()
        ->and(fn() => $service->generate('owner', 1, 1))->toThrow(RuntimeException::class, 'older account epoch');
});
