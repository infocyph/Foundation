<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Auth\Authorization\Decision\AuthorizationDecision;
use Infocyph\Foundation\Auth\Authorization\Gate\AuthorizerInterface;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthClientAuthentication;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientAuthenticationMethod;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientType;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthGrantType;
use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalType;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Http\Middleware\AuthMiddleware;
use Infocyph\Foundation\Http\Middleware\OAuthAudienceMiddleware;
use Infocyph\Foundation\Http\Middleware\OAuthScopeMiddleware;
use Infocyph\Foundation\Http\Middleware\PermissionMiddleware;
use Infocyph\Foundation\Http\Resolver\OAuthBearerTokenPrincipalResolver;
use Infocyph\Foundation\Http\Response\AuthExceptionMapper;
use Infocyph\Foundation\Http\Response\AuthResponseFactory;
use Infocyph\Foundation\Tests\Fixtures\OAuth21FlowFixture;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

it('resolves account and service OAuth bearer tokens into the existing principal and authorization pipeline', function (): void {
    $fixture = new OAuth21FlowFixture();
    $audience = 'https://resource.example.test';

    try {
        $accountToken = oauth21AccountBearerToken($fixture, $audience);
        $serviceToken = oauth21ServiceBearerToken($fixture, $audience);
        $validator = $fixture->accessValidator;
        $resolver = new OAuthBearerTokenPrincipalResolver(new ConfigRepository([
            'auth' => [
                'http' => [
                    'bearer_header' => 'Authorization',
                    'bearer_prefix' => 'Bearer ',
                ],
                'oauth' => ['resource_audiences' => [$audience]],
            ],
        ]), new RuntimeStateContainer([
            \Infocyph\Foundation\Auth\OAuth\Token\OAuthAccessTokenValidator::class => $validator,
        ]));

        $account = $resolver->resolve(Request::fake(headers: ['Authorization' => 'Bearer ' . $accountToken]));
        $service = $resolver->resolve(Request::fake(headers: ['Authorization' => 'Bearer ' . $serviceToken]));

        \PHPUnit\Framework\Assert::assertInstanceOf(PrincipalInterface::class, $account);
        \PHPUnit\Framework\Assert::assertInstanceOf(PrincipalInterface::class, $service);

        expect($account)->not->toBeNull()
            ->and($account->type())->toBe(PrincipalType::ACCOUNT)
            ->and($account->accountId())->toBe('account-1')
            ->and($account->metadata()['auth_via'] ?? null)->toBe('oauth_bearer')
            ->and($account->metadata()['oauth_scopes'] ?? null)->toBe(['profile.read'])
            ->and($service)->not->toBeNull()
            ->and($service->type())->toBe(PrincipalType::SERVICE)
            ->and($service->accountId())->toBeNull()
            ->and($service->metadata()['auth_via'] ?? null)->toBe('oauth_bearer')
            ->and($service->metadata()['oauth_scopes'] ?? null)->toBe(['service.read']);

        $authorizer = new class implements AuthorizerInterface {
            /** @var list<array{principal:PrincipalInterface,ability:string}> */
            public array $seen = [];

            #[\Override]
            public function authorize(PrincipalInterface $principal, string $ability, mixed $resource = null, array $context = []): void
            {
                unset($resource, $context);
                $this->seen[] = ['principal' => $principal, 'ability' => $ability];
            }

            #[\Override]
            public function can(PrincipalInterface $principal, string $ability, mixed $resource = null, array $context = []): AuthorizationDecision
            {
                unset($resource, $context);
                $this->seen[] = ['principal' => $principal, 'ability' => $ability];

                return AuthorizationDecision::allow();
            }
        };
        $responses = new AuthResponseFactory();
        $exceptions = new AuthExceptionMapper($responses);
        $context = new CurrentPrincipalContext(RuntimeStateContainer::principal());
        $auth = new AuthMiddleware($context, $responses);
        $permission = new PermissionMiddleware($context, $authorizer, $exceptions, $responses, ['resource.read']);
        $next = static function (Request $request): Response {
            unset($request);

            return Response::json(['ok' => true]);
        };

        foreach ([$account, $service] as $principal) {
            expect($principal)->not->toBeNull();
            $context->set($principal);
            expect($auth(Request::fake(), $next)->getStatusCode())->toBe(200)
                ->and($permission(Request::fake(), $next)->getStatusCode())->toBe(200);
        }

        expect($authorizer->seen)->toHaveCount(2)
            ->and($authorizer->seen[0]['principal'])->toBe($account)
            ->and($authorizer->seen[0]['ability'])->toBe('resource.read')
            ->and($authorizer->seen[1]['principal'])->toBe($service)
            ->and($authorizer->seen[1]['ability'])->toBe('resource.read');

        expect(fn() => $permission(Request::fake(), static fn(): never => throw new \RuntimeException('downstream failure')))
            ->toThrow(\RuntimeException::class, 'downstream failure');
        foreach ([Request::fake(), Request::fake(headers: ['Accept' => 'application/json'])] as $request) {
            $response = $exceptions->toResponse($request, new \RuntimeException('internal-secret-marker'));
            expect($response->getStatusCode())->toBe(500)
                ->and((string) $response->getBody())->toContain('An unexpected error occurred.')
                ->not->toContain('internal-secret-marker');
        }
    } finally {
        $fixture->close();
    }
});

/**
 * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
 * @throws \JsonException
 * @throws \Infocyph\Epicrypt\Exception\Token\InvalidTokenException
 * @throws \Infocyph\Epicrypt\Exception\Token\KeyResolutionException
 * @throws \Throwable
 */
function oauth21AccountBearerToken(OAuth21FlowFixture $fixture, string $audience): string
{
    $redirect = 'https://account-resource.example.test/callback';
    $verifier = str_repeat('a', 64);
    $registration = $fixture->clients->register(
        OAuthClientType::Public,
        [OAuthGrantType::AuthorizationCode],
        [$redirect],
        ['profile.read'],
        [$audience],
    );
    $request = $fixture->requests->validate([
        'client_id' => $registration->client->clientId,
        'redirect_uri' => $redirect,
        'response_type' => 'code',
        'code_challenge' => OAuth21FlowFixture::pkceChallenge($verifier),
        'code_challenge_method' => 'S256',
        'scope' => 'profile.read',
        'audience' => $audience,
    ]);
    $principal = new Principal('account-1', accountId: 'account-1', metadata: ['security_epoch' => 1]);
    $fixture->consents->grant($principal, $request);
    $code = $fixture->codes->issue($request, $principal);

    return $fixture->tokens->exchange([
        'grant_type' => OAuthGrantType::AuthorizationCode->value,
        'code' => $code->code,
        'redirect_uri' => $redirect,
        'code_verifier' => $verifier,
    ], new OAuthClientAuthentication(
        OAuthClientAuthenticationMethod::None,
        $registration->client->clientId,
    ))->accessToken;
}

/**
 * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
 * @throws \InvalidArgumentException
 * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
 * @throws \JsonException
 * @throws \Infocyph\Epicrypt\Exception\Token\InvalidTokenException
 * @throws \Infocyph\Epicrypt\Exception\Token\KeyResolutionException
 */
function oauth21ServiceBearerToken(OAuth21FlowFixture $fixture, string $audience): string
{
    $registration = $fixture->clients->register(
        OAuthClientType::Confidential,
        [OAuthGrantType::ClientCredentials],
        [],
        ['service.read'],
        [$audience],
    );

    return $fixture->tokens->exchange([
        'grant_type' => OAuthGrantType::ClientCredentials->value,
        'scope' => 'service.read',
    ], new OAuthClientAuthentication(
        OAuthClientAuthenticationMethod::ClientSecretBasic,
        $registration->client->clientId,
        $registration->secret,
    ))->accessToken;
}


it('checks OAuth resource requirements without coercion or unsafe challenge scope syntax', function (): void {
    $context = new CurrentPrincipalContext(RuntimeStateContainer::principal());
    $scope = new OAuthScopeMiddleware($context, ['profile.read']);
    $audience = new OAuthAudienceMiddleware($context, ['resource']);
    $request = Request::fake();
    $next = static fn(): Response => Response::json(['ok' => true]);

    $context->set(new Principal('subject', metadata: [
        'auth_via' => 'oauth_bearer',
        'oauth_scopes' => [true, 1, '', 'profile.read'],
        'oauth_audiences' => [false, 'resource'],
    ]));
    expect($scope($request, $next)->getStatusCode())->toBe(200)
        ->and($audience($request, $next)->getStatusCode())->toBe(200);

    $context->set(new Principal('subject', metadata: [
        'auth_via' => 'oauth_bearer',
        'oauth_scopes' => 'profile.read',
        'oauth_audiences' => [true, 1],
    ]));
    expect($scope($request, $next)->getStatusCode())->toBe(403)
        ->and($audience($request, $next)->getStatusCode())->toBe(401);

    foreach ([[''], [true], [1], ['resource' => 'resource']] as $invalidAudiences) {
        expect(fn() => new OAuthAudienceMiddleware($context, $invalidAudiences))->toThrow(\InvalidArgumentException::class);
    }

    foreach (['', 'two scopes', 'quote"', "line\nbreak", 'back\\slash'] as $invalid) {
        expect(fn() => new OAuthScopeMiddleware($context, [$invalid]))->toThrow(\InvalidArgumentException::class);
    }
});
