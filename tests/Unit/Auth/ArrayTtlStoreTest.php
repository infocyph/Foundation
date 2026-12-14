<?php

declare(strict_types=1);

use Infocyph\Foundation\Auth\Support\ArrayTtlStore;
use Infocyph\Foundation\Testing\FrozenClock;

it('rejects local TTL deadline overflow without replacing live authentication state', function (): void {
    $clock = new FrozenClock(PHP_INT_MAX - 2);
    $store = new ArrayTtlStore($clock);
    $store->put('proof', 'original', 2);

    expect(fn() => $store->put('proof', 'replacement', 3))->toThrow(InvalidArgumentException::class)
        ->and($store->get('proof'))->toBe('original');

    $clock->advance(2);
    expect($store->pull('proof', 'missing'))->toBe('missing')
        ->and(fn() => $store->put('proof', 'replacement', 1))->toThrow(InvalidArgumentException::class);
});

it('reclaims abandoned expired TTL entries during bounded new-key insertions', function (): void {
    $clock = new FrozenClock(100);
    $store = new ArrayTtlStore($clock);
    $store->put('live', 'keep', 1000);
    for ($index = 0; $index < 128; ++$index) {
        $store->put('old-' . $index, 'expired', 1);
    }

    $clock->advance(1);
    for ($index = 0; $index < 128; ++$index) {
        $store->put('new-' . $index, 'current', 1000);
    }

    // Verify retained storage, not merely lazy expiry when an old key is read.
    expect(new ReflectionProperty($store, 'items')->getValue($store))->toHaveCount(129)
        ->and($store->get('live'))->toBe('keep')
        ->and($store->pull('new-0'))->toBe('current')
        ->and($store->pull('new-0', 'missing'))->toBe('missing');
});
