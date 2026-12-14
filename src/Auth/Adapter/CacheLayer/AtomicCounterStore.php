<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\CacheLayer;

use Infocyph\CacheLayer\Counter\AtomicCounterStoreInterface;
use Infocyph\Foundation\Auth\Contract\Cache\CounterStoreInterface;
use Infocyph\Foundation\Cache\FoundationCacheKey;

final readonly class AtomicCounterStore implements CounterStoreInterface
{
    public function __construct(
        private AtomicCounterStoreInterface $counters,
        private string $domain = 'foundation.auth.counter.v1',
        private string $prefix = 'ac',
    ) {}

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    #[\Override]
    public function increment(string $key, int $by = 1, ?int $ttlSeconds = null): int
    {
        if ($by < 1 || ($ttlSeconds !== null && $ttlSeconds < 1)) {
            throw new \InvalidArgumentException('Authentication counter increment and TTL must be positive.');
        }

        return $this->counters->increment($this->key($key), $by, $ttlSeconds)->value;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    #[\Override]
    public function reset(string $key): void
    {
        if (!$this->counters->delete($this->key($key))) {
            throw new \RuntimeException('Authentication counter could not be reset.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function key(string $key): string
    {
        return FoundationCacheKey::security($this->prefix, $this->domain, $key);
    }
}
