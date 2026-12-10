<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutReason;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;

final readonly class DBLayerLockoutStore extends ClockedDBLayerStore implements LockoutStoreInterface
{
    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function isLocked(string $accountId): bool
    {
        $row = $this->query('lockouts')->where('account_id', '=', $accountId)->first();
        if ($row === null || ($row['account_id'] ?? null) !== $accountId) {
            return false;
        }

        $until = $this->intOrNull($row['until_at'] ?? null);

        return $until === null || $until > $this->now();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function lock(string $accountId, LockoutReason $reason, ?int $until = null): void
    {
        $this->upsertRecord('lockouts', 'account_id', [
            'account_id' => $accountId,
            'reason' => $reason->value,
            'until_at' => $until,
        ]);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function unlock(string $accountId): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($accountId): void {
            $query = $connection->table($this->table('lockouts'))->where('account_id', '=', $accountId);
            $row = $query->cloneBuilder()->addSelectAs('account_id', 'account_id')->lockForUpdate()->first();
            if ($row !== null && ($row['account_id'] ?? null) === $accountId) {
                $query->delete();
            }
        }, 3);
    }
}
