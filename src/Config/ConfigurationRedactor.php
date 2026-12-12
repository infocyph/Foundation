<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config;

final readonly class ConfigurationRedactor
{
    private const int MAX_BUDGET = 1_048_576;

    private const int MAX_DEPTH = 64;

    /** @var list<string> */
    private const array SENSITIVE_KEYS = [
        'authorization', 'cookie', 'cookies', 'credential', 'credentials', 'key', 'keys',
        'password', 'passwords', 'private', 'secret', 'secrets', 'token', 'tokens',
    ];

    /** @return array<array-key,mixed>|bool|float|int|string|null */
    public function redact(mixed $value, ?string $key = null): array|bool|float|int|string|null
    {
        $remaining = self::MAX_BUDGET;

        return $this->project($value, $key, 0, $remaining);
    }

    /** @return array<array-key,mixed>|bool|float|int|string|null */
    private function project(mixed $value, ?string $key, int $depth, int &$remaining): array|bool|float|int|string|null
    {
        $remaining -= 128 + strlen($key ?? '');
        if ($remaining <= 0) {
            return '[TRUNCATED]';
        }
        if ($key !== null && $this->sensitive($key)) {
            return '[REDACTED]';
        }
        if ($depth >= self::MAX_DEPTH) {
            return '[TRUNCATED]';
        }
        if (is_string($value)) {
            $remaining -= strlen($value);

            return $remaining <= 0 ? '[TRUNCATED]' : $value;
        }
        if (!is_array($value)) {
            return match (true) {
                is_object($value) => ['class' => $value::class],
                is_scalar($value), $value === null => $value,
                default => '[RESOURCE]',
            };
        }

        return $this->projectArray($value, $key, $depth, $remaining);
    }

    /**
     * @param array<array-key,mixed> $value
     * @return array<array-key,mixed>|string
     */
    private function projectArray(array $value, ?string $key, int $depth, int &$remaining): array|string
    {
        $redacted = [];
        foreach ($value as $itemKey => $item) {
            if (strlen((string) $itemKey) >= $remaining) {
                $remaining = 0;

                return '[TRUNCATED]';
            }
            $path = $key === null ? (string) $itemKey : $key . '.' . $itemKey;
            $redacted[$itemKey] = $this->project($item, $path, $depth + 1, $remaining);
            if ($remaining <= 0) {
                return '[TRUNCATED]';
            }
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
