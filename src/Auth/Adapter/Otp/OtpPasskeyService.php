<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Otp;

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyAuthenticationResult;
use Infocyph\Foundation\Auth\Passkey\PasskeyChallenge;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredential;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredentialStoreInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyRegistrationResult;
use Infocyph\Foundation\Auth\Passkey\PasskeyServiceInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyVerificationResult;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\OTP\Passkey;
use Infocyph\OTP\Result\PasskeyResult;
use Infocyph\OTP\ValueObjects\PasskeyCeremony;

/**
 * Native OTP/WebAuthn passkey service implementation.
 *
 * @api
 */
final readonly class OtpPasskeyService implements PasskeyServiceInterface
{
    private const string AUTHENTICATION_BINDING = 'foundation:passkey:authentication:v2';

    public function __construct(
        private Passkey $passkey,
        private PasskeyCredentialStoreInterface $credentials,
        private AccountProviderInterface $accounts,
        private AuthIdGeneratorInterface $ids,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Throwable
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    #[\Override]
    public function finishAuthentication(PasskeyAuthenticationResult $result): PasskeyVerificationResult
    {
        $credentialJson = $this->credentialJson($result->metadata);
        $credentialId = $this->passkey->extractCredentialId($credentialJson);
        $credential = $this->credentials->findByCredentialId($credentialId);

        if (!$credential instanceof PasskeyCredential || $credential->credentialId !== $credentialId || $credential->isRevoked()) {
            return new PasskeyVerificationResult(
                false,
                credentialId: $credentialId,
                reason: 'credential_not_found',
            );
        }

        $account = $this->accounts->findById($credential->accountId);
        if ($account === null || $account->id() !== $credential->accountId || $account->status() !== AccountStatus::ACTIVE || $account->securityEpoch() < 1) {
            return new PasskeyVerificationResult(false, reason: 'passkey_account_ineligible');
        }

        $prefix = substr($result->challengeId, 0, 2);
        $binding = match ($prefix) {
            'a.' => $this->authenticationBinding($account->id(), $account->securityEpoch()),
            'd.' => self::AUTHENTICATION_BINDING,
            default => null,
        };
        if ($binding === null) {
            return new PasskeyVerificationResult(false, reason: 'passkey_challenge_invalid');
        }

        $verification = $this->passkey->finishAuthentication(
            binding: $binding,
            ceremonyId: substr($result->challengeId, 2),
            credentialRecordJson: $this->credentialRecordJson($credential),
            credentialJson: $credentialJson,
            now: $this->clock->now(),
            runwire: CacheRunwire::current(),
        );

        if (!$verification->matched) {
            return $this->verificationFailure($credential, $verification);
        }
        if (!$this->matchesVerifiedOwner($verification, $account->id(), $credentialId)) {
            return new PasskeyVerificationResult(false, reason: 'passkey_credential_owner_mismatch');
        }

        return new PasskeyVerificationResult(
            true,
            accountId: $credential->accountId,
            credentialId: $verification->credentialId,
            context: [
                'otp_reason' => $verification->reason->value,
                'user_handle' => $verification->userHandle,
                'replay_detected' => $verification->replayDetected,
            ],
            credentialRecordJson: $verification->credentialRecordJson,
            expectedRevision: $credential->revision,
            securityEpoch: $account->securityEpoch(),
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function finishRegistration(PasskeyRegistrationResult $result, AccountInterface $account): PasskeyCredential
    {
        if ($result->accountId !== $account->id() || $account->status() !== AccountStatus::ACTIVE || $account->securityEpoch() < 1) {
            throw new \RuntimeException('Passkey registration account is ineligible.');
        }

        $verification = $this->passkey->finishRegistration(
            binding: $this->registrationBinding($account->id(), $account->securityEpoch()),
            ceremonyId: $result->challengeId,
            credentialJson: $this->credentialJson($result->metadata),
            now: $this->clock->now(),
            runwire: CacheRunwire::current(),
        );

        if (!$verification->matched || $verification->credentialId === null || $verification->credentialRecordJson === null
            || !$this->matchesVerifiedOwner($verification, $account->id(), $verification->credentialId)
        ) {
            throw new \RuntimeException(sprintf(
                'Passkey registration failed: %s.',
                $verification->reason->value,
            ));
        }

        $metadata = $result->metadata;
        unset($metadata['credential'], $metadata['credential_json']);
        $metadata['otp_passkey'] = ['user_handle' => $verification->userHandle];

        return new PasskeyCredential(
            id: $this->ids->credentialId(),
            accountId: $result->accountId,
            credentialId: $verification->credentialId,
            credentialRecordJson: $verification->credentialRecordJson,
            publicKey: '',
            signCount: 0,
            transports: $result->transports,
            createdAt: $this->clock->now(),
            metadata: $metadata,
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Symfony\Component\Serializer\Exception\ExceptionInterface
     * @throws \LogicException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function startAuthentication(?string $accountId = null): PasskeyChallenge
    {
        $records = [];
        $userHandle = null;
        $binding = self::AUTHENTICATION_BINDING;

        if ($accountId !== null) {
            $account = $this->accounts->findById($accountId);
            $epoch = $account !== null && $account->id() === $accountId && $account->status() === AccountStatus::ACTIVE
                ? $account->securityEpoch() : 0;
            if ($epoch > 0) {
                $records = $this->activeCredentialRecords($accountId);
            }
            $userHandle = $this->userHandle($accountId);
            $binding = $this->authenticationBinding($accountId, $epoch);
        }

        $now = $this->clock->now();
        $ceremony = $this->passkey->beginAuthentication(
            binding: $binding,
            credentialRecordsJson: $records,
            userHandle: $userHandle,
            now: $now,
            runwire: CacheRunwire::current(),
        );

        return $this->challenge($ceremony, $accountId, $now, $accountId === null ? 'd.' : 'a.');
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Symfony\Component\Serializer\Exception\ExceptionInterface
     * @throws \LogicException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function startRegistration(AccountInterface $account): PasskeyChallenge
    {
        if ($account->status() !== AccountStatus::ACTIVE || $account->securityEpoch() < 1) {
            throw new \RuntimeException('Passkey registration account is ineligible.');
        }

        $accountId = $account->id();
        $metadata = $account->metadata();
        $displayName = $metadata['name'] ?? null;
        if (!is_string($displayName) || trim($displayName) === '') {
            $displayName = $account->identifier();
        }

        $now = $this->clock->now();
        $ceremony = $this->passkey->beginRegistration(
            binding: $this->registrationBinding($accountId, $account->securityEpoch()),
            userHandle: $this->userHandle($accountId),
            username: $account->identifier(),
            displayName: $displayName,
            existingCredentialRecordsJson: $this->activeCredentialRecords($accountId),
            now: $now,
            runwire: CacheRunwire::current(),
        );

        return $this->challenge($ceremony, $accountId, $now);
    }

    /**
     * @return list<string>
     * @throws \RuntimeException
     */
    private function activeCredentialRecords(string $accountId): array
    {
        $records = [];

        foreach ($this->credentials->findForAccount($accountId) as $credential) {
            if ($credential->accountId !== $accountId || $credential->isRevoked()) {
                continue;
            }

            $records[] = $this->credentialRecordJson($credential);
        }

        return $records;
    }

    private function authenticationBinding(string $accountId, int $securityEpoch): string
    {
        return self::AUTHENTICATION_BINDING . ':' . hash('sha3-256', $accountId) . ':' . $securityEpoch;
    }

    /**
     * @throws \RuntimeException
     */
    private function challenge(PasskeyCeremony $ceremony, ?string $accountId, int $issuedAt, string $prefix = ''): PasskeyChallenge
    {
        $options = json_decode($ceremony->optionsJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($options)) {
            throw new \RuntimeException('OTP returned invalid passkey ceremony options.');
        }

        $challenge = $options['challenge'] ?? '';

        return new PasskeyChallenge(
            id: $prefix . $ceremony->id,
            accountId: $accountId,
            purpose: $ceremony->type,
            challenge: is_string($challenge) ? $challenge : '',
            issuedAt: $issuedAt,
            expiresAt: $ceremony->expiresAt,
            metadata: [
                'publicKey' => $options,
                'otp_passkey' => true,
            ],
        );
    }

    /**
     * @param array<string, mixed> $metadata
     * @throws \InvalidArgumentException
     */
    private function credentialJson(array $metadata): string
    {
        $json = $metadata['credential_json'] ?? null;
        if (is_string($json) && $json !== '') {
            return $json;
        }

        $credential = ValueNormalizer::associativeArray($metadata['credential'] ?? null);
        if ($credential === []) {
            throw new \InvalidArgumentException('Passkey verification requires the full browser credential payload.');
        }

        return json_encode($credential, JSON_THROW_ON_ERROR);
    }

    /**
     * @throws \RuntimeException
     */
    private function credentialRecordJson(PasskeyCredential $credential): string
    {
        if (is_string($credential->credentialRecordJson) && $credential->credentialRecordJson !== '') {
            return $credential->credentialRecordJson;
        }

        $otp = ValueNormalizer::associativeArray($credential->metadata['otp_passkey'] ?? null);
        $record = $otp['credential_record_json'] ?? null;
        if (is_string($record) && $record !== '') {
            return $record;
        }

        $legacy = ValueNormalizer::associativeArray($credential->metadata['webauthn'] ?? null);
        $legacyRecord = ValueNormalizer::associativeArray($legacy['credential_record'] ?? null);
        if ($legacyRecord !== []) {
            return json_encode($legacyRecord, JSON_THROW_ON_ERROR);
        }

        throw new \RuntimeException('Stored passkey credential is missing the authoritative OTP credential record.');
    }

    private function matchesVerifiedOwner(PasskeyResult $verification, string $accountId, string $credentialId): bool
    {
        $handle = rtrim(strtr(base64_encode($this->userHandle($accountId)), '+/', '-_'), '=');

        return $verification->credentialId === $credentialId
            && $verification->userHandle !== null && hash_equals($handle, $verification->userHandle);
    }

    private function registrationBinding(string $accountId, int $securityEpoch): string
    {
        return 'foundation:passkey:registration:v2:' . hash('sha3-256', $accountId) . ':' . $securityEpoch;
    }

    private function userHandle(string $accountId): string
    {
        return hash('sha3-256', "foundation:passkey:user:v1\0" . $accountId, true);
    }

    private function verificationFailure(PasskeyCredential $credential, PasskeyResult $result): PasskeyVerificationResult
    {
        return new PasskeyVerificationResult(
            false,
            accountId: $credential->accountId,
            credentialId: $credential->credentialId,
            reason: $result->replayDetected ? 'passkey_replayed' : 'passkey_invalid',
            context: [
                'otp_reason' => $result->reason->value,
                'replay_detected' => $result->replayDetected,
            ],
        );
    }
}
