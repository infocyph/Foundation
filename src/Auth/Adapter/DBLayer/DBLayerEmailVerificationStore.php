<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\TransactionException;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailDestinationChanged;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationRequest;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\EmailVerificationStoreInterface;

final readonly class DBLayerEmailVerificationStore extends DBLayerConsumableStore implements EmailVerificationStoreInterface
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
        $this->consumeRequest('emailVerifications', $requestId);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws EmailDestinationChanged
     * @throws TransactionException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    #[\Override]
    public function consumeAndApply(string $requestId, callable $apply): bool
    {
        try {
            return $this->consumeRequestAndApply('emailVerifications', $requestId, $apply);
        } catch (TransactionException $exception) {
            $previous = $exception->getPrevious();
            // DBLayer wraps application failures after rollback. Unwrap this
            // specific trusted-denial signal only when rollback succeeded.
            // Preserve rollback failures and all unrelated transaction errors.
            if ($previous instanceof EmailDestinationChanged
                && $exception->getMessage() === 'Transaction failed: ' . $previous->getMessage()
            ) {
                throw $previous;
            }

            throw $exception;
        }
    }

    /** @throws \Throwable */
    #[\Override]
    public function consumeAtEpoch(EmailVerificationRequest $request, int $epoch, int $verifiedAt, AccountStoreInterface $accounts): bool
    {
        if (!$accounts instanceof DBLayerAccountStore) {
            throw new \LogicException('Email verification requires the owning account store.');
        }

        return $this->accountConnection($accounts)->transaction(function (Connection $connection) use ($request, $epoch, $verifiedAt, $accounts): bool {
            $this->lockAccountWrites($connection, $request->accountId);
            $account = $this->mutationQuery($connection->table($this->table('accounts'))->where('id', '=', $request->accountId))->first();
            if ($account === null || ($account['id'] ?? null) !== $request->accountId || $epoch < 1
                || $this->int($account['security_epoch'] ?? null) !== $epoch
            ) {
                return false;
            }
            if (!$this->matchesDestination($account, $request->email)) {
                return false;
            }

            $row = $this->mutationQuery($connection->table($this->table('emailVerifications'))->where('id', '=', $request->id))->first();
            if ($row === null || !$this->mapRequest($row)->matchesEpoch($request, $epoch)) {
                return false;
            }

            return $this->consumeRequestAndApply('emailVerifications', $request->id, static function () use ($request, $verifiedAt, $accounts): void {
                if (!$accounts->markVerifiedForEmail($request->accountId, $request->email, $verifiedAt)) {
                    throw new EmailDestinationChanged('Verification destination changed before account mutation.');
                }
            });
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
    public function find(string $requestId): ?EmailVerificationRequest
    {
        return $this->findRequest('emailVerifications', $this->mapRequest(...), $requestId);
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
    public function save(EmailVerificationRequest $request): void
    {
        $this->insertRecord('emailVerifications', [
            'id' => $request->id,
            'account_id' => $request->accountId,
            'email' => $request->email,
            'requested_at' => $request->requestedAt,
            'expires_at' => $request->expiresAt,
            'consumed_at' => $request->consumedAt,
            'context' => DBLayerJson::encode($request->context),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRequest(array $row): EmailVerificationRequest
    {
        return new EmailVerificationRequest(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            email: $this->string($row['email'] ?? ''),
            requestedAt: $this->int($row['requested_at'] ?? 0),
            expiresAt: $this->int($row['expires_at'] ?? 0),
            consumedAt: $this->intOrNull($row['consumed_at'] ?? null),
            context: DBLayerJson::decode($row['context'] ?? null),
        );
    }

    /** @param array<string, mixed> $account */
    private function matchesDestination(array $account, string $email): bool
    {
        $destination = Account::emailDestination(
            $this->string($account['identifier'] ?? null),
            DBLayerJson::decode($account['metadata'] ?? null),
        );

        return $destination !== null && strcasecmp($destination, $email) === 0;
    }
}
