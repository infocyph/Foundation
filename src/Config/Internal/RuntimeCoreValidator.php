<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config\Internal;

use Infocyph\Foundation\Config\ConfigIssue;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Config\DeploymentTopology;

final readonly class RuntimeCoreValidator
{
    public function __construct(private ConfigRepository $config) {}

    /**
     * @param list<string> $allowed
     * @return list<ConfigIssue>
     */
    public static function allowedString(string $key, mixed $value, array $allowed): array
    {
        return is_string($value) && in_array($value, $allowed, true)
            ? []
            : [new ConfigIssue(
                sprintf('%s must be one of: %s.', $key, implode(', ', $allowed)),
                $key,
            )];
    }

    /** @return list<ConfigIssue> */
    public static function finiteNumber(string $key, mixed $value, float $minimum, ?float $maximum = null): array
    {
        if (!is_int($value) && !is_float($value)) {
            return [new ConfigIssue($key . ' must be a finite number.', $key)];
        }

        $number = (float) $value;

        return is_finite($number) && $number >= $minimum && ($maximum === null || $number <= $maximum)
            ? []
            : [new ConfigIssue($key . ' is outside its supported range.', $key)];
    }

    /** @return list<ConfigIssue> */
    public function container(): array
    {
        $issues = self::allowedString(
            'app.container.compiled_activation',
            $this->config->get('app.container.compiled_activation', 'off'),
            ['off', 'always'],
        );
        $path = $this->config->get('app.container.compiled', 'bootstrap/cache/container.php');
        if (!is_string($path) || trim($path) === '') {
            $issues[] = new ConfigIssue(
                'app.container.compiled must be a non-empty application-owned path.',
                'app.container.compiled',
            );
        }
        if (!is_bool($this->config->get('app.container.lazy_loading', true))) {
            $issues[] = new ConfigIssue(
                'app.container.lazy_loading must be true or false.',
                'app.container.lazy_loading',
            );
        }

        return $issues;
    }

    /** @return list<ConfigIssue> */
    public function notifications(): array
    {
        $issues = $this->notificationChannelIssues($this->config->get('notifications.channels', []));

        $sender = $this->config->get('notifications.email.default_sender', 'default');
        if (!is_string($sender) || trim($sender) === '') {
            $issues[] = new ConfigIssue(
                'notifications.email.default_sender must be a non-empty sender profile name.',
                'notifications.email.default_sender',
            );
        }

        $from = $this->config->get('notifications.email.default_from');
        if ($from !== null && (!is_string($from) || trim($from) === '')) {
            $issues[] = new ConfigIssue(
                'notifications.email.default_from must be null or a non-empty mailbox string.',
                'notifications.email.default_from',
            );
        }

        return $issues;
    }

    /** @return list<ConfigIssue> */
    public function responses(): array
    {
        $issues = [];
        $vendor = $this->config->get('responses.json_dispatch.vendor', 'infocyph');
        if (!is_string($vendor) || preg_match('/^[a-z0-9][a-z0-9.-]*$/D', $vendor) !== 1) {
            $issues[] = new ConfigIssue(
                'responses.json_dispatch.vendor must be a lowercase media-type token.',
                'responses.json_dispatch.vendor',
            );
        }
        $version = $this->config->get('responses.json_dispatch.application_version', '1.0.0');
        if (!is_string($version) || $version === '') {
            $issues[] = new ConfigIssue(
                'responses.json_dispatch.application_version must be a non-empty string.',
                'responses.json_dispatch.application_version',
            );
        }
        if (!is_bool($this->config->get('responses.json_dispatch.tunnel_errors', false))) {
            $issues[] = new ConfigIssue(
                'responses.json_dispatch.tunnel_errors must be true or false.',
                'responses.json_dispatch.tunnel_errors',
            );
        }

        return $issues;
    }

    /** @return list<ConfigIssue> */
    public function topology(): array
    {
        return self::allowedString(
            'app.topology',
            $this->config->get('app.topology', DeploymentTopology::SINGLE_NODE->value),
            array_map(static fn(DeploymentTopology $topology): string => $topology->value, DeploymentTopology::cases()),
        );
    }

    /** @return list<ConfigIssue> */
    private function notificationChannelIssues(mixed $channels): array
    {
        if (!is_array($channels)) {
            return [new ConfigIssue(
                'notifications.channels must be a channel service map.',
                'notifications.channels',
            )];
        }

        foreach ($channels as $name => $definition) {
            if (!is_string($name)
                || trim($name) === ''
                || ((!is_string($definition) || trim($definition) === '') && !is_object($definition))
            ) {
                return [new ConfigIssue(
                    'notifications.channels must map non-empty names to service class names or channel instances.',
                    'notifications.channels',
                )];
            }
        }

        return [];
    }
}
