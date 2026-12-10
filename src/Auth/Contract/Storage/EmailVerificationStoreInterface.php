<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Storage;

use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationRequest;

interface EmailVerificationStoreInterface
{
    public function consume(string $requestId): void;

    /** @param callable():void $apply Transactional account mutation; may retry on database contention. */
    public function consumeAndApply(string $requestId, callable $apply): bool;

    public function find(string $requestId): ?EmailVerificationRequest;

    /** Insert a new request; reject duplicate identities without replacing consumed state. */
    public function save(EmailVerificationRequest $request): void;
}
