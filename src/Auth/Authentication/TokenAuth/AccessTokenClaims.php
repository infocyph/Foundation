<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\TokenAuth;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;

final readonly class AccessTokenClaims
{
    /**
     * @param list<string> $scopes
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $subjectId,
        public ?string $actorId,
        public int $issuedAt,
        public int $expiresAt,
        public int $securityEpoch,
        public array $scopes = [],
        public array $metadata = [],
        public ?int $actorSecurityEpoch = null,
    ) {}

    public static function resolveVerifiedAccount(TokenVerificationResult $verification, AccountProviderInterface $accounts): ?AccountInterface
    {
        $epoch = $verification->claims['security_epoch'] ?? null;
        $actor = $verification->claims['act'] ?? null;
        $actorEpoch = $verification->claims['actor_security_epoch'] ?? null;
        if (!$verification->verified || $verification->subjectId === null || !is_int($epoch)
            || ($actor !== null && !is_string($actor)) || ($actorEpoch !== null && !is_int($actorEpoch))
        ) {
            return null;
        }

        return self::resolveAccount($accounts, $verification->subjectId, $epoch, $actor, $actorEpoch);
    }

    public function currentAccount(AccountProviderInterface $accounts): ?AccountInterface
    {
        return self::resolveAccount($accounts, $this->subjectId, $this->securityEpoch, $this->actorId, $this->actorSecurityEpoch);
    }

    private static function eligible(?AccountInterface $account, string $id, int $epoch): bool
    {
        return $account !== null && $id !== '' && $epoch > 0 && $account->id() === $id
            && $account->status() === AccountStatus::ACTIVE && $account->securityEpoch() === $epoch;
    }

    private static function resolveAccount(AccountProviderInterface $accounts, string $subject, int $epoch, ?string $actor, ?int $actorEpoch): ?AccountInterface
    {
        if (($actor === null) !== ($actorEpoch === null) || $epoch < 1 || $subject === '') {
            return null;
        }

        $account = $accounts->findById($subject);
        if ($account === null || !self::eligible($account, $subject, $epoch)) {
            return null;
        }

        if ($actor !== null && $actorEpoch !== null && !self::eligible(
            $actor === $subject ? $account : $accounts->findById($actor),
            $actor,
            $actorEpoch,
        )) {
            return null;
        }

        return $account;
    }
}
