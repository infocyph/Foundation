<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Exception\StorageException;

final class InMemoryAccountStore implements AccountProviderInterface, AccountStoreInterface
{
    /**
     * @var array<string, AccountInterface>
     */
    private array $accounts = [];

    /** @var array<string, string> */
    private array $identifiers = [];

    /** @throws \LogicException|\OverflowException */
    #[\Override]
    public function commitLogin(AccountInterface $expected, AuthSession $session, SessionStoreInterface $sessions, LockoutStoreInterface $locks, #[\SensitiveParameter] ?string $rehash = null): bool
    {
        if (!$sessions instanceof InMemorySessionStore || !$locks instanceof InMemoryLockoutStore) {
            throw new \LogicException('In-memory login requires the in-memory session and lockout owners.');
        }
        $actual = $this->accounts[$expected->id()] ?? null;
        if (!$actual instanceof Account || !$session->matchesAccount($expected) || !$session->matchesAccount($actual)
            || $actual->identifier() !== $expected->identifier() || $actual->passwordHash() === null
            || $actual->passwordHash() !== $expected->passwordHash() || $actual->metadata() !== $expected->metadata()
        ) {
            return false;
        }
        if ($sessions->find($session->id) !== null || $locks->isLocked($expected->id())) {
            return false;
        }

        $sessions->create($session);
        if ($rehash !== null) {
            $this->accounts[$expected->id()] = $actual->withPasswordHash($rehash, false);
        }

        return true;
    }

    /** @throws \OverflowException */
    #[\Override]
    public function compareAndSwapPasswordHash(string $accountId, #[\SensitiveParameter] string $expectedHash, #[\SensitiveParameter] string $passwordHash, int $expectedEpoch): bool
    {
        $account = $this->accounts[$accountId] ?? null;
        $stored = $account?->passwordHash();
        if (!$account instanceof Account || $stored === null || !hash_equals($stored, $expectedHash)
            || $expectedEpoch < 1 || $account->securityEpoch() !== $expectedEpoch || !$account->status()->allowsPasswordChange()
        ) {
            return false;
        }

        $this->accounts[$accountId] = $account->withPasswordHash($passwordHash);

        return true;
    }

    /** @throws \OverflowException|\RuntimeException */
    #[\Override]
    public function createIfAbsent(AccountInterface $account): bool
    {
        if (isset($this->accounts[$account->id()]) || $this->findByIdentifier($account->identifier()) !== null) {
            return false;
        }

        $this->save($account);

        return true;
    }

    #[\Override]
    public function findById(string $id): ?AccountInterface
    {
        return $this->accounts[$id] ?? null;
    }

    #[\Override]
    public function findByIdentifier(string $identifier): ?AccountInterface
    {
        $id = $this->identifiers[$identifier] ?? null;

        return $id === null ? null : $this->findById($id);
    }

    /** @throws \Infocyph\Foundation\Auth\Exception\StorageException|\OverflowException */
    #[\Override]
    public function markVerified(string $accountId, int $verifiedAt): void
    {
        $account = $this->requireConcreteAccount($accountId);
        $metadata = $account->metadata();
        $metadata['verified_at'] = $verifiedAt;

        $updated = $account
            ->withMetadata($metadata)
            ->withStatus($account->status() === AccountStatus::PENDING_VERIFICATION ? AccountStatus::ACTIVE : $account->status());

        $this->accounts[$accountId] = $updated;
    }

    /** @throws \OverflowException */
    #[\Override]
    public function markVerifiedForEmail(string $accountId, string $email, int $verifiedAt): bool
    {
        $account = $this->accounts[$accountId] ?? null;
        if (!$account instanceof Account) {
            return false;
        }

        $storedEmail = Account::emailDestination($account->identifier(), $account->metadata());
        if ($storedEmail === null || strcasecmp($storedEmail, $email) !== 0) {
            return false;
        }

        $metadata = $account->metadata();
        $metadata['verified_at'] = $verifiedAt;
        $this->accounts[$accountId] = $account
            ->withMetadata($metadata)
            ->withStatus($account->status() === AccountStatus::PENDING_VERIFICATION ? AccountStatus::ACTIVE : $account->status());

        return true;
    }

    /** @throws \OverflowException|\RuntimeException */
    #[\Override]
    public function save(AccountInterface $account): void
    {
        $id = $account->id();
        $identifier = $account->identifier();
        $owner = $this->identifiers[$identifier] ?? null;
        if ($owner !== null && $owner !== $id) {
            throw new \RuntimeException('Authentication record conflicts with a different exact identity.');
        }

        $actual = $this->accounts[$id] ?? null;
        $epoch = $actual?->securityEpoch() ?? 1;
        $metadata = $account->metadata();
        $destinationChanged = $actual !== null
            && Account::emailDestination($actual->identifier(), $actual->metadata()) !== Account::emailDestination($identifier, $metadata);
        if ($actual !== null && (
            $actual->identifier() !== $account->identifier()
            || $actual->status() !== $account->status()
            || $actual->passwordHash() !== $account->passwordHash()
            || $destinationChanged
        )) {
            $epoch = Account::nextSecurityEpoch($epoch);
        }

        $updated = new Account(
            $account->id(),
            $account->identifier(),
            $account->status(),
            $account->passwordHash(),
            $destinationChanged ? Account::withoutEmailVerification($metadata) : $metadata,
            $epoch,
        );
        if ($actual !== null && $actual->identifier() !== $identifier) {
            unset($this->identifiers[$actual->identifier()]);
        }
        $this->accounts[$id] = $updated;
        $this->identifiers[$identifier] = $id;
    }

    /** @throws \Infocyph\Foundation\Auth\Exception\StorageException|\OverflowException */
    #[\Override]
    public function updateMetadata(string $accountId, array $metadata): void
    {
        $account = $this->requireConcreteAccount($accountId);
        $this->accounts[$accountId] = $account->withMetadata($metadata);
    }

    /** @throws \Infocyph\Foundation\Auth\Exception\StorageException|\OverflowException */
    #[\Override]
    public function updatePasswordHash(string $accountId, string $passwordHash): void
    {
        $account = $this->requireConcreteAccount($accountId);
        $this->accounts[$accountId] = $account->withPasswordHash($passwordHash);
    }

    /** @throws \Infocyph\Foundation\Auth\Exception\StorageException|\OverflowException */
    #[\Override]
    public function updateStatus(string $accountId, AccountStatus $status): void
    {
        $account = $this->requireConcreteAccount($accountId);
        $this->accounts[$accountId] = $account->withStatus($status);
    }

    /**
     * @throws \Infocyph\Foundation\Auth\Exception\StorageException
     */
    private function requireAccount(string $accountId): AccountInterface
    {
        $account = $this->accounts[$accountId] ?? null;

        if ($account === null) {
            throw new StorageException(sprintf('Account "%s" was not found.', $accountId));
        }

        return $account;
    }

    /**
     * @throws \Infocyph\Foundation\Auth\Exception\StorageException
     */
    private function requireConcreteAccount(string $accountId): Account
    {
        $account = $this->requireAccount($accountId);

        if (!$account instanceof Account) {
            throw new StorageException(sprintf('Account "%s" must be an %s instance for in-memory mutation.', $accountId, Account::class));
        }

        return $account;
    }
}
