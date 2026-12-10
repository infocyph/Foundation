<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerJson;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;
use Infocyph\Foundation\Auth\OAuth\Client\OAuthClient;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthClientStoreInterface;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientAuthenticationMethod;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientType;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthGrantType;

final readonly class DBLayerOAuthClientStore extends DBLayerStore implements OAuthClientStoreInterface
{
    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $clientId): ?OAuthClient
    {
        $row = $this->query('oauthClients')->where('client_id', '=', $clientId)->first();

        return $row !== null && ($row['client_id'] ?? null) === $clientId ? $this->mapClient($row) : null;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function list(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new \InvalidArgumentException('OAuth client list limit must be between 1 and 500.');
        }

        $rows = $this->query('oauthClients')
            ->orderBy('created_at', 'desc')
            ->orderBy('client_id', 'asc')
            ->limit($limit)
            ->get();

        return array_map($this->mapClient(...), $rows);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function redirectUris(string $clientId): array
    {
        $rows = $this->query('oauthRedirectUris')
            ->addSelectAs('client_id', 'client_id')
            ->addSelectAs('redirect_uri', 'redirect_uri')
            ->where('client_id', '=', $clientId)
            ->orderBy('id', 'asc')
            ->get();
        $values = [];
        foreach ($rows as $row) {
            if (($row['client_id'] ?? null) !== $clientId) {
                continue;
            }
            $value = $this->stringOrNull($row['redirect_uri'] ?? null);
            if ($value !== null && $value !== '0') {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param list<string> $redirectUris
     * @param list<string> $scopes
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
    public function register(OAuthClient $client, array $redirectUris, array $scopes): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($client, $redirectUris, $scopes): void {
            if (!$connection->table($this->table('oauthClients'))->insert($this->clientRecord($client))) {
                throw new \RuntimeException('Required OAuth client was not inserted.');
            }

            $this->insertRedirectUris($connection, $client->clientId, $redirectUris, $client->createdAt);
            $this->insertScopes($connection, $client->clientId, $scopes, $client->createdAt);
        });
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
    public function replaceRedirectUris(string $clientId, array $redirectUris, int $createdAt): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($clientId, $redirectUris, $createdAt): void {
            $this->assertClientIdentity($connection, $clientId);
            $connection->table($this->table('oauthRedirectUris'))->where('client_id', '=', $clientId)->delete();
            $this->insertRedirectUris($connection, $clientId, $redirectUris, $createdAt);
        }, 3);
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
    public function replaceScopes(string $clientId, array $scopes, int $createdAt): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($clientId, $scopes, $createdAt): void {
            $this->assertClientIdentity($connection, $clientId);
            $connection->table($this->table('oauthClientScopes'))->where('client_id', '=', $clientId)->delete();
            $this->insertScopes($connection, $clientId, $scopes, $createdAt);
        }, 3);
    }

    /** @throws \Throwable */
    #[\Override]
    public function replaceSecretHash(OAuthClient $expected, #[\SensitiveParameter] string $hash, int $updatedAt): bool
    {
        return $this->connection()->transaction(function (Connection $connection) use ($expected, $hash, $updatedAt): bool {
            $row = $this->lockedClient($connection, $expected->clientId);
            if ($row === null
                || ($row['id'] ?? null) !== $expected->id
                || $this->intOrNull($row['created_at'] ?? null) !== $expected->createdAt
                || ($row['secret_hash'] ?? null) !== $expected->secretHash
                || $expected->secretHash === null
                || ($row['auth_method'] ?? null) !== $expected->authenticationMethod->value
                || !$this->truthy($row['enabled'] ?? false)
                || ($row['disabled_at'] ?? null) !== null
            ) {
                return false;
            }

            $connection->table($this->table('oauthClients'))->where('client_id', '=', $expected->clientId)
                ->update(['secret_hash' => $hash, 'updated_at' => $updatedAt]);

            return true;
        }, 3) === true;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function save(OAuthClient $client): void
    {
        $record = $this->clientRecord($client);
        $this->connection()->transaction(function (Connection $connection) use ($client, $record): void {
            $table = $this->table('oauthClients');
            // Either unique key may identify a conflict; the locked read below
            // accepts only the complete, exact persisted client identity.
            if ($connection->table($table)->insertIfAbsentAny($record)) {
                return;
            }

            $row = $this->lockedClient($connection, $client->clientId);
            if ($row === null
                || ($row['id'] ?? null) !== $client->id
                || ($row['client_id'] ?? null) !== $client->clientId
                || $this->intOrNull($row['created_at'] ?? null) !== $client->createdAt
            ) {
                throw new \RuntimeException('OAuth client save cannot replace its persisted identity.');
            }

            $updates = $record;
            unset($updates['id'], $updates['client_id'], $updates['created_at']);
            $connection->table($table)->where('client_id', '=', $client->clientId)->update($updates);
        }, 3);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function scopes(string $clientId): array
    {
        $rows = $this->query('oauthClientScopes')
            ->addSelectAs('client_id', 'client_id')
            ->addSelectAs('scope', 'scope')
            ->where('client_id', '=', $clientId)
            ->orderBy('scope', 'asc')
            ->get();
        $values = [];
        foreach ($rows as $row) {
            if (($row['client_id'] ?? null) !== $clientId) {
                continue;
            }
            $value = $this->stringOrNull($row['scope'] ?? null);
            if ($value !== null) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /** @throws \Throwable */
    #[\Override]
    public function setEnabled(string $clientId, bool $enabled, int $updatedAt): bool
    {
        return $this->connection()->transaction(function (Connection $connection) use ($clientId, $enabled, $updatedAt): bool {
            if ($this->lockedClient($connection, $clientId) === null) {
                return false;
            }

            $connection->table($this->table('oauthClients'))->where('client_id', '=', $clientId)
                ->update(['enabled' => $enabled, 'disabled_at' => $enabled ? null : $updatedAt, 'updated_at' => $updatedAt]);

            return true;
        }, 3) === true;
    }

    /** @throws \Throwable */
    private function assertClientIdentity(Connection $connection, string $clientId): void
    {
        if ($this->lockedClient($connection, $clientId) === null) {
            throw new \RuntimeException('OAuth policy replacement requires an existing exact client identity.');
        }
    }

    /** @return array<string, mixed> */
    private function clientRecord(OAuthClient $client): array
    {
        return [
            'id' => $client->id,
            'client_id' => $client->clientId,
            'client_type' => $client->type->value,
            'auth_method' => $client->authenticationMethod->value,
            'secret_hash' => $client->secretHash,
            'grants' => DBLayerJson::encodeList(array_map(
                static fn(OAuthGrantType $grant): string => $grant->value,
                $client->grants,
            )),
            'audiences' => DBLayerJson::encodeList($client->audiences),
            'enabled' => $client->enabled,
            'created_at' => $client->createdAt,
            'updated_at' => $client->updatedAt,
            'disabled_at' => $client->disabledAt,
            'metadata' => DBLayerJson::encode($client->metadata),
        ];
    }

    /**
     * @param list<string> $redirectUris
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function insertRedirectUris(Connection $connection, string $clientId, array $redirectUris, int $createdAt): void
    {
        if ($redirectUris === []) {
            return;
        }

        $rows = [];
        foreach ($redirectUris as $uri) {
            if (str_contains($clientId, "\0") || str_contains($uri, "\0")) {
                throw new \InvalidArgumentException('OAuth redirect identity components must not contain NUL bytes.');
            }

            $rows[] = [
                'id' => hash('sha3-256', "foundation.oauth.redirect-uri\0" . $clientId . "\0" . $uri),
                'client_id' => $clientId,
                'redirect_uri_hash' => hash('sha3-256', "foundation.oauth.redirect-uri-value\0" . $uri),
                'redirect_uri' => $uri,
                'created_at' => $createdAt,
            ];
        }

        if (!$connection->table($this->table('oauthRedirectUris'))->insert($rows)) {
            throw new \RuntimeException('OAuth redirect policy was not persisted.');
        }
    }

    /**
     * @param list<string> $scopes
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function insertScopes(Connection $connection, string $clientId, array $scopes, int $createdAt): void
    {
        if ($scopes === []) {
            return;
        }

        $rows = array_map(static fn(string $scope): array => [
            'client_id' => $clientId,
            'scope' => $scope,
            'created_at' => $createdAt,
        ], $scopes);

        if (!$connection->table($this->table('oauthClientScopes'))->insert($rows)) {
            throw new \RuntimeException('OAuth scope policy was not persisted.');
        }
    }

    /**
     * @return array<string,mixed>|null
     * @throws \Throwable
     */
    private function lockedClient(Connection $connection, string $clientId): ?array
    {
        $row = $connection->table($this->table('oauthClients'))->where('client_id', '=', $clientId)
            ->lockForUpdate()
            ->first();

        return $row !== null && ($row['client_id'] ?? null) === $clientId ? $row : null;
    }

    /**
     * @param array<string, mixed> $row
     * @throws \RuntimeException
     */
    private function mapClient(array $row): OAuthClient
    {
        $type = OAuthClientType::tryFrom($this->string($row['client_type'] ?? ''));
        $method = OAuthClientAuthenticationMethod::tryFrom($this->string($row['auth_method'] ?? ''));
        if (!$type instanceof OAuthClientType || !$method instanceof OAuthClientAuthenticationMethod) {
            throw new \RuntimeException('Stored OAuth client policy is invalid.');
        }

        $grants = [];
        foreach (DBLayerJson::decodeStringList($row['grants'] ?? null) as $value) {
            $grant = OAuthGrantType::tryFrom($value);
            if (!$grant instanceof OAuthGrantType) {
                throw new \RuntimeException('Stored OAuth client grant policy is invalid.');
            }
            $grants[] = $grant;
        }

        return new OAuthClient(
            id: $this->string($row['id'] ?? ''),
            clientId: $this->string($row['client_id'] ?? ''),
            type: $type,
            authenticationMethod: $method,
            secretHash: $this->stringOrNull($row['secret_hash'] ?? null),
            grants: $grants,
            audiences: DBLayerJson::decodeStringList($row['audiences'] ?? null),
            enabled: $this->truthy($row['enabled'] ?? false),
            createdAt: $this->int($row['created_at'] ?? 0),
            updatedAt: $this->int($row['updated_at'] ?? 0),
            disabledAt: $this->intOrNull($row['disabled_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }
}
