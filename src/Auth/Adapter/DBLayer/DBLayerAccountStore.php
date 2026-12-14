<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;

final readonly class DBLayerAccountStore extends DBLayerStore implements AccountProviderInterface, AccountStoreInterface
{
    /** @throws \Throwable */
    #[\Override]
    public function commitLogin(AccountInterface $expected, AuthSession $session, SessionStoreInterface $sessions, LockoutStoreInterface $locks, #[\SensitiveParameter] ?string $rehash = null): bool
    {
        if (!$sessions instanceof DBLayerSessionStore || !$locks instanceof DBLayerLockoutStore) {
            throw new \LogicException('Account, session and lockout persistence must share the login transaction.');
        }
        $connection = $this->loginConnection($sessions, $locks);
        if (!$session->matchesAccount($expected) || $expected->passwordHash() === null) {
            return false;
        }

        return $connection->transaction(function (Connection $connection) use ($expected, $session, $sessions, $locks, $rehash): bool {
            $this->lockAccountWrites($connection, $expected->id());
            $query = $connection->table($this->table('accounts'))->where('id', '=', $expected->id());
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            if ($row === null || ($row['id'] ?? null) !== $expected->id()) {
                return false;
            }
            $actual = $this->mapAccount($row);
            $hash = $actual->passwordHash();
            if (!$this->matchesLoginSnapshot($actual, $expected) || $locks->isLocked($expected->id(), true)) {
                return false;
            }

            if (!$this->applyLoginRehash($query, $hash, $rehash)) {
                return false;
            }
            $sessions->create($session);

            return true;
        }, 3) === true;
    }

    /** @throws \Throwable */
    #[\Override]
    public function compareAndSwapPasswordHash(string $accountId, #[\SensitiveParameter] string $expectedHash, #[\SensitiveParameter] string $passwordHash, int $expectedEpoch): bool
    {
        return $this->connection()->transaction(function (Connection $connection) use ($accountId, $expectedHash, $passwordHash, $expectedEpoch): bool {
            $this->lockAccountWrites($connection, $accountId);
            $query = $connection->table($this->table('accounts'))->where('id', '=', $accountId);
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            $stored = $row['password_hash'] ?? null;
            if ($row === null || ($row['id'] ?? null) !== $accountId || !is_string($stored) || !hash_equals($stored, $expectedHash)
                || $expectedEpoch < 1 || $this->epoch($row['security_epoch'] ?? null) !== $expectedEpoch
                || AccountStatus::tryFrom($this->string($row['status'] ?? null))?->allowsPasswordChange() !== true
            ) {
                return false;
            }

            return $query->update([
                'password_hash' => $passwordHash,
                'security_epoch' => Account::nextSecurityEpoch($this->epoch($row['security_epoch'] ?? null)),
            ]) === 1;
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
        $record = $this->accountRecord($account);
        $this->connection()->transaction(function (Connection $connection) use ($record, $account): void {
            $table = $this->table('accounts');
            if ($connection->table($table)->insertIfAbsentAny($record)) {
                return;
            }

            $query = $connection->table($table)->where('id', '=', $account->id());
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            if ($row === null || ($row['id'] ?? null) !== $account->id()) {
                throw new \RuntimeException('Authentication record conflicts with a different exact identity.');
            }

            $actual = $this->mapAccount($row);
            $epoch = $actual->securityEpoch();
            $destinationChanged = Account::emailDestination($actual->identifier(), $actual->metadata())
                !== Account::emailDestination($account->identifier(), $account->metadata());
            if ($actual->identifier() !== $account->identifier() || $actual->status() !== $account->status() || $actual->passwordHash() !== $account->passwordHash()
                || $destinationChanged
            ) {
                $epoch = Account::nextSecurityEpoch($epoch);
            }
            $updates = $record;
            unset($updates['id']);
            $updates['security_epoch'] = $epoch;
            $updates['metadata'] = DBLayerJson::encode($destinationChanged
                ? Account::withoutEmailVerification($account->metadata())
                : Account::preserveEmailVerification($actual->metadata(), $account->metadata()));
            $query->update($updates);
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
        $this->updateExact($accountId, ['password_hash' => $passwordHash], true);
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
        $this->updateExact($accountId, ['status' => $status->value], true);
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
            'security_epoch' => 1,
        ];
    }

    /** @throws \Throwable */
    private function applyLoginRehash(QueryBuilder $query, #[\SensitiveParameter] ?string $current, #[\SensitiveParameter] ?string $rehash): bool
    {
        return $rehash === null || $rehash === $current || $query->update(['password_hash' => $rehash]) === 1;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $values
     */
    private function changesRecoveryDestination(array $row, array $values): bool
    {
        if (!array_key_exists('metadata', $values)) {
            return false;
        }
        $identifier = $this->string($row['identifier'] ?? null);

        return Account::emailDestination($identifier, DBLayerJson::decode($row['metadata'] ?? null))
            !== Account::emailDestination($identifier, DBLayerJson::decode($values['metadata']));
    }

    /** @throws \Throwable */
    private function loginConnection(DBLayerSessionStore $sessions, DBLayerLockoutStore $locks): Connection
    {
        $connection = $sessions->accountConnection($this);
        $locks->accountConnection($this);
        if ($connection->transactionLevel() !== 0) {
            throw new \LogicException('Login requires a fresh owning transaction, not an existing database snapshot.');
        }

        return $connection;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapAccount(array $row): Account
    {
        return new Account(
            id: $this->string($row['id'] ?? ''),
            identifier: $this->string($row['identifier'] ?? ''),
            status: AccountStatus::from($this->string($row['status'] ?? null)),
            passwordHash: $this->stringOrNull($row['password_hash'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
            securityEpoch: $this->epoch($row['security_epoch'] ?? null),
        );
    }

    private function matchesEmail(Account $account, string $email): bool
    {
        $storedEmail = Account::emailDestination($account->identifier(), $account->metadata());

        return $storedEmail !== null && strcasecmp($storedEmail, $email) === 0;
    }

    private function matchesLoginSnapshot(AccountInterface $actual, AccountInterface $expected): bool
    {
        return $actual->status() === AccountStatus::ACTIVE
            && $actual->securityEpoch() > 0
            && $actual->securityEpoch() === $expected->securityEpoch()
            && $actual->identifier() === $expected->identifier()
            && $actual->passwordHash() === $expected->passwordHash()
            && $actual->metadata() === $expected->metadata();
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function preserveVerification(array $row, array $values, bool $destinationChanged): array
    {
        if (array_key_exists('metadata', $values)) {
            $metadata = DBLayerJson::decode($values['metadata']);
            $values['metadata'] = DBLayerJson::encode($destinationChanged
                ? Account::withoutEmailVerification($metadata)
                : Account::preserveEmailVerification(DBLayerJson::decode($row['metadata'] ?? null), $metadata));
        }

        return $values;
    }

    /**
     * @param array<string,mixed> $values
     * @throws \Throwable
     */
    private function updateExact(string $accountId, array $values, bool $invalidate = false): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($accountId, $values, $invalidate): void {
            $this->lockAccountWrites($connection, $accountId);
            $query = $connection->table($this->table('accounts'))->where('id', '=', $accountId);
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            if ($row === null || ($row['id'] ?? null) !== $accountId) {
                return;
            }

            $destinationChanged = $this->changesRecoveryDestination($row, $values);
            $values = $this->preserveVerification($row, $values, $destinationChanged);
            if (($invalidate && (array_key_exists('password_hash', $values) || ($values['status'] ?? null) !== ($row['status'] ?? null))) || $destinationChanged) {
                $values['security_epoch'] = Account::nextSecurityEpoch($this->epoch($row['security_epoch'] ?? null));
            }
            $query->update($values);
        }, 3);
    }

    /** @throws \Throwable */
    private function verifyExact(string $accountId, int $verifiedAt, ?string $email = null): bool
    {
        return $this->connection()->transaction(function (Connection $connection) use ($accountId, $verifiedAt, $email): bool {
            $this->lockAccountWrites($connection, $accountId);
            $query = $connection->table($this->table('accounts'))->where('id', '=', $accountId);
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            if ($row === null || ($row['id'] ?? null) !== $accountId) {
                return false;
            }

            $account = $this->mapAccount($row);
            $metadata = $account->metadata();
            if ($email !== null && ($verifiedAt < 1 || !$this->matchesEmail($account, $email))) {
                return false;
            }

            $verified = $account->withEmailVerification($verifiedAt);
            $status = $verified->status();
            $verifiedMetadata = $verified->metadata();
            // Native JSON storage may reorder object keys. Keep strict value
            // comparison without requiring the original top-level key order.
            ksort($metadata);
            ksort($verifiedMetadata);
            if ($status === $account->status() && $metadata === $verifiedMetadata) {
                return true;
            }

            return $query->update([
                'status' => $status->value,
                'metadata' => DBLayerJson::encode($verified->metadata()),
                'security_epoch' => $verified->securityEpoch(),
            ]) === 1;
        }, 3) === true;
    }
}
