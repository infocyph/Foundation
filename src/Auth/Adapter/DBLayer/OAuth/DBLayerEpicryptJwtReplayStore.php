<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\Epicrypt\Token\Jwt\JwtReplayStoreInterface;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;
use Infocyph\Foundation\Support\ValueNormalizer;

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

        return $this->query('oauthReplayStates')->insertIfAbsent($values, ['id']);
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
        $row = $this->query('oauthReplayStates')
            ->select('namespace_hash', 'token_id', 'expires_at')
            ->where('id', '=', $this->id($namespace, $tokenId))
            ->first();

        if ($row === null) {
            return false;
        }
        $stored = ValueNormalizer::unsignedInt($row['expires_at'] ?? null);

        // A corrupt existing revocation marker must never reopen a token.
        return ($row['namespace_hash'] ?? null) !== hash('sha256', $namespace)
            || ($row['token_id'] ?? null) !== $tokenId || $stored === null || $stored === $expiresAt;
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
