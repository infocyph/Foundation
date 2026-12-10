<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Mfa\MfaFactor;
use Infocyph\Foundation\Auth\Mfa\MfaFactorCompareAndSwapStoreInterface;

final class InMemoryMfaFactorStore implements MfaFactorCompareAndSwapStoreInterface
{
    /** @var array<string, MfaFactor> */
    private array $factors = [];

    /** @var array<string, true> */
    private array $removed = [];

    #[\Override]
    public function compareAndSwap(?MfaFactor $expected, MfaFactor $updated): bool
    {
        if ($expected === null) {
            if ($updated->revision !== 0 || isset($this->factors[$updated->id]) || isset($this->removed[$updated->id])) {
                return false;
            }

            $this->factors[$updated->id] = $updated;

            return true;
        }

        $current = $this->factors[$expected->id] ?? null;
        if (!$current instanceof MfaFactor
            || $updated->id !== $expected->id
            || $current->accountId !== $expected->accountId
            || $updated->accountId !== $expected->accountId
            || $current->type !== $expected->type
            || $updated->type !== $expected->type
            || $current->createdAt !== $expected->createdAt
            || $updated->createdAt !== $expected->createdAt
            || $current->revision !== $expected->revision
            || $updated->revision !== $expected->revision + 1
        ) {
            return false;
        }

        $this->factors[$updated->id] = $updated;

        return true;
    }

    #[\Override]
    public function findFactor(string $accountId, string $factorId): ?MfaFactor
    {
        $factor = $this->factors[$factorId] ?? null;

        return $factor !== null && $factor->accountId === $accountId ? $factor : null;
    }

    #[\Override]
    public function findForAccount(string $accountId): array
    {
        return array_values(array_filter(
            $this->factors,
            static fn(MfaFactor $factor): bool => $factor->accountId === $accountId,
        ));
    }

    #[\Override]
    public function remove(MfaFactor $expected): bool
    {
        $current = $this->factors[$expected->id] ?? null;
        if ($current === null
            || $current->accountId !== $expected->accountId
            || $current->type !== $expected->type
            || $current->createdAt !== $expected->createdAt
            || $current->revision !== $expected->revision
        ) {
            return false;
        }

        unset($this->factors[$expected->id]);
        $this->removed[$expected->id] = true;

        return true;
    }

    /** @throws \LogicException */
    #[\Override]
    public function save(MfaFactor $factor): void
    {
        if (isset($this->factors[$factor->id]) || isset($this->removed[$factor->id])) {
            throw new \LogicException('Duplicate MFA factor identity.');
        }

        $this->factors[$factor->id] = $factor;
    }
}
