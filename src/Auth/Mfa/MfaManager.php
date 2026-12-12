<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerMfaFactorStore;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService;
use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutManager;
use Infocyph\Foundation\Auth\Authentication\Lockout\LockoutStatus;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Contract\Cache\TtlStoreInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Notification\AuthNotifierInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Notification\AuthNotification;
use Infocyph\Foundation\Auth\Notification\AuthNotificationType;
use Infocyph\Foundation\Auth\Support\AuthEventRecorder;
use Infocyph\Foundation\Auth\Support\SystemClock;

final readonly class MfaManager
{
    public function __construct(
        private MfaFactorCompareAndSwapStoreInterface $factors,
        private MfaVerifierInterface $verifier,
        private RecoveryCodeServiceInterface $recoveryCodes,
        private TtlStoreInterface $ttl,
        private AuditEventStoreInterface $audit,
        private AuthNotifierInterface $notifier,
        private AuthIdGeneratorInterface $ids,
        private AccountProviderInterface $accounts,
        private SessionStoreInterface $sessions,
        private LockoutManager $lockouts,
        private int $challengeTtlSeconds = 300,
        private int $satisfiedTtlSeconds = 900,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @param array<string, mixed> $context
     * @throws \Throwable
     */
    public function activateFactor(string $accountId, string $factorId, array $context = [], ?int $expectedRevision = null, ?int $expectedEpoch = null): MfaEnrollmentResult
    {
        $epoch = $this->enrollmentEpoch($accountId);
        if ($epoch === null || ($expectedEpoch !== null && $epoch !== $expectedEpoch)) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, code: 'mfa_account_invalid', context: $context);
        }
        $factor = $this->ownedFactor($accountId, $factorId);

        if ($factor === null) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, code: 'mfa_factor_not_found', context: $context);
        }
        if ($expectedRevision !== null && $factor->revision !== $expectedRevision) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, $factor, code: 'mfa_factor_conflict', context: $context);
        }
        if (!$this->isPrimaryFactor($factor)) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, $factor, code: 'mfa_factor_not_activatable', context: $context);
        }
        $enabledFactor = $factor->enabled ? $factor : $factor->activated();
        if (!$this->activateForEpoch($factor, $enabledFactor, $epoch)) {
            return new MfaEnrollmentResult(
                MfaStatus::INVALID,
                $factor,
                code: 'mfa_factor_conflict',
                context: $context,
            );
        }

        return new MfaEnrollmentResult(
            MfaStatus::ACTIVATED,
            $enabledFactor,
            code: $factor->enabled ? 'mfa_factor_already_active' : 'mfa_factor_activated',
            context: $context,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     * @throws \Throwable
     */
    public function enrollFactor(
        string $accountId,
        MfaFactorType|string $type,
        string $label,
        array $metadata = [],
        bool $enabled = false,
        int $recoveryCodeCount = 0,
    ): MfaEnrollmentResult {
        if ($accountId === '' || $recoveryCodeCount > 100) {
            throw new \InvalidArgumentException('Invalid MFA account identity or recovery code count.');
        }

        $securityEpoch = $this->enrollmentEpoch($accountId);
        if ($securityEpoch === null) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, code: 'mfa_account_invalid');
        }
        $resolvedType = $type instanceof MfaFactorType ? $type->value : $type;
        $safeContext = $this->safeEnrollmentContext($metadata);
        if ($resolvedType === MfaFactorType::RECOVERY_CODE->value) {
            return new MfaEnrollmentResult(
                MfaStatus::INVALID,
                code: 'mfa_recovery_factor_managed_internally',
                context: $safeContext,
            );
        }

        $factor = new MfaFactor(
            id: $this->ids->challengeId(),
            accountId: $accountId,
            type: $resolvedType,
            label: $label,
            enabled: $enabled,
            createdAt: $this->clock->now(),
            metadata: $metadata,
        );

        $enrollment = $this->persistEnrollment($factor, $securityEpoch, $recoveryCodeCount);
        if (!$enrollment->successful()) {
            return new MfaEnrollmentResult(
                $enrollment->status,
                $enrollment->factor,
                code: $enrollment->code,
                context: $safeContext,
            );
        }

        $this->record(
            AuthEventType::MFA_ENROLLED,
            $accountId,
            ['factor_id' => $factor->id, 'factor_type' => $factor->type] + $safeContext,
            AuthEventSeverity::NOTICE,
        );

        return new MfaEnrollmentResult(
            MfaStatus::ENROLLED,
            $factor,
            $enrollment->recoveryCodes,
            'mfa_factor_enrolled',
            $safeContext,
        );
    }

    /** @internal Capture the eligible account epoch before native enrollment proof verification. */
    public function enrollmentEpoch(string $accountId): ?int
    {
        $account = $this->accounts->findById($accountId);

        return $account !== null && $account->id() === $accountId && $account->securityEpoch() > 0
            && in_array($account->status(), [AccountStatus::ACTIVE, AccountStatus::MFA_ENROLLMENT_REQUIRED], true)
            ? $account->securityEpoch() : null;
    }

    public function isSatisfied(AuthSession $session): bool
    {
        return $this->acceptedEpoch($session->accountId, $session) !== null
            && $this->ttl->get($this->satisfiedKey($session), false) === true;
    }

    /** @param array<string, mixed> $context */
    public function issueChallenge(
        string $accountId,
        MfaChallengePurpose|string $purpose = MfaChallengePurpose::LOGIN,
        ?string $factorId = null,
        array $context = [],
        ?AuthSession $session = null,
    ): MfaChallengeResult {
        $epoch = $this->acceptedEpoch($accountId, $session);
        if ($epoch === null || $this->lockouts->isLocked($accountId)) {
            return new MfaChallengeResult(MfaStatus::INVALID, code: 'mfa_account_invalid', context: $context);
        }
        $factor = $factorId !== null ? $this->ownedFactor($accountId, $factorId) : $this->firstEnabledFactor($accountId);

        if ($factor === null || !$this->isPrimaryFactor($factor) || !$factor->enabled) {
            return new MfaChallengeResult(MfaStatus::INVALID, code: 'mfa_factor_not_available', context: $context);
        }

        $now = $this->clock->now();
        $challenge = new MfaChallenge(
            id: $this->ids->challengeId(),
            accountId: $accountId,
            factorId: $factor->id,
            purpose: $purpose instanceof MfaChallengePurpose ? $purpose->value : $purpose,
            issuedAt: $now,
            expiresAt: $now + $this->challengeTtlSeconds,
            metadata: $context,
            securityEpoch: $epoch,
            sessionBinding: $session === null ? null : $this->sessionBinding($session),
        );

        $this->ttl->put($this->challengeKey($challenge->id), $challenge->toArray(), $this->challengeTtlSeconds);
        $this->record(
            AuthEventType::MFA_CHALLENGED,
            $accountId,
            ['challenge_id' => $challenge->id, 'factor_id' => $factor->id] + $context,
        );
        $this->notifier->send(new AuthNotification(
            AuthNotificationType::MFA_CHALLENGE_REQUESTED,
            $accountId,
            ['challenge_id' => $challenge->id, 'factor_id' => $factor->id, 'purpose' => $challenge->purpose] + $context,
        ));

        return new MfaChallengeResult(
            MfaStatus::CHALLENGE_ISSUED,
            $challenge,
            factor: $factor,
            code: 'mfa_challenge_issued',
            context: $context,
        );
    }

    /** @param array<string, mixed> $context */
    public function removeFactor(string $accountId, string $factorId, array $context = []): MfaEnrollmentResult
    {
        $factor = $this->ownedFactor($accountId, $factorId);

        if ($factor === null) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, code: 'mfa_factor_not_found', context: $context);
        }
        if (!$this->isPrimaryFactor($factor)) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, $factor, code: 'mfa_factor_not_removable', context: $context);
        }

        if (!$this->factors->remove($factor)) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, $factor, code: 'mfa_factor_conflict', context: $context);
        }

        $this->record(
            AuthEventType::MFA_DISABLED,
            $accountId,
            ['factor_id' => $factorId] + $context,
            AuthEventSeverity::NOTICE,
        );

        return new MfaEnrollmentResult(MfaStatus::REMOVED, $factor, code: 'mfa_factor_removed', context: $context);
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    public function verifyChallenge(
        string $challengeId,
        #[\SensitiveParameter]
        string $code,
        array $context = [],
        ?AuthSession $session = null,
    ): MfaChallengeResult {
        $challenge = $this->challenge($this->ttl->get($this->challengeKey($challengeId)));

        if (!$challenge instanceof MfaChallenge || $challenge->id !== $challengeId) {
            return new MfaChallengeResult(MfaStatus::INVALID, code: 'mfa_challenge_not_found', context: $context);
        }

        if ($challenge->isExpiredAt($this->clock->now())) {
            $this->ttl->delete($this->challengeKey($challengeId));

            return new MfaChallengeResult(MfaStatus::EXPIRED, $challenge, code: 'mfa_challenge_expired', context: $context);
        }

        if (!$this->challengeAccepted($challenge, $session) || $this->lockouts->isLocked($challenge->accountId)) {
            return new MfaChallengeResult(MfaStatus::INVALID, $challenge, code: 'mfa_account_invalid', context: $context);
        }
        if ($this->activeChallengeFactor($challenge) === null) {
            return new MfaChallengeResult(MfaStatus::INVALID, $challenge, code: 'mfa_factor_not_available', context: $context);
        }

        $verification = $this->verifier->verify($challenge, $code);

        if (!$verification->verified) {
            return new MfaChallengeResult(
                MfaStatus::INVALID,
                $challenge,
                $verification,
                code: $this->failureCode($challenge->accountId, $verification->reason ?? 'mfa_code_invalid', $context),
                context: $context,
            );
        }

        $consumed = $this->challenge($this->ttl->pull($this->challengeKey($challengeId)));
        if (!$consumed instanceof MfaChallenge || $consumed->toArray() !== $challenge->toArray()) {
            return new MfaChallengeResult(
                MfaStatus::INVALID,
                $challenge,
                $verification,
                code: 'mfa_challenge_already_used',
                context: $context,
            );
        }

        if (!$this->challengeAccepted($consumed, $session)
            || !$this->lockouts->store()->allowsAuthentication($this->accounts, $consumed->accountId, $consumed->securityEpoch)
        ) {
            return new MfaChallengeResult(MfaStatus::INVALID, $challenge, code: 'mfa_account_invalid', context: $context);
        }
        $factor = $this->verifiedChallengeFactor($consumed, $verification);
        if ($factor === null) {
            return new MfaChallengeResult(MfaStatus::INVALID, $challenge, code: 'mfa_factor_not_available', context: $context);
        }
        $this->markSatisfied($session);

        return new MfaChallengeResult(
            MfaStatus::VERIFIED,
            $challenge,
            $verification,
            $factor,
            'mfa_verified',
            $context,
            $challenge->accountId,
            $challenge->securityEpoch,
        );
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    public function verifyRecoveryCode(
        string $accountId,
        #[\SensitiveParameter]
        string $code,
        array $context = [],
        ?AuthSession $session = null,
    ): MfaChallengeResult {
        $epoch = $this->acceptedEpoch($accountId, $session);
        if ($epoch === null || $this->lockouts->isLocked($accountId) || !$this->hasEnabledPrimaryFactor($accountId)) {
            return new MfaChallengeResult(MfaStatus::INVALID, code: 'recovery_code_unavailable', context: $context);
        }

        $verification = $this->recoveryCodes->verify($accountId, $code, $epoch);

        if (!$verification->verified) {
            return new MfaChallengeResult(
                MfaStatus::INVALID,
                code: $this->failureCode($accountId, $verification->reason ?? 'recovery_code_invalid', $context),
                context: $context,
            );
        }

        if ($this->acceptedEpoch($accountId, $session) !== $epoch
            || !$this->lockouts->store()->allowsAuthentication($this->accounts, $accountId, $epoch)
        ) {
            return new MfaChallengeResult(MfaStatus::INVALID, code: 'mfa_account_invalid', context: $context);
        }
        $this->markSatisfied($session);
        $this->record(AuthEventType::RECOVERY_CODE_USED, $accountId, $context, AuthEventSeverity::WARNING);

        return new MfaChallengeResult(
            MfaStatus::RECOVERY_CODE_VERIFIED,
            verification: new MfaVerificationResult(true, recoveryCodeUsed: true, context: $context),
            code: 'recovery_code_verified',
            context: $context,
            accountId: $accountId,
            securityEpoch: $epoch,
        );
    }

    private function acceptedEpoch(string $accountId, ?AuthSession $session): ?int
    {
        if ($session === null) {
            return $this->currentEpoch($accountId);
        }
        if ($session->accountId !== $accountId || $session->securityEpoch < 1) {
            return null;
        }
        $current = $this->sessions->accept($session->id, $this->clock->now(), $this->accounts);

        return $current !== null && $current->matchesCredential($session) ? $session->securityEpoch : null;
    }

    /** @throws \Throwable */
    private function activateForEpoch(MfaFactor $factor, MfaFactor $updated, int $securityEpoch): bool
    {
        if ($this->factors instanceof DBLayerMfaFactorStore) {
            return $this->factors->activateForAccount($factor, $securityEpoch, $this->accounts);
        }
        if ($this->enrollmentEpoch($factor->accountId) !== $securityEpoch) {
            return false;
        }

        return $factor->enabled
            ? $this->ownedFactor($factor->accountId, $factor->id) == $factor
            : $this->factors->compareAndSwap($factor, $updated);
    }

    private function activeChallengeFactor(MfaChallenge $challenge): ?MfaFactor
    {
        if ($challenge->factorId === null) {
            return null;
        }
        $factor = $this->ownedFactor($challenge->accountId, $challenge->factorId);

        return $factor !== null && $factor->enabled && $this->isPrimaryFactor($factor) ? $factor : null;
    }

    private function challenge(mixed $payload): ?MfaChallenge
    {
        if (!is_array($payload)) {
            return null;
        }

        $normalized = [];
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return MfaChallenge::fromArray($normalized);
    }

    private function challengeAccepted(MfaChallenge $challenge, ?AuthSession $session): bool
    {
        $bound = $challenge->sessionBinding;
        $matches = $session === null ? $bound === null : ($bound !== null && hash_equals($bound, $this->sessionBinding($session)));

        return $matches && $this->acceptedEpoch($challenge->accountId, $session) === $challenge->securityEpoch;
    }

    private function challengeKey(string $challengeId): string
    {
        return 'mfa:challenge:v3:' . $challengeId;
    }

    private function currentEpoch(string $accountId): ?int
    {
        $account = $this->accounts->findById($accountId);

        return $account !== null && $account->id() === $accountId && $account->status() === AccountStatus::ACTIVE
            && $account->securityEpoch() > 0 ? $account->securityEpoch() : null;
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    private function failureCode(string $accountId, string $code, array $context): string
    {
        $lockout = $this->lockouts->recordMfaFailure($accountId, $context);

        return $lockout->status === LockoutStatus::LOCKED ? 'account_locked' : $code;
    }

    private function firstEnabledFactor(string $accountId): ?MfaFactor
    {
        foreach ($this->factors->findForAccount($accountId) as $factor) {
            if ($factor->accountId === $accountId && $factor->enabled && $this->isPrimaryFactor($factor)) {
                return $factor;
            }
        }

        return null;
    }

    private function hasEnabledPrimaryFactor(string $accountId): bool
    {
        return $this->firstEnabledFactor($accountId) !== null;
    }

    private function isPrimaryFactor(MfaFactor $factor): bool
    {
        return $factor->type !== MfaFactorType::RECOVERY_CODE->value;
    }

    private function markSatisfied(?AuthSession $session): void
    {
        if ($session !== null) {
            $this->ttl->put($this->satisfiedKey($session), true, $this->satisfiedTtlSeconds);
        }
    }

    private function ownedFactor(string $accountId, string $factorId): ?MfaFactor
    {
        $factor = $this->factors->findFactor($accountId, $factorId);

        return $factor !== null && $factor->accountId === $accountId && $factor->id === $factorId ? $factor : null;
    }

    /** @throws \Throwable */
    private function persistEnrollment(MfaFactor $factor, int $securityEpoch, int $count): MfaEnrollmentResult
    {
        if ($this->factors instanceof DBLayerMfaFactorStore) {
            if (!$this->recoveryCodes instanceof OtpRecoveryCodeService) {
                throw new \LogicException('Persisted MFA enrollment requires native recovery storage.');
            }

            return $this->factors->enrollForAccount($factor, $securityEpoch, $this->accounts, $this->recoveryCodes, $count);
        }
        if (!$this->factors->compareAndSwap(null, $factor)) {
            return new MfaEnrollmentResult(MfaStatus::INVALID, $factor, code: 'mfa_factor_conflict');
        }

        return new MfaEnrollmentResult(
            MfaStatus::ENROLLED,
            $factor,
            $this->recoveryCodes->generate($factor->accountId, $count, $securityEpoch),
            'mfa_factor_enrolled',
        );
    }

    /** @param array<string, mixed> $metadata */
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

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function safeEnrollmentContext(array $metadata): array
    {
        $safe = $metadata;
        $otp = $safe['otp'] ?? null;
        if (!is_array($otp)) {
            return $safe;
        }

        foreach (['credential_record_json', 'pin', 'private_key', 'secret'] as $key) {
            if (array_key_exists($key, $otp)) {
                $otp[$key] = '[redacted]';
            }
        }
        $safe['otp'] = $otp;

        return $safe;
    }

    private function satisfiedKey(AuthSession $session): string
    {
        return 'mfa:satisfied:v3:' . $this->sessionBinding($session);
    }

    private function sessionBinding(AuthSession $session): string
    {
        $identity = sprintf(
            'foundation:mfa:session:v3:%d:%d:%d:%s%d:%s',
            $session->securityEpoch,
            $session->createdAt,
            strlen($session->accountId),
            $session->accountId,
            strlen($session->id),
            $session->id,
        );

        return hash('sha3-256', $identity);
    }

    private function verifiedChallengeFactor(MfaChallenge $challenge, MfaVerificationResult $verification): ?MfaFactor
    {
        $factor = $this->activeChallengeFactor($challenge);

        return $factor !== null && $verification->factorId === $factor->id ? $factor : null;
    }
}
