<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalType;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Http\Middleware\ResolvePrincipalMiddleware;
use Infocyph\Foundation\Http\Resolver\PrincipalResolverInterface;
use Infocyph\Foundation\Http\Resolver\RequestPrincipalResolver;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use LogicException;
use RuntimeException;

it('clears OAuth account principal metadata at the persistent execution reset boundary', function (): void {
    $app = Foundation::worker(['app' => ['env' => 'testing']]);
    $app->execution()->run(static function () use ($app): void {
        $principals = $app->make(CurrentPrincipalContext::class);
        $principals->set(new Principal(
            id: 'account-1',
            type: PrincipalType::ACCOUNT,
            accountId: 'account-1',
            metadata: [
                'auth_via' => 'oauth_bearer',
                'oauth_token_id' => 'token-1',
                'oauth_client_id' => 'oc_client',
                'oauth_authorization_id' => 'authorization-1',
                'oauth_scopes' => ['profile.read'],
                'oauth_audiences' => ['https://api.example.test'],
                'oauth_expires_at' => time() + 300,
            ],
        ));

        expect($principals->get()?->metadata())->toHaveKey('oauth_token_id', 'token-1');
    });

    $app->execution()->run(static function () use ($app): void {
        $principals = $app->make(CurrentPrincipalContext::class);
        expect($principals->get())->toBeNull();

        $principals->set(new Principal(
            'next-account',
            accountId: 'next-account',
            metadata: ['auth_via' => 'session'],
        ));
        expect($principals->get()?->metadata())
            ->toBe(['auth_via' => 'session'])
            ->not->toHaveKey('oauth_token_id')
            ->not->toHaveKey('oauth_client_id')
            ->not->toHaveKey('oauth_scopes');
    });
});

it('clears OAuth service principal metadata at the same reset boundary', function (): void {
    $app = Foundation::worker(['app' => ['env' => 'testing']]);
    $app->execution()->run(static function () use ($app): void {
        $principals = $app->make(CurrentPrincipalContext::class);
        $principals->set(new Principal(
            id: 'oc_service',
            type: PrincipalType::SERVICE,
            accountId: null,
            metadata: [
                'auth_via' => 'oauth_bearer',
                'oauth_token_id' => 'service-token',
                'oauth_client_id' => 'oc_service',
                'oauth_scopes' => ['service.read'],
                'oauth_audiences' => ['https://api.example.test'],
            ],
        ));

        expect($principals->get()?->type())->toBe(PrincipalType::SERVICE);
    });
    $app->execution()->run(static function () use ($app): void {
        expect($app->make(CurrentPrincipalContext::class)->get())->toBeNull();
    });
});


it('restores the prior principal when request attribute projection fails', function (): void {
    $context = new CurrentPrincipalContext(RuntimeStateContainer::principal());
    $previous = new Principal('previous');
    $context->set($previous);
    $broken = new class implements PrincipalInterface {
        /** @throws RuntimeException */
        #[\Override]
        public function accountId(): ?string
        {
            throw new RuntimeException('Principal attribute projection failed.');
        }

        #[\Override]
        public function id(): string
        {
            return 'broken';
        }

        #[\Override]
        public function metadata(): array
        {
            return [];
        }

        #[\Override]
        public function type(): PrincipalType
        {
            return PrincipalType::ACCOUNT;
        }
    };
    $resolver = new class($broken) implements PrincipalResolverInterface {
        public function __construct(private readonly PrincipalInterface $principal) {}

        #[\Override]
        public function name(): string
        {
            return 'fixture';
        }

        #[\Override]
        public function resolve(Request $request): PrincipalInterface
        {
            unset($request);

            return $this->principal;
        }
    };
    $middleware = new ResolvePrincipalMiddleware($context, new RequestPrincipalResolver(new ConfigRepository(), ['fixture' => $resolver]));
    $next = static fn(): never => throw new LogicException('Unexpected handler execution.');

    expect(fn() => $middleware(Request::fake(), $next))->toThrow(RuntimeException::class, 'Principal attribute projection failed.')
        ->and($context->get())->toBe($previous);

    $context->clear();
    expect(fn() => $middleware(Request::fake(), $next))->toThrow(RuntimeException::class, 'Principal attribute projection failed.')
        ->and($context->get())->toBeNull();
});

it('clears stale request identity projection when no credential resolves', function (): void {
    $context = new CurrentPrincipalContext(RuntimeStateContainer::principal());
    $previous = new Principal('previous', accountId: 'previous');
    $context->set($previous);
    $middleware = new ResolvePrincipalMiddleware($context, new RequestPrincipalResolver(new ConfigRepository(), []));
    $request = Request::fake()->withAttributes([
        'auth.account_id' => 'previous',
        'auth.principal' => $previous,
        'auth.principal_id' => 'previous',
        'auth.principal_type' => 'account',
    ]);

    $response = $middleware($request, static function (Request $request) use ($context): Response {
        expect($context->get())->toBeNull()
            ->and($request->getAttribute('auth.account_id'))->toBeNull()
            ->and($request->getAttribute('auth.principal'))->toBeNull()
            ->and($request->getAttribute('auth.principal_id'))->toBeNull()
            ->and($request->getAttribute('auth.principal_type'))->toBeNull();

        return Response::plaintext('ok', 200);
    });

    expect($response->getStatusCode())->toBe(200)
        ->and($context->get())->toBe($previous);
});
