<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Runtime;

use Closure;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Connection\ConnectionLease;
use Infocyph\DBLayer\Connection\PoolManager;
use Throwable;

/**
 * Mutable state owned by exactly one InterMix execution scope.
 *
 * Shared Foundation services resolve this object on demand instead of retaining
 * execution state themselves. Dedicated DBLayer connections and pooled leases
 * are therefore isolated across concurrent requests/jobs/commands/scheduler
 * invocations.
 */
final class RuntimeExecutionState
{
    private bool $cleaned = false;

    /** @var list<Closure():void> */
    private array $cleanupCallbacks = [];

    /** @var array<string, ConnectionLease> */
    private array $connectionLeases = [];

    /** @var array<string, Connection> */
    private array $connections = [];

    /** @var array<int, Connection> */
    private array $freshConnections = [];

    /**
     * @throws \Throwable
     */
    public function __destruct()
    {
        $this->cleanup(false);
    }

    /**
     * @throws \Throwable
     */
    public function cleanup(bool $throw = true): void
    {
        if ($this->cleaned) {
            return;
        }

        $this->cleaned = true;
        $callbacks = $this->cleanupCallbacks;
        $leases = $this->connectionLeases;
        $connections = $this->connections;
        $freshConnections = $this->freshConnections;
        $this->cleanupCallbacks = [];
        $this->connectionLeases = [];
        $this->connections = [];
        $this->freshConnections = [];

        $failure = $this->cleanupDeferred($callbacks);
        $failure = $this->cleanupLeases($leases, $failure);
        $failure = $this->cleanupConnections($connections, $failure);
        $failure = $this->cleanupConnections($freshConnections, $failure);

        if ($throw && $failure !== null) {
            throw $failure;
        }
    }

    /**
     * @throws \LogicException
     */
    public function connection(string $name, ConnectionConfig $config): Connection
    {
        $this->assertOpen();

        return $this->connections[$name] ??= new Connection($config, $name);
    }

    /**
     * Register scope-owned cleanup such as releasing a lock or removing a
     * temporary resource. Callbacks run once in reverse acquisition order.
     *
     * @param callable():void $cleanup
     * @throws \LogicException
     */
    public function deferCleanup(callable $cleanup): void
    {
        $this->assertOpen();
        $this->cleanupCallbacks[] = Closure::fromCallable($cleanup);
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function freshConnection(string $name, ConnectionConfig $config): Connection
    {
        $this->assertOpen();

        $connection = new Connection($config, $name);
        $this->freshConnections[spl_object_id($connection)] = $connection;

        return $connection;
    }

    public function hasDatabaseConnections(): bool
    {
        return $this->connections !== []
            || $this->connectionLeases !== []
            || $this->freshConnections !== [];
    }

    /**
     * Own one exclusive DBLayer lease for this execution/name until cleanup.
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function leasedConnection(string $name, PoolManager $pool): Connection
    {
        $this->assertOpen();

        $lease = $this->connectionLeases[$name] ?? null;
        if ($lease instanceof ConnectionLease) {
            return $lease->connection();
        }

        $lease = $pool->checkout($name);
        $this->connectionLeases[$name] = $lease;

        return $lease->connection();
    }

    /**
     * @throws \LogicException
     */
    private function assertOpen(): void
    {
        if ($this->cleaned) {
            throw new \LogicException('The current Foundation execution state has already been cleaned.');
        }
    }

    /**
     * @param array<array-key, Connection> $connections
     */
    private function cleanupConnections(array $connections, ?Throwable $failure): ?Throwable
    {
        foreach ($connections as $connection) {
            try {
                while ($connection->transactionLevel() > 0) {
                    $connection->rollbackTransaction();
                }
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }

            try {
                $connection->disconnect();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        return $failure;
    }

    /** @param list<Closure():void> $callbacks */
    private function cleanupDeferred(array $callbacks): ?Throwable
    {
        $failure = null;
        for ($index = count($callbacks) - 1; $index >= 0; --$index) {
            try {
                $callbacks[$index]();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        return $failure;
    }

    /**
     * DBLayer owns pooled-connection sanitation. Foundation only releases the
     * execution's lease and never duplicates reset/rollback logic here.
     *
     * @param array<string, ConnectionLease> $leases
     */
    private function cleanupLeases(array $leases, ?Throwable $failure): ?Throwable
    {
        foreach ($leases as $lease) {
            try {
                $lease->release();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        return $failure;
    }
}
