<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Configuration;

use Infocyph\Foundation\Auth\OAuth\Value\OAuthGrantType;
use Infocyph\Foundation\Config\ConfigIssue;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Config\SharedStateTopology;
use Infocyph\Foundation\Exception\ConfigurationException;

final readonly class OAuthConfigValidator
{
    public function __construct(private ConfigRepository $config) {}

    /** @return list<ConfigIssue> */
    public function validate(bool $production): array
    {
        $enabled = $this->config->get('auth.oauth.enabled', false);
        if (!is_bool($enabled)) {
            return [new ConfigIssue('auth.oauth.enabled must be a boolean.', 'auth.oauth.enabled')];
        }
        if (!$enabled) {
            return [];
        }

        $issues = [];
        $this->validateIssuer($issues, $production);
        $this->validatePositiveInteger($issues, 'auth.oauth.access_token_ttl');
        $this->validatePositiveInteger($issues, 'auth.oauth.authorization_code_ttl', 60);
        $this->validatePositiveInteger($issues, 'auth.oauth.refresh_token_ttl');
        $this->validateGrants($issues);
        $this->validatePkce($issues);
        $this->validateResourceAudiences($issues);
        $this->validateScopePermissions($issues);
        $issues = [...$issues, ...new OAuthSigningConfigValidator($this->config)->validate()];
        $issues = [...$issues, ...new OpenIdConfigValidator($this->config)->validate()];
        $this->validateRoutes($issues);
        $this->validateRateLimits($issues);
        $this->validateRateLimitStore($issues, $production);
        $this->validateDatabase($issues);

        return $issues;
    }

    /** @param list<ConfigIssue> $issues */
    private function validateDatabase(array &$issues): void
    {
        $name = $this->config->get('database.default');
        if (!is_string($name) || trim($name) === '') {
            $issues[] = new ConfigIssue(
                'database.default must be configured when OAuth is enabled.',
                'database.default',
            );

            return;
        }

        $connection = $this->config->get('database.connections.' . trim($name));
        if (!is_array($connection) || $connection === []) {
            $issues[] = new ConfigIssue(
                sprintf('database.connections.%s must exist when OAuth is enabled.', trim($name)),
                'database.connections.' . trim($name),
            );
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validateGrants(array &$issues): void
    {
        $grants = $this->config->get('auth.oauth.grants');
        if (!is_array($grants) || $grants === [] || !array_is_list($grants)) {
            $issues[] = new ConfigIssue('auth.oauth.grants must be a non-empty list.', 'auth.oauth.grants');

            return;
        }

        $seen = [];
        foreach ($grants as $grant) {
            if (!is_string($grant) || OAuthGrantType::tryFrom($grant) === null || isset($seen[$grant])) {
                $issues[] = new ConfigIssue(
                    'auth.oauth.grants contains an unsupported or duplicate grant type.',
                    'auth.oauth.grants',
                );

                return;
            }
            $seen[$grant] = true;
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validateIssuer(array &$issues, bool $production): void
    {
        $issuer = $this->config->get('auth.oauth.issuer');
        if (!is_string($issuer) || trim($issuer) === '' || filter_var($issuer, FILTER_VALIDATE_URL) === false) {
            $issues[] = new ConfigIssue('auth.oauth.issuer must be a valid URL.', 'auth.oauth.issuer');

            return;
        }

        $parts = parse_url($issuer);
        if (!is_array($parts) || isset($parts['query']) || isset($parts['fragment'])) {
            $issues[] = new ConfigIssue(
                'auth.oauth.issuer must not contain query or fragment components.',
                'auth.oauth.issuer',
            );

            return;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ($production && $scheme !== 'https') {
            $issues[] = new ConfigIssue('auth.oauth.issuer must use HTTPS in production.', 'auth.oauth.issuer');
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validatePkce(array &$issues): void
    {
        $methods = $this->config->get('auth.oauth.pkce_methods');
        if (!is_array($methods) || $methods !== ['S256']) {
            $issues[] = new ConfigIssue(
                'auth.oauth.pkce_methods must be exactly ["S256"] in Foundation 2.1.',
                'auth.oauth.pkce_methods',
            );
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validatePositiveInteger(array &$issues, string $key, ?int $maximum = null): void
    {
        $value = $this->config->get($key);
        if (is_int($value) && $value > 0 && ($maximum === null || $value <= $maximum)) {
            return;
        }

        $message = $maximum === null
            ? sprintf('%s must be a positive integer.', $key)
            : sprintf('%s must be a positive integer no greater than %d.', $key, $maximum);
        $issues[] = new ConfigIssue($message, $key);
    }

    /** @param list<ConfigIssue> $issues */
    private function validateRateLimitEndpoint(array &$issues, string $endpoint, mixed $policy): void
    {
        $key = 'auth.oauth.rate_limits.' . $endpoint;
        if (!is_array($policy) || array_is_list($policy)) {
            $issues[] = new ConfigIssue(sprintf('%s must define max and window.', $key), $key);

            return;
        }

        foreach (['max', 'window'] as $field) {
            $value = $policy[$field] ?? null;
            if (!is_int($value) || $value < 1) {
                $issues[] = new ConfigIssue(
                    sprintf('%s.%s must be a positive integer.', $key, $field),
                    $key . '.' . $field,
                );
            }
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validateRateLimits(array &$issues): void
    {
        $limits = $this->config->get('auth.oauth.rate_limits');
        if (!is_array($limits) || array_is_list($limits)) {
            $issues[] = new ConfigIssue(
                'auth.oauth.rate_limits must be a map of endpoint policies.',
                'auth.oauth.rate_limits',
            );

            return;
        }

        $endpoints = ['authorization', 'token', 'revocation', 'introspection'];
        if ($this->config->get('auth.oauth.oidc.enabled', false) === true) {
            $endpoints[] = 'userinfo';
        }

        foreach ($endpoints as $endpoint) {
            $this->validateRateLimitEndpoint($issues, $endpoint, $limits[$endpoint] ?? null);
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validateRateLimitStore(array &$issues, bool $production): void
    {
        $store = $this->config->get('auth.oauth.rate_limit_store');
        if ($store !== null && (!is_string($store) || trim($store) === '')) {
            $issues[] = new ConfigIssue(
                'auth.oauth.rate_limit_store must be null or a non-empty cache store name.',
                'auth.oauth.rate_limit_store',
            );

            return;
        }
        if (!$production) {
            return;
        }

        try {
            new SharedStateTopology($this->config)->assertCacheStore(
                is_string($store) ? trim($store) : null,
                'OAuth endpoint rate limiting',
            );
        } catch (ConfigurationException $exception) {
            $issues[] = new ConfigIssue($exception->getMessage(), 'auth.oauth.rate_limit_store');
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validateResourceAudiences(array &$issues): void
    {
        $audiences = $this->config->get('auth.oauth.resource_audiences', []);
        if (!is_array($audiences) || !array_is_list($audiences) || count($audiences) > 16) {
            $issues[] = new ConfigIssue(
                'auth.oauth.resource_audiences must be a list containing at most 16 audience identifiers.',
                'auth.oauth.resource_audiences',
            );

            return;
        }

        $seen = [];
        foreach ($audiences as $audience) {
            if (!is_string($audience) || trim($audience) === '' || strlen($audience) > 2048 || isset($seen[$audience])) {
                $issues[] = new ConfigIssue(
                    'auth.oauth.resource_audiences must contain unique non-empty strings no longer than 2048 bytes.',
                    'auth.oauth.resource_audiences',
                );

                return;
            }
            $seen[$audience] = true;
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validateRoutes(array &$issues): void
    {
        $seen = [];
        foreach (['authorization', 'token', 'revocation', 'introspection', 'jwks'] as $name) {
            $key = 'auth.oauth.routes.' . $name;
            $path = $this->config->get($key);
            if (!is_string($path) || !$this->validRoutePath($path)) {
                $issues[] = new ConfigIssue(sprintf('%s must be a local absolute path.', $key), $key);

                continue;
            }

            if (isset($seen[$path])) {
                $issues[] = new ConfigIssue('OAuth protocol route paths must be unique.', $key);

                continue;
            }
            $seen[$path] = true;
        }
    }

    /** @param list<ConfigIssue> $issues */
    private function validateScopePermissions(array &$issues): void
    {
        $mapping = $this->config->get('auth.oauth.scope_permissions', []);
        if (!is_array($mapping) || (array_is_list($mapping) && $mapping !== [])) {
            $issues[] = new ConfigIssue(
                'auth.oauth.scope_permissions must be a map of OAuth scope names to Foundation permission names.',
                'auth.oauth.scope_permissions',
            );

            return;
        }

        foreach ($mapping as $scope => $permission) {
            if (
                !is_string($scope)
                || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $scope) !== 1
                || !is_string($permission)
                || trim($permission) === ''
                || strlen($permission) > 255
            ) {
                $issues[] = new ConfigIssue(
                    'auth.oauth.scope_permissions contains an invalid scope or permission name.',
                    'auth.oauth.scope_permissions',
                );

                return;
            }
        }
    }

    private function validRoutePath(string $path): bool
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return false;
        }

        $parts = parse_url($path);

        return is_array($parts)
            && !isset($parts['scheme'])
            && !isset($parts['host'])
            && !isset($parts['query'])
            && !isset($parts['fragment']);
    }
}
