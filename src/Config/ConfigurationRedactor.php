<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config;

final readonly class ConfigurationRedactor
{
    /** @var list<string> */
    private const array SENSITIVE_KEYS = [
        'authorization', 'cookie', 'cookies', 'credential', 'credentials', 'key', 'keys',
        'password', 'passwords', 'private', 'secret', 'secrets', 'token', 'tokens',
    ];

    /** @return array<array-key,mixed>|bool|float|int|string|null */
    public function redact(mixed $value, ?string $key = null): array|bool|float|int|string|null
    {
        if ($key !== null && $this->sensitive($key)) {
            return '[REDACTED]';
        }
        if (!is_array($value)) {
            return match (true) {
                is_object($value) => ['class' => $value::class],
                is_scalar($value), $value === null => $value,
                default => '[RESOURCE]',
            };
        }

        $redacted = [];
        foreach ($value as $itemKey => $item) {
            $path = $key === null ? (string) $itemKey : $key . '.' . $itemKey;
            $redacted[$itemKey] = $this->redact($item, $path);
        }

        return $redacted;
    }

    private function sensitive(string $key): bool
    {
        $path = strtolower($key);
        if (preg_match('/(?:^|\.)auth\.value(?:\.|$)/D', $path) === 1) {
            return true;
        }
        if (array_any(
            explode('.', $path),
            static fn(string $part): bool => in_array($part, ['defaultheaders', 'default_headers', 'dsn', 'uri', 'url', 'proxy'], true),
        )) {
            return true;
        }

        $normalized = preg_replace('/(?<=[a-z0-9])[A-Z]|(?<=[A-Z])[A-Z](?=[a-z])/', '_$0', $key) ?? $key;
        $segments = preg_split('/[^a-z0-9]+/', strtolower($normalized), flags: PREG_SPLIT_NO_EMPTY);
        if ($segments === false) {
            return false;
        }

        return array_any(
            $segments,
            static fn(string $segment): bool => in_array($segment, self::SENSITIVE_KEYS, true),
        );
    }
}
