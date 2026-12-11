<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerJson;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthAuthorizationStoreInterface;

final readonly class DBLayerEpicryptOAuthAuthorizationStore extends DBLayerStore implements OAuthAuthorizationStoreInterface
{
    /** @throws \Throwable */
    #[\Override]
    public function bindAccountEpoch(OAuthAuthorizationRecord $record, int $securityEpoch, AccountProviderInterface $accounts): bool
    {
        return $this->accountConnection($accounts)->transaction(function (Connection $connection) use ($record, $securityEpoch): bool {
            if (!$this->lockEligibleAccount($connection, $record->subject, $securityEpoch)) {
                return false;
            }

            $query = $connection->table($this->table('oauthAuthorizations'))->where('id', '=', $record->authorizationId);
            $row = $query->cloneBuilder()->lockForUpdate()->first();
            if ($row === null || $this->int($row['security_epoch'] ?? null) !== 0
                || $this->map($row, $record->authorizationId) != $record || $record->revokedAt !== null
            ) {
                return false;
            }

            return $query->where('security_epoch', '=', 0)->whereNull('revoked_at')
                ->update(['security_epoch' => $securityEpoch]) === 1;
        }, 3) === true;
    }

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
        return $this->findBound($authorizationId)['record'] ?? null;
    }

    /**
     * @return array{record:OAuthAuthorizationRecord,securityEpoch:int}|null
     * @throws \Throwable
     */
    #[\Override]
    public function findBound(string $authorizationId): ?array
    {
        $row = $this->query('oauthAuthorizations')->as('g')
            ->joinAs($this->table('accounts'), 'a', 'g.account_id', '=', 'a.id')
            ->addSelect('g.*')
            ->addSelectAs('a.id', 'epoch_account_id')
            ->addSelectAs('a.security_epoch', 'current_security_epoch')
            ->addSelectAs('a.status', 'epoch_account_status')
            ->where('g.id', '=', $authorizationId)
            ->first();
        if ($row === null || ($row['id'] ?? null) !== $authorizationId
            || ($row['account_id'] ?? null) !== ($row['epoch_account_id'] ?? null)
            || ($row['epoch_account_status'] ?? null) !== AccountStatus::ACTIVE->value
        ) {
            return null;
        }

        $securityEpoch = $this->int($row['security_epoch'] ?? null);
        if ($securityEpoch < 1 || $securityEpoch !== $this->int($row['current_security_epoch'] ?? null)) {
            return null;
        }

        $record = $this->map($row, $authorizationId);

        return $record === null ? null : ['record' => $record, 'securityEpoch' => $securityEpoch];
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
                    $record = $this->map($row, $this->string($row['id'] ?? ''), $clientId);
                    if ($record !== null) {
                        $records[] = $record;
                    }
                }

                return count($records) < $limit;
            },
        );

        return array_slice($records, 0, $limit);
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
        $result = $this->connection()->transaction(
            fn(Connection $transaction): array => $this->revokeUsing($transaction, $authorizationId, $revokedAt),
            3,
        );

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
     * @param array<string,mixed> $row
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    private function map(array $row, string $authorizationId, ?string $clientId = null): ?OAuthAuthorizationRecord
    {
        if (($row['id'] ?? null) !== $authorizationId || ($clientId !== null && ($row['client_id'] ?? null) !== $clientId)) {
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

    /**
     * @return array{record:?OAuthAuthorizationRecord,changed:bool}
     * @throws \Throwable
     */
    private function revokeUsing(Connection $connection, string $authorizationId, int $revokedAt): array
    {
        $query = $connection->table($this->table('oauthAuthorizations'))->where('id', '=', $authorizationId);
        $row = $query->cloneBuilder()->lockForUpdate()->first();
        if ($row === null || ($row['id'] ?? null) !== $authorizationId) {
            return ['record' => null, 'changed' => false];
        }

        $record = $this->map($row, $authorizationId);
        if ($record === null) {
            throw new \RuntimeException('Stored OAuth authorization has no valid protocol record.');
        }
        if ($record->revokedAt !== null) {
            return ['record' => $record, 'changed' => false];
        }

        $revoked = $record->revoked($revokedAt);
        if ($query->whereNull('revoked_at')->update(['revoked_at' => $revokedAt]) !== 1) {
            throw new \RuntimeException('Locked OAuth authorization was not revoked.');
        }

        return ['record' => $revoked, 'changed' => true];
    }
}
