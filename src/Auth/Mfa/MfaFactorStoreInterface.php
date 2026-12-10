<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

interface MfaFactorStoreInterface
{
    /**
     * @return list<MfaFactor>
     */
    public function findForAccount(string $accountId): array;

    public function remove(string $factorId): void;

    /** Insert a new factor; existing factors require a revision-checked update. */
    public function save(MfaFactor $factor): void;
}
