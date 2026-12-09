<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Contract\Cache\CounterStoreInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;

final class InMemoryCounterStore implements CounterStoreInterface
{
    /**
     * @var array<array-key, array{value: int, expires_at: int|null}>
     */
    private array $values = [];

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    /** @throws \InvalidArgumentException */
    #[\Override]
    public function increment(string $key, int $by = 1, ?int $ttlSeconds = null): int
    {
        if ($by < 1 || ($ttlSeconds !== null && $ttlSeconds < 1)) {
            throw new \InvalidArgumentException('Authentication counter increment and TTL must be positive.');
        }

        $now = $this->clock->now();
        $current = $this->values[$key] ?? null;

        if ($current !== null && $current['expires_at'] !== null && $current['expires_at'] <= $now) {
            unset($this->values[$key]);
            $current = null;
        }

        if ($current === null && $ttlSeconds !== null && $now > PHP_INT_MAX - $ttlSeconds) {
            throw new \InvalidArgumentException('Authentication counter deadline exceeds the integer range.');
        }

        $previous = $current['value'] ?? 0;
        if ($previous > PHP_INT_MAX - $by) {
            throw new \InvalidArgumentException('Authentication counter exceeds the integer range.');
        }
        $value = $previous + $by;

        if ($current === null) {
            $this->pruneExpired($now);
        }

        $this->values[$key] = [
            'value' => $value,
            'expires_at' => $current !== null ? $current['expires_at'] : ($ttlSeconds === null ? null : $now + $ttlSeconds),
        ];

        return $value;
    }

    #[\Override]
    public function reset(string $key): void
    {
        unset($this->values[$key]);
    }

    /**
     * Reclaim abandoned expired keys incrementally on new insertions only.
     * The array cursor persists between calls; never scan the whole store.
     */
    private function pruneExpired(int $now): void
    {
        if (count($this->values) < 64) {
            return;
        }
        if (key($this->values) === null) {
            reset($this->values);
        }

        for ($budget = 8; $budget > 0; --$budget) {
            $expiredKey = key($this->values);
            if ($expiredKey === null) {
                break;
            }

            $deadline = $this->values[$expiredKey]['expires_at'];
            next($this->values);
            if ($deadline !== null && $deadline <= $now) {
                unset($this->values[$expiredKey]);
            }
        }
    }
}
