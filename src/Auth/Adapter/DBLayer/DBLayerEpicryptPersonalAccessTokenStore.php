<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\Epicrypt\Auth\Personal\PersonalAccessTokenRecord;
use Infocyph\Epicrypt\Auth\Personal\PersonalAccessTokenStoreInterface;
use Infocyph\Epicrypt\Auth\Personal\PersonalAccessTokenUsageStoreInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class DBLayerEpicryptPersonalAccessTokenStore extends DBLayerStore implements
    PersonalAccessTokenStoreInterface,
    PersonalAccessTokenUsageStoreInterface
{
    private const int TRANSACTION_ATTEMPTS = 3;

    /** @throws \Throwable */
    public function bindAccountEpoch(PersonalAccessTokenRecord $record, int $securityEpoch, AccountProviderInterface $accounts): bool
    {
        return $this->accountConnection($accounts)->transaction(function (Connection $connection) use ($record, $securityEpoch): bool {
            if (!$this->lockEligibleAccount($connection, $record->subject, $securityEpoch)) {
                return false;
            }

            $query = $connection->table($this->table('personalAccessTokens'))->where('token_id', '=', $record->tokenId);
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            if ($row === null || ValueNormalizer::unsignedInt($row['security_epoch'] ?? null) !== 0
                || ($row['subject_hash'] ?? null) !== $this->subjectHash($record->subject)
                || (array) $this->map($row) !== (array) $record || $record->revokedAt !== null
            ) {
                return false;
            }

            return $query->where('security_epoch', '=', 0)->whereNull('revoked_at')
                ->update(['security_epoch' => $securityEpoch]) === 1;
        }, self::TRANSACTION_ATTEMPTS) === true;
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
    public function create(PersonalAccessTokenRecord $record): bool
    {
        $result = $this->connection()->transaction(function (Connection $connection) use ($record): bool {
            $this->serializeSubject($connection, $record->subject);

            return $connection->table($this->table('personalAccessTokens'))->insertIfAbsent([
                'token_id' => $record->tokenId,
                'subject_hash' => $this->subjectHash($record->subject),
                'subject' => $record->subject,
                'security_epoch' => 0,
                'name' => $record->name,
                'abilities' => DBLayerJson::encodeList($record->abilities),
                'created_at' => $record->createdAt,
                'expires_at' => $record->expiresAt,
                'revoked_at' => $record->revokedAt,
                'last_used_at' => null,
            ], ['token_id']);
        }, self::TRANSACTION_ATTEMPTS);

        return $result === true;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $tokenId): ?PersonalAccessTokenRecord
    {
        return $this->findUsing($this->connection(), $tokenId);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function lastUsedAt(string $tokenId, string $subject): ?int
    {
        $row = $this->query('personalAccessTokens')->where('token_id', '=', $tokenId)
            ->where('subject_hash', '=', $this->subjectHash($subject))->first();

        return $row !== null && ($row['token_id'] ?? null) === $tokenId && ($row['subject'] ?? null) === $subject
            ? ValueNormalizer::unsignedInt($row['last_used_at'] ?? null) : null;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function listForSubject(string $subject, int $limit = 100): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Personal-access-token list limit must be between 1 and 100.');
        }

        $rows = $this->query('personalAccessTokens')
            ->where('subject_hash', '=', $this->subjectHash($subject))
            ->where('subject', '=', $subject)
            ->orderBy('created_at', 'desc')
            ->orderBy('token_id', 'asc')
            ->limit($limit)
            ->get();

        return array_map($this->map(...), array_values(array_filter($rows, static fn(array $row): bool => ($row['subject'] ?? null) === $subject)));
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
    public function revoke(string $tokenId, string $subject, int $revokedAt): ?PersonalAccessTokenRecord
    {
        $result = $this->connection()->transaction(function (Connection $connection) use ($tokenId, $subject, $revokedAt): ?PersonalAccessTokenRecord {
            $query = $connection->table($this->table('personalAccessTokens'))->where('token_id', '=', $tokenId)
                ->where('subject_hash', '=', $this->subjectHash($subject));
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            if ($row === null || ($row['token_id'] ?? null) !== $tokenId || ($row['subject'] ?? null) !== $subject) {
                return null;
            }

            if (($row['revoked_at'] ?? null) === null) {
                if ($query->whereNull('revoked_at')->update(['revoked_at' => $revokedAt]) !== 1) {
                    return null;
                }
                $row['revoked_at'] = $revokedAt;
            }

            return $this->map($row);
        }, self::TRANSACTION_ATTEMPTS);

        return $result instanceof PersonalAccessTokenRecord ? $result : null;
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
    public function revokeAll(string $subject, int $revokedAt): int
    {
        $result = $this->connection()->transaction(function (Connection $connection) use ($subject, $revokedAt): int {
            $this->serializeSubject($connection, $subject);

            return $connection->execute(
                sprintf(
                    'UPDATE %s SET revoked_at = ? WHERE subject_hash = ? AND subject = ? AND revoked_at IS NULL',
                    $this->table('personalAccessTokens'),
                ),
                [$revokedAt, $this->subjectHash($subject), $subject],
            )->rowCount();
        }, self::TRANSACTION_ATTEMPTS);

        return is_int($result) ? $result : 0;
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
    public function touch(
        string $tokenId,
        string $subject,
        int $usedAt,
        int $minimumIntervalSeconds,
    ): ?int {
        if ($usedAt < 1 || $minimumIntervalSeconds < 0) {
            return null;
        }

        $result = $this->connection()->transaction(function (Connection $connection) use (
            $tokenId,
            $subject,
            $usedAt,
            $minimumIntervalSeconds,
        ): ?int {
            $query = $connection->table($this->table('personalAccessTokens'))->where('token_id', '=', $tokenId)
                ->where('subject_hash', '=', $this->subjectHash($subject));
            $row = $this->lockUsageToken($connection, $query, $tokenId, $subject);
            if ($row === null || !$this->validTimeline($row) || !$this->activeAt($row, $usedAt)) {
                return null;
            }

            $lastUsedAt = ValueNormalizer::unsignedInt($row['last_used_at'] ?? null);
            if ($lastUsedAt !== null && ($usedAt <= $lastUsedAt || $lastUsedAt > $usedAt - $minimumIntervalSeconds)) {
                return $lastUsedAt;
            }

            return $query->whereNull('revoked_at')->update(['last_used_at' => $usedAt]) === 1 ? $usedAt : $lastUsedAt;
        }, self::TRANSACTION_ATTEMPTS);

        return is_int($result) ? $result : null;
    }

    /** @param array<string, mixed> $row */
    private function activeAt(array $row, int $now): bool
    {
        $created = ValueNormalizer::unsignedInt($row['created_at'] ?? null);
        $expires = ValueNormalizer::unsignedInt($row['expires_at'] ?? null);

        return $created !== null && $created > 0 && $now >= $created
            && ($expires === null || $now < $expires) && ($row['revoked_at'] ?? null) === null;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function findUsing(Connection $connection, string $tokenId): ?PersonalAccessTokenRecord
    {
        $row = $connection->table($this->table('personalAccessTokens'))->as('t')
            ->joinAs($this->table('accounts'), 'a', 't.subject', '=', 'a.id')
            ->addSelect('t.*')
            ->addSelectAs('a.id', 'epoch_account_id')
            ->addSelectAs('a.status', 'epoch_account_status')
            ->addSelectAs('a.security_epoch', 'current_security_epoch')
            ->where('t.token_id', '=', $tokenId)->first();
        if ($row === null || ($row['token_id'] ?? null) !== $tokenId
            || ($row['subject'] ?? null) !== ($row['epoch_account_id'] ?? null)
            || ($row['epoch_account_status'] ?? null) !== AccountStatus::ACTIVE->value
            || ($row['subject_hash'] ?? null) !== $this->subjectHash($this->string($row['subject'] ?? null))
        ) {
            return null;
        }
        $epoch = $this->epoch($row['security_epoch'] ?? null);

        return $epoch > 0 && $epoch === $this->epoch($row['current_security_epoch'] ?? null) && $this->validTimeline($row) ? $this->map($row) : null;
    }

    /**
     * @return array<string,mixed>|null
     * @throws \Throwable
     */
    private function lockUsageToken(Connection $connection, QueryBuilder $query, string $tokenId, string $subject): ?array
    {
        $this->lockAccountWrites($connection, $subject);
        $account = $this->mutationQuery($connection->table($this->table('accounts'))->where('id', '=', $subject))->first();
        $epoch = $this->epoch($account['security_epoch'] ?? null);
        if ($account === null || ($account['id'] ?? null) !== $subject || ($account['status'] ?? null) !== AccountStatus::ACTIVE->value || $epoch < 1) {
            return null;
        }
        $row = $this->mutationQuery($query->cloneBuilder()->where('security_epoch', '=', $epoch))->first();

        return $row !== null && ($row['token_id'] ?? null) === $tokenId && ($row['subject'] ?? null) === $subject
            && $this->epoch($row['security_epoch'] ?? null) === $epoch ? $row : null;
    }

    /**
     * @param array<string,mixed> $row
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \RuntimeException
     */
    private function map(array $row): PersonalAccessTokenRecord
    {
        if (!$this->validTimeline($row)) {
            throw new \RuntimeException('Stored PAT timeline is malformed.');
        }

        return new PersonalAccessTokenRecord(
            tokenId: $this->string($row['token_id'] ?? ''),
            subject: $this->string($row['subject'] ?? ''),
            name: $this->string($row['name'] ?? ''),
            abilities: DBLayerJson::requireStringList($row['abilities'] ?? null),
            createdAt: ValueNormalizer::unsignedInt($row['created_at'] ?? null) ?? throw new \RuntimeException('Stored PAT creation time is malformed.'),
            expiresAt: ValueNormalizer::unsignedInt($row['expires_at'] ?? null),
            revokedAt: ValueNormalizer::unsignedInt($row['revoked_at'] ?? null),
        );
    }

    /**
     * @throws \Throwable
     */
    private function serializeSubject(Connection $connection, string $subject): void
    {
        $hash = $this->subjectHash($subject);

        // Establish the subject row if absent; the following UPDATE acquires
        // the serialization lock and increments the revision in this transaction.
        $connection->table($this->table('personalAccessTokenSubjects'))->insertIfAbsent([
            'subject_hash' => $hash,
            'revision' => 0,
        ], ['subject_hash']);

        $connection->execute(
            sprintf(
                'UPDATE %s SET revision = revision + 1 WHERE subject_hash = ?',
                $this->table('personalAccessTokenSubjects'),
            ),
            [$hash],
        );
    }

    private function subjectHash(string $subject): string
    {
        return hash('sha3-256', "foundation.personal-access-token.subject\0" . $subject);
    }

    /** @param array<string, mixed> $row */
    private function validTimeline(array $row): bool
    {
        return $this->validUnsignedFields($row, ['created_at'], ['expires_at', 'revoked_at', 'last_used_at'])
            && DBLayerJson::decodeStrictStringList($row['abilities'] ?? null) !== null;
    }
}
