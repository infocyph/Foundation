<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authorization\Gate;

final readonly class Ability
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $name,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public array $context = [],
    ) {}

    /**
     * @param array<string, mixed> $context
     */
    public static function from(string $name, mixed $resource = null, array $context = []): self
    {
        $resourceType = null;
        $resourceId = null;

        if (is_object($resource)) {
            $resourceType = $resource::class;
            $resourceId = self::resourceIdentity($resource->id ?? null);
        } elseif (is_array($resource)) {
            $resourceType = isset($resource['type']) && is_string($resource['type']) ? $resource['type'] : null;
            $resourceId = self::resourceIdentity($resource['id'] ?? null);
        } else {
            $resourceId = self::resourceIdentity($resource);
        }

        return new self($name, $resourceType, $resourceId, $context);
    }

    private static function resourceIdentity(mixed $id): ?string
    {
        return match (true) {
            is_int($id) => (string) $id,
            is_string($id) && $id !== '' => $id,
            default => null,
        };
    }

    public static function isConcrete(string $name): bool
    {
        return strlen($name) <= 255 && preg_match('/\\A[A-Za-z0-9_.-]+(?::[A-Za-z0-9_.-]+)*\\z/D', $name) === 1;
    }

    public static function isGrantPattern(string $name): bool
    {
        if ($name === '*') {
            return true;
        }

        return strlen($name) <= 255 && self::isConcrete(str_ends_with($name, ':*') ? substr($name, 0, -2) : $name);
    }

    public function accepts(string $grantedAbility): bool
    {
        if (!self::isConcrete($this->name)) {
            return false;
        }

        if ($grantedAbility === '*' || $grantedAbility === $this->name) {
            return true;
        }

        return str_ends_with($grantedAbility, ':*')
            && str_starts_with($this->name, substr($grantedAbility, 0, -1));
    }
}
