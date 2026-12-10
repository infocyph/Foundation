<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\Session;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Exception\SessionException;
use Infocyph\Foundation\Auth\Support\SystemClock;

final readonly class SessionManager
{
    public function __construct(
        private SessionStoreInterface $sessions,
        private AuthIdGeneratorInterface $ids,
        private SessionConfig $config = new SessionConfig(),
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @param array<string, mixed> $metadata
     */
    public function create(string $accountId, ?string $deviceId = null, array $metadata = []): AuthSession
    {
        $session = $this->newSession($accountId, $deviceId, $metadata);
        $this->sessions->create($session);

        return $session;
    }

    /** @param array<string, mixed> $metadata */
    public function createAuthenticated(AccountStoreInterface $accounts, AccountInterface $expected, #[\SensitiveParameter] ?string $rehash, ?string $deviceId = null, array $metadata = []): ?AuthSession
    {
        $session = $this->newSession($expected->id(), $deviceId, $metadata);

        return $accounts->commitLogin($expected, $session, $this->sessions, $rehash) ? $session : null;
    }

    public function isExpired(AuthSession $session): bool
    {
        return $session->isExpiredAt($this->clock->now());
    }

    public function isRecentlyAuthenticated(AuthSession $session, int $windowSeconds): bool
    {
        return $session->recentAuthAt !== null && $session->recentAuthAt >= ($this->clock->now() - $windowSeconds);
    }

    public function revoke(string $sessionId): void
    {
        $this->sessions->revoke($sessionId);
    }

    public function revokeAllForAccount(string $accountId, ?string $exceptSessionId = null): void
    {
        $this->sessions->revokeAllForAccount($accountId, $exceptSessionId);
    }

    /**
     * @throws \Infocyph\Foundation\Auth\Exception\SessionException
     */
    public function rotate(string $sessionId): AuthSession
    {
        $existing = $this->sessions->find($sessionId);

        if ($existing === null) {
            throw new SessionException(sprintf('Session "%s" was not found.', $sessionId));
        }

        $now = $this->clock->now();
        if ($existing->isExpiredAt($now)) {
            throw new SessionException(sprintf('Session "%s" has expired.', $sessionId));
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
        );

        if (!$this->sessions->rotate($existing, $replacement, $this->clock->now())) {
            throw new SessionException(sprintf('Session "%s" changed, expired or was revoked during rotation.', $sessionId));
        }

        return $replacement;
    }

    public function status(AuthSession $session): SessionStatus
    {
        return $this->isExpired($session) ? SessionStatus::EXPIRED : SessionStatus::ACTIVE;
    }

    public function touch(string $sessionId): ?AuthSession
    {
        $session = $this->sessions->find($sessionId);

        if ($session === null) {
            return null;
        }

        $now = $this->clock->now();
        $this->sessions->touch($sessionId, $now);

        return $session->seenAt($now);
    }

    /** @param array<string, mixed> $metadata */
    private function newSession(string $accountId, ?string $deviceId, array $metadata): AuthSession
    {
        $now = $this->clock->now();

        return new AuthSession(
            id: $this->ids->sessionId(),
            accountId: $accountId,
            deviceId: $deviceId,
            createdAt: $now,
            lastSeenAt: $now,
            expiresAt: $now + $this->config->absoluteTtlSeconds,
            recentAuthAt: $now,
            metadata: $metadata,
        );
    }
}
