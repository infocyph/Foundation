<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Contract\Cache\TtlStoreInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;

final class ArrayTtlStore implements TtlStoreInterface
{
    /**
     * @var array<string, array{value: mixed, expires_at: int}>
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

        $this->items[$key] = [
            'value' => $value,
            'expires_at' => $now + $ttlSeconds,
        ];
    }
}
