<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetRequest;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\PasswordResetStoreInterface;

final readonly class DBLayerPasswordResetStore extends DBLayerConsumableStore implements PasswordResetStoreInterface
{
    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function consume(string $requestId): void
    {
        $this->consumeRequest('passwordResets', $requestId);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    #[\Override]
    public function consumeAndApply(string $requestId, callable $apply): bool
    {
        return $this->consumeRequestAndApply('passwordResets', $requestId, $apply);
    }

    /** @throws \Throwable */
    #[\Override]
    public function consumeAtEpoch(PasswordResetRequest $request, int $epoch, #[\SensitiveParameter] string $passwordHash, AccountProviderInterface $accounts): bool
    {
        if (!$accounts instanceof DBLayerAccountStore) {
            throw new \LogicException('Password reset requires the owning account store.');
        }

        return $this->accountConnection($accounts)->transaction(function (Connection $connection) use ($request, $epoch, $passwordHash, $accounts): bool {
            $this->lockAccountWrites($connection, $request->accountId);
            $account = $this->mutationQuery($connection->table($this->table('accounts'))->where('id', '=', $request->accountId))->first();
            if ($account === null || ($account['id'] ?? null) !== $request->accountId || $epoch < 1
                || $this->epoch($account['security_epoch'] ?? null) !== $epoch
                || AccountStatus::tryFrom($this->string($account['status'] ?? null))?->allowsPasswordReset() !== true
            ) {
                return false;
            }

            $row = $this->mutationQuery($connection->table($this->table('passwordResets'))->where('id', '=', $request->id))->first();
            if ($row === null || !$this->mapRequest($row)->matchesEpoch($request, $epoch)) {
                return false;
            }

            return $this->consumeRequestAndApply('passwordResets', $request->id, fn() => $accounts->updatePasswordHash($request->accountId, $passwordHash));
        }, 3) === true;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $requestId): ?PasswordResetRequest
    {
        return $this->findRequest('passwordResets', $this->mapRequest(...), $requestId);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function save(PasswordResetRequest $request): void
    {
        $this->insertRecord('passwordResets', [
            'id' => $request->id,
            'account_id' => $request->accountId,
            'requested_at' => $request->requestedAt,
            'expires_at' => $request->expiresAt,
            'consumed_at' => $request->consumedAt,
            'context' => DBLayerJson::encode($request->context),
        ]);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function wasConsumed(string $requestId): bool
    {
        return $this->requestWasConsumed('passwordResets', $requestId);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRequest(array $row): PasswordResetRequest
    {
        return new PasswordResetRequest(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            requestedAt: $this->int($row['requested_at'] ?? 0),
            expiresAt: $this->int($row['expires_at'] ?? 0),
            consumedAt: $this->intOrNull($row['consumed_at'] ?? null),
            context: DBLayerJson::decode($row['context'] ?? null),
        );
    }
}
