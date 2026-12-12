<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Mfa\MfaEnrollmentResult;
use Infocyph\Foundation\Auth\Mfa\MfaEnrollmentStoreInterface;
use Infocyph\Foundation\Auth\Mfa\MfaFactor;
use Infocyph\Foundation\Auth\Mfa\MfaFactorType;
use Infocyph\Foundation\Auth\Mfa\MfaStatus;
use Infocyph\Foundation\Auth\Mfa\RecoveryCodeServiceInterface;

final class InMemoryMfaFactorStore implements MfaEnrollmentStoreInterface
{
    /** @var array<string, MfaFactor> */
    private array $factors = [];

    /** @var array<string, true> */
    private array $removed = [];

    /** @throws \LogicException|\InvalidArgumentException|\OverflowException */
    #[\Override]
    public function activateForAccount(MfaFactor $expected, int $securityEpoch, AccountProviderInterface $accounts): bool
    {
        if (!$this->eligibleAccount($accounts, $expected->accountId, $securityEpoch)) {
            return false;
        }

        return $expected->enabled
            ? $this->findFactor($expected->accountId, $expected->id) === $expected
            : $this->compareAndSwap($expected, $expected->activated());
    }

    #[\Override]
    public function compareAndSwap(?MfaFactor $expected, MfaFactor $updated): bool
    {
        if ($expected === null) {
            if ($updated->revision !== 0 || isset($this->factors[$updated->id]) || isset($this->removed[$updated->id])) {
                return false;
            }

            $this->factors[$updated->id] = $updated;

            return true;
        }

        $current = $this->factors[$expected->id] ?? null;
        if ($current === null || !$current->matchesRevision($expected) || !$updated->isSuccessorOf($expected)) {
            return false;
        }

        $this->factors[$updated->id] = $updated;

        return true;
    }

    /** @throws \Throwable */
    #[\Override]
    public function enrollForAccount(
        MfaFactor $factor,
        int $securityEpoch,
        AccountProviderInterface $accounts,
        RecoveryCodeServiceInterface $recovery,
        int $count,
    ): MfaEnrollmentResult {
        $this->requireRecoveryOwner($recovery);
        if (!$this->eligibleAccount($accounts, $factor->accountId, $securityEpoch)) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, code: 'mfa_account_invalid');
        }
        if (!$this->compareAndSwap(null, $factor)) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, $factor, code: 'mfa_factor_conflict');
        }

        try {
            $codes = $recovery->generate($factor->accountId, $count, $securityEpoch);
        } catch (\Throwable $failure) {
            // Both built-in generators publish only after successful preparation;
            // their in-memory write path has no suspension or external callbacks.
            unset($this->factors[$factor->id]);

            throw $failure;
        }

        return new MfaEnrollmentResult(MfaStatus::ENROLLED, $factor, $codes, 'mfa_factor_enrolled');
    }

    #[\Override]
    public function findFactor(string $accountId, string $factorId): ?MfaFactor
    {
        $factor = $this->factors[$factorId] ?? null;

        return $factor !== null && $factor->id === $factorId && $factor->accountId === $accountId ? $factor : null;
    }

    #[\Override]
    public function findForAccount(string $accountId): array
    {
        return array_values(array_filter(
            $this->factors,
            static fn(MfaFactor $factor): bool => $factor->accountId === $accountId,
        ));
    }

    /** @throws \Throwable */
    #[\Override]
    public function regenerateForAccount(
        MfaFactor $expected,
        int $securityEpoch,
        AccountProviderInterface $accounts,
        RecoveryCodeServiceInterface $recovery,
        int $count,
        bool $completeRequiredEnrollment = false,
    ): MfaEnrollmentResult {
        $this->requireRecoveryOwner($recovery);
        $status = $completeRequiredEnrollment ? AccountStatus::MFA_ENROLLMENT_REQUIRED : AccountStatus::ACTIVE;
        if (!$accounts instanceof InMemoryAccountStore || !$this->eligibleAccount($accounts, $expected->accountId, $securityEpoch, $status)
            || !$expected->enabled || $expected->type === MfaFactorType::RECOVERY_CODE->value
            || $this->findFactor($expected->accountId, $expected->id) !== $expected
        ) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, code: 'mfa_recovery_unavailable');
        }

        $epoch = $completeRequiredEnrollment ? Account::nextSecurityEpoch($securityEpoch) : $securityEpoch;
        $codes = $recovery->generate($expected->accountId, $count, $epoch);
        if ($completeRequiredEnrollment) {
            $accounts->updateStatus($expected->accountId, AccountStatus::ACTIVE);
        }

        return new MfaEnrollmentResult(
            $completeRequiredEnrollment ? MfaStatus::ENROLLMENT_COMPLETED : MfaStatus::RECOVERY_CODES_REGENERATED,
            $expected,
            $codes,
            $completeRequiredEnrollment ? 'mfa_enrollment_completed' : 'mfa_recovery_regenerated',
        );
    }

    #[\Override]
    public function remove(MfaFactor $expected): bool
    {
        $current = $this->factors[$expected->id] ?? null;
        if ($current === null || !$current->matchesRevision($expected)) {
            return false;
        }

        unset($this->factors[$expected->id]);
        $this->removed[$expected->id] = true;

        return true;
    }

    /** @throws \LogicException */
    #[\Override]
    public function save(MfaFactor $factor): void
    {
        if (isset($this->factors[$factor->id]) || isset($this->removed[$factor->id])) {
            throw new \LogicException('Duplicate MFA factor identity.');
        }

        $this->factors[$factor->id] = $factor;
    }

    /** @throws \LogicException */
    private function eligibleAccount(AccountProviderInterface $accounts, string $accountId, int $securityEpoch, ?AccountStatus $requiredStatus = null): bool
    {
        if (!$accounts instanceof InMemoryAccountStore) {
            throw new \LogicException('In-memory MFA requires the in-memory account owner.');
        }
        $account = $accounts->findById($accountId);

        return $account instanceof Account && $account->id() === $accountId
            && $securityEpoch > 0 && $account->securityEpoch() === $securityEpoch
            && in_array($account->status(), $requiredStatus === null ? [AccountStatus::ACTIVE, AccountStatus::MFA_ENROLLMENT_REQUIRED] : [$requiredStatus], true);
    }

    /** @throws \LogicException */
    private function requireRecoveryOwner(RecoveryCodeServiceInterface $recovery): void
    {
        if (!$recovery instanceof InMemoryRecoveryCodeService
            && !($recovery instanceof OtpRecoveryCodeService && $recovery->usesFactorStore($this))
        ) {
            throw new \LogicException('In-memory MFA recovery requires its native recovery storage.');
        }
    }
}
