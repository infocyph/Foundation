<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Runtime;

/**
 * Per-application, development-only record of process-bound service resolution.
 * InterMix owns service state; Foundation records only pre-fork safety facts.
 */
final class ForkSafetyTracker
{
    private ?string $firstResolved = null;

    public function firstResolvedService(): ?string
    {
        return $this->firstResolved;
    }

    public function mark(string $id): void
    {
        $this->firstResolved ??= $id;
    }
}
