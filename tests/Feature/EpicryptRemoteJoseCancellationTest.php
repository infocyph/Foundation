<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Epicrypt\Integration\Runwire\RunwireExecutionContext;
use Infocyph\Epicrypt\Token\Jwt\ContextAwareRemoteJoseHostResolverInterface;
use Infocyph\Epicrypt\Token\Jwt\RemoteJoseTransportInterface;
use Infocyph\Epicrypt\Token\Jwt\RemoteJwks;
use Infocyph\Epicrypt\Token\Jwt\RemoteJwksConfiguration;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\RuntimeContext;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\SimpleCache\CacheInterface;

it('never serves stale remote JOSE keys when a selected resolver cancels the borrowed Foundation host', function (bool $throwDuringResolution): void {
    if (PHP_SAPI !== 'cli') {
        throw new \LogicException('The remote JOSE qualification requires CLI.');
    }

    $runtime = RuntimeContext::standalone();
    $hostRequest = RequestContext::create($runtime);

    $resolver = new class($hostRequest, $throwDuringResolution) implements ContextAwareRemoteJoseHostResolverInterface {
        public int $calls = 0;

        public function __construct(
            private RequestContext $hostRequest,
            private bool $throwDuringResolution,
        ) {}

        /**
         * @throws \Infocyph\Runwire\Exception\CancelledException
         */
        #[\Override]
        public function resolve(string $hostname, ?RunwireExecutionContext $context = null): array
        {
            expect($hostname)->toBe('issuer.example')
                ->and($context?->request)->toBe($this->hostRequest);
            ++$this->calls;
            $this->hostRequest->cancel(CancellationReason::HOST_CANCELLED);
            if ($this->throwDuringResolution) {
                $this->hostRequest->cancellation->throwIfCancelled();
            }

            return ['1.1.1.1'];
        }
    };

    $client = $this->createMock(RemoteJoseTransportInterface::class);
    $client->expects($this->never())->method('sendRequestToApprovedPeers');
    $factory = $this->createMock(RequestFactoryInterface::class);
    $factory->expects($this->never())->method('createRequest');

    $cache = $this->createMock(CacheInterface::class);
    $cache->expects($this->once())->method('get')->willReturn([
        'jwks' => ['keys' => []],
        'freshUntil' => 0,
        'staleUntil' => PHP_INT_MAX - 1,
    ]);
    $cache->expects($this->never())->method('set');

    $remote = new RemoteJwks(
        $client,
        $factory,
        new RemoteJwksConfiguration(
            issuer: 'https://issuer.example',
            jwksUri: 'https://issuer.example/jwks',
        ),
        cache: $cache,
        hostResolver: $resolver,
    );

    CacheRunwire::bind($runtime);
    try {
        CacheRunwire::share(
            $hostRequest,
            null,
            static function () use ($remote): void {
                $borrowed = CacheRunwire::current();
                if ($borrowed === null) {
                    throw new \RuntimeException('Expected a bound Runwire execution context.');
                }

                $context = new RunwireExecutionContext(
                    $borrowed->runtime,
                    $borrowed->request,
                    $borrowed->scope,
                );

                expect(fn() => $remote->load(context: $context))
                    ->toThrow(CancelledException::class);
            },
            $runtime,
        );

        expect($resolver->calls)->toBe(1)
            ->and($hostRequest->cancelled())->toBeTrue();
    } finally {
        $hostRequest->complete();
        CacheRunwire::release($runtime);
    }
})->with([
    'resolver throws native cancellation' => [true],
    'resolver returns after host cancellation' => [false],
]);
