<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;

final readonly class DBLayerSessionStore extends DBLayerStore implements SessionStoreInterface
{
    /** @throws \Throwable */
    #[\Override]
    public function accept(string $sessionId, int $now, AccountProviderInterface $accounts): ?AuthSession
    {
        $connection = $this->accountConnection($accounts);

        $expected = $this->find($sessionId);
        if ($expected === null || $expected->securityEpoch < 1 || $expected->isExpiredAt($now)) {
            return null;
        }

        /** @var mixed $result */
        $result = $connection->transaction(function (Connection $connection) use ($expected, $now): ?AuthSession {
            if (!$this->lockEligibleAccount($connection, $expected)) {
                return null;
            }

            return $this->touchLocked($connection, $expected->id, $now, $expected);
        }, 3);

        return $result instanceof AuthSession ? $result : null;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function create(AuthSession $session): void
    {
        $this->insertRecord('sessions', [
            'id' => $session->id,
            'account_id' => $session->accountId,
            'device_id' => $session->deviceId,
            'created_at' => $session->createdAt,
            'last_seen_at' => $session->lastSeenAt,
            'expires_at' => $session->expiresAt,
            'recent_auth_at' => $session->recentAuthAt,
            'metadata' => DBLayerJson::encode($session->metadata),
            'security_epoch' => $session->securityEpoch,
        ]);
    }

    /** @throws \Throwable */
    #[\Override]
    public function createForAccount(AuthSession $session, AccountProviderInterface $accounts): bool
    {
        return $this->accountConnection($accounts)->transaction(function (Connection $connection) use ($session): bool {
            if (!$this->lockEligibleAccount($connection, $session)) {
                return false;
            }

            $this->create($session);

            return true;
        }, 3) === true;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $sessionId): ?AuthSession
    {
        $row = $this->query('sessions')->where('id', '=', $sessionId)->first();

        return $row !== null && ($row['id'] ?? null) === $sessionId ? $this->mapSession($row) : null;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revoke(string $sessionId): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($sessionId): void {
            $query = $connection->table($this->table('sessions'))->where('id', '=', $sessionId);
            $row = $query->cloneBuilder()->addSelectAs('id', 'id')->lockForUpdate()->first();
            if ($row !== null && ($row['id'] ?? null) === $sessionId) {
                $query->delete();
            }
        }, 3);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revokeAllForAccount(string $accountId, ?string $exceptSessionId = null): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($accountId, $exceptSessionId): void {
            $table = $this->table('sessions');
            $rows = $connection->table($table)
                ->addSelectAs('id', 'id')
                ->addSelectAs('account_id', 'account_id')
                ->where('account_id', '=', $accountId)
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            foreach ($rows as $row) {
                $id = $this->string($row['id'] ?? '');
                if (($row['account_id'] ?? null) === $accountId && $id !== '' && $id !== $exceptSessionId) {
                    $connection->table($table)->where('id', '=', $id)->delete();
                }
            }
        }, 3);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    #[\Override]
    public function rotate(AuthSession $current, AuthSession $replacement, int $now): bool
    {
        if ($replacement->id === $current->id || $replacement->accountId !== $current->accountId || $current->securityEpoch < 1 || $replacement->securityEpoch !== $current->securityEpoch) {
            return false;
        }

        return $this->connection()->transaction(function (Connection $connection) use ($current, $replacement, $now): bool {
            $query = $connection->table($this->table('sessions'))
                ->where('id', '=', $current->id)
                ->where('account_id', '=', $current->accountId)
                ->where('security_epoch', '=', $current->securityEpoch)
                ->where('created_at', '=', $current->createdAt)
                ->where('last_seen_at', '=', $current->lastSeenAt)
                ->where('expires_at', '=', $current->expiresAt)
                ->where('expires_at', '>', $now);
            foreach (['device_id' => $current->deviceId, 'recent_auth_at' => $current->recentAuthAt] as $column => $value) {
                $value === null ? $query->whereNull($column) : $query->where($column, '=', $value);
            }
            $row = $query->cloneBuilder()->lockForUpdate()->first();
            if ($row === null || ($row['id'] ?? null) !== $current->id || ($row['account_id'] ?? null) !== $current->accountId
                || $this->stringOrNull($row['device_id'] ?? null) !== $current->deviceId
            ) {
                return false;
            }

            if ($query->delete() !== 1) {
                return false;
            }

            $this->create($replacement);

            return true;
        }, attempts: 3) === true;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function touch(string $sessionId, int $lastSeenAt): ?AuthSession
    {
        /** @var mixed $result */
        $result = $this->connection()->transaction(
            fn(Connection $connection): ?AuthSession => $this->touchLocked($connection, $sessionId, $lastSeenAt),
            3,
        );

        return $result instanceof AuthSession ? $result : null;
    }

    /** @throws \Throwable */
    private function accountConnection(AccountProviderInterface $accounts): Connection
    {
        $connection = $this->connection();
        if (!$accounts instanceof DBLayerAccountStore || $accounts->connection() !== $connection || $accounts->table('accounts') !== $this->table('accounts')) {
            throw new \LogicException('Account and session persistence must share the acceptance transaction.');
        }

        return $connection;
    }

    /** @throws \Throwable */
    private function lockEligibleAccount(Connection $connection, AuthSession $session): bool
    {
        $row = $connection->table($this->table('accounts'))
            ->where('id', '=', $session->accountId)->lockForUpdate()->first();

        return $row !== null && ($row['id'] ?? null) === $session->accountId
            && ($row['status'] ?? null) === AccountStatus::ACTIVE->value
            && $session->securityEpoch > 0
            && $this->int($row['security_epoch'] ?? null) === $session->securityEpoch;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapSession(array $row): AuthSession
    {
        return new AuthSession(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            deviceId: $this->stringOrNull($row['device_id'] ?? null),
            createdAt: $this->int($row['created_at'] ?? 0),
            lastSeenAt: $this->int($row['last_seen_at'] ?? 0),
            expiresAt: $this->int($row['expires_at'] ?? 0),
            recentAuthAt: $this->intOrNull($row['recent_auth_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
            securityEpoch: $this->int($row['security_epoch'] ?? null),
        );
    }

    /** @throws \Throwable */
    private function touchLocked(Connection $connection, string $sessionId, int $lastSeenAt, ?AuthSession $expected = null): ?AuthSession
    {
        $query = $connection->table($this->table('sessions'))->where('id', '=', $sessionId);
        $row = $query->cloneBuilder()->lockForUpdate()->first();
        if ($row === null || ($row['id'] ?? null) !== $sessionId) {
            return null;
        }

        $session = $this->mapSession($row);
        if ($session->isExpiredAt($lastSeenAt) || ($expected !== null && !$session->matchesCredential($expected))) {
            return null;
        }

        if ($lastSeenAt <= $session->lastSeenAt) {
            return $session;
        }

        return $query->update(['last_seen_at' => $lastSeenAt]) === 1 ? $session->seenAt($lastSeenAt) : null;
    }
}
