<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;

abstract readonly class DBLayerConsumableStore extends ClockedDBLayerStore
{
    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    protected function consumeRequest(string $table, string $requestId): void
    {
        $this->consumeRequestAndApply($table, $requestId, null);
    }

    /**
     * @param (callable():void)|null $apply
     * @throws \Throwable
     */
    protected function consumeRequestAndApply(string $table, string $requestId, ?callable $apply): bool
    {
        return $this->connection()->transaction(function (Connection $connection) use ($table, $requestId, $apply): bool {
            $now = $this->now();
            $query = $connection->table($this->table($table))->where('id', '=', $requestId)->whereNull('consumed_at');
            if ($apply !== null) {
                $query->where('expires_at', '>', $now);
            }

            $row = $this->mutationQuery($query->cloneBuilder()->addSelectAs('id', 'id'))->first();
            if ($row === null || ($row['id'] ?? null) !== $requestId || $query->update(['consumed_at' => $now]) !== 1) {
                return false;
            }

            if ($apply !== null) {
                $apply();
            }

            return true;
        }, 3) === true;
    }

    /**
     * @template TRequest
     * @param callable(array<string, mixed>): TRequest $mapper
     * @return TRequest|null
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    protected function findRequest(string $table, callable $mapper, string $requestId): mixed
    {
        $row = $this->query($table)->where('id', '=', $requestId)->first();

        return $row !== null && ($row['id'] ?? null) === $requestId ? $mapper($row) : null;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    protected function requestWasConsumed(string $table, string $requestId): bool
    {
        $row = $this->query($table)->addSelectAs('id', 'id')->addSelectAs('consumed_at', 'consumed_at')
            ->where('id', '=', $requestId)->first();

        return $row !== null && ($row['id'] ?? null) === $requestId && $this->intOrNull($row['consumed_at'] ?? null) !== null;
    }
}
