<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;

/** Account-authoritative enrollment and activation persistence boundary. */
interface MfaEnrollmentStoreInterface extends MfaFactorCompareAndSwapStoreInterface
{
    /** Revalidate the account epoch and activate the exact expected factor revision. */
    public function activateForAccount(MfaFactor $expected, int $securityEpoch, AccountProviderInterface $accounts): bool;

    /** Publish a primary factor and its recovery generation together, or leave both unchanged. */
    public function enrollForAccount(
        MfaFactor $factor,
        int $securityEpoch,
        AccountProviderInterface $accounts,
        RecoveryCodeServiceInterface $recovery,
        int $count,
    ): MfaEnrollmentResult;

    /** Replace recovery codes for an active account, or explicitly complete required enrollment at a new epoch. */
    public function regenerateForAccount(
        MfaFactor $expected,
        int $securityEpoch,
        AccountProviderInterface $accounts,
        RecoveryCodeServiceInterface $recovery,
        int $count,
        bool $completeRequiredEnrollment = false,
    ): MfaEnrollmentResult;
}
