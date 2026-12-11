<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutResult;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutStatus;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutReason;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;

final class InMemoryLockoutStore implements LockoutStoreInterface
{
    /**
     * @var array<string, array{reason: LockoutReason, until: int|null}>
     */
    private array $locks = [];

    private readonly InMemoryCounterStore $budgets;

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
        $this->budgets = new InMemoryCounterStore($clock);
    }

    /** @throws \LogicException */
    #[\Override]
    public function allowsAuthentication(AccountProviderInterface $accounts, string $accountId, int $securityEpoch): bool
    {
        if (!$accounts instanceof InMemoryAccountStore) {
            throw new \LogicException('In-memory authentication admission requires the in-memory account owner.');
        }
        $account = $accounts->findById($accountId);

        return $account !== null && $account->id() === $accountId && $account->status() === AccountStatus::ACTIVE
            && $securityEpoch > 0 && $account->securityEpoch() === $securityEpoch && !$this->isLocked($accountId);
    }

    #[\Override]
    public function isLocked(string $accountId): bool
    {
        $lock = $this->locks[$accountId] ?? null;

        if ($lock === null) {
            return false;
        }

        if ($lock['until'] !== null && $lock['until'] <= $this->clock->now()) {
            unset($this->locks[$accountId]);

            return false;
        }

        return true;
    }

    #[\Override]
    public function lock(string $accountId, LockoutReason $reason, ?int $until = null): LockoutResult
    {
        $current = $this->locks[$accountId] ?? null;
        if ($current !== null && ($current['until'] === null || ($until !== null && $until <= $current['until']))) {
            return new LockoutResult(LockoutStatus::LOCKED, $accountId, $current['reason'], $current['until'], code: 'account_locked');
        }

        $this->locks[$accountId] = ['reason' => $reason, 'until' => $until];

        return new LockoutResult(LockoutStatus::LOCKED, $accountId, $reason, $until, code: 'account_locked');
    }

    /** @throws \InvalidArgumentException */
    #[\Override]
    public function recordFailure(string $accountId, LockoutReason $reason, LockoutConfig $config): LockoutResult
    {
        [$purpose, $threshold] = $config->failurePolicy($reason);
        $now = $this->clock->now();
        if ($now > PHP_INT_MAX - max($config->windowSeconds, $config->lockSeconds)) {
            throw new \InvalidArgumentException('Authentication failure deadline exceeds the integer range.');
        }
        $attempts = $this->budgets->increment($purpose . ':' . $accountId, ttlSeconds: $config->windowSeconds);
        if ($attempts < $threshold) {
            return new LockoutResult(LockoutStatus::FAILURE_RECORDED, $accountId, $reason, attempts: $attempts, code: $purpose . '_failure_recorded');
        }

        $effective = $this->lock($accountId, $reason, $now + $config->lockSeconds);

        return new LockoutResult($effective->status, $accountId, $effective->reason, $effective->lockedUntil, $attempts, $effective->code);
    }

    #[\Override]
    public function unlock(string $accountId): void
    {
        foreach (['login', 'mfa', 'passkey'] as $purpose) {
            $this->budgets->reset($purpose . ':' . $accountId);
        }
        unset($this->locks[$accountId]);
    }
}
