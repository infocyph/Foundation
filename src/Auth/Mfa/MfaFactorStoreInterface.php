<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

interface MfaFactorStoreInterface
{
    /**
     * @return list<MfaFactor>
     */
    public function findForAccount(string $accountId): array;

    /** Retire only the exact authorized factor at its expected revision; its identity cannot be reused. */
    public function remove(MfaFactor $expected): bool;

    /** Insert a new factor; existing factors require a revision-checked update. */
    public function save(MfaFactor $factor): void;
}
