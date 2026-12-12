<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config\Internal;

use Infocyph\ArrayKit\Config\Support\Environment;
use Infocyph\Foundation\Auth\Internal\AuthSecretResolver;
use Infocyph\Foundation\Config\ConfigIssue;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Exception\ConfigurationException;

final readonly class TokenSecretConfigValidator
{
    public function __construct(
        private ConfigRepository $config,
    ) {}

    /** @return list<ConfigIssue> */
    public function validate(int $minimumBytes, bool $required = true): array
    {
        $issues = [];
        $raw = $this->config->get('auth.token_secret');
        if ($raw !== null && $raw !== '') {
            $issues[] = new ConfigIssue(
                'Raw auth.token_secret values are not allowed; use auth.token_secret_environment.',
                'auth.token_secret',
            );
        }

        try {
            $environment = new AuthSecretResolver($this->config)->environmentName();
        } catch (ConfigurationException $exception) {
            $issues[] = new ConfigIssue(
                $exception->getMessage(),
                'auth.token_secret_environment',
            );

            return $issues;
        }

        $secret = Environment::get($environment);
        if (!is_string($secret) || $secret === '') {
            if ($required) {
                $issues[] = new ConfigIssue(
                    sprintf(
                        '%s must provide the authentication token secret for the selected production token policy.',
                        $environment,
                    ),
                    'auth.token_secret_environment',
                );
            }

            return $issues;
        }

        if (AuthSecretResolver::isDevelopmentPlaceholder($secret)) {
            $issues[] = new ConfigIssue(
                'The authentication token secret must not use a development placeholder.',
                'auth.token_secret_environment',
            );

            return $issues;
        }

        if (strlen($secret) < $minimumBytes) {
            $issues[] = new ConfigIssue(
                sprintf(
                    'Authentication token secret must be at least %d bytes for the selected token policy.',
                    $minimumBytes,
                ),
                'auth.token_secret_environment',
            );
        }

        return $issues;
    }
}
