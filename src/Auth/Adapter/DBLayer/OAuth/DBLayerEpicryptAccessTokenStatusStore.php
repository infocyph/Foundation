<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAccessTokenStatusRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAccessTokenStatusStoreInterface;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;

final readonly class DBLayerEpicryptAccessTokenStatusStore extends DBLayerStore implements OAuthAccessTokenStatusStoreInterface
{
    /**
     * @throws \Throwable
     */
    #[\Override]
    public function create(OAuthAccessTokenStatusRecord $record): bool
    {
        $id = $this->id($record->issuer, $record->tokenId);

        $values = [
            'id' => $id,
            'issuer' => $record->issuer,
            'token_id' => $record->tokenId,
            'subject' => $record->subject,
            'client_id' => $record->clientId,
            'authorization_id' => $record->authorizationId,
            'expires_at' => $record->expiresAt,
            'revoked_at' => $record->revokedAt,
        ];

        return $this->query('oauthAccessStatuses')->insertIfAbsent($values, ['id']);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $issuer, string $tokenId): ?OAuthAccessTokenStatusRecord
    {
        $row = $this->query('oauthAccessStatuses')->where('id', '=', $this->id($issuer, $tokenId))->first();

        return $row !== null ? $this->map($row, $issuer, $tokenId) : null;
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
    public function revoke(string $issuer, string $tokenId, int $revokedAt): ?OAuthAccessTokenStatusRecord
    {
        $id = $this->id($issuer, $tokenId);
        $result = $this->connection()->transaction(function (Connection $transaction) use ($issuer, $tokenId, $revokedAt, $id): ?OAuthAccessTokenStatusRecord {
            $table = $this->table('oauthAccessStatuses');
            $affected = $transaction->table($table)->where('id', '=', $id)->whereNull('revoked_at')->update(['revoked_at' => $revokedAt]);
            $row = $this->mutationQuery($transaction->table($table)->where('id', '=', $id))->first();
            $record = $row !== null ? $this->map($row, $issuer, $tokenId) : null;
            if ($affected > 0 && $record === null) {
                throw new \RuntimeException('Updated OAuth access-token status has no matching identity.');
            }

            return $record;
        });

        return $result instanceof OAuthAccessTokenStatusRecord ? $result : null;
    }

    /** @throws \InvalidArgumentException */
    private function id(string $issuer, string $tokenId): string
    {
        if (str_contains($issuer, "\0") || str_contains($tokenId, "\0")) {
            throw new \InvalidArgumentException('OAuth identity components must not contain NUL bytes.');
        }

        return hash('sha256', "foundation.oauth.access-status\0" . $issuer . "\0" . $tokenId);
    }

    /**
     * @param array<string,mixed> $row
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \RuntimeException
     */
    private function map(array $row, string $issuer, string $tokenId): OAuthAccessTokenStatusRecord
    {
        if (!hash_equals($issuer, $this->string($row['issuer'] ?? ''))
            || !hash_equals($tokenId, $this->string($row['token_id'] ?? ''))) {
            throw new \RuntimeException('Stored OAuth access-token status identity is malformed.');
        }

        if (!$this->validUnsignedFields($row, ['expires_at'], ['revoked_at'])) {
            throw new \RuntimeException('Stored OAuth access-token status timeline is malformed.');
        }

        return new OAuthAccessTokenStatusRecord(
            issuer: $issuer,
            tokenId: $tokenId,
            subject: $this->string($row['subject'] ?? ''),
            clientId: $this->string($row['client_id'] ?? ''),
            expiresAt: $this->int($row['expires_at'] ?? 0),
            authorizationId: $this->stringOrNull($row['authorization_id'] ?? null),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
        );
    }
}
