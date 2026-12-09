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
