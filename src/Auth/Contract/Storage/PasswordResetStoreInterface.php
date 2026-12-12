<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Storage;

use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetRequest;

interface PasswordResetStoreInterface
{
    public function consume(string $requestId): void;

    /** @param callable():void $apply Transactional account mutation; may retry on database contention. */
    public function consumeAndApply(string $requestId, callable $apply): bool;

    /** Consume the original request and replace the password atomically at its issued account epoch. */
    public function consumeAtEpoch(PasswordResetRequest $request, int $epoch, string $passwordHash, AccountProviderInterface $accounts): bool;

    public function find(string $requestId): ?PasswordResetRequest;

    /** Insert a new request; reject duplicate identities without replacing consumed state. */
    public function save(PasswordResetRequest $request): void;

    public function wasConsumed(string $requestId): bool;
}
