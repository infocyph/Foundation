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

    public function redact(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && $this->sensitive($key)) {
            return '[REDACTED]';
        }
        if (!is_array($value)) {
            return is_object($value) ? ['class' => $value::class] : $value;
        }

        $redacted = [];
        foreach ($value as $itemKey => $item) {
            if ($key === 'auth' && $itemKey === 'value') {
                $redacted[$itemKey] = '[REDACTED]';

                continue;
            }

            $redacted[$itemKey] = $this->redact($item, is_string($itemKey) ? $itemKey : null);
        }

        return $redacted;
    }

    private function sensitive(string $key): bool
    {
        if (in_array(strtolower($key), ['defaultheaders', 'default_headers'], true)) {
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
