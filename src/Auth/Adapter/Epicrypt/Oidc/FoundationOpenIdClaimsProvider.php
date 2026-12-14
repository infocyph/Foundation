<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt\Oidc;

use Infocyph\Epicrypt\Auth\Oidc\OpenIdClaimsProviderInterface;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;

final readonly class FoundationOpenIdClaimsProvider implements OpenIdClaimsProviderInterface
{
    private const array PROFILE_CLAIMS = [
        'name',
        'given_name',
        'family_name',
        'preferred_username',
    ];

    public function __construct(private AccountProviderInterface $accounts) {}

    #[\Override]
    public function claims(string $principalId, string $clientId, array $scopes): array
    {
        unset($clientId);

        $account = $this->accounts->findById($principalId);
        if ($account === null || $account->id() !== $principalId) {
            return [];
        }

        $metadata = $account->metadata();

        return [
            ...$this->profileClaims($metadata, $scopes),
            ...$this->emailClaims($account, $scopes),
        ];
    }

    /**
     * @param list<string> $scopes
     * @return array<string, mixed>
     */
    private function emailClaims(AccountInterface $account, array $scopes): array
    {
        if (!in_array('email', $scopes, true)) {
            return [];
        }

        $email = Account::emailDestination($account->identifier(), $account->metadata());
        if ($email === null) {
            return [];
        }

        $claims = ['email' => $email];
        if (Account::hasVerifiedEmail($account)) {
            $claims['email_verified'] = true;
        }

        return $claims;
    }

    /**
     * @param array<string, mixed> $metadata
     * @param list<string> $scopes
     * @return array<string, mixed>
     */
    private function profileClaims(array $metadata, array $scopes): array
    {
        if (!in_array('profile', $scopes, true)) {
            return [];
        }

        $claims = [];
        foreach (self::PROFILE_CLAIMS as $name) {
            $value = $metadata[$name] ?? null;
            if (is_string($value) && $value !== '') {
                $claims[$name] = $value;
            }
        }

        return $claims;
    }
}
