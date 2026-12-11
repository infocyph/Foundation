<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\Impersonation;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Principal\PrincipalType;
use Infocyph\Foundation\Auth\Support\AuthEventRecorder;
use Infocyph\Foundation\Auth\Support\SystemClock;

/**
 * Application-facing impersonation lifecycle and audit operations.
 *
 * @api
 */
final readonly class ImpersonationManager
{
    public function __construct(
        private AuditEventStoreInterface $audit,
        private AuthIdGeneratorInterface $ids,
        private AccountProviderInterface $accounts,
        private SessionStoreInterface $sessions,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @param array<string, mixed> $context
     */
    public function startImpersonation(AuthSession $actor, AccountInterface $target, array $context = []): ImpersonationResult
    {
        $session = new ImpersonationSession($actor, $target->id(), $target->securityEpoch(), $this->clock->now(), $context);
        if (!$this->actorAccepted($actor) || !$this->targetAccepted($session) || $actor->accountId === $target->id()) {
            return new ImpersonationResult(code: 'impersonation_invalid', context: $context);
        }

        $this->record(AuthEventType::IMPERSONATION_STARTED, $target->id(), $actor->accountId, ['target_account_id' => $target->id()] + $context);

        return $this->impersonated($session, 'impersonation_started');
    }

    /** Revalidate a trusted, server-owned impersonation session before reuse. */
    public function resumeImpersonation(ImpersonationSession $session): ImpersonationResult
    {
        return $this->actorAccepted($session->actorSession) && $this->targetAccepted($session)
            ? $this->impersonated($session, 'impersonation_resumed')
            : new ImpersonationResult(code: 'impersonation_invalid');
    }

    /**
     * @param array<string, mixed> $context
     */
    public function stopImpersonation(ImpersonationSession $session, array $context = []): ImpersonationResult
    {
        $actor = $session->actorSession;
        $this->record(AuthEventType::IMPERSONATION_STOPPED, $session->targetAccountId, $actor->accountId, ['target_account_id' => $session->targetAccountId] + $context);
        if (!$this->actorAccepted($actor)) {
            return new ImpersonationResult(code: 'impersonation_invalid', context: $context);
        }

        $principal = new Principal(
            id: $actor->accountId,
            type: PrincipalType::ACCOUNT,
            accountId: $actor->accountId,
            metadata: ['security_epoch' => $actor->securityEpoch, 'auth_time' => $actor->recentAuthAt],
        );

        return new ImpersonationResult($principal, $session, 'impersonation_stopped', $context);
    }

    private function actorAccepted(AuthSession $actor): bool
    {
        $current = $this->sessions->accept($actor->id, $this->clock->now(), $this->accounts);

        return $current !== null && $current->matchesCredential($actor);
    }

    private function impersonated(ImpersonationSession $session, string $code): ImpersonationResult
    {
        $principal = new Principal(
            id: $session->targetAccountId,
            type: PrincipalType::IMPERSONATED,
            accountId: $session->targetAccountId,
            metadata: [
                'impersonator_id' => $session->actorSession->accountId,
                'security_epoch' => $session->targetSecurityEpoch,
                'actor_security_epoch' => $session->actorSession->securityEpoch,
            ],
        );

        return new ImpersonationResult($principal, $session, $code, $session->metadata);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function record(AuthEventType $type, string $accountId, string $actorId, array $metadata): void
    {
        AuthEventRecorder::record(
            $this->audit,
            $this->ids,
            $this->clock,
            $type,
            $accountId,
            actorId: $actorId,
            metadata: $metadata,
            severity: AuthEventSeverity::NOTICE,
        );
    }

    private function targetAccepted(ImpersonationSession $session): bool
    {
        $target = $this->accounts->findById($session->targetAccountId);

        return $target !== null && $target->id() === $session->targetAccountId
            && $target->status() === AccountStatus::ACTIVE && $session->targetSecurityEpoch > 0
            && $target->securityEpoch() === $session->targetSecurityEpoch;
    }
}
