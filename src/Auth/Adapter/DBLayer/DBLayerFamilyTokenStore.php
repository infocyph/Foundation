<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;

abstract readonly class DBLayerFamilyTokenStore extends ClockedDBLayerStore
{
    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    protected function revokeTokenFamily(string $table, string $familyId): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($table, $familyId): void {
            $tableName = $this->table($table);
            $family = $this->familyQuery($connection, $table, $familyId);
            $owner = $family->cloneBuilder()->lockForUpdate()->first();
            if ($owner === null || ($owner['revoked_at'] ?? null) !== null) {
                return;
            }

            $now = $this->now();
            $family->update(['revoked_at' => $now]);
            $rows = $connection->table($tableName)
                ->addSelectAs('id', 'id')->addSelectAs('family_id', 'family_id')
                ->where('family_id', '=', $familyId)->whereNull('revoked_at')
                ->orderBy('id', 'asc')->lockForUpdate()->get();
            foreach ($rows as $row) {
                $id = $this->string($row['id'] ?? null);
                if ($id !== '' && ($row['family_id'] ?? null) === $familyId) {
                    $connection->table($tableName)->where('id', '=', $id)->whereNull('revoked_at')->update(['revoked_at' => $now]);
                }
            }
        }, 3);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @param non-empty-string $hashColumn
     * @param callable():void $saveReplacement
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    protected function rotateTokenIfActive(
        string $table,
        string $tokenId,
        string $accountId,
        string $familyId,
        string $hashColumn,
        string $tokenHash,
        callable $saveReplacement,
    ): bool {
        return $this->connection()->transaction(function (Connection $connection) use (
            $table,
            $tokenId,
            $accountId,
            $familyId,
            $hashColumn,
            $tokenHash,
            $saveReplacement,
        ): bool {
            $owner = $this->familyQuery($connection, $table, $familyId)->lockForUpdate()->first();
            if ($owner === null || ($owner['account_id'] ?? null) !== $accountId || ($owner['revoked_at'] ?? null) !== null) {
                return false;
            }

            $now = $this->now();
            $query = $connection->table($this->table($table))->where('id', '=', $tokenId)
                ->where('account_id', '=', $accountId)->where('family_id', '=', $familyId)
                ->where($hashColumn, '=', $tokenHash)->whereNull('rotated_at')->whereNull('revoked_at')
                ->where('expires_at', '>', $now);
            $row = $query->cloneBuilder()->lockForUpdate()->first();
            if ($row === null || !$this->matchesToken($row, $tokenId, $accountId, $familyId, $hashColumn, $tokenHash)) {
                return false;
            }

            if ($query->update(['rotated_at' => $now]) !== 1) {
                return false;
            }

            $saveReplacement();

            return true;
        }, attempts: 3) === true;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    protected function tokenFamilyWasRevoked(string $table, string $familyId): bool
    {
        return $this->familyQuery($this->connection(), $table, $familyId)->whereNotNull('revoked_at')->first() !== null;
    }

    /**
     * @param array<string, mixed> $record
     * @throws \Throwable
     */
    protected function issueToken(string $table, string $familyId, string $accountId, array $record): void
    {
        $created = $this->connection()->transaction(function (Connection $connection) use ($table, $familyId, $accountId, $record): bool {
            if (!$connection->table($this->table('tokenFamilies'))->insertIfAbsent([
                'id' => hash('sha3-256', $table . ':' . $familyId),
                'account_id' => $accountId,
                'family_id' => $familyId,
                'kind' => $table,
            ], ['id'])) {
                return false;
            }

            $this->insertRecord($table, $record);

            return true;
        }, 3);
        if ($created !== true) {
            throw new \LogicException('Token family identity already exists.');
        }
    }

    /** @throws \Throwable */
    private function familyQuery(Connection $connection, string $table, string $familyId): \Infocyph\DBLayer\Query\QueryBuilder
    {
        return $connection->table($this->table('tokenFamilies'))
            ->where('id', '=', hash('sha3-256', $table . ':' . $familyId));
    }

    /**
     * @param array<string,mixed> $row
     */
    private function matchesToken(array $row, string $tokenId, string $accountId, string $familyId, string $hashColumn, string $tokenHash): bool
    {
        return ($row['id'] ?? null) === $tokenId
            && ($row['account_id'] ?? null) === $accountId
            && ($row['family_id'] ?? null) === $familyId
            && ($row[$hashColumn] ?? null) === $tokenHash;
    }
}
