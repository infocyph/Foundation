<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Storage;

use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;

interface SessionStoreInterface
{
    /** Accept a live session against its authoritative account and update usage atomically. */
    public function accept(string $sessionId, int $now, AccountProviderInterface $accounts): ?AuthSession;

    /** Insert a record inside an already authorized persistence boundary. */
    public function create(AuthSession $session): void;

    /** Insert only while the authoritative account is eligible and the credential epoch matches. */
    public function createForAccount(AuthSession $session, AccountProviderInterface $accounts): bool;

    public function find(string $sessionId): ?AuthSession;

    public function revoke(string $sessionId): void;

    public function revokeAllForAccount(string $accountId, ?string $exceptSessionId = null): void;

    /** Atomically replace a live session while its account epoch and credential remain authoritative. */
    public function rotate(AuthSession $current, AuthSession $replacement, int $now, AccountProviderInterface $accounts): bool;

    /** Return the authoritative live session with monotonic usage, or null. */
    public function touch(string $sessionId, int $lastSeenAt): ?AuthSession;
}
