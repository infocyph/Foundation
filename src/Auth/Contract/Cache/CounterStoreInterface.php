<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Cache;

interface CounterStoreInterface
{
    /**
     * Increment by a positive amount; an optional positive TTL is set only on initialization.
     * Subsequent increments retain the original deadline (including no expiry).
     */
    public function increment(string $key, int $by = 1, ?int $ttlSeconds = null): int;

    public function reset(string $key): void;
}
