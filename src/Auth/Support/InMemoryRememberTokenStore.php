<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\RememberTokenStoreInterface;

final class InMemoryRememberTokenStore extends AbstractInMemoryFamilyTokenStore implements RememberTokenStoreInterface
{
    #[\Override]
    public function find(string $recordId): ?RememberTokenRecord
    {
        $record = $this->findStored($recordId);

        return $record instanceof RememberTokenRecord ? $record : null;
    }

    #[\Override]
    public function findBySelector(string $selector): ?RememberTokenRecord
    {
        foreach ($this->records as $record) {
            if ($record instanceof RememberTokenRecord && $record->selector === $selector) {
                return $record;
            }
        }

        return null;
    }

    /** @throws \LogicException */
    #[\Override]
    public function markUsed(RememberTokenRecord $expected, int $usedAt, ?AccountProviderInterface $accounts = null): ?RememberTokenRecord
    {
        if ($accounts !== null && !$this->matchesAccount($expected, $accounts)) {
            return null;
        }

        $record = $this->find($expected->id);
        if ($record === null || !$record->matchesCredential($expected) || $record->isRevoked()
            || $record->rotatedAt !== null || $record->isExpiredAt($this->clock->now())
            || $this->wasFamilyRevoked($record->familyId)
        ) {
            return null;
        }

        if ($record->lastUsedAt !== null && $usedAt <= $record->lastUsedAt) {
            return $record;
        }

        return $this->records[$expected->id] = $record->withLastUsedAt($usedAt);
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function rotate(string $recordId, RememberTokenRecord $replacement): void
    {
        $current = $this->find($recordId);
        if ($current === null || !$this->rotateIfActive($current, $replacement)) {
            throw new \RuntimeException('Token cannot be rotated more than once.');
        }
    }

    /** @throws \LogicException */
    #[\Override]
    public function rotateIfActive(RememberTokenRecord $current, RememberTokenRecord $replacement, ?AccountProviderInterface $accounts = null): bool
    {
        if ($accounts !== null && !$this->matchesAccount($current, $accounts)) {
            return false;
        }

        $actual = $this->find($current->id);

        return $actual !== null
            && $actual->matchesCredential($current)
            && $replacement->deviceId === $current->deviceId
            && $this->rotateStoredIfActive($current, $replacement);
    }

    /** @throws \LogicException */
    #[\Override]
    public function save(RememberTokenRecord $record): void
    {
        $this->saveStored($record);
    }

    /** @throws \LogicException */
    #[\Override]
    public function saveForAccount(RememberTokenRecord $record, AccountProviderInterface $accounts): bool
    {
        if (!$this->matchesAccount($record, $accounts)) {
            return false;
        }

        $this->saveStored($record);

        return true;
    }
}
