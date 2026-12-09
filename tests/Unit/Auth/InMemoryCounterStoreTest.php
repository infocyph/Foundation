<?php

declare(strict_types=1);

use Infocyph\Foundation\Auth\Support\InMemoryCounterStore;
use Infocyph\Foundation\Testing\FrozenClock;

it('keeps the initial counter deadline instead of extending a lockout window on each attempt', function (): void {
    $clock = new FrozenClock(100);
    $store = new InMemoryCounterStore($clock);

    expect($store->increment('login', ttlSeconds: 10))->toBe(1);
    $clock->advance(9);
    expect($store->increment('login', ttlSeconds: 10))->toBe(2);
    $clock->advance(1);
    expect($store->increment('login', ttlSeconds: 10))->toBe(1);

    expect($store->increment('permanent'))->toBe(1)
        ->and($store->increment('permanent', ttlSeconds: 1))->toBe(2);
    $clock->advance(10);
    expect($store->increment('permanent'))->toBe(3);
    $store->reset('permanent');
    expect($store->increment('permanent'))->toBe(1);
});

it('rejects invalid increments and integer overflow without changing counter state', function (): void {
    $store = new InMemoryCounterStore();
    expect(fn() => $store->increment('login', 0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $store->increment('login', -1))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $store->increment('login', ttlSeconds: 0))->toThrow(InvalidArgumentException::class)
        ->and($store->increment('login', PHP_INT_MAX))->toBe(PHP_INT_MAX)
        ->and(fn() => $store->increment('login'))->toThrow(InvalidArgumentException::class);
});

it('rejects deadline overflow without replacing an existing fixed window', function (): void {
    $clock = new FrozenClock(PHP_INT_MAX - 2);
    $store = new InMemoryCounterStore($clock);

    expect(fn() => $store->increment('login', ttlSeconds: 3))->toThrow(InvalidArgumentException::class)
        ->and($store->increment('login', ttlSeconds: 2))->toBe(1)
        ->and($store->increment('login', ttlSeconds: PHP_INT_MAX))->toBe(2);

    $clock->advance(2);
    expect(fn() => $store->increment('login', ttlSeconds: 1))->toThrow(InvalidArgumentException::class)
        ->and($store->increment('login'))->toBe(1);
});

it('reclaims abandoned expired counters without evicting live or permanent entries', function (): void {
    $clock = new FrozenClock(100);
    $store = new InMemoryCounterStore($clock);
    $store->increment('permanent', 5);
    $store->increment('live', 3, 1000);
    for ($index = 0; $index < 128; ++$index) {
        $store->increment('old-' . $index, ttlSeconds: 1);
    }

    $clock->advance(1);
    for ($index = 0; $index < 128; ++$index) {
        $store->increment('new-' . $index, ttlSeconds: 1000);
    }

    expect(new ReflectionProperty($store, 'values')->getValue($store))->toHaveCount(130)
        ->and($store->increment('permanent'))->toBe(6)
        ->and($store->increment('live'))->toBe(4)
        ->and($store->increment('new-0'))->toBe(2);
});
