<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\Epicrypt\Token\Jwt\JwtReplayStoreInterface;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;

final readonly class DBLayerEpicryptJwtReplayStore extends DBLayerStore implements JwtReplayStoreInterface
{
    /**
     * @throws \Throwable
     */
    #[\Override]
    public function consume(string $namespace, string $tokenId, int $expiresAt): bool
    {
        $id = $this->id($namespace, $tokenId);

        $values = [
            'id' => $id,
            'namespace_hash' => hash('sha256', $namespace),
            'token_id' => $tokenId,
            'expires_at' => $expiresAt,
        ];
        $connection = $this->connection();
        if (in_array($connection->getDriverName(), ['pgsql', 'sqlite', 'mysql', 'mariadb'], true)) {
            return $connection->table($this->table('oauthReplayStates'))->insertIfAbsent($values, ['id']);
        }

        try {
            $this->insertRecord('oauthReplayStates', $values);

            return true;
        } catch (\Infocyph\DBLayer\Exceptions\DBException $exception) {
            if (!$exception->isNativeUniqueViolation($connection->getDriverName())) {
                throw $exception;
            }

            if ($this->first(
                sprintf('SELECT id FROM %s WHERE id = ?', $this->table('oauthReplayStates')),
                [$id],
            ) !== null) {
                return false;
            }

            throw $exception;
        }
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function isRevoked(string $namespace, string $tokenId, int $expiresAt): bool
    {
        $row = $this->first(
            sprintf('SELECT expires_at FROM %s WHERE id = ?', $this->table('oauthReplayStates')),
            [$this->id($namespace, $tokenId)],
        );

        return is_array($row) && $this->int($row['expires_at'] ?? 0) === $expiresAt;
    }

    /** @throws \InvalidArgumentException */
    private function id(string $namespace, string $tokenId): string
    {
        if (str_contains($namespace, "\0") || str_contains($tokenId, "\0")) {
            throw new \InvalidArgumentException('OAuth identity components must not contain NUL bytes.');
        }

        return hash('sha256', "foundation.oauth.replay\0" . $namespace . "\0" . $tokenId);
    }
}
