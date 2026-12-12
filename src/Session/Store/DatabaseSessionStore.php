<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Session\Store;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Session\SessionPayload;
use Infocyph\Foundation\Session\SessionStoreInterface;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class DatabaseSessionStore implements SessionStoreInterface
{
    public function __construct(
        private Connection $connection,
        private string $table = 'sessions',
    ) {}

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    #[\Override]
    public function delete(string $id): void
    {
        $this->connection->table($this->table)->where('id', '=', $id)->delete();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    #[\Override]
    public function load(string $id, int $now): ?SessionPayload
    {
        $row = $this->connection->table($this->table)->where('id', '=', $id)->first();
        if ($row === null) {
            return null;
        }

        $expiresAt = ValueNormalizer::unsignedInt($row['expires_at'] ?? null);
        $payload = $row['payload'] ?? null;
        if ($expiresAt === null || !is_string($payload)) {
            $this->delete($id);

            return null;
        }
        if ($expiresAt <= $now) {
            $this->delete($id);

            return null;
        }

        $decoded = SessionPayload::fromJson($payload);
        if ($decoded === null) {
            $this->delete($id);

            return null;
        }

        return $decoded->expiresAt === $expiresAt ? $decoded : null;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    #[\Override]
    public function prune(int $now, int $limit = 1_000): int
    {
        if ($limit <= 0) {
            return 0;
        }

        $ids = $this->connection->table($this->table)
            ->where('expires_at', '<=', $now)
            ->limit($limit)
            ->pluck('id');
        $normalized = [];
        foreach ($ids as $id) {
            if (is_string($id) && $id !== '') {
                $normalized[] = $id;
            }
        }

        return $normalized === []
            ? 0
            : $this->connection->table($this->table)
                ->whereIn('id', $normalized)
                ->where('expires_at', '<=', $now)
                ->delete();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    #[\Override]
    public function save(string $id, SessionPayload $payload): void
    {
        $this->connection->table($this->table)->upsert([
            'id' => $id,
            'payload' => $payload->toJson(),
            'expires_at' => $payload->expiresAt,
        ], ['id'], ['payload', 'expires_at']);
    }
}
