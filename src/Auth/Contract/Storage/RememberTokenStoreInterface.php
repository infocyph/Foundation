<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Storage;

use Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord;

interface RememberTokenStoreInterface
{
    public function find(string $recordId): ?RememberTokenRecord;

    public function findBySelector(string $selector): ?RememberTokenRecord;

    /** Return the authoritative active token after recording use, or null if no longer active. */
    public function markUsed(RememberTokenRecord $expected, int $usedAt, ?AccountProviderInterface $accounts = null): ?RememberTokenRecord;

    public function revokeFamily(string $familyId): void;

    public function rotate(string $recordId, RememberTokenRecord $replacement): void;

    /** With an account owner, enforce its authoritative epoch atomically; null is storage-only. */
    public function rotateIfActive(RememberTokenRecord $current, RememberTokenRecord $replacement, ?AccountProviderInterface $accounts = null): bool;

    /** Insert a new token; never replace an existing identity or terminal state. */
    public function save(RememberTokenRecord $record): void;

    /** Issue only while the authoritative account is eligible at the supplied credential epoch. */
    public function saveForAccount(RememberTokenRecord $record, AccountProviderInterface $accounts): bool;

    public function wasFamilyRevoked(string $familyId): bool;
}
