<?php

declare(strict_types=1);

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Communication\GrpcInboundWorker;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Worker\WorkerRuntime;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Grpc\GrpcStatus;
use Infocyph\TalkingBytes\Grpc\Receiver\GrpcInboundExchange;
use Infocyph\TalkingBytes\Grpc\Receiver\GrpcInboundHandlerInterface;
use Infocyph\TalkingBytes\Grpc\Receiver\GrpcInboundRequest;
use Infocyph\TalkingBytes\Grpc\Receiver\GrpcInboundResponse;
use Infocyph\TalkingBytes\Grpc\Receiver\GrpcInboundSource;
use Infocyph\TalkingBytes\Grpc\Testing\FakeGrpcInboundExchange;
use Infocyph\TalkingBytes\Grpc\Testing\FakeGrpcInboundSource;

final class FoundationTalkingBytesGrpcHandler implements GrpcInboundHandlerInterface
{
    public static int $handled = 0;

    public static int $next = 0;

    private int $sequence;

    public function __construct()
    {
        self::$next++;
        $this->sequence = self::$next;
    }

    /**
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function handle(GrpcInboundRequest $request): GrpcInboundResponse
    {
        ++self::$handled;

        return GrpcInboundResponse::ok([
            'sequence' => $this->sequence,
            'message' => $request->message,
        ]);
    }
}

final class FoundationTalkingBytesGrpcSource implements GrpcInboundSource
{
    public bool $requestStopOnAccept = false;

    public bool $sawCancellation = false;

    public bool $stopRequested = false;

    private FakeGrpcInboundSource $inner;

    public function __construct()
    {
        $this->inner = new FakeGrpcInboundSource();
    }

    #[\Override]
    public function accept(?CancellationSignal $cancellation = null): ?GrpcInboundExchange
    {
        $this->sawCancellation = $this->sawCancellation || $cancellation !== null;
        $exchange = $this->inner->accept($cancellation);
        if ($this->requestStopOnAccept && $exchange instanceof GrpcInboundExchange) {
            $this->stopRequested = true;
        }

        return $exchange;
    }

    public function enqueue(GrpcInboundRequest $request): FakeGrpcInboundExchange
    {
        return $this->inner->enqueue($request);
    }

    public function pendingCount(): int
    {
        return $this->inner->pendingCount();
    }
}

final class FoundationTalkingBytesGrpcProvider extends ServiceProvider
{
    public function __construct(private readonly FoundationTalkingBytesGrpcSource $source) {}

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        unset($context);
        $builder->value(GrpcInboundSource::class, $this->source);
        $builder->factory(
            FoundationTalkingBytesGrpcHandler::class,
            FactoryDefinition::construct(FoundationTalkingBytesGrpcHandler::class),
            LifetimeEnum::Scoped,
        );
    }
}

it('runs accepted gRPC exchanges inside fresh Foundation worker execution scopes', function (): void {
    FoundationTalkingBytesGrpcHandler::$handled = 0;
    FoundationTalkingBytesGrpcHandler::$next = 0;
    $source = new FoundationTalkingBytesGrpcSource();
    $first = $source->enqueue(new GrpcInboundRequest('/foundation.v1.Test/Call', ['id' => 1]));
    $second = $source->enqueue(new GrpcInboundRequest('/foundation.v1.Test/Call', ['id' => 2]));
    $heartbeat = 0;

    $app = foundationTalkingBytesGrpcApplication($source);
    $runtime = new WorkerRuntime(
        $app,
        static function () use (&$heartbeat): void {
            ++$heartbeat;
        },
        static fn(): bool => $first->completed() && $second->completed(),
    );

    $result = $app->make(GrpcInboundWorker::class)->run($runtime);

    $firstMessage = $first->response()?->message;
    $secondMessage = $second->response()?->message;
    if (!is_array($firstMessage) || !is_array($secondMessage)) {
        throw new \UnexpectedValueException('gRPC workers must publish structured response messages.');
    }
    expect($result)->toBe(0)
        ->and($source->sawCancellation)->toBeTrue()
        ->and($heartbeat)->toBeGreaterThanOrEqual(2)
        ->and($first->completed())->toBeTrue()
        ->and($second->completed())->toBeTrue()
        ->and($firstMessage['sequence'] ?? null)->toBe(1)
        ->and($secondMessage['sequence'] ?? null)->toBe(2)
        ->and(FoundationTalkingBytesGrpcHandler::$handled)->toBe(2)
        ->and($firstMessage['message'] ?? null)->toBe(['id' => 1])
        ->and($secondMessage['message'] ?? null)->toBe(['id' => 2]);
});

it('forwards Foundation stop policy through TalkingBytes inbound cancellation', function (): void {
    FoundationTalkingBytesGrpcHandler::$handled = 0;
    FoundationTalkingBytesGrpcHandler::$next = 0;
    $source = new FoundationTalkingBytesGrpcSource();
    $exchange = $source->enqueue(new GrpcInboundRequest('/foundation.v1.Test/Call', ['id' => 3]));
    $source->requestStopOnAccept = true;

    $app = foundationTalkingBytesGrpcApplication($source);
    $runtime = new WorkerRuntime(
        $app,
        stopRequested: static fn(): bool => $source->stopRequested,
    );

    $result = $app->make(GrpcInboundWorker::class)->run($runtime);

    expect($result)->toBe(0)
        ->and($source->sawCancellation)->toBeTrue()
        ->and($exchange->completed())->toBeTrue()
        ->and($exchange->response()?->status)->toBe(GrpcStatus::Cancelled)
        ->and(FoundationTalkingBytesGrpcHandler::$handled)->toBe(0);
});

/**
 * @throws \Exception
 * @throws \Infocyph\Foundation\Exception\ConfigurationException
 * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \Psr\Cache\InvalidArgumentException
 * @throws \Throwable
 */
function foundationTalkingBytesGrpcApplication(
    FoundationTalkingBytesGrpcSource $source,
): \Infocyph\Foundation\Application\Application {
    return Foundation::worker([
        'app' => [
            'base_path' => sys_get_temp_dir(),
            'capabilities' => ['communication'],
        ],
        '_config_cache' => false,
        'providers' => [
            'worker' => [
                new FoundationTalkingBytesGrpcProvider($source),
            ],
        ],
        'communication' => [
            'grpc' => [
                'inbound' => [
                    'source_service' => GrpcInboundSource::class,
                    'idle_sleep_milliseconds' => 0,
                    'heartbeat_interval_milliseconds' => 5_000,
                    'handlers' => [
                        '/foundation.v1.Test/Call' => FoundationTalkingBytesGrpcHandler::class,
                    ],
                ],
            ],
        ],
    ])->boot();
}
