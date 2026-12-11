<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Passkey;

use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;

interface PasskeyCredentialCompareAndSwapStoreInterface extends PasskeyCredentialStoreInterface
{
    /**
     * Atomically create or replace one passkey credential using its persisted revision.
     *
     * Creation is allowed only with no expected credential and revision zero.
     * An existing internal or opaque credential identity returns false.
     * Replacement succeeds only when the stored revision still matches the
     * expected credential and the update advances it by exactly one revision.
     */
    public function compareAndSwap(?PasskeyCredential $expected, PasskeyCredential $updated): bool;

    /** Apply the credential revision change only while the verified account epoch is current. */
    public function compareAndSwapForAccount(?PasskeyCredential $expected, PasskeyCredential $updated, int $securityEpoch, AccountProviderInterface $accounts): bool;
}
