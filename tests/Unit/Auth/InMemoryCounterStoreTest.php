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
