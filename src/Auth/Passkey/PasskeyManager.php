<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Passkey;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutManager;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutStatus;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Notification\AuthNotifierInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;
use Infocyph\Foundation\Auth\Notification\AuthNotification;
use Infocyph\Foundation\Auth\Notification\AuthNotificationType;
use Infocyph\Foundation\Auth\Support\AuthEventRecorder;
use Infocyph\Foundation\Auth\Support\SystemClock;

final readonly class PasskeyManager
{
    public function __construct(
        private PasskeyServiceInterface $service,
        private PasskeyCredentialCompareAndSwapStoreInterface $credentials,
        private AuditEventStoreInterface $audit,
        private AuthNotifierInterface $notifier,
        private AuthIdGeneratorInterface $ids,
        private AccountProviderInterface $accounts,
        private LockoutManager $lockouts,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function finishAuthentication(PasskeyAuthenticationResult $result, array $context = []): PasskeyAuthenticationOutcome
    {
        $verification = $this->service->finishAuthentication($result);

        if ($verification->verified) {
            $persisted = $this->persistVerifiedCredential($verification);
            if ($persisted !== null) {
                return new PasskeyAuthenticationOutcome(
                    PasskeyAuthenticationStatus::INVALID,
                    verification: $persisted,
                    code: $persisted->reason ?? 'passkey_state_stale',
                    context: $context,
                );
            }

            if ($verification->accountId === null) {
                return new PasskeyAuthenticationOutcome(
                    PasskeyAuthenticationStatus::INVALID,
                    verification: $this->persistenceFailure($verification, 'passkey_account_missing'),
                    code: 'passkey_account_missing',
                    context: $context,
                );
            }

            $this->record(
                AuthEventType::PASSKEY_USED,
                $verification->accountId,
                ['credential_id' => $verification->credentialId] + $context,
            );

            return new PasskeyAuthenticationOutcome(
                PasskeyAuthenticationStatus::VERIFIED,
                verification: $verification,
                code: 'passkey_verified',
                context: $context,
            );
        }

        $code = $verification->reason ?? 'passkey_invalid';
        if ($verification->accountId !== null) {
            $lockout = $this->lockouts->recordPasskeyFailure(
                $verification->accountId,
                ['credential_id' => $verification->credentialId, 'reason' => $verification->reason] + $context,
            );

            $code = $lockout->status === LockoutStatus::LOCKED
                ? ($lockout->code ?? 'account_locked')
                : ($lockout->code ?? $code);
        }

        return new PasskeyAuthenticationOutcome(
            PasskeyAuthenticationStatus::INVALID,
            verification: $verification,
            code: $code,
            context: $context,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public function finishRegistration(PasskeyRegistrationResult $result, AccountInterface $account, array $context = []): PasskeyRegistrationOutcome
    {
        if ($result->accountId !== $account->id() || !$this->registrationAccountIsCurrent($account)) {
            return new PasskeyRegistrationOutcome(PasskeyRegistrationStatus::INVALID, code: 'passkey_account_ineligible', context: $context);
        }

        $credential = $this->service->finishRegistration($result, $account);
        if ($credential->accountId !== $account->id()
            || !$this->credentials->compareAndSwapForAccount(null, $credential, $account->securityEpoch(), $this->accounts)
        ) {
            return new PasskeyRegistrationOutcome(
                PasskeyRegistrationStatus::INVALID,
                credential: $credential,
                code: 'passkey_credential_conflict',
                context: $context,
            );
        }

        $metadata = [
            'passkey_id' => $credential->id,
            'credential_id' => $credential->credentialId,
        ] + $context;
        $this->record(
            AuthEventType::PASSKEY_REGISTERED,
            $credential->accountId,
            $metadata,
            AuthEventSeverity::NOTICE,
        );
        $this->notifier->send(new AuthNotification(
            AuthNotificationType::PASSKEY_REGISTERED,
            $credential->accountId,
            $metadata,
        ));

        return new PasskeyRegistrationOutcome(
            PasskeyRegistrationStatus::REGISTERED,
            credential: $credential,
            code: 'passkey_registered',
            context: $context,
        );
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function revokeCredential(string $accountId, string $credentialId, array $context = []): void
    {
        $matches = array_values(array_filter(
            $this->credentials->findForAccount($accountId),
            static fn(PasskeyCredential $candidate): bool => $candidate->accountId === $accountId
                && !$candidate->isRevoked() && ($candidate->id === $credentialId || $candidate->credentialId === $credentialId),
        ));
        if (count($matches) !== 1) {
            throw new \InvalidArgumentException('Passkey credential does not uniquely belong to the requested account.');
        }
        $credential = $matches[0];
        if (!$this->credentials->compareAndSwap($credential, $credential->revokedAt($this->clock->now()))) {
            throw new \RuntimeException('Passkey credential changed concurrently during revocation.');
        }

        $this->record(
            AuthEventType::PASSKEY_REMOVED,
            $accountId,
            ['credential_id' => $credentialId] + $context,
            AuthEventSeverity::NOTICE,
        );
        $this->notifier->send(new AuthNotification(
            AuthNotificationType::PASSKEY_REMOVED,
            $accountId,
            ['credential_id' => $credentialId] + $context,
        ));
    }

    /**
     * @param array<string, mixed> $context
     */
    public function startAuthentication(?string $accountId = null, array $context = []): PasskeyAuthenticationOutcome
    {
        $challenge = $this->service->startAuthentication($accountId);

        return new PasskeyAuthenticationOutcome(
            PasskeyAuthenticationStatus::STARTED,
            $challenge,
            code: 'passkey_authentication_started',
            context: $context,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public function startRegistration(AccountInterface $account, array $context = []): PasskeyRegistrationOutcome
    {
        if (!$this->registrationAccountIsCurrent($account)) {
            return new PasskeyRegistrationOutcome(PasskeyRegistrationStatus::INVALID, code: 'passkey_account_ineligible', context: $context);
        }

        $challenge = $this->service->startRegistration($account);

        return new PasskeyRegistrationOutcome(
            PasskeyRegistrationStatus::STARTED,
            $challenge,
            code: 'passkey_registration_started',
            context: $context,
        );
    }

    private function persistenceFailure(
        PasskeyVerificationResult $verification,
        string $reason,
    ): PasskeyVerificationResult {
        return new PasskeyVerificationResult(
            false,
            accountId: $verification->accountId,
            credentialId: $verification->credentialId,
            reason: $reason,
            context: $verification->context,
            expectedRevision: $verification->expectedRevision,
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    private function persistVerifiedCredential(PasskeyVerificationResult $verification): ?PasskeyVerificationResult
    {
        if (
            $verification->credentialId === null
            || $verification->credentialRecordJson === null
            || $verification->expectedRevision === null
            || $verification->securityEpoch === null || $verification->securityEpoch < 1
            || $verification->accountId === null
        ) {
            return $this->persistenceFailure($verification, 'passkey_state_invalid');
        }

        $expected = $this->credentials->findByCredentialId($verification->credentialId);
        if (
            !$expected instanceof PasskeyCredential
            || $expected->revision !== $verification->expectedRevision
            || $expected->credentialId !== $verification->credentialId
            || $expected->accountId !== $verification->accountId
        ) {
            return $this->persistenceFailure($verification, 'passkey_state_stale');
        }

        $updated = $expected->withCredentialRecord(
            $verification->credentialRecordJson,
            $this->clock->now(),
            $verification->signCount,
        );

        return $this->credentials->compareAndSwapForAccount($expected, $updated, $verification->securityEpoch, $this->accounts, $this->lockouts->store())
            ? null
            : $this->persistenceFailure($verification, 'passkey_state_stale');
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function record(
        AuthEventType $type,
        string $accountId,
        array $metadata = [],
        AuthEventSeverity $severity = AuthEventSeverity::INFO,
    ): void {
        AuthEventRecorder::record(
            $this->audit,
            $this->ids,
            $this->clock,
            $type,
            $accountId,
            metadata: $metadata,
            severity: $severity,
        );
    }

    private function registrationAccountIsCurrent(AccountInterface $expected): bool
    {
        $account = $this->accounts->findById($expected->id());

        return $expected->status() === AccountStatus::ACTIVE && $expected->securityEpoch() > 0
            && $account !== null && $account->id() === $expected->id()
            && $account->status() === AccountStatus::ACTIVE && $account->securityEpoch() === $expected->securityEpoch();
    }
}
