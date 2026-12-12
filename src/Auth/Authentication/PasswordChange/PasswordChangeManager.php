<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\PasswordChange;

use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Notification\AuthNotifierInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordHasherInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordPolicyInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerifierInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;
use Infocyph\Foundation\Auth\Notification\AuthNotification;
use Infocyph\Foundation\Auth\Notification\AuthNotificationType;
use Infocyph\Foundation\Auth\Support\AuthEventRecorder;
use Infocyph\Foundation\Auth\Support\SystemClock;

/**
 * Application-facing password change and notification orchestration.
 *
 * @api
 */
final readonly class PasswordChangeManager
{
    public function __construct(
        private AccountProviderInterface $accounts,
        private AccountStoreInterface $accountStore,
        private PasswordVerifierInterface $passwords,
        private AuditEventStoreInterface $audit,
        private AuthNotifierInterface $notifier,
        private AuthIdGeneratorInterface $ids,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @param array<string, mixed> $context
     */
    public function change(string $accountId, #[\SensitiveParameter] string $currentPassword, #[\SensitiveParameter] string $newPasswordHash, array $context = []): PasswordChangeResult
    {
        $account = $this->accounts->findById($accountId);

        $passwordHash = $account?->passwordHash();
        if ($account === null || $passwordHash === null) {
            return new PasswordChangeResult(PasswordChangeStatus::ACCOUNT_NOT_FOUND, 'account_not_found', $context);
        }

        $verification = $this->passwords->verify($currentPassword, $passwordHash);

        if (!$verification->verified) {
            return new PasswordChangeResult(PasswordChangeStatus::INVALID_CREDENTIALS, 'invalid_credentials', $context);
        }

        if (!$this->accountStore->compareAndSwapPasswordHash($accountId, $passwordHash, $newPasswordHash, $account->securityEpoch())) {
            return new PasswordChangeResult(PasswordChangeStatus::INVALID_CREDENTIALS, 'invalid_credentials', $context);
        }

        AuthEventRecorder::record(
            $this->audit,
            $this->ids,
            $this->clock,
            AuthEventType::PASSWORD_CHANGED,
            $accountId,
            metadata: $context,
            severity: AuthEventSeverity::NOTICE,
        );
        $this->notifier->send(new AuthNotification(AuthNotificationType::PASSWORD_CHANGED, $accountId, $context));

        return new PasswordChangeResult(PasswordChangeStatus::CHANGED, 'password_changed', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function changeWithPlainPassword(
        string $accountId,
        #[\SensitiveParameter]
        string $currentPassword,
        #[\SensitiveParameter]
        string $newPlainPassword,
        PasswordHasherInterface $hasher,
        ?PasswordPolicyInterface $policy = null,
        array $context = [],
    ): PasswordChangeResult {
        if ($policy !== null) {
            $policyResult = $policy->validate($newPlainPassword, $context);

            if (!$policyResult->valid) {
                return new PasswordChangeResult(
                    PasswordChangeStatus::POLICY_FAILED,
                    $policyResult->code ?? 'password_policy_failed',
                    ['violations' => $policyResult->violations] + $context,
                );
            }
        }

        return $this->change($accountId, $currentPassword, $hasher->hash($newPlainPassword, $context), $context);
    }
}
