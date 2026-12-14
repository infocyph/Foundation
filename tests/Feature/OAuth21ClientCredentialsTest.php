<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Auth\OAuth\Token\OAuthClientAuthentication;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientAuthenticationMethod;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientType;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthGrantType;
use Infocyph\Foundation\Tests\Fixtures\OAuth21FlowFixture;

it('completes the confidential client credentials flow as a service authorization', function (): void {
    $fixture = new OAuth21FlowFixture();
    $audience = 'https://service-api.example.test';

    try {
        $registration = $fixture->clients->register(
            OAuthClientType::Confidential,
            [OAuthGrantType::ClientCredentials],
            [],
            ['service.read'],
            [$audience],
        );
        expect($registration->secret)->not->toBeNull();

        $response = $fixture->tokens->exchange([
            'grant_type' => OAuthGrantType::ClientCredentials->value,
            'scope' => 'service.read',
        ], new OAuthClientAuthentication(
            OAuthClientAuthenticationMethod::ClientSecretBasic,
            $registration->client->clientId,
            $registration->secret,
        ));
        $claims = $fixture->accessTokens->verify($response->accessToken, $audience);
        expect($response->tokenType)->toBe('Bearer')
            ->and($response->scopes)->toBe(['service.read'])
            ->and($response->refreshToken)->toBeNull()
            ->and($claims->subject)->toBe($registration->client->clientId)
            ->and($claims->clientId)->toBe($registration->client->clientId)
            ->and($claims->scopes)->toBe(['service.read'])
            ->and($claims->authorizationId)->toBeNull();
    } finally {
        $fixture->close();
    }
});

it('preserves numeric-looking OAuth scope and audience identifiers as strings', function (): void {
    $fixture = new OAuth21FlowFixture();

    try {
        $registration = $fixture->clients->register(
            OAuthClientType::Confidential,
            [OAuthGrantType::ClientCredentials],
            [],
            ['1', '01'],
            ['2', '02'],
        );
        $client = $registration->client;
        expect($client->audiences)->toBe(['2', '02'])
            ->and($fixture->clients->enabled($client->clientId)?->audiences)->toBe(['2', '02'])
            ->and($fixture->clients->scopes($client->clientId))->toBe(['01', '1']);

        $selection = $fixture->scopes->resolve($client, ['1', '01'], ['2', '02']);
        expect($selection->scopes)->toBe(['1', '01'])
            ->and($selection->audiences)->toBe(['2', '02'])
            ->and($fixture->scopes->narrow(['1', '01'], ['01']))->toBe(['01'])
            ->and(fn() => $fixture->scopes->narrow(['1', '01'], ['1', '1']))->toThrow(\InvalidArgumentException::class)
            ->and(fn() => $fixture->scopes->resolve($client, ['1'], ['3']))->toThrow(\InvalidArgumentException::class);
    } finally {
        $fixture->close();
    }
});
