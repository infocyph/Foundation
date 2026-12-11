<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\StepUp;

use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Contract\Cache\TtlStoreInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Support\SystemClock;
use Infocyph\Foundation\Support\ValueNormalizer;

/**
 * Application-facing step-up authentication policy operations.
 *
 * @api
 */
final readonly class StepUpManager
{
    private const int MAX_STEP_UP_SECONDS = 86400;

    public function __construct(
        private TtlStoreInterface $ttl,
        private AccountProviderInterface $accounts,
        private SessionStoreInterface $sessions,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    public function evaluate(AuthSession $session, string $ability, array $context = []): StepUpResult
    {
        $method = self::method($context['method'] ?? StepUpMethod::RECENT_AUTH);
        $requirement = new StepUpRequirement(
            ability: $ability,
            maxAgeSeconds: self::duration($context['max_age_seconds'] ?? 900),
            method: $method,
        );
        $now = $this->clock->now();
        if (!$this->accepts($session, $now)) {
            return new StepUpResult(true, $requirement, null, 'step_up_required', $context);
        }

        $satisfiedAt = ValueNormalizer::nullableInt($this->ttl->get($this->key($session, $ability, $method)));
        if ($satisfiedAt !== null && $satisfiedAt <= $now && $satisfiedAt >= $now - $requirement->maxAgeSeconds) {
            return new StepUpResult(false, $requirement, $satisfiedAt, 'step_up_already_satisfied', $context);
        }

        $recent = $method === StepUpMethod::RECENT_AUTH
            && $session->recentAuthAt !== null
            && $session->recentAuthAt <= $now
            && $session->recentAuthAt >= $now - $requirement->maxAgeSeconds;

        return new StepUpResult(!$recent, $requirement, $satisfiedAt, $recent ? 'step_up_not_required' : 'step_up_required', $context);
    }

    /**
     * The caller supplies the original session after successful method verification.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function markSatisfied(AuthSession $session, string $ability, StepUpMethod $method = StepUpMethod::RECENT_AUTH, int $ttlSeconds = 900): void
    {
        $ttl = self::duration($ttlSeconds);
        $now = $this->clock->now();
        if (!$this->accepts($session, $now)) {
            throw new \LogicException('Step-up requires a current authenticated session.');
        }
        $this->ttl->put($this->key($session, $ability, $method), $now, $ttl);
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     */
    public function requiresStepUp(AuthSession $session, string $ability, array $context = []): bool
    {
        return $this->evaluate($session, $ability, $context)->required;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function duration(mixed $seconds): int
    {
        if (!is_int($seconds) || $seconds < 1 || $seconds > self::MAX_STEP_UP_SECONDS) {
            throw new \InvalidArgumentException('Step-up validity must be between 1 and 86400 seconds.');
        }

        return $seconds;
    }

    private static function method(mixed $method): StepUpMethod
    {
        if (is_string($method)) {
            $method = StepUpMethod::tryFrom($method);
        }

        return $method instanceof StepUpMethod
            ? $method
            : throw new \InvalidArgumentException('Unsupported step-up verification method.');
    }

    private function accepts(AuthSession $session, int $now): bool
    {
        if ($session->securityEpoch < 1 || $session->isExpiredAt($now)) {
            return false;
        }
        $current = $this->sessions->accept($session->id, $now, $this->accounts);

        return $current !== null && $current->matchesCredential($session);
    }

    private function key(AuthSession $session, string $ability, StepUpMethod $method): string
    {
        return sprintf(
            'step-up:v2:%d:%d:%d:%s%d:%s%d:%s:%s',
            $session->securityEpoch,
            $session->createdAt,
            strlen($session->accountId),
            $session->accountId,
            strlen($session->id),
            $session->id,
            strlen($ability),
            $ability,
            $method->value,
        );
    }
}
