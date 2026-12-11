<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Account\AccountStatus;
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

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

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

    #[\Override]
    public function unlock(string $accountId): void
    {
        unset($this->locks[$accountId]);
    }
}
