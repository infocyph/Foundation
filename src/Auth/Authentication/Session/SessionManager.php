<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\Session;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Exception\SessionException;
use Infocyph\Foundation\Auth\Support\SystemClock;

final readonly class SessionManager
{
    public function __construct(
        private SessionStoreInterface $sessions,
        private AuthIdGeneratorInterface $ids,
        private AccountProviderInterface $accounts,
        private SessionConfig $config = new SessionConfig(),
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @param array<string, mixed> $metadata
     * @throws \Infocyph\Foundation\Auth\Exception\SessionException
     */
    public function create(AccountInterface $account, ?string $deviceId = null, array $metadata = []): AuthSession
    {
        $session = $this->newSession($account, $deviceId, $metadata);
        if (!$session->matchesAccount($account) || !$this->sessions->createForAccount($session, $this->accounts)) {
            throw new SessionException('Cannot create a session for an ineligible account or occupied session identity.');
        }

        return $session;
    }

    /** @param array<string, mixed> $metadata */
    public function createAuthenticated(AccountStoreInterface $accounts, LockoutStoreInterface $locks, AccountInterface $expected, #[\SensitiveParameter] ?string $rehash, ?string $deviceId = null, array $metadata = []): ?AuthSession
    {
        $session = $this->newSession($expected, $deviceId, $metadata);

        return $accounts->commitLogin($expected, $session, $this->sessions, $locks, $rehash) ? $session : null;
    }

    public function isExpired(AuthSession $session): bool
    {
        return $session->isExpiredAt($this->clock->now());
    }

    public function isRecentlyAuthenticated(AuthSession $session, int $windowSeconds): bool
    {
        $now = $this->clock->now();
        $authenticatedAt = $session->recentAuthAt;

        return $windowSeconds >= 0 && $now >= 0 && $authenticatedAt !== null
            && $authenticatedAt >= 0 && $authenticatedAt <= $now
            && !$session->isExpiredAt($now) && $now - $authenticatedAt <= $windowSeconds;
    }

    public function revoke(#[\SensitiveParameter] string $sessionId): void
    {
        $this->sessions->revoke($sessionId);
    }

    public function revokeAllForAccount(string $accountId, #[\SensitiveParameter] ?string $exceptSessionId = null): void
    {
        $this->sessions->revokeAllForAccount($accountId, $exceptSessionId);
    }

    /**
     * @throws \Infocyph\Foundation\Auth\Exception\SessionException
     */
    public function rotate(#[\SensitiveParameter] string $sessionId): AuthSession
    {
        $existing = $this->sessions->find($sessionId);

        if ($existing === null) {
            throw new SessionException('Session was not found.');
        }

        $now = $this->clock->now();
        if ($existing->isExpiredAt($now)) {
            throw new SessionException('Session has expired.');
        }

        $replacement = new AuthSession(
            id: $this->ids->sessionId(),
            accountId: $existing->accountId,
            deviceId: $existing->deviceId,
            createdAt: $now,
            lastSeenAt: $now,
            expiresAt: $now + $this->config->absoluteTtlSeconds,
            recentAuthAt: $existing->recentAuthAt,
            metadata: $existing->metadata,
            securityEpoch: $existing->securityEpoch,
        );

        if (!$this->sessions->rotate($existing, $replacement, $this->clock->now(), $this->accounts)) {
            throw new SessionException('Session changed, expired or was revoked during rotation.');
        }

        return $replacement;
    }

    public function status(AuthSession $session): SessionStatus
    {
        return $this->isExpired($session) ? SessionStatus::EXPIRED : SessionStatus::ACTIVE;
    }

    public function touch(#[\SensitiveParameter] string $sessionId): ?AuthSession
    {
        return $this->sessions->touch($sessionId, $this->clock->now());
    }

    /** @param array<string, mixed> $metadata */
    private function newSession(AccountInterface $account, ?string $deviceId, array $metadata): AuthSession
    {
        $now = $this->clock->now();

        return new AuthSession(
            id: $this->ids->sessionId(),
            accountId: $account->id(),
            deviceId: $deviceId,
            createdAt: $now,
            lastSeenAt: $now,
            expiresAt: $now + $this->config->absoluteTtlSeconds,
            recentAuthAt: $now,
            metadata: $metadata,
            securityEpoch: $account->securityEpoch(),
        );
    }
}
