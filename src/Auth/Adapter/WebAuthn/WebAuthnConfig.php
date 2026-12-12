<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\WebAuthn;

use Infocyph\Foundation\Exception\ConfigurationException;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class WebAuthnConfig
{
    public function __construct(
        public ?string $rpId,
        public ?string $origin,
        public int $challengeTtl,
        public bool $allowSubdomains = false,
    ) {}

    /**
     * @param array<string, mixed> $config
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public static function fromArray(array $config): self
    {
        $challengeTtl = ValueNormalizer::unsignedInt(array_key_exists('challenge_ttl', $config) ? $config['challenge_ttl'] : 300);
        if ($challengeTtl === null || $challengeTtl < 1 || $challengeTtl > 600) {
            throw new ConfigurationException('auth.webauthn.challenge_ttl must be between 1 and 600 seconds.');
        }

        $allowSubdomains = array_key_exists('allow_subdomains', $config) ? $config['allow_subdomains'] : false;
        if (!is_bool($allowSubdomains)) {
            throw new ConfigurationException('auth.webauthn.allow_subdomains must be a boolean.');
        }

        return new self(
            rpId: ValueNormalizer::nullableString($config['rp_id'] ?? null),
            origin: ValueNormalizer::nullableString($config['origin'] ?? null),
            challengeTtl: $challengeTtl,
            allowSubdomains: $allowSubdomains,
        );
    }

}
