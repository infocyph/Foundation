<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Feature;

use DomainException;
use Fiber;
use Infocyph\ArrayKit\Collection\LazyCollection;
use Infocyph\CacheLayer\Integration\Runwire\RunwireExecutionContext as CacheRunwireContext;
use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Epicrypt\Integration\Runwire\RunwireExecutionContext as EpicryptRunwireContext;

use Infocyph\InterMix\Integration\Runwire\RunwireIntegration as InterMixRunwire;
use Infocyph\Omnibus\Integration\Runwire\RunwireBinding as OmnibusRunwire;
use Infocyph\OTP\Support\RunwireState as OtpRunwireState;
use Infocyph\Pathwise\Integration\Runwire\RunwireExecutionContext as PathwiseRunwireContext;
use Infocyph\ReqShield\Support\RunwireExecution as ReqShieldRunwire;
use Infocyph\ReqShield\Validator;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Runtime\Host\HostProtocolVersion;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\TalkingBytes\Integration\Runwire\RunwireBinding as TalkingBytesRunwire;
use Infocyph\UID\Runtime\RunwireBinding as UidRunwire;
use Infocyph\Webrick\Runtime\Http\RunwireRuntimeAdapter;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;

it('pins the selected published native Runwire APIs across all Foundation library owners', function (): void {
    foreach ([
        LazyCollection::class => 'withRunwire',
        CacheRunwire::class => 'share',
        Connection::class => 'withRunwire',
        EpicryptRunwireContext::class => 'checkpoint',
        InterMixRunwire::class => 'withinRequest',
        OmnibusRunwire::class => 'withRunwire',
        OtpRunwireState::class => 'checkpoint',
        PathwiseRunwireContext::class => 'checkpoint',
        Validator::class => 'validateWithRunwire',
        TalkingBytesRunwire::class => 'deadline',
        UidRunwire::class => 'assertActive',
        RunwireRuntimeAdapter::class => 'context',
    ] as $owner => $method) {
        expect(class_exists($owner))->toBeTrue()
            ->and(method_exists($owner, $method))->toBeTrue();
    }

    $dbRuntime = (new ReflectionMethod(Connection::class, 'withRunwire'))->getParameters()[0]->getType();
    if (!$dbRuntime instanceof ReflectionNamedType) {
        throw new RuntimeException('Runwire binding parameter must have a named runtime type.');
    }
    expect($dbRuntime->getName())->toBe(RuntimeContext::class);
});

it('forwards one exact Runwire runtime and request into native library boundaries', function (): void {
    $runtime = RuntimeContext::standalone();
    $request = RequestContext::create($runtime);

    $array = LazyCollection::from([1, 2])->withRunwire($runtime, $request);
    $epicrypt = new EpicryptRunwireContext($runtime, $request);
    $pathwise = new PathwiseRunwireContext($runtime, $request);
    $reqshield = new ReqShieldRunwire($runtime, $request);
    $uid = new UidRunwire($runtime, $request);
    $talkingBytes = new TalkingBytesRunwire($runtime, $request);
    $omnibus = new OmnibusRunwire();
    $otp = new CacheRunwireContext($runtime, $request);

    try {
        expect($array->all())->toBe([1, 2])
            ->and($uid->runtime)->toBe($runtime)
            ->and($uid->request)->toBe($request)
            ->and($pathwise->runtime)->toBe($runtime)
            ->and($pathwise->request)->toBe($request)
            ->and($epicrypt->runtime)->toBe($runtime)
            ->and($epicrypt->request)->toBe($request);

        $epicrypt->checkpoint();
        $pathwise->checkpoint();
        $uid->assertActive();
        $reqshield->checkpoint();
        OtpRunwireState::checkpoint($otp);

        expect($talkingBytes->deadline())->toBeNull()
            ->and($omnibus->withRunwire(
                $runtime,
                static fn(): array => [$omnibus->runtime(), $omnibus->request()],
                $request,
            ))->toBe([$runtime, $request])
            ->and($omnibus->runtime())->toBeNull();
    } finally {
        $request->complete();
    }

    expect(fn() => $epicrypt->checkpoint())->toThrow(LogicException::class)
        ->and(fn() => $pathwise->checkpoint())->toThrow(LogicException::class)
        ->and(fn() => $uid->assertActive())->toThrow(LogicException::class)
        ->and(fn() => $reqshield->checkpoint())->toThrow(LogicException::class);
});

it('forwards exact Runwire identities through native intermediary and borrowed child scopes into selected libraries', function (): void {
    $builder = \Infocyph\InterMix\DI\ContainerBuilder::create('foundation.runwire.child.' . bin2hex(random_bytes(6)));
    InterMixRunwire::registerInputs($builder);
    $container = $builder->build();
    $runtime = RuntimeContext::standalone();
    $request = RequestContext::create($runtime);
    $bridge = new InterMixRunwire($container);
    $connection = new \Infocyph\DBLayer\Connection\Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]),
    );
    $omnibus = new OmnibusRunwire();
    CacheRunwire::bind($runtime);
    $bridge->bind($runtime);

    try {
        $captured = null;
        $values = $bridge->withinRequest(
            $request,
            null,
            static function (\Infocyph\InterMix\DI\RuntimeContainerInterface $owner) use (
                $bridge,
                $runtime,
                $request,
                $connection,
                $omnibus,
                &$captured,
            ): array {
                $captured = $owner->captureScopeContext();
                $parent = [\foundationService($owner, RuntimeContext::class), \foundationService($owner, RequestContext::class)];
                $parentCache = CacheRunwire::current();

                $intermediary = static function () use (
                    $bridge,
                    $captured,
                    $runtime,
                    $request,
                    $connection,
                    $omnibus,
                ): array {
                    $fiber = new Fiber(static function () use (
                        $bridge,
                        $captured,
                        $runtime,
                        $request,
                        $connection,
                        $omnibus,
                    ): array {
                        $nativeResult = $bridge->withinScopeContext(
                            $captured,
                            $request,
                            null,
                            static function (\Infocyph\InterMix\DI\RuntimeContainerInterface $child) use (
                                $runtime,
                                $request,
                                $connection,
                                $omnibus,
                            ): array {
                                $epicrypt = new EpicryptRunwireContext($runtime, $request);
                                $pathwise = new PathwiseRunwireContext($runtime, $request);
                                $reqshield = new ReqShieldRunwire($runtime, $request);
                                $uid = new UidRunwire($runtime, $request);
                                $epicrypt->checkpoint();
                                $pathwise->checkpoint();
                                $reqshield->checkpoint();
                                $uid->assertActive();
                                OtpRunwireState::checkpoint(new CacheRunwireContext($runtime, $request));

                                $database = $connection->withRunwire(
                                    $runtime,
                                    static fn(): ?array => $connection->runwireBinding(),
                                    $request,
                                );
                                $messaging = $omnibus->withRunwire(
                                    $runtime,
                                    static fn(): array => [$omnibus->runtime(), $omnibus->request()],
                                    $request,
                                );

                                return [
                                    \foundationService($child, RuntimeContext::class),
                                    \foundationService($child, RequestContext::class),
                                    CacheRunwire::current()?->runtime,
                                    CacheRunwire::current()?->request,
                                    $database,
                                    $messaging,
                                    LazyCollection::from([10, 20])->withRunwire($runtime, $request)->all(),
                                    (new TalkingBytesRunwire($runtime, $request))->deadline(),
                                ];
                            },
                        );
                        \PHPUnit\Framework\Assert::assertIsArray($nativeResult);

                        return $nativeResult;
                    });
                    $fiber->start();

                    $nativeResult = $fiber->getReturn();
                    \PHPUnit\Framework\Assert::assertIsArray($nativeResult);

                    return $nativeResult;
                };

                return [$parent, $parentCache, $intermediary(), CacheRunwire::current()];
            },
        );

        \PHPUnit\Framework\Assert::assertIsArray($values);
        [$parent, $parentCache, $child, $restoredCache] = $values;
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\CacheLayer\Integration\Runwire\RunwireExecutionContext::class, $parentCache);
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\CacheLayer\Integration\Runwire\RunwireExecutionContext::class, $restoredCache);
        \PHPUnit\Framework\Assert::assertIsArray($child);
        expect($parent)->toBe([$runtime, $request])
            ->and($parentCache->runtime)->toBe($runtime)
            ->and($parentCache->request)->toBe($request)
            ->and($child[0])->toBe($runtime)
            ->and($child[1])->toBe($request)
            ->and($child[2])->toBe($runtime)
            ->and($child[3])->toBe($request)
            ->and($child[4])->toBe([
                'runtime' => $runtime,
                'request' => $request,
                'scope' => null,
            ])
            ->and($child[5])->toBe([$runtime, $request])
            ->and($child[6])->toBe([10, 20])
            ->and($child[7])->toBeNull()
            ->and($restoredCache->request)->toBe($request)
            ->and(CacheRunwire::current())->toBeNull()
            ->and($omnibus->runtime())->toBeNull()
            ->and($connection->runwireBinding())->toBeNull();

        if ($captured === null) {
            throw new RuntimeException('Expected a captured scope context before cancellation.');
        }
        expect(fn(): mixed => $bridge->withinScopeContext(
            $captured,
            $request,
            null,
            static fn(): string => 'stale-child',
        ))->toThrow(\Infocyph\InterMix\Exceptions\ContainerException::class);
    } finally {
        $bridge->release($runtime);
        CacheRunwire::release($runtime);
        $request->complete();
    }
});

it('rejects host cancellation at the native intermediary and child boundaries', function (): void {
    $builder = \Infocyph\InterMix\DI\ContainerBuilder::create('foundation.runwire.cancel.' . bin2hex(random_bytes(6)));
    InterMixRunwire::registerInputs($builder);
    $runtime = RuntimeContext::standalone();
    $request = RequestContext::create($runtime);
    $bridge = new InterMixRunwire($builder->build());
    $bridge->bind($runtime);

    try {
        $request->cancel(\Infocyph\Runwire\Runtime\Enum\CancellationReason::HOST_CANCELLED);
        expect($request->cancelled())->toBeTrue()
            ->and(function () use ($request): void {
                $request->cancellation->throwIfCancelled();
            })
            ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
            ->and(fn(): mixed => $bridge->withinRequest(
                $request,
                null,
                static function () use ($runtime, $request): void {
                    (new ReqShieldRunwire($runtime, $request))->checkpoint();
                },
            ))->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
            ->and(function () use ($runtime, $request): void {
                (new ReqShieldRunwire($runtime, $request))->checkpoint();
            })
            ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
            ->and(function () use ($runtime, $request): void {
                (new UidRunwire($runtime, $request))->assertActive();
            })
            ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
    } finally {
        $bridge->release($runtime);
        $request->complete();
    }
});

it('detaches a throwing Foundation exception reporter from the native Runwire request boundary', function (): void {
    $builder = \Infocyph\InterMix\DI\ContainerBuilder::create(
        'foundation.runwire.throwing-reporter.' . bin2hex(random_bytes(6)),
    );
    InterMixRunwire::registerInputs($builder);
    $runtime = RuntimeContext::standalone();
    $integration = new InterMixRunwire($builder->build(), ownsCacheLayerLifecycle: true);
    $integration->bind($runtime);
    $failingRequest = RequestContext::create($runtime);
    $followingRequest = RequestContext::create($runtime);
    $logger = new \Infocyph\Foundation\Logging\HttpExceptionLogger(
        new \Infocyph\Foundation\Logging\ExceptionReporter(
            new class extends \Psr\Log\AbstractLogger {
                /**
                 * @throws \DomainException
                 */
                #[\Override]
                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    unset($level, $message, $context);

                    throw new DomainException('failure in native exception reporter');
                }
            },
        ),
    );

    try {
        expect(fn(): mixed => $integration->withinRequest(
            $failingRequest,
            null,
            static function (\Infocyph\InterMix\DI\RuntimeContainerInterface $owner) use (
                $runtime,
                $failingRequest,
                $logger,
            ): void {
                expect(\foundationService($owner, RuntimeContext::class))->toBe($runtime)
                    ->and(\foundationService($owner, RequestContext::class))->toBe($failingRequest);

                $logger->error('failure', [
                    'status' => 500,
                    'exception' => new RuntimeException('original handler error'),
                ]);
            },
        ))->toThrow(DomainException::class, 'failure in native exception reporter');

        expect(CacheRunwire::current())->toBeNull();

        $result = $integration->withinRequest(
            $followingRequest,
            null,
            static fn(\Infocyph\InterMix\DI\RuntimeContainerInterface $owner): array => [
                \foundationService($owner, RuntimeContext::class),
                \foundationService($owner, RequestContext::class),
                CacheRunwire::current()?->request,
            ],
        );
        expect($result)->toBe([$runtime, $followingRequest, $followingRequest])
            ->and(CacheRunwire::current())->toBeNull();
    } finally {
        $integration->release($runtime);
        $failingRequest->complete();
        $followingRequest->complete();
    }

    expect(CacheRunwire::runtime())->toBeNull();
});

it('pins the published Runwire 3 host methods and named request/runtime contracts', function (): void {
    foreach ([
        Runtime::class => [
            'create' => ['options'],
            'listen' => ['server'],
            'run' => [],
            'serveApplication' => ['factory'],
        ],
        RuntimeContext::class => [
            'standalone' => [],
            'fromCapabilities' => [
                'capabilities', 'mode', 'workerSlot', 'generation', 'pid', 'concurrent', 'metrics',
            ],
        ],
        RequestContext::class => [
            'create' => [
                'runtime', 'policy', 'requestId', 'startNanoseconds', 'maxAttributes',
            ],
        ],
    ] as $owner => $methods) {
        foreach ($methods as $method => $names) {
            $reflection = new ReflectionMethod($owner, $method);
            $actual = array_map(
                static fn(ReflectionParameter $parameter): string => $parameter->getName(),
                $reflection->getParameters(),
            );
            expect($actual)->toBe($names);
        }
    }

    $options = new RuntimeOptions();
    $explicit = new RuntimeOptions(driver: RuntimeDriver::SWOOLE);
    expect($options->driver)->toBe(RuntimeDriver::AUTO)
        ->and($explicit->driver)->toBe(RuntimeDriver::SWOOLE)
        ->and(Runtime::create($explicit)->selection())->toBeNull()
        ->and(RuntimeDriver::from('native'))->toBe(RuntimeDriver::NATIVE);

    $runtime = RuntimeContext::standalone();
    $request = RequestContext::create($runtime, requestId: 'foundation-runwire3-api');

    try {
        expect($request->runtime())->toBe($runtime)
            ->and($request->cancel(CancellationReason::HOST_CANCELLED))->toBeTrue()
            ->and($request->cancelled())->toBeTrue();
    } finally {
        $request->complete();
    }
    expect($request->completed())->toBeTrue();
});

it('retains only supported Runwire 4 protocols and runtime drivers', function (): void {
    expect(ProtocolVersion::cases())->toBe([ProtocolVersion::HTTP_1_1, ProtocolVersion::HTTP_2])
        ->and(HostProtocolVersion::from('HTTP/1.1'))->toBe(ProtocolVersion::HTTP_1_1)
        ->and(HostProtocolVersion::from('HTTP/2'))->toBe(ProtocolVersion::HTTP_2)
        ->and(fn() => HostProtocolVersion::from('HTTP/3'))->toThrow(\InvalidArgumentException::class)
        ->and(array_column(RuntimeDriver::cases(), 'value'))->not->toContain('workerman');
});
