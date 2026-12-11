<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;

final class InMemorySessionStore implements SessionStoreInterface
{
    /**
     * @var array<string, AuthSession>
     */
    private array $sessions = [];

    #[\Override]
    public function accept(string $sessionId, int $now, AccountProviderInterface $accounts): ?AuthSession
    {
        $expected = $this->sessions[$sessionId] ?? null;
        if ($expected === null || $expected->isExpiredAt($now)) {
            return null;
        }

        $account = $accounts->findById($expected->accountId);
        $current = $this->find($sessionId);
        if ($account === null || $current === null || !$current->matchesCredential($expected) || !$current->matchesAccount($account)) {
            return null;
        }

        return $this->touch($sessionId, $now);
    }

    #[\Override]
    public function create(AuthSession $session): void
    {
        $this->sessions[$session->id] = $session;
    }

    /** @throws \LogicException */
    #[\Override]
    public function createForAccount(AuthSession $session, AccountProviderInterface $accounts): bool
    {
        if (!$accounts instanceof InMemoryAccountStore) {
            throw new \LogicException('In-memory session creation requires the in-memory account owner.');
        }

        $account = $accounts->findById($session->accountId);
        if ($account === null || !$session->matchesAccount($account) || isset($this->sessions[$session->id])) {
            return false;
        }

        $this->create($session);

        return true;
    }

    #[\Override]
    public function find(string $sessionId): ?AuthSession
    {
        return $this->sessions[$sessionId] ?? null;
    }

    #[\Override]
    public function revoke(string $sessionId): void
    {
        unset($this->sessions[$sessionId]);
    }

    #[\Override]
    public function revokeAllForAccount(string $accountId, ?string $exceptSessionId = null): void
    {
        foreach ($this->sessions as $sessionId => $session) {
            if ($session->accountId !== $accountId) {
                continue;
            }

            if ($exceptSessionId !== null && $session->id === $exceptSessionId) {
                continue;
            }

            unset($this->sessions[$sessionId]);
        }
    }

    /** @throws \LogicException */
    #[\Override]
    public function rotate(AuthSession $current, AuthSession $replacement, int $now, AccountProviderInterface $accounts): bool
    {
        if (!$accounts instanceof InMemoryAccountStore) {
            throw new \LogicException('In-memory session rotation requires the in-memory account owner.');
        }

        $account = $accounts->findById($current->accountId);
        $actual = $this->find($current->id);
        if ($account === null || !$current->matchesAccount($account) || !$current->canRotateTo($replacement, $now)
            || $actual === null || !$actual->matchesCredential($current) || $actual->lastSeenAt !== $current->lastSeenAt
            || isset($this->sessions[$replacement->id])
        ) {
            return false;
        }

        unset($this->sessions[$current->id]);
        $this->sessions[$replacement->id] = $replacement;

        return true;
    }

    #[\Override]
    public function touch(string $sessionId, int $lastSeenAt): ?AuthSession
    {
        $session = $this->sessions[$sessionId] ?? null;
        if ($session === null || $session->isExpiredAt($lastSeenAt)) {
            return null;
        }

        if ($lastSeenAt <= $session->lastSeenAt) {
            return $session;
        }

        return $this->sessions[$sessionId] = $session->seenAt($lastSeenAt);
    }
}
