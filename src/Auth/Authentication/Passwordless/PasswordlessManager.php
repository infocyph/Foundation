<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\Passwordless;

use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Cache\TtlStoreInterface;
use Infocyph\Foundation\Auth\Contract\Notification\AuthNotifierInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;
use Infocyph\Foundation\Auth\Notification\AuthNotification;
use Infocyph\Foundation\Auth\Notification\AuthNotificationType;
use Infocyph\Foundation\Cache\FoundationCacheKey;

final readonly class PasswordlessManager
{
    public function __construct(
        private PasswordlessTokenServiceInterface $tokens,
        private AuthNotifierInterface $notifier,
        private TtlStoreInterface $ttl,
        private int $ttlSeconds,
        private AccountProviderInterface $accounts,
        private LockoutStoreInterface $locks,
    ) {}

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function issue(string $identifier, array $context = []): PasswordlessResult
    {
        $account = $this->accounts->findByIdentifier($identifier);
        $destination = $account === null ? null : $this->destination($account);
        if ($account === null || $account->identifier() !== $identifier || $account->status() !== AccountStatus::ACTIVE || $account->securityEpoch() < 1 || $destination === null || $this->locks->isLocked($account->id())) {
            return new PasswordlessResult(PasswordlessStatus::INVALID, code: 'passwordless_invalid_account', context: $context);
        }

        $token = $this->tokens->issue($account->identifier(), $context);
        $this->ttl->put($this->key($token), [
            'account_id' => $account->id(),
            'security_epoch' => $account->securityEpoch(),
            'identifier' => $account->identifier(),
            'destination' => $destination,
        ], $this->ttlSeconds);
        $this->notifier->send(new AuthNotification(AuthNotificationType::PASSWORDLESS_LOGIN_REQUESTED, $account->id(), [
            'identifier' => $account->identifier(),
            'security_epoch' => $account->securityEpoch(),
            'destination' => $destination,
            'token' => $token,
        ] + $context));

        return new PasswordlessResult(PasswordlessStatus::ISSUED, $token, code: 'passwordless_token_issued', context: $context);
    }

    /**
     * @param array<string, mixed> $context
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function verify(#[\SensitiveParameter] string $token, array $context = []): PasswordlessResult
    {
        $verification = $this->tokens->verify($token);
        $account = null;
        if ($verification->verified) {
            $account = $this->redeem($token, $verification);
            if ($account === null) {
                $verification = new TokenVerificationResult(false, failureReason: 'invalid_token');
            }
        }

        return new PasswordlessResult(
            $verification->verified ? PasswordlessStatus::VERIFIED : (($verification->failureReason === 'expired_token') ? PasswordlessStatus::EXPIRED : PasswordlessStatus::INVALID),
            token: $token,
            verification: $verification,
            code: $verification->verified ? 'passwordless_token_verified' : ($verification->failureReason ?? 'passwordless_token_invalid'),
            context: $context,
            accountId: $account?->id(),
            securityEpoch: $account?->securityEpoch(),
        );
    }

    private function destination(AccountInterface $account): ?string
    {
        return Account::emailDestination($account->identifier(), $account->metadata());
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function key(#[\SensitiveParameter] string $token): string
    {
        return FoundationCacheKey::security('pl', 'foundation.auth.passwordless.redemption.v2', $token);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function redeem(#[\SensitiveParameter] string $token, TokenVerificationResult $verification): ?AccountInterface
    {
        $state = $this->ttl->pull($this->key($token));
        if (!is_array($state) || !is_string($state['account_id'] ?? null)
            || !is_int($state['security_epoch'] ?? null) || $state['security_epoch'] < 1
            || !is_string($state['identifier'] ?? null) || !is_string($state['destination'] ?? null)
            || $verification->subjectId !== $state['identifier']
        ) {
            return null;
        }

        $account = $this->accounts->findById($state['account_id']);

        return $account !== null && $account->id() === $state['account_id']
            && $account->status() === AccountStatus::ACTIVE && $account->securityEpoch() === $state['security_epoch']
            && $account->identifier() === $state['identifier'] && $this->destination($account) === $state['destination']
            && $this->locks->allowsAuthentication($this->accounts, $account->id(), $state['security_epoch'])
            ? $account : null;
    }
}
