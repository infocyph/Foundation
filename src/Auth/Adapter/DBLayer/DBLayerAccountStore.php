<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;

final readonly class DBLayerAccountStore extends DBLayerStore implements AccountProviderInterface, AccountStoreInterface
{
    /** @throws \Throwable */
    #[\Override]
    public function commitLogin(AccountInterface $expected, AuthSession $session, SessionStoreInterface $sessions, #[\SensitiveParameter] ?string $rehash = null): bool
    {
        $connection = $this->connection();
        if (!$sessions instanceof DBLayerSessionStore || $sessions->connection() !== $connection) {
            throw new \LogicException('Account and session persistence must share the login transaction.');
        }
        if ($expected->id() !== $session->accountId || $expected->status() !== AccountStatus::ACTIVE || $expected->passwordHash() === null) {
            return false;
        }

        return $connection->transaction(function (Connection $connection) use ($expected, $session, $sessions, $rehash): bool {
            $query = $connection->table($this->table('accounts'))->where('id', '=', $expected->id());
            $row = $query->cloneBuilder()->lockForUpdate()->first();
            if ($row === null || ($row['id'] ?? null) !== $expected->id()) {
                return false;
            }
            $actual = $this->mapAccount($row);
            $hash = $actual->passwordHash();
            if (!$this->matchesLoginSnapshot($actual, $expected)) {
                return false;
            }

            if ($rehash !== null && $rehash !== $hash && $query->update(['password_hash' => $rehash]) !== 1) {
                return false;
            }
            $sessions->create($session);

            return true;
        }, 3) === true;
    }

    /** @throws \Throwable */
    #[\Override]
    public function compareAndSwapPasswordHash(string $accountId, #[\SensitiveParameter] string $expectedHash, #[\SensitiveParameter] string $passwordHash): bool
    {
        return $this->connection()->transaction(function (Connection $connection) use ($accountId, $expectedHash, $passwordHash): bool {
            $query = $connection->table($this->table('accounts'))->where('id', '=', $accountId);
            $row = $query->cloneBuilder()->lockForUpdate()->first();
            $stored = $row['password_hash'] ?? null;
            if ($row === null || ($row['id'] ?? null) !== $accountId || !is_string($stored) || !hash_equals($stored, $expectedHash)) {
                return false;
            }

            return hash_equals($stored, $passwordHash) || $query->update(['password_hash' => $passwordHash]) === 1;
        }, 3) === true;
    }

    /** @throws \Throwable */
    #[\Override]
    public function createIfAbsent(AccountInterface $account): bool
    {
        return $this->query('accounts')->insertIfAbsentAny($this->accountRecord($account));
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function findById(string $id): ?AccountInterface
    {
        $row = $this->query('accounts')->where('id', '=', $id)->first();

        return $row !== null && ($row['id'] ?? null) === $id ? $this->mapAccount($row) : null;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function findByIdentifier(string $identifier): ?AccountInterface
    {
        $row = $this->query('accounts')->where('identifier', '=', $identifier)->first();

        return $row !== null && ($row['identifier'] ?? null) === $identifier ? $this->mapAccount($row) : null;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function markVerified(string $accountId, int $verifiedAt): void
    {
        $this->verifyExact($accountId, $verifiedAt);
    }

    /**
     * Validate the authoritative destination while holding the account row lock.
     *
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function markVerifiedForEmail(string $accountId, string $email, int $verifiedAt): bool
    {
        return $this->verifyExact($accountId, $verifiedAt, $email);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function save(AccountInterface $account): void
    {
        $this->upsertRecord('accounts', 'id', $this->accountRecord($account));
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function updateMetadata(string $accountId, array $metadata): void
    {
        $this->updateExact($accountId, ['metadata' => DBLayerJson::encode($metadata)]);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function updatePasswordHash(string $accountId, string $passwordHash): void
    {
        $this->updateExact($accountId, ['password_hash' => $passwordHash]);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function updateStatus(string $accountId, AccountStatus $status): void
    {
        $this->updateExact($accountId, ['status' => $status->value]);
    }

    /** @return array<string, mixed> */
    private function accountRecord(AccountInterface $account): array
    {
        return [
            'id' => $account->id(),
            'identifier' => $account->identifier(),
            'status' => $account->status()->value,
            'password_hash' => $account->passwordHash(),
            'metadata' => DBLayerJson::encode($account->metadata()),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapAccount(array $row): Account
    {
        return new Account(
            id: $this->string($row['id'] ?? ''),
            identifier: $this->string($row['identifier'] ?? ''),
            status: AccountStatus::from($this->string($row['status'] ?? AccountStatus::ACTIVE->value, AccountStatus::ACTIVE->value)),
            passwordHash: $this->stringOrNull($row['password_hash'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }

    private function matchesEmail(Account $account, string $email): bool
    {
        $identifier = $account->identifier();
        $storedEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false ? $identifier : $this->stringOrNull($account->metadata()['email'] ?? null);

        return $storedEmail !== null && filter_var($storedEmail, FILTER_VALIDATE_EMAIL) !== false && strcasecmp($storedEmail, $email) === 0;
    }

    private function matchesLoginSnapshot(AccountInterface $actual, AccountInterface $expected): bool
    {
        return $actual->status() === AccountStatus::ACTIVE
            && $actual->identifier() === $expected->identifier()
            && $actual->passwordHash() === $expected->passwordHash()
            && $actual->metadata() === $expected->metadata();
    }

    /**
     * @param array<string,mixed> $values
     * @throws \Throwable
     */
    private function updateExact(string $accountId, array $values): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($accountId, $values): void {
            $query = $connection->table($this->table('accounts'))->where('id', '=', $accountId);
            $row = $query->cloneBuilder()->addSelectAs('id', 'id')->lockForUpdate()->first();
            if ($row !== null && ($row['id'] ?? null) === $accountId) {
                $query->update($values);
            }
        }, 3);
    }

    /** @throws \Throwable */
    private function verifyExact(string $accountId, int $verifiedAt, ?string $email = null): bool
    {
        return $this->connection()->transaction(function (Connection $connection) use ($accountId, $verifiedAt, $email): bool {
            $query = $connection->table($this->table('accounts'))->where('id', '=', $accountId);
            $row = $query->cloneBuilder()->lockForUpdate()->first();
            if ($row === null || ($row['id'] ?? null) !== $accountId) {
                return false;
            }

            $account = $this->mapAccount($row);
            $metadata = $account->metadata();
            if ($email !== null && !$this->matchesEmail($account, $email)) {
                return false;
            }

            $status = $account->status() === AccountStatus::PENDING_VERIFICATION ? AccountStatus::ACTIVE : $account->status();
            if ($status === $account->status() && ($metadata['verified_at'] ?? null) === $verifiedAt) {
                return true;
            }

            $metadata['verified_at'] = $verifiedAt;

            return $query->update(['status' => $status->value, 'metadata' => DBLayerJson::encode($metadata)]) === 1;
        }, 3) === true;
    }
}
