<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\MfaSecretProtector;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Mfa\MfaEnrollmentResult;
use Infocyph\Foundation\Auth\Mfa\MfaEnrollmentStoreInterface;
use Infocyph\Foundation\Auth\Mfa\MfaFactor;
use Infocyph\Foundation\Auth\Mfa\MfaFactorType;
use Infocyph\Foundation\Auth\Mfa\MfaStatus;
use Infocyph\Foundation\Auth\Mfa\RecoveryCodeServiceInterface;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Support\ValueNormalizer;
use Psr\Container\ContainerInterface;

final readonly class DBLayerMfaFactorStore extends DBLayerStore implements MfaEnrollmentStoreInterface
{
    public function __construct(
        ContainerInterface $services,
        AuthTables $tables,
        ?string $connection = null,
        private ?MfaSecretProtector $secretProtector = null,
    ) {
        parent::__construct($services, $tables, $connection);
    }

    /** @throws \Throwable */
    #[\Override]
    public function activateForAccount(MfaFactor $expected, int $securityEpoch, AccountProviderInterface $accounts): bool
    {
        $connection = $this->accountConnection($accounts);
        if ($connection->transactionLevel() !== 0) {
            throw new \LogicException('MFA activation requires a fresh owning transaction.');
        }

        return $connection->transaction(function (Connection $transaction) use ($expected, $securityEpoch): bool {
            if (!$this->lockEnrollmentAccount($transaction, $expected->accountId, $securityEpoch)) {
                return false;
            }
            if (!$expected->enabled) {
                return $this->compareAndSwap($expected, $expected->activated());
            }
            return $this->lockActiveFactor($transaction, $expected);
        }) === true;
    }

    /**
     * @throws \Throwable
     */
    #[\Override]
    public function compareAndSwap(?MfaFactor $expected, MfaFactor $updated): bool
    {
        if ($expected === null) {
            if ($updated->revision !== 0) {
                return false;
            }

            return $this->query('mfaFactors')->insertIfAbsent($this->record($updated), ['id']);
        }

        if (!$updated->isSuccessorOf($expected)) {
            return false;
        }

        $record = $this->record($updated);
        unset($record['id'], $record['account_id'], $record['type'], $record['created_at']);

        return $this->connection()->transaction(function (Connection $transaction) use ($expected, $record): bool {
            $table = $this->table('mfaFactors');
            $row = $transaction->table($table)
                ->select('id', 'account_id', 'type', 'created_at', 'revision')
                ->where('id', '=', $expected->id)
                ->where('removed', '=', false)
                ->lockForUpdate()
                ->first();
            if (!$this->matchesFactorRow($row, $expected)) {
                return false;
            }

            return $transaction->table($table)
                ->where('id', '=', $expected->id)
                ->where('revision', '=', $expected->revision)
                ->where('removed', '=', false)
                ->update($record) === 1;
        }, 3) === true;
    }

    /** @throws \Throwable */
    #[\Override]
    public function enrollForAccount(
        MfaFactor $factor,
        int $securityEpoch,
        AccountProviderInterface $accounts,
        RecoveryCodeServiceInterface $recovery,
        int $count,
    ): MfaEnrollmentResult {
        $connection = $this->recoveryConnection($accounts, $recovery);

        $result = $connection->transaction(function (Connection $transaction) use ($factor, $securityEpoch, $recovery, $count): MfaEnrollmentResult {
            if (!$this->lockEnrollmentAccount($transaction, $factor->accountId, $securityEpoch)) {
                return new MfaEnrollmentResult(MfaStatus::INVALID, code: 'mfa_account_invalid');
            }
            if (!$this->compareAndSwap(null, $factor)) {
                return new MfaEnrollmentResult(MfaStatus::INVALID, $factor, code: 'mfa_factor_conflict');
            }

            return new MfaEnrollmentResult(
                MfaStatus::ENROLLED,
                $factor,
                $recovery->generate($factor->accountId, $count, $securityEpoch),
                'mfa_factor_enrolled',
            );
        });

        return $result instanceof MfaEnrollmentResult
            ? $result : throw new \LogicException('Invalid MFA enrollment transaction result.');
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function findFactor(string $accountId, string $factorId): ?MfaFactor
    {
        $row = $this->query('mfaFactors')->where('id', '=', $factorId)->where('account_id', '=', $accountId)->where('removed', '=', false)->first();
        if ($row === null || ($row['id'] ?? null) !== $factorId || ($row['account_id'] ?? null) !== $accountId) {
            return null;
        }

        return $this->mapFactor($row);
    }

    /** @throws \Throwable */
    #[\Override]
    public function findForAccount(string $accountId): array
    {
        $factors = [];
        foreach ($this->query('mfaFactors')->where('account_id', '=', $accountId)->where('removed', '=', false)->get() as $row) {
            if (($row['account_id'] ?? null) === $accountId) {
                $factors[] = $this->mapFactor($row);
            }
        }

        return $factors;
    }

    /** @throws \Throwable */
    #[\Override]
    public function regenerateForAccount(
        MfaFactor $expected,
        int $securityEpoch,
        AccountProviderInterface $accounts,
        RecoveryCodeServiceInterface $recovery,
        int $count,
        bool $completeRequiredEnrollment = false,
    ): MfaEnrollmentResult {
        $connection = $this->recoveryConnection($accounts, $recovery);
        $result = $connection->transaction(function (Connection $transaction) use ($expected, $securityEpoch, $recovery, $count, $completeRequiredEnrollment): MfaEnrollmentResult {
            $status = $completeRequiredEnrollment ? AccountStatus::MFA_ENROLLMENT_REQUIRED : AccountStatus::ACTIVE;
            if (!$this->lockEnrollmentAccount($transaction, $expected->accountId, $securityEpoch, $status)
                || !$this->lockActiveFactor($transaction, $expected)
            ) {
                return new MfaEnrollmentResult(MfaStatus::INVALID, code: 'mfa_recovery_unavailable');
            }

            $epoch = $completeRequiredEnrollment ? Account::nextSecurityEpoch($securityEpoch) : $securityEpoch;
            $codes = $recovery->generate($expected->accountId, $count, $epoch);
            if ($completeRequiredEnrollment) {
                $this->completeRequiredAccount($transaction, $expected->accountId, $securityEpoch, $epoch);
            }

            return new MfaEnrollmentResult(
                $completeRequiredEnrollment ? MfaStatus::ENROLLMENT_COMPLETED : MfaStatus::RECOVERY_CODES_REGENERATED,
                $expected,
                $codes,
                $completeRequiredEnrollment ? 'mfa_enrollment_completed' : 'mfa_recovery_regenerated',
            );
        });

        return $result instanceof MfaEnrollmentResult
            ? $result : throw new \LogicException('Invalid MFA recovery transaction result.');
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function remove(MfaFactor $expected): bool
    {
        return $this->connection()->transaction(function (Connection $connection) use ($expected): bool {
            $query = $connection->table($this->table('mfaFactors'))->where('id', '=', $expected->id)->where('removed', '=', false);
            $row = $query->cloneBuilder()->select('id', 'account_id', 'type', 'created_at', 'revision')->lockForUpdate()->first();
            if (!$this->matchesFactorRow($row, $expected)) {
                return false;
            }

            return $query->where('revision', '=', $expected->revision)->update([
                'removed' => true,
                'enabled' => false,
                'label' => null,
                'metadata' => null,
            ]) === 1;
        }, 3) === true;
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
    public function save(MfaFactor $factor): void
    {
        $this->insertRecord('mfaFactors', $this->record($factor));
    }

    /** @throws \Throwable */
    private function completeRequiredAccount(Connection $connection, string $accountId, int $expectedEpoch, int $nextEpoch): void
    {
        if ($connection->table($this->table('accounts'))->where('id', '=', $accountId)
            ->where('status', '=', AccountStatus::MFA_ENROLLMENT_REQUIRED->value)
            ->where('security_epoch', '=', $expectedEpoch)
            ->update(['status' => AccountStatus::ACTIVE->value, 'security_epoch' => $nextEpoch]) !== 1
        ) {
            throw new \RuntimeException('Required MFA enrollment account transition failed.');
        }
    }

    /** @throws \Throwable */
    private function lockActiveFactor(Connection $transaction, MfaFactor $expected): bool
    {
        if (!$expected->enabled || $expected->type === MfaFactorType::RECOVERY_CODE->value) {
            return false;
        }
        $row = $transaction->table($this->table('mfaFactors'))
            ->where('id', '=', $expected->id)->where('removed', '=', false)->lockForUpdate()->first();

        return $this->matchesFactorRow($row, $expected) && $this->truthy($row['enabled'] ?? false);
    }

    /** @throws \Throwable */
    private function lockEnrollmentAccount(Connection $connection, string $accountId, int $securityEpoch, ?AccountStatus $requiredStatus = null): bool
    {
        $row = $connection->table($this->table('accounts'))
            ->where('id', '=', $accountId)->lockForUpdate()->first();

        return $row !== null && ($row['id'] ?? null) === $accountId && $securityEpoch > 0
            && $this->epoch($row['security_epoch'] ?? null) === $securityEpoch
            && in_array($row['status'] ?? null, $requiredStatus === null ? [AccountStatus::ACTIVE->value, AccountStatus::MFA_ENROLLMENT_REQUIRED->value] : [$requiredStatus->value], true);
    }

    /**
     * @param array<string, mixed> $row
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function mapFactor(array $row): MfaFactor
    {
        $revision = ValueNormalizer::unsignedInt($row['revision'] ?? null);
        $createdAt = ValueNormalizer::unsignedInt($row['created_at'] ?? null);
        if ($revision === null || $createdAt === null) {
            throw new \RuntimeException('Stored MFA factor revision or creation time is malformed.');
        }

        $factor = new MfaFactor(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            type: $this->string($row['type'] ?? ''),
            label: $this->string($row['label'] ?? ''),
            enabled: $this->truthy($row['enabled'] ?? false),
            createdAt: $createdAt,
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
            revision: $revision,
        );

        return $this->secretProtector?->unprotect($factor) ?? $factor;
    }

    /** @param array<string, mixed>|null $row */
    private function matchesFactorRow(?array $row, MfaFactor $expected): bool
    {
        return $row !== null && ($row['id'] ?? null) === $expected->id
            && ($row['account_id'] ?? null) === $expected->accountId
            && ($row['type'] ?? null) === $expected->type
            && ValueNormalizer::unsignedInt($row['created_at'] ?? null) === $expected->createdAt
            && ValueNormalizer::unsignedInt($row['revision'] ?? null) === $expected->revision;
    }

    /** @return array<string, mixed> */
    private function record(MfaFactor $factor): array
    {
        $stored = $this->secretProtector?->protect($factor) ?? $factor;

        return [
            'id' => $stored->id,
            'account_id' => $stored->accountId,
            'type' => $stored->type,
            'label' => $stored->label,
            'enabled' => $stored->enabled ? 1 : 0,
            'created_at' => $stored->createdAt,
            'metadata' => DBLayerJson::encode($stored->metadata),
            'revision' => $stored->revision,
        ];
    }

    /** @throws \Throwable */
    private function recoveryConnection(AccountProviderInterface $accounts, RecoveryCodeServiceInterface $recovery): Connection
    {
        $connection = $this->accountConnection($accounts);
        if (!$recovery instanceof OtpRecoveryCodeService || !$recovery->usesFactorStore($this) || $connection->transactionLevel() !== 0) {
            throw new \LogicException('MFA recovery requires a fresh transaction with its own recovery storage.');
        }

        return $connection;
    }
}
