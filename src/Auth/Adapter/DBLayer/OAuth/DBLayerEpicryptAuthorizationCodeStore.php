<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeConsumeStatus;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeRecord;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeStoreInterface;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerJson;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;

final readonly class DBLayerEpicryptAuthorizationCodeStore extends DBLayerStore implements AuthorizationCodeStoreInterface
{
    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function consume(
        #[\SensitiveParameter]
        AuthorizationCodeRecord $record,
        int $now,
    ): AuthorizationCodeConsumeStatus {
        $expected = $this->oauthAuthorizationBinding($record->authorizationId);
        $result = $this->connection()->transaction(fn(Connection $transaction): AuthorizationCodeConsumeStatus => $this->consumeTransaction($transaction, $record, $now, $expected), 3);

        if (!$result instanceof AuthorizationCodeConsumeStatus) {
            throw new \RuntimeException('OAuth authorization-code transaction returned an invalid result.');
        }

        return $result;
    }

    /**
     * @throws \Throwable
     */
    #[\Override]
    public function create(#[\SensitiveParameter] AuthorizationCodeRecord $record): bool
    {
        $values = [
            'id' => $record->codeId,
            'authorization_id' => $record->authorizationId,
            'expires_at' => $record->expiresAt,
            'state_digest' => $record->stateDigest,
            'consumed_at' => null,
        ];

        return $this->query('oauthAuthorizationCodeStates')->insertIfAbsent($values, ['id']);
    }

    /**
     * @param array<string,mixed>|null $expected
     * @throws \Throwable
     */
    private function consumeTransaction(Connection $transaction, #[\SensitiveParameter] AuthorizationCodeRecord $record, int $now, ?array $expected): AuthorizationCodeConsumeStatus
    {
        $authorization = $this->lockOAuthAuthorization($transaction, $record->authorizationId, $expected);
        if ($authorization === null || !$this->validAuthorization($authorization)) {
            return AuthorizationCodeConsumeStatus::INVALID;
        }

        $table = $this->table('oauthAuthorizationCodeStates');
        $row = $this->mutationQuery($transaction->table($table)->where('id', '=', $record->codeId))->first();
        if ($row === null || !$this->validUnsignedFields($row, ['expires_at'], ['consumed_at'])) {
            return AuthorizationCodeConsumeStatus::INVALID;
        }

        $stored = new AuthorizationCodeRecord(
            codeId: $this->string($row['id'] ?? ''),
            authorizationId: $this->string($row['authorization_id'] ?? ''),
            expiresAt: $this->int($row['expires_at'] ?? 0),
            stateDigest: $this->string($row['state_digest'] ?? ''),
        );
        if (!$stored->sameState($record)) {
            return AuthorizationCodeConsumeStatus::INVALID;
        }
        if ($this->intOrNull($row['consumed_at'] ?? null) !== null) {
            return AuthorizationCodeConsumeStatus::REPLAYED;
        }
        if ($stored->expiresAt <= $now) {
            return AuthorizationCodeConsumeStatus::EXPIRED;
        }
        if ($this->int($authorization['expires_at'] ?? null) <= $now) {
            return AuthorizationCodeConsumeStatus::INVALID;
        }

        $affected = $transaction->table($table)
            ->where('id', '=', $record->codeId)
            ->where('authorization_id', '=', $record->authorizationId)
            ->where('expires_at', '=', $record->expiresAt)
            ->where('state_digest', '=', $record->stateDigest)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', $now)
            ->update(['consumed_at' => $now]);
        if ($affected !== 1) {
            throw new \RuntimeException('Locked OAuth authorization code was not consumed.');
        }

        return AuthorizationCodeConsumeStatus::CONSUMED;
    }

    /** @param array<string, mixed> $authorization */
    private function validAuthorization(array $authorization): bool
    {
        return $this->validUnsignedFields($authorization, ['created_at', 'expires_at'])
            && DBLayerJson::decodeStrictStringList($authorization['scopes'] ?? null) !== null
            && DBLayerJson::decodeStrictStringList($authorization['audiences'] ?? null) !== null;
    }
}
