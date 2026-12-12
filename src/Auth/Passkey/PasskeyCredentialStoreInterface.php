<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Passkey;

interface PasskeyCredentialStoreInterface
{
    public function findByCredentialId(string $credentialId): ?PasskeyCredential;

    /**
     * @return list<PasskeyCredential>
     */
    public function findForAccount(string $accountId): array;

    /** Revoke only the exact opaque credential ID, never the internal record ID. */
    public function revoke(string $credentialId): void;

    /** Insert a new credential without replacing existing or revoked identities. */
    public function save(PasskeyCredential $credential): void;

    public function updateUsage(string $credentialId, int $signCount, int $usedAt): void;
}
