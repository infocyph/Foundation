<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Consent;

final readonly class OAuthConsent
{
    /**
     * @param list<string> $scopes
     * @param list<string> $audiences
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $clientId,
        public string $scopeFingerprint,
        public array $scopes,
        public array $audiences,
        public int $grantedAt,
        public ?int $revokedAt = null,
        public array $metadata = [],
    ) {}

    /**
     * @param list<string> $scopes
     * @param list<string> $audiences
     * @throws \InvalidArgumentException
     */
    public static function fingerprint(array $scopes, array $audiences): string
    {
        foreach ([$scopes, $audiences] as $values) {
            if (array_any($values, static fn(string $value): bool => $value === '' || str_contains($value, "\0"))) {
                throw new \InvalidArgumentException('OAuth consent scopes and audiences must be non-empty and cannot contain NUL bytes.');
            }
        }

        sort($scopes, SORT_STRING);
        sort($audiences, SORT_STRING);

        return hash('sha256', implode("\0", $scopes) . "\0\0" . implode("\0", $audiences));
    }

    public function active(): bool
    {
        return $this->revokedAt === null;
    }
}
