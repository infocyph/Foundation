<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Otp;

use DateTimeImmutable;
use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Foundation\Auth\Mfa\MfaFactor;
use Infocyph\Foundation\Auth\Mfa\MfaFactorCompareAndSwapStoreInterface;
use Infocyph\Foundation\Auth\Mfa\MfaFactorType;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\OTP\Contracts\RecoveryCodeStoreInterface;
use Infocyph\OTP\Support\RunwireState;
use RuntimeException;

/**
 * Application-backed OTP recovery-code storage implementation.
 *
 * @api
 */
final readonly class OtpRecoveryCodeStore implements RecoveryCodeStoreInterface
{
    private const int MAX_CAS_ATTEMPTS = 5;

    private const int MAX_CODE_COUNT = 100;

    private const string METADATA_KEY = 'otp_recovery';

    public function __construct(private MfaFactorCompareAndSwapStoreInterface $factors) {}

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    #[\Override]
    public function consume(string $binding, #[\SensitiveParameter] string $hashedCode, DateTimeImmutable $usedAt): array
    {
        [$accountId, $epoch] = $this->identity($binding);
        if ($usedAt->getTimestamp() < 0) {
            throw new RuntimeException('OTP recovery use timestamp cannot be negative.');
        }

        for ($attempt = 0; $attempt < self::MAX_CAS_ATTEMPTS; $attempt++) {
            $factor = $this->find($accountId);
            if ($factor === null || $this->generationEpoch($factor) !== $epoch) {
                return ['consumed' => false, 'total' => 0, 'remaining' => 0, 'lastUsedAt' => null];
            }

            $state = $this->state($factor);
            $index = $this->digestIndex($state['hashes'], $hashedCode);
            if ($index === null) {
                return [
                    'consumed' => false,
                    'total' => $state['total'],
                    'remaining' => count($state['hashes']),
                    'lastUsedAt' => $state['lastUsedAt'],
                ];
            }

            $hashes = $state['hashes'];
            unset($hashes[$index]);
            $hashes = array_values($hashes);
            $updated = $factor->withMetadata($this->withRecoveryMetadata(
                $factor->metadata,
                $hashes,
                $state['total'],
                $state['issuedAt'],
                $usedAt,
                $epoch,
            ));
            RunwireState::checkpoint(CacheRunwire::current());
            if ($this->factors->compareAndSwap($factor, $updated)) {
                return [
                    'consumed' => true,
                    'total' => $state['total'],
                    'remaining' => count($hashes),
                    'lastUsedAt' => $usedAt,
                ];
            }
        }

        throw new RuntimeException('Unable to atomically consume recovery state after concurrent updates.');
    }

    /** @throws \RuntimeException */
    #[\Override]
    public function metadata(string $binding): array
    {
        [$accountId, $epoch] = $this->identity($binding);
        $factor = $this->find($accountId);
        if ($factor === null || $this->generationEpoch($factor) !== $epoch) {
            return ['total' => 0, 'remaining' => 0, 'lastUsedAt' => null];
        }

        $state = $this->state($factor);

        return [
            'total' => $state['total'],
            'remaining' => count($state['hashes']),
            'lastUsedAt' => $state['lastUsedAt'],
        ];
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    #[\Override]
    public function replace(string $binding, #[\SensitiveParameter] array $hashedCodes, DateTimeImmutable $issuedAt): array
    {
        [$accountId, $epoch] = $this->identity($binding);
        if ($issuedAt->getTimestamp() < 0) {
            throw new RuntimeException('OTP recovery issuance timestamp cannot be negative.');
        }
        $hashes = $this->hashes($hashedCodes);
        $total = count($hashes);

        for ($attempt = 0; $attempt < self::MAX_CAS_ATTEMPTS; $attempt++) {
            $factor = $this->find($accountId);
            if ($factor === null) {
                $created = new MfaFactor(
                    id: $this->factorId($accountId),
                    accountId: $accountId,
                    type: MfaFactorType::RECOVERY_CODE->value,
                    label: 'Recovery codes',
                    enabled: false,
                    createdAt: $issuedAt->getTimestamp(),
                    metadata: $this->withRecoveryMetadata([], $hashes, $total, $issuedAt, null, $epoch),
                );
                RunwireState::checkpoint(CacheRunwire::current());
                if ($this->factors->compareAndSwap(null, $created)) {
                    return ['total' => $total, 'remaining' => $total, 'lastUsedAt' => null];
                }

                continue;
            }

            if ($this->generationEpoch($factor) > $epoch) {
                throw new RuntimeException('Cannot replace recovery codes from an older account epoch.');
            }

            $updated = $factor->withMetadata($this->withRecoveryMetadata(
                $factor->metadata,
                $hashes,
                $total,
                $issuedAt,
                null,
                $epoch,
            ));
            RunwireState::checkpoint(CacheRunwire::current());
            if ($this->factors->compareAndSwap($factor, $updated)) {
                return ['total' => $total, 'remaining' => $total, 'lastUsedAt' => null];
            }
        }

        throw new RuntimeException('Unable to atomically replace recovery state after concurrent updates.');
    }

    public function usesFactorStore(MfaFactorCompareAndSwapStoreInterface $factors): bool
    {
        return $this->factors === $factors;
    }

    /** @param list<string> $hashes */
    private function digestIndex(array $hashes, #[\SensitiveParameter] string $candidate): ?int
    {
        foreach ($hashes as $index => $hash) {
            if (hash_equals($hash, $candidate)) {
                return $index;
            }
        }

        return null;
    }

    private function factorId(string $accountId): string
    {
        return 'otp-recovery-' . hash('sha256', $accountId);
    }

    /** @throws \RuntimeException */
    private function find(string $accountId): ?MfaFactor
    {
        $factorId = $this->factorId($accountId);
        $factor = $this->factors->findFactor($accountId, $factorId);
        if ($factor !== null && (
            $factor->id !== $factorId
            || $factor->accountId !== $accountId
            || $factor->type !== MfaFactorType::RECOVERY_CODE->value
        )) {
            throw new RuntimeException('Stored OTP recovery factor identity is invalid.');
        }

        return $factor;
    }

    /** @throws \RuntimeException */
    private function generationEpoch(MfaFactor $factor): int
    {
        $stored = $factor->metadata[self::METADATA_KEY] ?? null;
        if (!is_array($stored)) {
            throw new RuntimeException('Stored OTP recovery state is malformed.');
        }
        $epoch = $stored['security_epoch'] ?? 0;
        if (!is_int($epoch) || $epoch < 0) {
            throw new RuntimeException('Stored OTP recovery epoch is malformed.');
        }

        return $epoch;
    }

    /**
     * @param array<array-key, mixed> $hashes
     * @return list<string>
     * @throws \RuntimeException
     */
    private function hashes(array $hashes): array
    {
        if (count($hashes) > self::MAX_CODE_COUNT) {
            throw new RuntimeException('OTP recovery state exceeds the supported code count.');
        }

        $validated = [];
        foreach ($hashes as $hash) {
            if (!is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                throw new RuntimeException('OTP recovery state requires SHA-256 hexadecimal digests.');
            }
            if (isset($validated[$hash])) {
                throw new RuntimeException('OTP recovery digests must be unique.');
            }
            $validated[$hash] = true;
        }

        return array_keys($validated);
    }

    /**
     * @return array{string,int}
     * @throws \RuntimeException
     */
    private function identity(string $binding): array
    {
        if (str_starts_with($binding, 'account-epoch:')) {
            $parts = explode(':', $binding, 3);
            $epoch = ValueNormalizer::unsignedInt($parts[1] ?? null);
            $accountId = $parts[2] ?? '';
            if ($epoch === null || $epoch < 1 || $accountId === '') {
                throw new RuntimeException('Invalid epoch-bound OTP recovery identity.');
            }

            return [$accountId, $epoch];
        }
        if (!str_starts_with($binding, 'account:')) {
            throw new RuntimeException('Foundation OTP recovery bindings must use account:<id>.');
        }
        $accountId = substr($binding, 8);
        if ($accountId === '') {
            throw new RuntimeException('Foundation OTP recovery account IDs cannot be empty.');
        }

        return [$accountId, 0];
    }

    /**
     * @return array{
     *     hashes:list<string>,
     *     issuedAt:DateTimeImmutable,
     *     lastUsedAt:DateTimeImmutable|null,
     *     total:int
     * }
     * @throws \RuntimeException
     */
    private function state(MfaFactor $factor): array
    {
        $stored = $factor->metadata[self::METADATA_KEY] ?? null;
        if (!is_array($stored)) {
            throw new RuntimeException('Stored OTP recovery state is malformed.');
        }

        $storedHashes = $stored['hashes'] ?? null;
        if (!is_array($storedHashes) || !array_is_list($storedHashes)) {
            throw new RuntimeException('Stored OTP recovery digests are malformed.');
        }

        $hashes = $this->hashes($storedHashes);
        $total = $stored['total'] ?? null;
        $issuedAt = $stored['issued_at'] ?? null;
        $lastUsedAt = $stored['last_used_at'] ?? null;
        if (!is_int($total) || $total < count($hashes) || $total > self::MAX_CODE_COUNT || !is_int($issuedAt) || $issuedAt < 0) {
            throw new RuntimeException('Stored OTP recovery metadata is malformed.');
        }
        if ($lastUsedAt !== null && (!is_int($lastUsedAt) || $lastUsedAt < 0)) {
            throw new RuntimeException('Stored OTP recovery timestamp is malformed.');
        }

        return [
            'hashes' => $hashes,
            'issuedAt' => new DateTimeImmutable()->setTimestamp($issuedAt),
            'lastUsedAt' => $lastUsedAt === null ? null : new DateTimeImmutable()->setTimestamp($lastUsedAt),
            'total' => $total,
        ];
    }

    /**
     * @param array<string, mixed> $metadata
     * @param list<string> $hashes
     * @return array<string, mixed>
     */
    private function withRecoveryMetadata(
        array $metadata,
        array $hashes,
        int $total,
        DateTimeImmutable $issuedAt,
        ?DateTimeImmutable $lastUsedAt,
        int $securityEpoch,
    ): array {
        $metadata[self::METADATA_KEY] = [
            'hashes' => $hashes,
            'issued_at' => $issuedAt->getTimestamp(),
            'last_used_at' => $lastUsedAt?->getTimestamp(),
            'security_epoch' => $securityEpoch,
            'total' => $total,
        ];

        return $metadata;
    }
}
