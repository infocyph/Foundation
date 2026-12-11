<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\Lockout;

use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutReason;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;
use Infocyph\Foundation\Auth\Support\AuthEventRecorder;
use Infocyph\Foundation\Auth\Support\SystemClock;

final readonly class LockoutManager
{
    private LockoutConfig $config;

    /** @throws \InvalidArgumentException */
    public function __construct(
        private LockoutStoreInterface $locks,
        private AuditEventStoreInterface $audit,
        private AuthIdGeneratorInterface $ids,
        ?LockoutConfig $config = null,
        private ClockInterface $clock = new SystemClock(),
    ) {
        $this->config = $config ?? new LockoutConfig();
    }

    public function isLocked(string $accountId): bool
    {
        return $this->locks->isLocked($accountId);
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    public function lock(string $accountId, LockoutReason $reason, ?int $until = null, array $context = []): LockoutResult
    {
        $now = $this->clock->now();
        if ($until === null && $now > PHP_INT_MAX - $this->config->lockSeconds) {
            throw new \InvalidArgumentException('Authentication lockout deadline exceeds the integer range.');
        }
        $until ??= $now + $this->config->lockSeconds;
        if ($until <= $now) {
            throw new \InvalidArgumentException('Authentication lockout deadline must be in the future.');
        }
        $effective = $this->locks->lock($accountId, $reason, $until);
        $this->recordAudit(AuthEventType::LOCKOUT_TRIGGERED, $accountId, ['reason' => $reason->value, 'until' => $effective->lockedUntil, 'effective_reason' => $effective->reason?->value] + $context, AuthEventSeverity::WARNING);

        return new LockoutResult(LockoutStatus::LOCKED, $accountId, $effective->reason, $effective->lockedUntil, code: 'account_locked', context: $context);
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    public function recordLoginFailure(string $accountId, array $context = []): LockoutResult
    {
        return $this->recordFailure($accountId, LockoutReason::TOO_MANY_LOGIN_ATTEMPTS, $context);
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    public function recordMfaFailure(string $accountId, array $context = []): LockoutResult
    {
        return $this->recordFailure($accountId, LockoutReason::TOO_MANY_MFA_FAILURES, $context);
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    public function recordPasskeyFailure(string $accountId, array $context = []): LockoutResult
    {
        return $this->recordFailure($accountId, LockoutReason::TOO_MANY_PASSKEY_FAILURES, $context);
    }

    /** The authoritative persistence owner used by both admission checks. */
    public function store(): LockoutStoreInterface
    {
        return $this->locks;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function unlock(string $accountId, array $context = []): LockoutResult
    {
        $this->locks->unlock($accountId);
        $this->recordAudit(AuthEventType::LOCKOUT_CLEARED, $accountId, $context);

        return new LockoutResult(LockoutStatus::UNLOCKED, $accountId, code: 'account_unlocked', context: $context);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function recordAudit(AuthEventType $type, string $accountId, array $metadata = [], AuthEventSeverity $severity = AuthEventSeverity::INFO): void
    {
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
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    private function recordFailure(string $accountId, LockoutReason $reason, array $context): LockoutResult
    {
        $result = $this->locks->recordFailure($accountId, $reason, $this->config);
        if ($result->status === LockoutStatus::LOCKED) {
            $context = ['attempts' => $result->attempts] + $context;
            $this->recordAudit(AuthEventType::LOCKOUT_TRIGGERED, $accountId, ['reason' => $reason->value, 'until' => $result->lockedUntil, 'effective_reason' => $result->reason?->value] + $context, AuthEventSeverity::WARNING);
        }

        return new LockoutResult($result->status, $accountId, $result->reason, $result->lockedUntil, $result->attempts, $result->code, $context);
    }
}
