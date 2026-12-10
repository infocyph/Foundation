<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord;
use Infocyph\Foundation\Auth\Contract\Storage\RefreshTokenStoreInterface;

final class InMemoryRefreshTokenStore extends AbstractInMemoryFamilyTokenStore implements RefreshTokenStoreInterface
{
    #[\Override]
    public function find(string $tokenId): ?RefreshTokenRecord
    {
        $record = $this->findStored($tokenId);

        if (!$record instanceof RefreshTokenRecord) {
            return null;
        }

        return $record;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function rotate(string $tokenId, RefreshTokenRecord $replacement): void
    {
        $current = $this->find($tokenId);
        if ($current === null || !$this->rotateIfActive($current, $replacement)) {
            throw new \RuntimeException('Token cannot be rotated more than once.');
        }
    }

    #[\Override]
    public function rotateIfActive(RefreshTokenRecord $current, RefreshTokenRecord $replacement): bool
    {
        $actual = $this->find($current->id);

        return $actual !== null
            && hash_equals($actual->tokenHash, $current->tokenHash)
            && $actual->clientId === $current->clientId
            && $actual->deviceId === $current->deviceId
            && $replacement->clientId === $current->clientId
            && $replacement->deviceId === $current->deviceId
            && $this->rotateStoredIfActive($current, $replacement);
    }

    /** @throws \LogicException */
    #[\Override]
    public function save(RefreshTokenRecord $record): void
    {
        $this->saveStored($record);
    }
}
