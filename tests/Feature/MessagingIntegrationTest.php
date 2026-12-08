<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Messaging\Job;
use Infocyph\Foundation\Runtime\ExecutionId;
use Infocyph\Foundation\Runtime\ExecutionScope;
use Infocyph\Foundation\Testing\TestKit;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\Omnibus\Consumer\Command\ConsumeRequest;
use Infocyph\Omnibus\Consumer\Command\ConsumerTask;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Handler\HandlerContext;
use Infocyph\Omnibus\Handler\HandlerMiddleware;
use Infocyph\Omnibus\Integration\Runwire\RunwireBinding;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Scheduling\ScheduledMessageDispatcher;
use Infocyph\Omnibus\Telemetry\TelemetrySink;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\RuntimeContext;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class FoundationMessage implements Job
{
    public function __construct(public string $value) {}
}

final readonly class FoundationFailingMessage
{
    public function __construct(public string $value) {}
}

final readonly class FoundationFiberMessage
{
    public function __construct(public string $value) {}
}

final readonly class FoundationEvent
{
    public function __construct(public string $value) {}
}

final class FoundationNativeJobMiddleware implements HandlerMiddleware
{
    /** @var list<array{queue:string,attempt:int,async:bool}> */
    public static array $observed = [];

    /** @param callable(object, Envelope, HandlerContext): mixed $next */
    #[\Override]
    public function process(object $message, Envelope $envelope, HandlerContext $context, callable $next): mixed
    {
        if ($message instanceof Job) {
            self::$observed[] = [
                'queue' => $context->queue,
                'attempt' => $context->attempt,
                'async' => $context->asynchronous,
            ];
        }

        return $next($message, $envelope, $context);
    }
}

final class FoundationMessagingTelemetrySink implements TelemetrySink
{
    /** @var list<string> */
    public array $metrics = [];

    public bool $fail = false;

    /**
     * @param array<string, bool|float|int|string> $attributes
     * @throws \RuntimeException
     */
    #[\Override]
    public function record(string $metric, float|int $value, array $attributes = []): void
    {
        unset($value, $attributes);
        $this->metrics[] = $metric;
        if ($this->fail) {
            throw new RuntimeException('Telemetry backend unavailable.');
        }
    }
}

final class FoundationMessageProbe
{
    private static int $next = 0;

    public readonly int $sequence;

    /** @api Constructed by native container definitions and compiled runtimes. */
    public function __construct()
    {
        self::$next++;
        $this->sequence = self::$next;
    }
}

final class FoundationMessageHandler
{
    /** @var list<array{value:string,sequence:int,envelope:bool,message:bool}> */
    public static array $handled = [];

    public function __construct(private Application $application) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     * @throws \Exception
     */
    public function __invoke(FoundationMessage $message, Envelope $envelope): void
    {
        $probe = $this->application->make(FoundationMessageProbe::class);
        self::$handled[] = [
            'value' => $message->value,
            'sequence' => $probe->sequence,
            'envelope' => $this->application->make(Envelope::class) === $envelope,
            'message' => $this->application->make('omnibus.message') === $message,
        ];
        if ($message->value === 'nested-borrowed-parent') {
            $this->application->make(MessageBus::class)
                ->dispatch(new FoundationMessage('nested-borrowed-child'));
        }
    }
}

final class FoundationSyncMessageHandler
{
    /** @var list<string> */
    public static array $handled = [];

    public function __invoke(FoundationMessage $message, Envelope $envelope): void
    {
        expect($envelope->message)->toBe($message);
        self::$handled[] = $message->value;
    }
}

final class FoundationFailingMessageHandler
{
    /** @var list<int> */
    public static array $scopes = [];

    public function __construct(private Application $application) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \RuntimeException
     */
    public function __invoke(): never
    {
        self::$scopes[] = $this->application->make(FoundationMessageProbe::class)->sequence;

        throw new RuntimeException('expected consumer failure');
    }
}

final class FoundationFiberMessageHandler
{
    /** @var list<array{value:string,before:int,after:int}> */
    public static array $handled = [];

    public function __construct(private Application $application) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function __invoke(FoundationFiberMessage $message): void
    {
        $before = $this->application->make(FoundationMessageProbe::class)->sequence;
        expect(Fiber::suspend($before))->toBeNull();
        $after = $this->application->make(FoundationMessageProbe::class)->sequence;
        self::$handled[] = ['value' => $message->value, 'before' => $before, 'after' => $after];
    }
}

final class FoundationEventListener
{
    /** @var list<string> */
    public static array $events = [];

    public function __invoke(FoundationEvent $event): void
    {
        self::$events[] = $event->value;
    }
}

final class FoundationScheduledMessageFactory
{
    public function __invoke(): FoundationMessage
    {
        return new FoundationMessage('scheduled');
    }
}
/**
 * @param array<string,mixed> $messaging
 * @throws \Exception
 * @throws \LogicException
 * @throws \Psr\Cache\InvalidArgumentException
 * @throws \Throwable
 */
function foundationMessagingApplication(array $messaging = [], bool $observed = false): Application
{
    $provider = new class($observed) extends ServiceProvider {
        public function __construct(private readonly bool $observed) {}

        /**
         * @throws \Exception
         * @throws \LogicException
         * @throws \Psr\Cache\InvalidArgumentException
         */
        #[\Override]
        public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
        {
            unset($context);

            $builder->factory(
                FoundationMessageProbe::class,
                FactoryDefinition::construct(FoundationMessageProbe::class),
                LifetimeEnum::Scoped,
            );
            $builder->factory(FoundationNativeJobMiddleware::class, FactoryDefinition::construct(FoundationNativeJobMiddleware::class), LifetimeEnum::Scoped);
            if ($this->observed) {
                $builder->factory(TelemetrySink::class, FactoryDefinition::construct(FoundationMessagingTelemetrySink::class));
            }
        }
    };

    return Foundation::cli([
        'providers' => ['cli' => [$provider]],
        'messaging' => array_replace_recursive([
            'handlers' => [
                FoundationMessage::class => FoundationMessageHandler::class,
                FoundationFailingMessage::class => FoundationFailingMessageHandler::class,
                FoundationFiberMessage::class => FoundationFiberMessageHandler::class,
            ],
            'listeners' => [FoundationEvent::class => [FoundationEventListener::class]],
            'routes' => [
                FoundationMessage::class => ['transport' => 'memory', 'queue' => 'default'],
                FoundationFailingMessage::class => ['transport' => 'memory', 'queue' => 'default'],
                FoundationFiberMessage::class => ['transport' => 'memory', 'queue' => 'default'],
            ],
            'scheduled_messages' => ['reports.daily' => FoundationScheduledMessageFactory::class],
            'retry' => [
                'maximum_attempts' => 1,
                'initial_delay_seconds' => 0.0,
                'multiplier' => 1.0,
                'maximum_delay_seconds' => 0.0,
                'jitter_ratio' => 0.0,
            ],
        ], $messaging),
    ]);
}

beforeEach(function (): void {
    FoundationNativeJobMiddleware::$observed = [];
    FoundationMessageHandler::$handled = [];
    FoundationFailingMessageHandler::$scopes = [];
    FoundationFiberMessageHandler::$handled = [];
    FoundationEventListener::$events = [];
});

it('keeps Omnibus deferred until messaging is selected', function (): void {
    $observer = new class extends ServiceProvider {
        public bool $resolved = false;

        /**
         * @throws \Infocyph\InterMix\Exceptions\ContainerException
         */
        #[\Override]
        public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
        {
            unset($context);
            $builder->onResolved(MessageBus::class, function (string $id): void {
                $this->resolved = $id === MessageBus::class;
            });
        }
    };
    $app = Foundation::cli(['providers' => ['cli' => [$observer]]]);

    expect($observer->resolved)->toBeFalse()
        ->and($app->has(MessageBus::class))->toBeTrue()
        ->and($observer->resolved)->toBeFalse();

    $app->make(MessageBus::class);
    expect($observer->resolved)->toBeTrue();
});

it('wires explicit event listeners and Foundation messaging fakes', function (): void {
    $app = foundationMessagingApplication();
    $events = $app->make(EventDispatcherInterface::class);
    expect($events->dispatch(new FoundationEvent('created')))
        ->toBeInstanceOf(FoundationEvent::class)
        ->and(FoundationEventListener::$events)->toBe(['created']);

    $recording = $app->make(TestKit::class)->fakeMessaging();
    $app->make(MessageBus::class)->dispatch(new FoundationMessage('fake'));
    $app->make(EventDispatcherInterface::class)->dispatch(new FoundationEvent('fake-event'));

    expect($recording->count(FoundationMessage::class))->toBe(1)
        ->and(FoundationEventListener::$events)->toBe(['created', 'fake-event']);
});

it('opts into native consumer telemetry without altering handler or failure outcomes', function (): void {
    $app = foundationMessagingApplication(observed: true);
    $sink = $app->make(TelemetrySink::class);
    \PHPUnit\Framework\Assert::assertInstanceOf(FoundationMessagingTelemetrySink::class, $sink);
    $bus = $app->make(MessageBus::class);
    $task = $app->make(ConsumerTask::class);

    $bus->dispatch(new FoundationMessage('observed'));
    expect($task->run(new ConsumeRequest(limit: 1))->succeeded)->toBe(1)
        ->and($sink->metrics)->toContain('queue.enqueued', 'queue.received', 'queue.acknowledged', 'queue.age_ms', 'queue.processing.succeeded', 'queue.processing.duration_ms');

    $sink->fail = true;
    $bus->dispatch(new FoundationFailingMessage('observed-failure'));
    expect($task->run(new ConsumeRequest(limit: 1))->failed)->toBe(1)
        ->and($sink->metrics)->toContain('queue.processing.failed', 'queue.failed', 'queue.rejected');

    $bus->dispatch(new FoundationMessage('observed-after-failure'));
    expect($task->run(new ConsumeRequest(limit: 1))->succeeded)->toBe(1);
});

it('creates a fresh InterMix scope after successful and failed message handling', function (): void {
    $app = foundationMessagingApplication();
    $bus = $app->make(MessageBus::class);
    $task = $app->make(ConsumerTask::class);

    $bus->dispatch(new FoundationMessage('first'));
    $first = $task->run(new ConsumeRequest(limit: 1));
    $bus->dispatch(new FoundationFailingMessage('failure'));
    $failure = $task->run(new ConsumeRequest(limit: 1));
    $bus->dispatch(new FoundationMessage('second'));
    $second = $task->run(new ConsumeRequest(limit: 1));

    expect($first->succeeded)->toBe(1)
        ->and($failure->failed)->toBe(1)
        ->and($second->succeeded)->toBe(1)
        ->and(FoundationMessageHandler::$handled)->toHaveCount(2)
        ->and(FoundationMessageHandler::$handled[0]['envelope'])->toBeTrue()
        ->and(FoundationMessageHandler::$handled[0]['message'])->toBeTrue()
        ->and(FoundationMessageHandler::$handled[0]['sequence'])->not->toBe(FoundationFailingMessageHandler::$scopes[0])
        ->and(FoundationFailingMessageHandler::$scopes[0])->not->toBe(FoundationMessageHandler::$handled[1]['sequence']);
});

it('isolates concurrent Fiber message executions in distinct Foundation scopes', function (): void {
    $app = foundationMessagingApplication();
    $bus = $app->make(MessageBus::class);
    $task = $app->make(ConsumerTask::class);

    $bus->dispatch(new FoundationFiberMessage('a'));
    $bus->dispatch(new FoundationFiberMessage('b'));

    $fiberA = new Fiber(static fn() => $task->run(new ConsumeRequest(limit: 1)));
    $fiberB = new Fiber(static fn() => $task->run(new ConsumeRequest(limit: 1)));

    $scopeA = $fiberA->start();
    $scopeB = $fiberB->start();

    expect($scopeA)->toBeInt()
        ->and($scopeB)->toBeInt()
        ->and($scopeA)->not->toBe($scopeB);

    $fiberB->resume();
    $fiberA->resume();

    $firstResult = $fiberA->getReturn();
    $secondResult = $fiberB->getReturn();
    \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Omnibus\Consumer\ConsumerResult::class, $firstResult);
    \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Omnibus\Consumer\ConsumerResult::class, $secondResult);
    expect($firstResult->succeeded)->toBe(1)
        ->and($secondResult->succeeded)->toBe(1)
        ->and(FoundationFiberMessageHandler::$handled)->toHaveCount(2);

    foreach (FoundationFiberMessageHandler::$handled as $handled) {
        expect($handled['after'])->toBe($handled['before']);
    }

    expect(array_column(FoundationFiberMessageHandler::$handled, 'before'))
        ->toContain($scopeA, $scopeB);
});

it('keeps real Omnibus bus and consumer delivery bound only to the live host request', function (): void {
    $app = foundationMessagingApplication();
    $bus = $app->make(MessageBus::class);
    $consumer = $app->make(ConsumerTask::class);
    $binding = $app->make(RunwireBinding::class);

    expect($binding->request())->toBeNull();

    $runtime = RuntimeContext::standalone();
    $host = RequestContext::create($runtime);
    CacheRunwire::bind($runtime);

    try {
        CacheRunwire::share($host, null, static function () use ($bus, $consumer, $binding, $host): void {
            expect($binding->request())->toBe($host);

            $bus->dispatch(new FoundationMessage('host-bound'));
            expect($consumer->run(new ConsumeRequest(limit: 1))->succeeded)->toBe(1);

            $host->cancel(CancellationReason::HOST_CANCELLED);
            expect(fn() => $bus->dispatch(new FoundationMessage('cancelled')))
                ->toThrow(CancelledException::class);
        }, $runtime);
    } finally {
        $host->complete();
        CacheRunwire::release($runtime);
    }

    expect($binding->request())->toBeNull();

    $bus->dispatch(new FoundationMessage('ordinary'));
    expect($consumer->run(new ConsumeRequest(limit: 1))->succeeded)->toBe(1)
        ->and(array_column(FoundationMessageHandler::$handled, 'value'))
        ->toBe(['host-bound', 'ordinary']);
});

it('dispatches nested Omnibus messages in the original borrowed host context without retaining it afterward', function (): void {
    $app = foundationMessagingApplication();
    $bus = $app->make(MessageBus::class);
    $consumer = $app->make(ConsumerTask::class);
    $binding = $app->make(RunwireBinding::class);
    $runtime = RuntimeContext::standalone();
    $request = RequestContext::create($runtime);
    CacheRunwire::bind($runtime);

    try {
        CacheRunwire::share($request, null, static function () use ($bus, $consumer, $binding, $request): void {
            expect($binding->request())->toBe($request);
            $bus->dispatch(new FoundationMessage('nested-borrowed-parent'));

            expect($consumer->run(new ConsumeRequest(limit: 1))->succeeded)->toBe(1)
                ->and($binding->request())->toBe($request)
                ->and($consumer->run(new ConsumeRequest(limit: 1))->succeeded)->toBe(1)
                ->and($binding->request())->toBe($request);

            $request->cancel(CancellationReason::HOST_CANCELLED);
            expect(fn() => $bus->dispatch(new FoundationMessage('post-cancel')))
                ->toThrow(CancelledException::class);
        }, $runtime);
    } finally {
        $request->complete();
        CacheRunwire::release($runtime);
    }

    expect($binding->request())->toBeNull()
        ->and(array_column(FoundationMessageHandler::$handled, 'value'))
        ->toBe(['nested-borrowed-parent', 'nested-borrowed-child'])
        ->and(FoundationMessageHandler::$handled[0]['sequence'])
        ->not->toBe(FoundationMessageHandler::$handled[1]['sequence']);

    $bus->dispatch(new FoundationMessage('ordinary-after-borrow'));
    expect($consumer->run(new ConsumeRequest(limit: 1))->succeeded)->toBe(1)
        ->and($binding->request())->toBeNull()
        ->and(array_column(FoundationMessageHandler::$handled, 'value'))
        ->toBe(['nested-borrowed-parent', 'nested-borrowed-child', 'ordinary-after-borrow']);
});

it('dispatches named scheduled messages through the configured route map', function (): void {
    $app = foundationMessagingApplication();
    $app->make(ScheduledMessageDispatcher::class)->dispatch('reports.daily');
    $result = $app->make(ConsumerTask::class)->run(new ConsumeRequest(limit: 1));
    expect($result->succeeded)->toBe(1)
        ->and(FoundationMessageHandler::$handled[0]['value'])->toBe('scheduled');
});

it('runs job-specific policy in native Omnibus middleware for sync and queued messages', function (): void {
    $app = foundationMessagingApplication([
        'handler_middleware' => [FoundationNativeJobMiddleware::class],
    ]);
    $bus = $app->make(MessageBus::class);
    $task = $app->make(ConsumerTask::class);
    $bus->dispatch(new FoundationMessage('queued'));
    $bus->dispatch(new FoundationFailingMessage('generic'));
    $result = $task->run(new ConsumeRequest(limit: 2));

    expect($result->succeeded)->toBe(1)
        ->and($result->failed)->toBe(1)
        ->and(FoundationNativeJobMiddleware::$observed)->toBe([
            ['queue' => 'default', 'attempt' => 1, 'async' => true],
        ]);

    FoundationSyncMessageHandler::$handled = [];
    $sync = foundationMessagingApplication([
        'handlers' => [FoundationMessage::class => FoundationSyncMessageHandler::class],
        'handler_middleware' => [FoundationNativeJobMiddleware::class],
        'routes' => [FoundationMessage::class => ['transport' => 'sync', 'queue' => 'immediate']],
    ]);
    $sync->make(ExecutionScope::class)->run(static function (ExecutionId $id) use ($sync): void {
        unset($id);
        $sync->make(MessageBus::class)->dispatch(new FoundationMessage('sync'));
    });
    expect(FoundationNativeJobMiddleware::$observed[1] ?? null)->toBe([
        'queue' => 'immediate', 'attempt' => 1, 'async' => false,
    ])->and(FoundationSyncMessageHandler::$handled)->toBe(['sync']);
});
