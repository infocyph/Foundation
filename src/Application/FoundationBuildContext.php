<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Application;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Module\ModuleFeatureCapabilityPolicy;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\InterMix\DI\Support\TraceLevelEnum;

/**
 * Public immutable context supplied to application service providers.
 *
 * @api
 */
final readonly class FoundationBuildContext
{
    /**
     * @param array<string, mixed> $config
     * @param array<string, bool> $capabilities
     * @param array<string, bool> $capabilityOverrides
     * @param array<string, bool>|null $featureSelections
     */
    public function __construct(
        public RuntimeMode $runtimeMode,
        public ?string $environment,
        public array $config,
        public bool $compiledConfig,
        public array $capabilities,
        public array $capabilityOverrides,
        public bool $lazyLoading,
        public bool $debugTracing,
        public TraceLevelEnum $debugTraceLevel,
        public bool $capabilitiesExplicit = false,
        public ?array $featureSelections = null,
    ) {}

    /**
     * Passing null preserves development's installed-package discovery unless
     * app.capabilities is configured. Passing an array, including an empty one,
     * makes the capability topology explicit.
     *
     * @param array<int|string, mixed>|null $capabilities
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public static function fromConfig(
        ConfigRepository $config,
        RuntimeMode $runtimeMode,
        ?array $capabilities = null,
    ): self {
        $capabilities = self::configuredCapabilities($config, $capabilities);
        $features = ModuleFeatureCapabilityPolicy::fromConfig($config);

        return new self(
            runtimeMode: $runtimeMode,
            environment: ValueNormalizer::nullableString($config->get('app.container.environment'))
                ?? ValueNormalizer::nullableString($config->get('app.env')),
            config: self::normalizedSourceConfig($config, $features),
            compiledConfig: $config->isCompiled(),
            capabilities: self::normalizeCapabilities($capabilities ?? []),
            capabilityOverrides: self::moduleCapabilityOverrides($config),
            lazyLoading: ValueNormalizer::bool($config->get('app.container.lazy_loading'), true),
            debugTracing: ValueNormalizer::bool(
                $config->get('app.container.debug_tracing.enabled'),
                false,
            ),
            debugTraceLevel: self::traceLevel(
                ValueNormalizer::string($config->get('app.container.debug_tracing.level'), 'node'),
            ),
            capabilitiesExplicit: $capabilities !== null,
            featureSelections: $features,
        );
    }

    public function hasCapability(string $capability): bool
    {
        return $this->rawCapability($capability)
            && ModuleFeatureCapabilityPolicy::permits($capability, $this->featureSelections);
    }

    public function hasCapabilityOverride(string $capability): bool
    {
        return array_key_exists($capability, $this->capabilityOverrides);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function hasFeature(string $feature): bool
    {
        return ModuleFeatureCapabilityPolicy::selected($feature, $this->featureSelections);
    }

    /**
     * Match bootstrap's explicit capability and module override policy before
     * the full provider graph is finalized; never inspect partial definitions.
     */
    public function permitsCapability(string $capability): bool
    {
        $allowedByCapabilities = $this->hasCapabilityOverride($capability)
            ? $this->rawCapability($capability)
            : (!$this->capabilitiesExplicit || $this->rawCapability($capability));

        return $allowedByCapabilities && ModuleFeatureCapabilityPolicy::permits($capability, $this->featureSelections);
    }

    /**
     * @param array<int|string, mixed>|null $capabilities
     * @return array<int|string, mixed>|null
     * @throws \UnexpectedValueException
     */
    private static function configuredCapabilities(ConfigRepository $config, ?array $capabilities): ?array
    {
        if ($capabilities !== null || !$config->has('app.capabilities')) {
            return $capabilities;
        }

        $configured = $config->get('app.capabilities');
        if (!is_array($configured)) {
            throw new \UnexpectedValueException('app.capabilities must be a capability list or map.');
        }

        return $configured;
    }

    /**
     * @return array<string,bool>
     * @throws \UnexpectedValueException
     */
    private static function moduleCapabilityOverrides(ConfigRepository $config): array
    {
        $configured = $config->get('modules.capabilities', []);
        if (!is_array($configured)) {
            throw new \UnexpectedValueException('modules.capabilities must be a capability map.');
        }

        $normalized = [];
        foreach ($configured as $name => $enabled) {
            if (is_string($name) && $name !== '') {
                $normalized[$name] = ValueNormalizer::bool($enabled, false);
            }
        }
        ksort($normalized);

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $capabilities
     * @return array<string, bool>
     */
    private static function normalizeCapabilities(array $capabilities): array
    {
        $normalized = [];
        foreach ($capabilities as $name => $enabled) {
            if (is_int($name)) {
                if (is_string($enabled) && $enabled !== '') {
                    $normalized[$enabled] = true;
                }

                continue;
            }

            if ($name !== '') {
                $normalized[$name] = ValueNormalizer::bool($enabled, false);
            }
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * Canonicalize the selected-feature map before the InterMix graph is
     * frozen; logically identical selections must keep the same graph digest.
     *
     * @param array<string,bool>|null $features
     * @return array<string,mixed>
     * @throws \UnexpectedValueException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private static function normalizedSourceConfig(ConfigRepository $config, ?array $features): array
    {
        $source = $config->all();
        if ($features === null) {
            return $source;
        }

        $modules = $source['modules'] ?? [];
        if (!is_array($modules)) {
            throw new \UnexpectedValueException('modules must contain a keyed feature configuration map.');
        }
        $modules['features'] = $features;
        $source['modules'] = $modules;

        return $source;
    }

    private static function traceLevel(string $value): TraceLevelEnum
    {
        return match (strtolower($value)) {
            'error' => TraceLevelEnum::Error,
            'info' => TraceLevelEnum::Info,
            'verbose' => TraceLevelEnum::Verbose,
            'warn', 'warning' => TraceLevelEnum::Warn,
            'off' => TraceLevelEnum::Off,
            default => TraceLevelEnum::Node,
        };
    }

    private function rawCapability(string $capability): bool
    {
        if ($capability === 'runwire') {
            return true;
        }

        if (array_key_exists($capability, $this->capabilityOverrides)) {
            return $this->capabilityOverrides[$capability];
        }

        return $this->capabilities[$capability] ?? false;
    }
}
