<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Token;

use Infocyph\Epicrypt\Auth\OAuth\OAuthResourceAccessTokenValidator;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\OAuth\Authorization\OAuthAuthorization;
use Infocyph\Foundation\Auth\OAuth\Client\OAuthClient;
use Infocyph\Foundation\Auth\OAuth\Client\OAuthClientManager;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthAuthorizationStoreInterface;
use Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException;

final readonly class OAuthAccessTokenValidator
{
    public function __construct(
        private OAuthResourceAccessTokenValidator $validator,
        private OAuthClientManager $clients,
        private OAuthAuthorizationStoreInterface $authorizations,
        private AccountProviderInterface $accounts,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\KeyResolutionException
     * @throws \JsonException
     * @throws \Infocyph\Epicrypt\Exception\Token\UnsupportedAlgorithmException
     */
    public function verify(#[\SensitiveParameter] string $token, string $expectedAudience): OAuthVerifiedAccessToken
    {
        return $this->verifyResource($token, $expectedAudience, 'GET', $expectedAudience);
    }

    /**
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\KeyResolutionException
     * @throws \JsonException
     * @throws \Infocyph\Epicrypt\Exception\Token\UnsupportedAlgorithmException
     */
    public function verifyResource(
        #[\SensitiveParameter]
        string $token,
        string $expectedAudience,
        string $method,
        string $uri,
        #[\SensitiveParameter]
        ?string $dpopProof = null,
    ): OAuthVerifiedAccessToken {
        $result = $this->validator->validate(
            accessToken: $token,
            audience: $expectedAudience,
            method: $method,
            uri: $uri,
            dpopProof: $dpopProof,
        );
        if (!$result->valid()) {
            throw new OAuthTokenException('OAuth access token is inactive.');
        }

        $claims = $result->accessToken->claims;
        $clientId = self::requiredString($claims, 'client_id');
        $client = $this->clients->enabled($clientId);
        if (!$client instanceof OAuthClient) {
            throw new OAuthTokenException('OAuth access token is inactive.');
        }

        $mapped = new OAuthAccessTokenClaims(
            issuer: self::requiredString($claims, 'iss'),
            subject: self::requiredString($claims, 'sub'),
            audiences: self::audiences($claims['aud'] ?? null),
            expiresAt: self::requiredInt($claims, 'exp'),
            issuedAt: self::requiredInt($claims, 'iat'),
            tokenId: self::requiredString($claims, 'jti'),
            clientId: $clientId,
            scopes: self::scopes($claims['scope'] ?? null),
            authorizationId: self::optionalString($claims['authorization_id'] ?? null),
        );

        $authorization = $this->authorization($mapped);
        $account = null;
        if ($authorization->accountId !== null) {
            $account = $this->accounts->findById($authorization->accountId);
            if ($account === null || $account->id() !== $authorization->accountId || $account->status() !== AccountStatus::ACTIVE
                || $authorization->securityEpoch !== $account->securityEpoch()
            ) {
                throw new OAuthTokenException('OAuth access token is inactive.');
            }
        }

        return new OAuthVerifiedAccessToken($mapped, $client, $authorization, $account);
    }

    /**
     * @return list<string>
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException
     */
    private static function audiences(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            return [$value];
        }
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new OAuthTokenException('OAuth access token audience claim is invalid.');
        }
        foreach ($value as $audience) {
            if (!is_string($audience) || $audience === '') {
                throw new OAuthTokenException('OAuth access token audience claim is invalid.');
            }
        }

        return $value;
    }

    private static function optionalString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string,mixed> $claims */
    private static function requiredInt(array $claims, string $name): int
    {
        $value = $claims[$name] ?? null;

        return is_int($value)
            ? $value
            : throw new OAuthTokenException('OAuth access token state is invalid.');
    }

    /** @param array<string,mixed> $claims */
    private static function requiredString(array $claims, string $name): string
    {
        $value = $claims[$name] ?? null;

        return is_string($value) && $value !== ''
            ? $value
            : throw new OAuthTokenException('OAuth access token state is invalid.');
    }

    /**
     * @return list<string>
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException
     */
    private static function scopes(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value)) {
            return explode(' ', $value);
        }
        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $scope) {
                if (!is_string($scope) || $scope === '') {
                    throw new OAuthTokenException('OAuth access token scope claim is invalid.');
                }
            }

            return $value;
        }

        throw new OAuthTokenException('OAuth access token scope claim is invalid.');
    }

    /**
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException
     */
    private function authorization(OAuthAccessTokenClaims $claims): OAuthAuthorization
    {
        if ($claims->authorizationId === null) {
            return new OAuthAuthorization(
                id: 'client:' . $claims->tokenId,
                clientId: $claims->clientId,
                accountId: null,
                scopes: $claims->scopes,
                audiences: $claims->audiences,
                createdAt: $claims->issuedAt,
                expiresAt: $claims->expiresAt,
            );
        }

        $bound = $this->authorizations->findBound($claims->authorizationId);
        if ($bound === null) {
            throw new OAuthTokenException('OAuth authorization is inactive.');
        }
        $record = $bound['record'];
        if ($record->revokedAt !== null || $record->subject !== $claims->subject || $record->clientId !== $claims->clientId) {
            throw new OAuthTokenException('OAuth authorization is inactive.');
        }

        return new OAuthAuthorization(
            id: $record->authorizationId,
            clientId: $record->clientId,
            accountId: $record->subject,
            scopes: $record->scopes,
            audiences: $record->audiences,
            createdAt: $record->authorizedAt,
            expiresAt: $record->expiresAt,
            revokedAt: $record->revokedAt,
            securityEpoch: $bound['securityEpoch'],
        );
    }
}
