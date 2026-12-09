<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Session\Store;

use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\Foundation\Cache\FoundationCacheKey;
use Infocyph\Foundation\Session\SessionPayload;
use Infocyph\Foundation\Session\SessionStoreInterface;

final readonly class CacheSessionStore implements SessionStoreInterface
{
    public function __construct(
        private CacheInterface $cache,
        private string $prefix = 'foundation.session.',
    ) {}

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    #[\Override]
    public function delete(string $id): void
    {
        if (!$this->cache->delete($this->key($id))) {
            throw new \RuntimeException('Unable to delete the browser session from the configured cache store.');
        }
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    #[\Override]
    public function load(string $id, int $now): ?SessionPayload
    {
        $value = $this->cache->get($this->key($id));
        $payload = is_array($value) ? SessionPayload::fromArray($value) : null;

        if ($payload !== null && $payload->expiresAt <= $now) {
            $this->delete($id);

            return null;
        }

        return $payload;
    }

    #[\Override]
    public function prune(int $now, int $limit = 1_000): int
    {
        unset($now, $limit);

        return 0;
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    #[\Override]
    public function save(string $id, SessionPayload $payload): void
    {
        $ttl = max(1, $payload->expiresAt - time());
        if (!$this->cache->set($this->key($id), $payload->toArray(), $ttl)) {
            throw new \RuntimeException('Unable to persist the browser session in the configured cache store.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function key(string $id): string
    {
        return FoundationCacheKey::security(
            'session',
            'browser-session-cache:' . $this->prefix,
            $id,
        );
    }
}
