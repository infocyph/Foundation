<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Storage;

use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutResult;

interface LockoutStoreInterface
{
    /** Accept new authentication only at the current active account epoch and inactive lockout. */
    public function allowsAuthentication(AccountProviderInterface $accounts, string $accountId, int $securityEpoch): bool;

    public function isLocked(string $accountId): bool;

    /** Retain the longest restriction in an owning mutation; return its effective reason and deadline (null is indefinite). */
    public function lock(string $accountId, LockoutReason $reason, ?int $until = null): LockoutResult;

    public function unlock(string $accountId): void;
}
