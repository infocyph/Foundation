<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Command;

/**
 * Application-facing CLI command registration and resolution.
 *
 * @api
 */
final class CommandRegistry
{
    /** @var array<string, CommandDescriptor> */
    private array $aliases = [];

    /** @var array<string, CommandDescriptor> */
    private array $commands = [];

    /**
     * @param array<array-key, mixed> $applicationCommands
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    public function __construct(
        array $applicationCommands = [],
        ?CommandCatalog $catalog = null,
        bool $includeSystem = true,
    ) {
        if ($includeSystem) {
            foreach (($catalog ?? new CommandCatalog())->descriptors() as $descriptor) {
                $this->register($descriptor);
            }
        }

        foreach ($applicationCommands as $route => $handler) {
            if (!is_string($handler) || !is_a($handler, CommandHandlerInterface::class, true)) {
                throw new \UnexpectedValueException(sprintf(
                    'Application command route "%s" must reference a %s class.',
                    is_string($route) ? $route : (string) $route,
                    CommandHandlerInterface::class,
                ));
            }
            $this->register(CommandDescriptor::fromClass(
                $handler,
                is_string($route) ? $route : null,
            ));
        }
    }

    /**
     * @param array<string, mixed> $manifest
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function fromManifest(array $manifest): self
    {
        $version = $manifest['version'] ?? null;
        $commands = $manifest['commands'] ?? null;
        if ($version !== 1 || !is_array($commands)) {
            throw new \UnexpectedValueException('Compiled command manifest has an unsupported format.');
        }

        $registry = new self(includeSystem: false);
        foreach ($commands as $name => $metadata) {
            if (!is_string($name) || !is_array($metadata)) {
                throw new \UnexpectedValueException('Compiled command manifest contains an invalid command entry.');
            }
            $descriptor = CommandDescriptor::fromManifest(self::associative($metadata));
            if ($descriptor->definition->commandName() !== $name) {
                throw new \UnexpectedValueException(sprintf(
                    'Compiled command key "%s" does not match descriptor name "%s".',
                    $name,
                    $descriptor->definition->commandName(),
                ));
            }
            $registry->register($descriptor);
        }

        return $registry;
    }

    /** @return array<string, CommandDescriptor> */
    public function all(): array
    {
        $commands = $this->commands;
        ksort($commands);

        return $commands;
    }

    public function find(string $name): ?CommandDescriptor
    {
        return $this->commands[$name] ?? $this->aliases[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->commands[$name]) || isset($this->aliases[$name]);
    }

    /**
     * @throws \UnexpectedValueException
     */
    public function register(CommandDescriptor $descriptor): void
    {
        $name = $descriptor->definition->commandName();
        if ($this->has($name)) {
            throw new \UnexpectedValueException(sprintf('Command route "%s" is already registered.', $name));
        }

        foreach ($descriptor->definition->aliases() as $alias) {
            if ($this->has($alias)) {
                throw new \UnexpectedValueException(sprintf('Command alias "%s" is already registered.', $alias));
            }
        }

        $descriptor->definition->freeze();
        $this->commands[$name] = $descriptor;
        foreach ($descriptor->definition->aliases() as $alias) {
            $this->aliases[$alias] = $descriptor;
        }
    }

    /** @return list<string> */
    public function suggestions(string $name, int $limit = 3): array
    {
        if ($limit < 1 || $name === '') {
            return [];
        }

        $needle = strtolower($name);
        $candidates = [];
        $needleLength = strlen($needle);
        foreach ([$this->commands, $this->aliases] as $routes) {
            foreach ($routes as $candidate => $descriptor) {
                if ($descriptor->definition->isHidden()) {
                    continue;
                }
                $normalized = strtolower($candidate);
                $distance = levenshtein($needle, $normalized);
                $threshold = max(2, (int) floor(max($needleLength, strlen($candidate)) / 3));
                if ($distance <= $threshold || str_contains($normalized, $needle)) {
                    $candidates[$candidate] = $distance;
                }
            }
        }

        uksort(
            $candidates,
            static fn(string $left, string $right): int => [$candidates[$left], $left]
                <=> [$candidates[$right], $right],
        );

        return array_slice(array_keys($candidates), 0, $limit);
    }

    /**
     * @return array<string, mixed>
     * @throws \LogicException
     */
    public function toManifest(): array
    {
        $commands = [];
        foreach ($this->all() as $name => $descriptor) {
            $commands[$name] = $descriptor->toManifest();
        }

        return [
            'version' => 1,
            'commands' => $commands,
        ];
    }

    /** @return list<CommandDescriptor> */
    public function visible(): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn(CommandDescriptor $descriptor): bool => !$descriptor->definition->isHidden(),
        ));
    }

    /**
     * @param array<int|string, mixed> $value
     * @return array<string, mixed>
     * @throws \UnexpectedValueException
     */
    private static function associative(array $value): array
    {
        $normalized = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException('Compiled command metadata must use string keys.');
            }
            $normalized[$key] = $item;
        }

        return $normalized;
    }
}
