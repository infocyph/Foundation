<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;

abstract class AbstractInMemoryFamilyTokenStore
{
    /**
     * @var array<string, AbstractFamilyTokenRecord>
     */
    protected array $records = [];

    /**
     * @var array<string, true>
     */
    protected array $revokedFamilies = [];

    /** @var array<string, true> */
    private array $issuedFamilies = [];

    public function __construct(
        protected readonly ClockInterface $clock = new SystemClock(),
    ) {}

    public function revokeFamily(string $familyId): void
    {
        if (!isset($this->issuedFamilies[$familyId])) {
            return;
        }

        $this->revokedFamilies[$familyId] = true;

        $now = $this->clock->now();
        foreach ($this->records as $recordId => $record) {
            if ($record->familyId !== $familyId || $record->isRevoked()) {
                continue;
            }

            $this->records[$recordId] = $record->withRevokedAt($now);
        }
    }

    public function wasFamilyRevoked(string $familyId): bool
    {
        return isset($this->revokedFamilies[$familyId]);
    }

    protected function findStored(string $recordId): ?AbstractFamilyTokenRecord
    {
        return $this->records[$recordId] ?? null;
    }

    /** @throws \LogicException */
    protected function matchesAccount(AbstractFamilyTokenRecord $record, AccountProviderInterface $accounts): bool
    {
        if (!$accounts instanceof InMemoryAccountStore) {
            throw new \LogicException('In-memory credentials require the in-memory account owner.');
        }

        $account = $accounts->findById($record->accountId);

        return $account !== null && $record->matchesAccount($account);
    }

    protected function rotateStoredIfActive(AbstractFamilyTokenRecord $expected, AbstractFamilyTokenRecord $replacement): bool
    {
        $actual = $this->records[$expected->id] ?? null;
        $now = $this->clock->now();
        if (!$actual instanceof AbstractFamilyTokenRecord
            || $actual->accountId !== $expected->accountId
            || $actual->familyId !== $expected->familyId
            || $actual->securityEpoch !== $expected->securityEpoch
            || $replacement->accountId !== $expected->accountId
            || $replacement->familyId !== $expected->familyId
            || $replacement->securityEpoch !== $expected->securityEpoch
            || $actual->rotatedAt !== null
            || $actual->isRevoked()
            || $actual->isExpiredAt($now)
            || isset($this->revokedFamilies[$actual->familyId])
            || isset($this->records[$replacement->id])
        ) {
            return false;
        }

        $this->records[$expected->id] = $actual->withRotatedAt($now);
        $this->records[$replacement->id] = $replacement;

        return true;
    }

    /** @throws \LogicException */
    protected function saveStored(AbstractFamilyTokenRecord $record): void
    {
        if (isset($this->records[$record->id]) || isset($this->issuedFamilies[$record->familyId])) {
            throw new \LogicException('Duplicate token or family identity.');
        }

        $this->records[$record->id] = $record;
        $this->issuedFamilies[$record->familyId] = true;
    }
}
