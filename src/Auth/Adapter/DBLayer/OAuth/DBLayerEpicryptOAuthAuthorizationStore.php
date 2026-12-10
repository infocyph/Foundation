<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationStoreInterface;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerJson;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;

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
        $result = $this->connection()->transaction(function (Connection $transaction) use ($authorizationId, $revokedAt): ?OAuthAuthorizationRecord {
            $affected = $transaction->table($this->table('oauthAuthorizations'))
                ->where('id', '=', $authorizationId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $revokedAt]);
            $record = $this->findUsing($transaction, $authorizationId);
            if ($affected > 0 && $record === null) {
                throw new \RuntimeException('Updated OAuth authorization has no matching protocol record.');
            }

            return $record;
        });

        return $result instanceof OAuthAuthorizationRecord ? $result : null;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function findUsing(Connection $connection, string $authorizationId): ?OAuthAuthorizationRecord
    {
        $row = $connection->table($this->table('oauthAuthorizations'))->where('id', '=', $authorizationId)->first();
        if ($row === null || ($row['id'] ?? null) !== $authorizationId) {
            return null;
        }

        $subject = $this->stringOrNull($row['account_id'] ?? null);
        $expiresAt = $this->intOrNull($row['expires_at'] ?? null);
        if ($subject === null || $expiresAt === null) {
            return null;
        }

        return new OAuthAuthorizationRecord(
            authorizationId: $this->string($row['id'] ?? ''),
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
