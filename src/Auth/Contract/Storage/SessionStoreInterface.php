<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Storage;

use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;

interface SessionStoreInterface
{
    /** Accept a live session against its authoritative account and update usage atomically. */
    public function accept(string $sessionId, int $now, AccountProviderInterface $accounts): ?AuthSession;

    public function create(AuthSession $session): void;

    public function find(string $sessionId): ?AuthSession;

    public function revoke(string $sessionId): void;

    public function revokeAllForAccount(string $accountId, ?string $exceptSessionId = null): void;

    /** Atomically replace an unchanged, live session; return false after revocation or contention. */
    public function rotate(AuthSession $current, AuthSession $replacement, int $now): bool;

    /** Return the authoritative live session with monotonic usage, or null. */
    public function touch(string $sessionId, int $lastSeenAt): ?AuthSession;
}
