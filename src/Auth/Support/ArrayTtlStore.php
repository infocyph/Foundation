<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Contract\Cache\TtlStoreInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;

final class ArrayTtlStore implements TtlStoreInterface
{
    /**
     * @var array<array-key, array{value: mixed, expires_at: int}>
     */
    private array $items = [];

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    #[\Override]
    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }

    /** @param array<array-key, mixed>|string|float|int|bool|null $default */
    #[\Override]
    public function get(string $key, array|string|float|int|bool|null $default = null): mixed
    {
        $item = $this->items[$key] ?? null;

        if ($item === null) {
            return $default;
        }
        if ($item['expires_at'] <= $this->clock->now()) {
            unset($this->items[$key]);

            return $default;
        }

        return $item['value'];
    }

    #[\Override]
    public function pull(string $key, ?string $default = null): mixed
    {
        $value = $this->get($key, $default);
        unset($this->items[$key]);

        return $value;
    }

    /**
     * @param array<array-key, mixed>|string|float|int|bool|null $value
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function put(string $key, array|string|float|int|bool|null $value, int $ttlSeconds): void
    {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('Foundation auth TTL must be at least one second.');
        }

        $now = $this->clock->now();
        if ($now > PHP_INT_MAX - $ttlSeconds) {
            throw new \InvalidArgumentException('Foundation auth TTL deadline exceeds the integer range.');
        }

        if (!isset($this->items[$key])) {
            $this->pruneExpired($now);
        }

        $this->items[$key] = [
            'value' => $value,
            'expires_at' => $now + $ttlSeconds,
        ];
    }

    /**
     * Reclaim abandoned expired keys incrementally on new insertions only.
     * The array cursor persists between calls; never scan the whole store.
     */
    private function pruneExpired(int $now): void
    {
        if (count($this->items) < 64) {
            return;
        }
        if (key($this->items) === null) {
            reset($this->items);
        }

        for ($budget = 8; $budget > 0; --$budget) {
            $expiredKey = key($this->items);
            if ($expiredKey === null) {
                break;
            }

            next($this->items);
            if ($this->items[$expiredKey]['expires_at'] <= $now) {
                unset($this->items[$expiredKey]);
            }
        }
    }
}
