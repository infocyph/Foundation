<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;

abstract readonly class DBLayerFamilyTokenStore extends ClockedDBLayerStore
{
    /**
     * @param array<string, mixed> $row
     * @throws \Throwable
     */
    protected function hasFamilyOwner(string $table, array $row): bool
    {
        $familyId = $this->string($row['family_id'] ?? null);
        $accountId = $this->string($row['account_id'] ?? null);
        if ($familyId === '' || $accountId === '') {
            return false;
        }

        return $this->matchesFamily($this->familyQuery($this->connection(), $table, $familyId)->first(), $table, $familyId, $accountId);
    }

    /**
     * @param array<string, mixed> $record
     * @throws \Throwable
     */
    protected function issueToken(string $table, string $familyId, string $accountId, array $record, ?AccountProviderInterface $accounts = null): bool
    {
        $connection = $accounts === null ? $this->connection() : $this->accountConnection($accounts);

        return $connection->transaction(function (Connection $connection) use ($table, $familyId, $accountId, $record, $accounts): bool {
            if ($accounts !== null && !$this->lockEligibleAccount($connection, $accountId, $this->epoch($record['security_epoch'] ?? null))) {
                return false;
            }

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
        }, 3) === true;
    }

    /** @throws \Throwable */
    protected function lockActiveFamily(Connection $connection, string $table, string $familyId, string $accountId): bool
    {
        $owner = $this->mutationQuery($this->familyQuery($connection, $table, $familyId))->first();

        return $this->matchesFamily($owner, $table, $familyId, $accountId) && ($owner['revoked_at'] ?? null) === null;
    }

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
            $owner = $this->mutationQuery($family->cloneBuilder())->first();
            if (!$this->matchesFamily($owner, $table, $familyId) || ($owner['revoked_at'] ?? null) !== null) {
                return;
            }

            $now = $this->now();
            $family->update(['revoked_at' => $now]);
            $rows = $this->mutationQuery($connection->table($tableName)
                ->addSelectAs('id', 'id')->addSelectAs('family_id', 'family_id')
                ->where('family_id', '=', $familyId)->whereNull('revoked_at')
                ->orderBy('id', 'asc'))->get();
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
     * @param array<string, string|null> $bindings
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
        int $securityEpoch,
        array $bindings,
        callable $saveReplacement,
        ?AccountProviderInterface $accounts = null,
    ): bool {
        $connection = $accounts === null ? $this->connection() : $this->accountConnection($accounts);

        return $connection->transaction(function (Connection $connection) use (
            $table,
            $tokenId,
            $accountId,
            $familyId,
            $hashColumn,
            $tokenHash,
            $securityEpoch,
            $bindings,
            $saveReplacement,
            $accounts,
        ): bool {
            if ($accounts !== null && !$this->lockEligibleAccount($connection, $accountId, $securityEpoch)) {
                return false;
            }
            if (!$this->lockActiveFamily($connection, $table, $familyId, $accountId)) {
                return false;
            }

            $now = $this->now();
            $query = $connection->table($this->table($table))->where('id', '=', $tokenId)
                ->where('account_id', '=', $accountId)->where('family_id', '=', $familyId)
                ->where('security_epoch', '=', $securityEpoch)
                ->where($hashColumn, '=', $tokenHash)->whereNull('rotated_at')->whereNull('revoked_at')
                ->where('expires_at', '>', $now);
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            if ($row === null || $this->epoch($row['security_epoch'] ?? null) !== $securityEpoch
                || !$this->matchesToken($row, $tokenId, $accountId, $familyId, $hashColumn, $tokenHash, $bindings)
            ) {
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
        $owner = $this->familyQuery($this->connection(), $table, $familyId)->first();

        return $owner !== null && (!$this->matchesFamily($owner, $table, $familyId) || ($owner['revoked_at'] ?? null) !== null);
    }

    /** @throws \Throwable */
    private function familyQuery(Connection $connection, string $table, string $familyId): \Infocyph\DBLayer\Query\QueryBuilder
    {
        return $connection->table($this->table('tokenFamilies'))
            ->where('id', '=', hash('sha3-256', $table . ':' . $familyId));
    }

    /** @param array<string, mixed>|null $owner */
    private function matchesFamily(?array $owner, string $table, string $familyId, ?string $accountId = null): bool
    {
        return $owner !== null
            && ($owner['kind'] ?? null) === $table
            && ($owner['family_id'] ?? null) === $familyId
            && ($accountId === null || ($owner['account_id'] ?? null) === $accountId);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string, string|null> $bindings
     */
    private function matchesToken(array $row, string $tokenId, string $accountId, string $familyId, string $hashColumn, string $tokenHash, array $bindings): bool
    {
        return ($row['id'] ?? null) === $tokenId
            && ($row['account_id'] ?? null) === $accountId
            && ($row['family_id'] ?? null) === $familyId
            && ($row[$hashColumn] ?? null) === $tokenHash
            && array_all($bindings, static fn(?string $value, string $column): bool => array_key_exists($column, $row) && $row[$column] === $value);
    }
}
