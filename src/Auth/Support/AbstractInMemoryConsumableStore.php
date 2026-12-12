<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;

abstract class AbstractInMemoryConsumableStore
{
    /**
     * @var array<string, AbstractConsumableRequest>
     */
    protected array $requests = [];

    public function __construct(
        protected readonly ClockInterface $clock = new SystemClock(),
    ) {}

    public function consume(string $requestId): void
    {
        $request = $this->requests[$requestId] ?? null;

        if ($request === null || $request->isConsumed()) {
            return;
        }

        $this->requests[$requestId] = $request->withConsumedAt($this->clock->now());
    }

    /**
     * @param callable():void $apply
     * @throws \Throwable
     */
    public function consumeAndApply(string $requestId, callable $apply): bool
    {
        $request = $this->requests[$requestId] ?? null;
        $now = $this->clock->now();
        if ($request === null || $request->isConsumed() || $request->isExpiredAt($now)) {
            return false;
        }

        $this->requests[$requestId] = $request->withConsumedAt($now);

        try {
            $apply();
        } catch (\Throwable $exception) {
            $this->requests[$requestId] = $request;

            throw $exception;
        }

        return true;
    }

    protected function findStored(string $requestId): ?AbstractConsumableRequest
    {
        return $this->requests[$requestId] ?? null;
    }

    /** @throws \LogicException */
    protected function saveStored(AbstractConsumableRequest $request): void
    {
        if (isset($this->requests[$request->id])) {
            throw new \LogicException('Duplicate one-time request identity.');
        }

        $this->requests[$request->id] = $request;
    }
}
