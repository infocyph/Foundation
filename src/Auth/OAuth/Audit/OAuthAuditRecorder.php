<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Audit;

use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;
use Infocyph\Foundation\Auth\Support\AuthEventRecorder;

final readonly class OAuthAuditRecorder
{
    private const array ALLOWED_METADATA = [
        'active',
        'algorithm',
        'authorization_id',
        'audiences',
        'client_id',
        'error',
        'grant_type',
        'key_id',
        'reason',
        'result',
        'scopes',
        'token_type',
    ];

    private const int MAX_LIST_ITEMS = 64;

    private const int MAX_LIST_SCAN = 256;

    private const int MAX_METADATA_BYTES = 2048;

    public function __construct(
        private AuditEventStoreInterface $audit,
        private AuthIdGeneratorInterface $ids,
        private ClockInterface $clock,
    ) {}

    /** @param array<string, mixed> $metadata */
    public function record(
        AuthEventType $type,
        ?string $accountId = null,
        #[\SensitiveParameter]
        array $metadata = [],
        AuthEventSeverity $severity = AuthEventSeverity::INFO,
    ): void {
        AuthEventRecorder::record(
            audit: $this->audit,
            ids: $this->ids,
            clock: $this->clock,
            type: $type,
            accountId: $accountId,
            actorId: $accountId,
            metadata: $this->sanitize($metadata),
            severity: $severity,
        );
    }

    private function allowedScalar(mixed $value): bool
    {
        return is_bool($value) || is_int($value) || is_string($value) || $value === null;
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function sanitize(#[\SensitiveParameter] array $metadata): array
    {
        /** @var array<string, mixed> $safe */
        $safe = [];
        foreach (self::ALLOWED_METADATA as $key) {
            if (!array_key_exists($key, $metadata)) {
                continue;
            }
            $value = $metadata[$key];
            if ($this->allowedScalar($value)) {
                $safe[$key] = is_string($value) ? mb_strcut($value, 0, self::MAX_METADATA_BYTES, 'UTF-8') : $value;

                continue;
            }
            if (in_array($key, ['scopes', 'audiences'], true) && is_array($value)) {
                $safe[$key] = $this->sanitizeList($value);
            }
        }

        return $safe;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return list<string>
     */
    private function sanitizeList(#[\SensitiveParameter] array $value): array
    {
        $items = [];
        $scanned = 0;
        foreach ($value as $item) {
            if (++$scanned > self::MAX_LIST_SCAN) {
                break;
            }
            if (!is_string($item) || $item === '') {
                continue;
            }
            $items[] = mb_strcut($item, 0, self::MAX_METADATA_BYTES, 'UTF-8');
            if (count($items) === self::MAX_LIST_ITEMS) {
                break;
            }
        }

        return $items;
    }
}
