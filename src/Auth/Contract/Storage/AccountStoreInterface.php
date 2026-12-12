<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Storage;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;

interface AccountStoreInterface
{
    /**
     * Revalidate the verified account snapshot and atomically persist its session
     * and optional password rehash, only when the authoritative login lockout
     * is inactive. Reject incompatible persistence owners.
     */
    public function commitLogin(AccountInterface $expected, AuthSession $session, SessionStoreInterface $sessions, LockoutStoreInterface $locks, ?string $rehash = null): bool;

    /** Replace a password only if the previously verified credential and security epoch are still authoritative. */
    public function compareAndSwapPasswordHash(string $accountId, string $expectedHash, string $passwordHash, int $expectedEpoch): bool;

    /** Create a new account without overwriting an existing ID or identifier. */
    public function createIfAbsent(AccountInterface $account): bool;

    public function markVerified(string $accountId, int $verifiedAt): void;

    /**
     * Atomically mark an account verified only while its authoritative
     * identifier/metadata email still matches the issued destination.
     */
    public function markVerifiedForEmail(string $accountId, string $email, int $verifiedAt): bool;

    public function save(AccountInterface $account): void;

    /**
     * @param array<string, mixed> $metadata
     */
    public function updateMetadata(string $accountId, array $metadata): void;

    public function updatePasswordHash(string $accountId, string $passwordHash): void;

    public function updateStatus(string $accountId, AccountStatus $status): void;
}
