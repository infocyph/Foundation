<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyAuthenticationResult;
use Infocyph\Foundation\Auth\Passkey\PasskeyChallenge;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredential;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredentialStoreInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyRegistrationResult;
use Infocyph\Foundation\Auth\Passkey\PasskeyServiceInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyVerificationResult;

final class InMemoryPasskeyService implements PasskeyServiceInterface
{
    /** @var array<string, PasskeyChallenge> */
    private array $challenges = [];

    public function __construct(
        private readonly PasskeyCredentialStoreInterface $credentials,
        private readonly ClockInterface $clock,
        private readonly AccountProviderInterface $accounts,
        private readonly int $ttlSeconds = 300,
    ) {}

    #[\Override]
    public function finishAuthentication(PasskeyAuthenticationResult $result): PasskeyVerificationResult
    {
        $challenge = $this->consumeChallenge($result->challengeId, 'authentication');
        if ($challenge === null) {
            return new PasskeyVerificationResult(false, reason: 'passkey_challenge_invalid');
        }

        $credential = $this->credentials->findByCredentialId($result->credentialId);
        if ($credential === null || $credential->credentialId !== $result->credentialId || $credential->isRevoked()) {
            return new PasskeyVerificationResult(false, reason: 'passkey_credential_not_found');
        }

        if ($challenge->accountId !== null && $credential->accountId !== $challenge->accountId) {
            return new PasskeyVerificationResult(false, reason: 'passkey_account_mismatch');
        }

        $account = $this->accounts->findById($credential->accountId);
        if ($account === null || $account->id() !== $credential->accountId || $account->status() !== AccountStatus::ACTIVE
            || $account->securityEpoch() < 1 || ($challenge->accountId !== null && ($challenge->metadata['security_epoch'] ?? null) !== $account->securityEpoch())
        ) {
            return new PasskeyVerificationResult(false, reason: 'passkey_account_ineligible');
        }

        if ($credential->signCount < 0 || $credential->signCount === PHP_INT_MAX) {
            return new PasskeyVerificationResult(false, reason: 'passkey_counter_invalid');
        }
        $record = $credential->credentialRecordJson ?? $this->memoryRecord($credential->credentialId);

        return new PasskeyVerificationResult(
            verified: true,
            accountId: $credential->accountId,
            credentialId: $credential->credentialId,
            signCount: $credential->signCount + 1,
            credentialRecordJson: $record,
            expectedRevision: $credential->revision,
            securityEpoch: $account->securityEpoch(),
        );
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function finishRegistration(PasskeyRegistrationResult $result, AccountInterface $account): PasskeyCredential
    {
        $challenge = $this->consumeChallenge($result->challengeId, 'registration');
        if ($challenge === null || $challenge->accountId !== $result->accountId
            || $result->accountId !== $account->id() || $account->status() !== AccountStatus::ACTIVE
            || $account->securityEpoch() < 1 || ($challenge->metadata['security_epoch'] ?? null) !== $account->securityEpoch()
        ) {
            throw new \RuntimeException('Passkey registration challenge is invalid or expired.');
        }

        return new PasskeyCredential(
            id: bin2hex(random_bytes(16)),
            accountId: $result->accountId,
            credentialId: $result->credentialId,
            credentialRecordJson: $this->memoryRecord($result->credentialId),
            publicKey: $result->publicKey,
            signCount: $result->signCount,
            transports: $result->transports,
            createdAt: $this->clock->now(),
            metadata: $result->metadata,
        );
    }

    #[\Override]
    public function startAuthentication(?string $accountId = null): PasskeyChallenge
    {
        return $this->storeChallenge($accountId, 'authentication');
    }

    /** @throws \RuntimeException */
    #[\Override]
    public function startRegistration(AccountInterface $account): PasskeyChallenge
    {
        if ($account->status() !== AccountStatus::ACTIVE || $account->securityEpoch() < 1) {
            throw new \RuntimeException('Passkey registration account is ineligible.');
        }

        return $this->storeChallenge($account->id(), 'registration', $account->securityEpoch());
    }

    private function consumeChallenge(string $challengeId, string $purpose): ?PasskeyChallenge
    {
        $challenge = $this->challenges[$challengeId] ?? null;
        unset($this->challenges[$challengeId]);

        if ($challenge === null || $challenge->purpose !== $purpose || $challenge->isExpiredAt($this->clock->now())) {
            return null;
        }

        return $challenge;
    }

    private function memoryRecord(string $credentialId): string
    {
        return json_encode(
            ['driver' => 'memory', 'credential_id' => $credentialId],
            JSON_THROW_ON_ERROR,
        );
    }

    private function storeChallenge(?string $accountId, string $purpose, ?int $securityEpoch = null): PasskeyChallenge
    {
        $now = $this->clock->now();
        if ($securityEpoch === null) {
            $account = $accountId === null ? null : $this->accounts->findById($accountId);
            $securityEpoch = $account !== null && $account->id() === $accountId && $account->status() === AccountStatus::ACTIVE
                ? $account->securityEpoch() : 0;
        }
        $challenge = new PasskeyChallenge(
            id: bin2hex(random_bytes(16)),
            accountId: $accountId,
            purpose: $purpose,
            challenge: bin2hex(random_bytes(24)),
            issuedAt: $now,
            expiresAt: $now + $this->ttlSeconds,
            metadata: ['security_epoch' => $securityEpoch],
        );

        $this->challenges[$challenge->id] = $challenge;

        return $challenge;
    }
}
