<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Module;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;

/**
 * Compile-time-only policy for the staged 3-module/8-feature topology.
 * It constrains capability allowlists; it cannot grant privileges.
 * Core auth/cache/logging/session/notifications remain independently owned.
 */
final class ModuleFeatureCapabilityPolicy
{
    /** @var array<string,string> */
    private const array CAPABILITY_OWNERS = [
        'communication' => 'execution.communication',
        'database' => 'data.database',
        'filesystem' => 'data.filesystem',
        'messaging' => 'execution.messaging',
        'otp' => 'security.mfa',
        'passkeys' => 'security.passkey',
        'security' => 'security.crypto',
        'validation' => 'security.validation',
    ];

    /**
     * Without an explicit map, ordinary app.capabilities remains the
     * application selection policy. A configured map, including an empty one,
     * enforces explicit feature selection. This is not a library-major fallback.
     *
     * @return array<string,bool>|null
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function fromConfig(ConfigRepository $config): ?array
    {
        if (!$config->has('modules.features')) {
            return null;
        }

        $configured = $config->get('modules.features');
        if (!is_array($configured) || ($configured !== [] && array_is_list($configured))) {
            throw new \UnexpectedValueException('modules.features must be a keyed feature-to-boolean map.');
        }

        $catalog = new ModuleArchitectureCatalog();
        $selected = [];
        foreach ($configured as $feature => $enabled) {
            if (!is_string($feature) || !is_bool($enabled)) {
                throw new \UnexpectedValueException('modules.features must contain boolean feature flags.');
            }

            $catalog->resolve($feature);
            $selected[$feature] = $enabled;
        }

        ksort($selected);
        self::assertSelectedDependencies($selected, $config, $catalog);

        return $selected;
    }

    /**
     * @param array<int|string, mixed> $capabilities
     * @return array<string, bool>
     */
    public static function normalizeCapabilities(array $capabilities): array
    {
        $normalized = [];
        foreach ($capabilities as $name => $value) {
            if (is_int($name)) {
                if (is_string($value) && $value !== '') {
                    $normalized[$value] = true;
                }

                continue;
            }

            if ($name !== '') {
                $normalized[$name] = ValueNormalizer::bool($value, false);
            }
        }

        ksort($normalized);

        return $normalized;
    }

    /** @return array<string,string> Capability names mapped to their optional feature owners. */
    public static function owners(): array
    {
        return self::CAPABILITY_OWNERS;
    }

    public static function owner(string $capability): ?string
    {
        return self::CAPABILITY_OWNERS[$capability] ?? null;
    }

    /** @param array<string,bool>|null $selections */
    public static function permits(string $capability, ?array $selections): bool
    {
        $owner = self::owner($capability);
        if ($owner === null || $selections === null) {
            return true;
        }

        return $selections[$owner] ?? false;
    }

    /**
     * @param array<string,bool>|null $selections
     * @throws \InvalidArgumentException
     */
    public static function selected(string $feature, ?array $selections): bool
    {
        new ModuleArchitectureCatalog()->resolve($feature);

        return $selections[$feature] ?? false;
    }

    /**
     * @param array<string,bool> $selected
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private static function assertSelectedDependencies(
        array $selected,
        ConfigRepository $config,
        ModuleArchitectureCatalog $catalog,
    ): void {
        foreach ($selected as $feature => $enabled) {
            if (!$enabled) {
                continue;
            }
            foreach ($catalog->resolve($feature)['definition']['dependencies'] as $dependency) {
                $when = $dependency['when'] ?? null;
                if ($when !== null && !self::condition($config, $when)) {
                    continue;
                }
                if (!($selected[$dependency['target']] ?? false)) {
                    throw new \LogicException(sprintf(
                        'Selected feature %s requires active dependency %s.',
                        $feature,
                        $dependency['target'],
                    ));
                }
            }
        }
    }

    /**
     * @param array{key:string,operator:'equals'|'not-empty',value?:bool|int|string} $when
     */
    private static function condition(ConfigRepository $config, array $when): bool
    {
        $value = $config->get($when['key']);

        return $when['operator'] === 'equals'
            ? $value === ($when['value'] ?? null)
            : (is_string($value) ? trim($value) !== '' : $value !== null && $value !== false && $value !== []);
    }
}
