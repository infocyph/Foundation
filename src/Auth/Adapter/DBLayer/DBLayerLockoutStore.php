<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutResult;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutStatus;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutReason;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;

final readonly class DBLayerLockoutStore extends ClockedDBLayerStore implements LockoutStoreInterface
{
    /** @throws \Throwable */
    #[\Override]
    public function allowsAuthentication(AccountProviderInterface $accounts, string $accountId, int $securityEpoch): bool
    {
        $connection = $this->accountConnection($accounts);
        if ($connection->transactionLevel() !== 0) {
            throw new \LogicException('Authentication admission requires a fresh owning transaction.');
        }

        return $connection->transaction(fn(Connection $connection): bool => $this->lockEligibleAccount($connection, $accountId, $securityEpoch)
            && !$this->isLocked($accountId, true), 3) === true;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function isLocked(string $accountId, bool $forUpdate = false): bool
    {
        $query = $this->query('lockouts')->where('account_id', '=', $accountId);
        $row = ($forUpdate ? $this->mutationQuery($query) : $query)->first();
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
    public function lock(string $accountId, LockoutReason $reason, ?int $until = null): LockoutResult
    {
        $connection = $this->connection();
        if ($connection->transactionLevel() !== 0) {
            throw new \LogicException('Lockout mutation requires a fresh owning transaction.');
        }
        $result = $connection->transaction(function (Connection $connection) use ($accountId, $reason, $until): LockoutResult {
            if ($this->lockBudget($connection, $accountId) === null) {
                throw new \RuntimeException('Lockout account identity conflicts with another exact account.');
            }

            return $this->persistRestriction($connection, $accountId, $reason, $until);
        }, 3);
        if (!$result instanceof LockoutResult) {
            throw new \LogicException('Unexpected lockout transaction result.');
        }

        return $result;
    }

    /** @throws \Throwable */
    #[\Override]
    public function recordFailure(string $accountId, LockoutReason $reason, LockoutConfig $config): LockoutResult
    {
        [$purpose, $threshold] = $config->failurePolicy($reason);
        $connection = $this->connection();
        if ($connection->transactionLevel() !== 0) {
            throw new \LogicException('Lockout mutation requires a fresh owning transaction.');
        }

        $result = $connection->transaction(function (Connection $connection) use ($accountId, $reason, $config, $purpose, $threshold): LockoutResult {
            $row = $this->lockBudget($connection, $accountId);
            if ($row === null) {
                throw new \RuntimeException('Lockout account identity conflicts with another exact account.');
            }

            $now = $this->now();
            if ($now > PHP_INT_MAX - max($config->windowSeconds, $config->lockSeconds)) {
                throw new \InvalidArgumentException('Authentication failure deadline exceeds the integer range.');
            }
            $attempts = $this->incrementBudget($connection, $accountId, $row, $purpose, $now, $config->windowSeconds);
            if ($attempts < $threshold) {
                return new LockoutResult(LockoutStatus::FAILURE_RECORDED, $accountId, $reason, attempts: $attempts, code: $purpose . '_failure_recorded');
            }

            $effective = $this->persistRestriction($connection, $accountId, $reason, $now + $config->lockSeconds);

            return new LockoutResult($effective->status, $accountId, $effective->reason, $effective->lockedUntil, $attempts, $effective->code);
        }, 3);
        if (!$result instanceof LockoutResult) {
            throw new \LogicException('Unexpected lockout transaction result.');
        }

        return $result;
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
        $connection = $this->connection();
        if ($connection->transactionLevel() !== 0) {
            throw new \LogicException('Lockout mutation requires a fresh owning transaction.');
        }
        $connection->transaction(function (Connection $connection) use ($accountId): void {
            if ($this->lockBudget($connection, $accountId) === null) {
                return;
            }
            $query = $connection->table($this->table('lockouts'))->where('account_id', '=', $accountId);
            $row = $this->mutationQuery($query->cloneBuilder()->addSelectAs('account_id', 'account_id'))->first();
            if ($row !== null && ($row['account_id'] ?? null) === $accountId && $query->delete() !== 1) {
                throw new \RuntimeException('Required lockout restriction was not removed.');
            }
            if ($connection->table($this->table('lockoutBudgets'))->where('account_id', '=', $accountId)->delete() !== 1) {
                throw new \RuntimeException('Required lockout failure budgets were not removed.');
            }
        }, 3);
    }

    /**
     * @param array<string, mixed> $row
     * @throws \Throwable
     */
    private function incrementBudget(Connection $connection, string $accountId, array $row, string $purpose, int $now, int $window): int
    {
        $countColumn = $purpose . '_count';
        $untilColumn = $purpose . '_until';
        $until = $this->intOrNull($row[$untilColumn] ?? null);
        $count = $until !== null && $until > $now ? $this->int($row[$countColumn] ?? null) : 0;
        if ($count < 0 || $count === PHP_INT_MAX) {
            throw new \RuntimeException('Invalid or exhausted authentication failure budget.');
        }
        $until = $until !== null && $until > $now ? $until : $now + $window;
        $attempts = $count + 1;
        if ($connection->table($this->table('lockoutBudgets'))->where('account_id', '=', $accountId)->update([
            $countColumn => $attempts,
            $untilColumn => $until,
            'expires_at' => max($until, $this->int($row['expires_at'] ?? null)),
        ]) !== 1) {
            throw new \RuntimeException('Required lockout failure budget was not updated.');
        }

        return $attempts;
    }

    /** @throws \Throwable */
    private function lockAccountIdentity(Connection $connection, string $accountId): bool
    {
        $row = $this->mutationQuery($connection->table($this->table('accounts'))->where('id', '=', $accountId)
            ->addSelectAs('id', 'id'))->first();

        return $row === null || ($row['id'] ?? null) === $accountId;
    }

    /**
     * @return array<string, mixed>|null
     * @throws \Throwable
     */
    private function lockBudget(Connection $connection, string $accountId): ?array
    {
        if (!$this->lockAccountIdentity($connection, $accountId)) {
            return null;
        }
        $table = $this->table('lockoutBudgets');
        $connection->table($table)->insertIfAbsentAny(['account_id' => $accountId]);
        $row = $this->mutationQuery($connection->table($table)->where('account_id', '=', $accountId))->first();
        if ($row === null) {
            throw new \RuntimeException('Required lockout failure budget was not claimed.');
        }

        return ($row['account_id'] ?? null) === $accountId ? $row : null;
    }

    /** @throws \Throwable */
    private function persistRestriction(Connection $connection, string $accountId, LockoutReason $reason, ?int $until): LockoutResult
    {
        $record = [
            'account_id' => $accountId,
            'reason' => $reason->value,
            'until_at' => $until,
        ];
        $table = $this->table('lockouts');
        if ($connection->table($table)->insertIfAbsentAny($record)) {
            return new LockoutResult(LockoutStatus::LOCKED, $accountId, $reason, $until, code: 'account_locked');
        }

        $query = $connection->table($table)->where('account_id', '=', $accountId);
        $row = $this->mutationQuery($query->cloneBuilder())->first();
        if ($row === null || ($row['account_id'] ?? null) !== $accountId) {
            throw new \RuntimeException('Lockout record conflicts with another exact account.');
        }

        $current = $this->intOrNull($row['until_at'] ?? null);
        if ($current === null || ($until !== null && $until <= $current)) {
            $storedReason = LockoutReason::from($this->string($row['reason'] ?? null));

            return new LockoutResult(LockoutStatus::LOCKED, $accountId, $storedReason, $current, code: 'account_locked');
        }

        if ($query->update(['reason' => $reason->value, 'until_at' => $until]) !== 1) {
            throw new \RuntimeException('Required lockout restriction was not updated.');
        }

        return new LockoutResult(LockoutStatus::LOCKED, $accountId, $reason, $until, code: 'account_locked');
    }
}
