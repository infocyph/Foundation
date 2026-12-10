<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

interface MfaFactorCompareAndSwapStoreInterface extends MfaFactorStoreInterface
{
    /**
     * Atomically create or replace one factor using its persisted revision.
     * Creation is allowed only when no expected factor is supplied and the new
     * factor starts at revision zero. Replacement succeeds only when the stored
     * revision and exact ID, account, type and creation time match the expected
     * factor. Replacement preserves these immutable fields and advances the
     * revision by exactly one.
     *
     * @param MfaFactor|null $expected Persisted factor expected before the write.
     * @param MfaFactor $updated Replacement factor to persist.
     */
    public function compareAndSwap(?MfaFactor $expected, MfaFactor $updated): bool;

    /** Retrieve one factor belonging to the exact account and factor identity. */
    public function findFactor(string $accountId, string $factorId): ?MfaFactor;
}
