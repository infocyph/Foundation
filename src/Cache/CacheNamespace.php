<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Cache;

use Infocyph\Foundation\Support\ValueNormalizer;

final class CacheNamespace
{
    /**
     * Enumerate the store and its tier identities without constructing backends.
     *
     * @param array<string,mixed> $store
     * @return \Generator<int,array{namespace:string,explicit:bool,label:string}>
     */
    public static function claims(string $prefix, string $name, array $store): \Generator
    {
        $explicit = ValueNormalizer::nullableString($store['namespace'] ?? null);
        yield ['namespace' => $explicit ?? self::derive($prefix, $name), 'explicit' => $explicit !== null, 'label' => $name];

        if (strtolower(ValueNormalizer::string($store['driver'] ?? null, $name)) !== 'tiered' || !is_array($store['tiers'] ?? null)) {
            return;
        }

        foreach ($store['tiers'] as $index => $tier) {
            if (!is_array($tier)) {
                continue;
            }

            $label = $name . '.tier.' . $index;
            $explicit = ValueNormalizer::nullableString($tier['namespace'] ?? null);
            yield ['namespace' => $explicit ?? self::derive($prefix, $label), 'explicit' => $explicit !== null, 'label' => $label];
        }
    }

    public static function derive(string $prefix, string $name): string
    {
        $namespace = $prefix . $name;
        $normalized = preg_replace('/[^A-Za-z0-9_.-]+/', '.', $namespace) ?? '';
        $normalized = trim($normalized, '.');
        if ($normalized === '') {
            $normalized = 'foundation';
        }
        if (strlen($normalized) <= 64) {
            return $normalized;
        }

        return substr($normalized, 0, 47) . '.' . substr(hash('xxh128', $namespace), 0, 16);
    }
}
