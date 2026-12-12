<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\WebAuthn;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Exception\ConfigurationException;

/**
 * OTP/WebAuthn capability resolver selected by the application provider graph.
 *
 * @api
 */
final readonly class WebAuthnConfigResolver
{
    public function __construct(
        private ConfigRepository $config,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function resolve(): WebAuthnConfig
    {
        $configured = $this->config->get('auth.webauthn', []);
        $resolved = WebAuthnConfig::fromArray($this->normalizeConfig($configured));

        if ($resolved->rpId === null || $resolved->origin === null) {
            throw new ConfigurationException(
                'auth.webauthn.rp_id and auth.webauthn.origin are required when auth.drivers.passkey=webauthn.',
            );
        }

        return $resolved;
    }

    /**
     * @return array<string, mixed>
     * @throws ConfigurationException
     */
    private function normalizeConfig(mixed $configured): array
    {
        if (!is_array($configured)) {
            throw new ConfigurationException('auth.webauthn must be a string-keyed map.');
        }

        $normalized = [];
        foreach ($configured as $key => $value) {
            if (!is_string($key)) {
                throw new ConfigurationException('auth.webauthn must be a string-keyed map.');
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }
}
