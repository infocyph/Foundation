<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerJson;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthAuthorizationStoreInterface;

final readonly class DBLayerEpicryptOAuthAuthorizationStore extends DBLayerStore implements OAuthAuthorizationStoreInterface
{
    /**
     * @throws \Throwable
     */
    #[\Override]
    public function create(OAuthAuthorizationRecord $record): bool
    {
        $values = [
            'id' => $record->authorizationId,
            'client_id' => $record->clientId,
            'account_id' => $record->subject,
            'scopes' => DBLayerJson::encodeList($record->scopes),
            'audiences' => DBLayerJson::encodeList($record->audiences),
            'created_at' => $record->authorizedAt,
            'expires_at' => $record->expiresAt,
            'revoked_at' => $record->revokedAt,
            'metadata' => null,
        ];

        return $this->query('oauthAuthorizations')->insertIfAbsent($values, ['id']);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $authorizationId): ?OAuthAuthorizationRecord
    {
        return $this->findUsing($this->connection(), $authorizationId);
    }

    /** @throws \Throwable */
    #[\Override]
    public function recent(int $limit = 100, ?string $clientId = null): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new \InvalidArgumentException('OAuth authorization list limit must be between 1 and 500.');
        }
        $query = $this->query('oauthAuthorizations');
        $clientId = $clientId === '' ? null : $clientId;
        if ($clientId !== null) {
            $query->where('client_id', '=', $clientId);
        }

        $records = [];
        $query->orderBy('created_at', 'desc')->orderBy('id', 'asc')->chunk(
            $limit,
            /** @param list<array<string,mixed>> $rows */
            function (array $rows) use (&$records, $clientId, $limit): bool {
                foreach ($rows as $row) {
                    if ($clientId !== null && ($row['client_id'] ?? null) !== $clientId) {
                        continue;
                    }
                    $record = $this->map($row, $this->string($row['id'] ?? ''));
                    if ($record !== null) {
                        $records[] = $record;
                        if (count($records) === $limit) {
                            return false;
                        }
                    }
                }

                return true;
            },
        );

        return $records;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    #[\Override]
    public function revoke(string $authorizationId, int $revokedAt): ?OAuthAuthorizationRecord
    {
        return $this->revokeWithResult($authorizationId, $revokedAt)['record'];
    }

    /** @throws \Throwable */
    #[\Override]
    public function revokeWithResult(string $authorizationId, int $revokedAt): array
    {
        $result = $this->connection()->transaction(function (Connection $transaction) use ($authorizationId, $revokedAt): array {
            $affected = $transaction->table($this->table('oauthAuthorizations'))
                ->where('id', '=', $authorizationId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $revokedAt]);
            $record = $this->findUsing($transaction, $authorizationId);
            if ($affected > 0 && $record === null) {
                throw new \RuntimeException('Updated OAuth authorization has no matching protocol record.');
            }

            return ['record' => $record, 'changed' => $affected === 1];
        });

        if (!is_array($result)
            || !is_bool($result['changed'] ?? null)
            || !array_key_exists('record', $result)
            || ($result['record'] !== null && !$result['record'] instanceof OAuthAuthorizationRecord)
            || ($result['changed'] && $result['record'] === null)
        ) {
            throw new \RuntimeException('OAuth authorization transaction returned an invalid result.');
        }

        return ['record' => $result['record'], 'changed' => $result['changed']];
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function findUsing(Connection $connection, string $authorizationId): ?OAuthAuthorizationRecord
    {
        $row = $connection->table($this->table('oauthAuthorizations'))->where('id', '=', $authorizationId)->first();

        return $row !== null ? $this->map($row, $authorizationId) : null;
    }

    /**
     * @param array<string,mixed> $row
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    private function map(array $row, string $authorizationId): ?OAuthAuthorizationRecord
    {
        if (($row['id'] ?? null) !== $authorizationId) {
            return null;
        }

        $subject = $this->stringOrNull($row['account_id'] ?? null);
        $expiresAt = $this->intOrNull($row['expires_at'] ?? null);
        if ($subject === null || $expiresAt === null) {
            return null;
        }

        return new OAuthAuthorizationRecord(
            authorizationId: $authorizationId,
            subject: $subject,
            clientId: $this->string($row['client_id'] ?? ''),
            scopes: DBLayerJson::decodeStringList($row['scopes'] ?? null),
            audiences: DBLayerJson::decodeStringList($row['audiences'] ?? null),
            authorizedAt: $this->int($row['created_at'] ?? 0),
            expiresAt: $expiresAt,
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
        );
    }
}
