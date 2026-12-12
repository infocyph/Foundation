<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\PasswordReset;

use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Notification\AuthNotifierInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordHasherInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordPolicyInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\PasswordResetStoreInterface;
use Infocyph\Foundation\Auth\Notification\AuthNotification;
use Infocyph\Foundation\Auth\Notification\AuthNotificationType;
use Infocyph\Foundation\Auth\Support\AuthEventRecorder;
use Infocyph\Foundation\Auth\Support\SystemClock;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class PasswordResetManager
{
    public function __construct(
        private PasswordResetTokenServiceInterface $tokens,
        private PasswordResetStoreInterface $store,
        private AccountProviderInterface $accounts,
        private AuthNotifierInterface $notifier,
        private AuditEventStoreInterface $audit,
        private AuthIdGeneratorInterface $ids,
        private int $ttlSeconds = 3600,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @param array<string, mixed> $context
     */
    public function complete(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $passwordHash, array $context = []): PasswordResetResult
    {
        $verification = $this->tokens->verify($token);

        if (!$verification->verified) {
            return new PasswordResetResult(PasswordResetStatus::INVALID, code: $verification->failureReason ?? 'invalid_token', context: $context);
        }

        $request = $this->resolveRequest($verification);

        if ($request === null) {
            return new PasswordResetResult(PasswordResetStatus::INVALID, code: 'reset_request_not_found', context: $context);
        }

        if ($verification->subjectId !== $request->accountId) {
            return new PasswordResetResult(PasswordResetStatus::INVALID, code: 'reset_request_mismatch', context: $context);
        }

        if ($request->isConsumed() || $this->store->wasConsumed($request->id)) {
            return new PasswordResetResult(PasswordResetStatus::CONSUMED, $request, code: 'reset_request_consumed', context: $context);
        }

        if ($request->isExpiredAt($this->clock->now())) {
            return new PasswordResetResult(PasswordResetStatus::EXPIRED, $request, code: 'reset_request_expired', context: $context);
        }

        $epoch = ValueNormalizer::unsignedInt($request->context['security_epoch'] ?? null);
        if ($epoch === null || $epoch < 1 || ($verification->claims['security_epoch'] ?? null) !== $epoch
            || !$this->store->consumeAtEpoch($request, $epoch, $passwordHash, $this->accounts)
        ) {
            return new PasswordResetResult(PasswordResetStatus::INVALID, code: 'reset_request_stale', context: $context);
        }
        $this->recordEvent(AuthEventType::PASSWORD_RESET_COMPLETED, $request->accountId, $context, ['request_id' => $request->id], AuthEventSeverity::NOTICE);

        return new PasswordResetResult(PasswordResetStatus::COMPLETED, $request, code: 'password_reset_completed', context: $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function completeWithPlainPassword(
        #[\SensitiveParameter]
        string $token,
        #[\SensitiveParameter]
        string $plainPassword,
        PasswordHasherInterface $hasher,
        ?PasswordPolicyInterface $policy = null,
        array $context = [],
    ): PasswordResetResult {
        if ($policy !== null) {
            $policyResult = $policy->validate($plainPassword, $context);

            if (!$policyResult->valid) {
                return new PasswordResetResult(
                    PasswordResetStatus::POLICY_FAILED,
                    code: $policyResult->code ?? 'password_policy_failed',
                    context: ['violations' => $policyResult->violations] + $context,
                );
            }
        }

        return $this->complete($token, $hasher->hash($plainPassword, $context), $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function issue(string $accountId, array $context = []): PasswordResetResult
    {
        $account = $this->accounts->findById($accountId);
        if ($account === null || $account->id() !== $accountId || $account->securityEpoch() < 1 || !$account->status()->allowsPasswordReset()) {
            return new PasswordResetResult(PasswordResetStatus::INVALID, code: 'reset_account_invalid', context: $context);
        }
        $now = $this->clock->now();
        $requestId = $this->ids->challengeId();
        $boundContext = ['security_epoch' => $account->securityEpoch()] + $context;
        $request = new PasswordResetRequest($requestId, $accountId, $now, $now + $this->ttlSeconds, context: $boundContext);

        $this->store->save($request);
        $token = $this->tokens->issue($accountId, ['request_id' => $requestId] + $boundContext);
        $this->notifier->send(new AuthNotification(AuthNotificationType::PASSWORD_RESET_REQUESTED, $accountId, [
            'request_id' => $requestId,
            'token' => $token,
            'security_epoch' => $account->securityEpoch(),
            'destination' => Account::emailDestination($account->identifier(), $account->metadata()),
        ] + $context));
        $this->recordEvent(AuthEventType::PASSWORD_RESET_REQUESTED, $accountId, $context, ['request_id' => $requestId], AuthEventSeverity::NOTICE);

        return new PasswordResetResult(PasswordResetStatus::REQUESTED, $request, $token, 'password_reset_requested', $context);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $metadata
     */
    private function recordEvent(
        AuthEventType $type,
        string $accountId,
        array $context = [],
        array $metadata = [],
        AuthEventSeverity $severity = AuthEventSeverity::INFO,
    ): void {
        AuthEventRecorder::record(
            $this->audit,
            $this->ids,
            $this->clock,
            $type,
            $accountId,
            metadata: $metadata + $context,
            severity: $severity,
        );
    }

    private function resolveRequest(TokenVerificationResult $verification): ?PasswordResetRequest
    {
        $requestId = $verification->claims['request_id'] ?? $verification->tokenId;

        if (!is_string($requestId) || $requestId === '') {
            return null;
        }

        return $this->store->find($requestId);
    }
}
