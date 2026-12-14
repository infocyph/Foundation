<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\Impersonation;

use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;

final readonly class ImpersonationSession
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public AuthSession $actorSession,
        public string $targetAccountId,
        public int $targetSecurityEpoch,
        public int $startedAt,
        public array $metadata = [],
    ) {}
}
