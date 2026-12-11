<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Contract\Storage;

use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord;

interface RefreshTokenStoreInterface
{
    /** Atomically accept an unchanged active refresh credential against its account and family. */
    public function accept(RefreshTokenRecord $expected, AccountProviderInterface $accounts): bool;

    public function find(string $tokenId): ?RefreshTokenRecord;

    public function revokeFamily(string $familyId): void;

    public function rotate(string $tokenId, RefreshTokenRecord $replacement): void;

    /** With an account owner, enforce its authoritative epoch atomically; null is storage-only. */
    public function rotateIfActive(RefreshTokenRecord $current, RefreshTokenRecord $replacement, ?AccountProviderInterface $accounts = null): bool;

    /** Insert a new token; never replace an existing identity or terminal state. */
    public function save(RefreshTokenRecord $record): void;

    /** Issue only while the authoritative account is eligible at the supplied credential epoch. */
    public function saveForAccount(RefreshTokenRecord $record, AccountProviderInterface $accounts): bool;

    public function wasFamilyRevoked(string $familyId): bool;
}
