<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredential;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredentialCompareAndSwapStoreInterface;

/**
 * Application-selectable in-memory passkey credential store.
 *
 * @api
 */
final class InMemoryPasskeyCredentialStore implements PasskeyCredentialCompareAndSwapStoreInterface
{
    /** @var array<string, string> */
    private array $credentialIds = [];

    /** @var array<string, PasskeyCredential> */
    private array $credentials = [];

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    #[\Override]
    public function compareAndSwap(?PasskeyCredential $expected, PasskeyCredential $updated): bool
    {
        $current = $this->credentials[$updated->id] ?? null;

        if ($expected === null) {
            if (!$updated->hasValidState() || $updated->revision !== 0 || $current !== null || $this->hasCredentialId($updated->credentialId)) {
                return false;
            }

            $this->credentials[$updated->id] = $updated;
            $this->credentialIds[$updated->credentialId] = $updated->id;

            return true;
        }

        if (
            !$current instanceof PasskeyCredential
            || !$updated->isSuccessorOf($expected)
            || !$current->matchesIdentity($expected)
            || $current->isRevoked()
            || $current->revision !== $expected->revision
        ) {
            return false;
        }

        $this->credentials[$updated->id] = $updated;

        return true;
    }

    /** @throws \LogicException */
    #[\Override]
    public function compareAndSwapForAccount(?PasskeyCredential $expected, PasskeyCredential $updated, int $securityEpoch, AccountProviderInterface $accounts, ?LockoutStoreInterface $locks = null): bool
    {
        if (!$accounts instanceof InMemoryAccountStore) {
            throw new \LogicException('In-memory passkeys require the in-memory account owner.');
        }
        if ($locks !== null && !$locks instanceof InMemoryLockoutStore) {
            throw new \LogicException('In-memory passkey authentication requires the in-memory lockout owner.');
        }
        $account = $accounts->findById($updated->accountId);

        return $account !== null && $account->id() === $updated->accountId && $account->status() === AccountStatus::ACTIVE
            && $securityEpoch > 0 && $account->securityEpoch() === $securityEpoch
            && ($locks === null || !$locks->isLocked($updated->accountId)) && $this->compareAndSwap($expected, $updated);
    }

    #[\Override]
    public function findByCredentialId(string $credentialId): ?PasskeyCredential
    {
        $id = $this->credentialIds[$credentialId] ?? null;
        $credential = $id === null ? null : ($this->credentials[$id] ?? null);

        return $credential !== null && $credential->credentialId === $credentialId && !$credential->isRevoked() ? $credential : null;
    }

    #[\Override]
    public function findForAccount(string $accountId): array
    {
        return array_values(array_filter(
            $this->credentials,
            static fn(PasskeyCredential $credential): bool => $credential->accountId === $accountId && !$credential->isRevoked(),
        ));
    }

    /** @throws \OverflowException */
    #[\Override]
    public function revoke(string $credentialId): void
    {
        $credential = $this->findByCredentialId($credentialId);
        if ($credential !== null) {
            $this->credentials[$credential->id] = $credential->revokedAt($this->clock->now());
        }
    }

    /** @throws \LogicException */
    #[\Override]
    public function save(PasskeyCredential $credential): void
    {
        if (!$credential->hasValidState()) {
            throw new \LogicException('Invalid passkey credential state.');
        }
        if (isset($this->credentials[$credential->id]) || $this->hasCredentialId($credential->credentialId)) {
            throw new \LogicException('Duplicate passkey credential identity.');
        }

        $this->credentials[$credential->id] = $credential;
        $this->credentialIds[$credential->credentialId] = $credential->id;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function updateUsage(string $credentialId, int $signCount, int $usedAt): void
    {
        $credential = $this->findByCredentialId($credentialId);
        if (!$credential instanceof PasskeyCredential) {
            return;
        }

        if (!$this->compareAndSwap($credential, $credential->used($signCount, $usedAt))) {
            throw new \RuntimeException('Passkey credential changed concurrently during usage persistence.');
        }
    }

    private function hasCredentialId(string $credentialId): bool
    {
        return isset($this->credentialIds[$credentialId]);
    }
}
