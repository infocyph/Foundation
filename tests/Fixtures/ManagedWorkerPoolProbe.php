<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Messaging\MessagingDatabaseSchema;
use Infocyph\Foundation\Operations\RuntimeControl;
use Infocyph\Foundation\Tests\Fixtures\ProbeInput;
use Infocyph\Foundation\Worker\WorkerManager;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Serialization\MessageCodec;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

require_once __DIR__ . '/ProbeInput.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

final readonly class ManagedPoolProbeMessage
{
    public function __construct(public string $value) {}
}

final readonly class ManagedPoolProbeCodec implements MessageCodec
{
    #[\Override]
    public function alias(): string
    {
        return 'foundation.managed-pool-probe.v1';
    }

    /** @throws UnexpectedValueException */
    #[\Override]
    public function decode(array $payload): object
    {
        $value = $payload['value'] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException('Invalid managed pool message.');
        }

        return new ManagedPoolProbeMessage($value);
    }

    /** @throws InvalidArgumentException */
    #[\Override]
    public function encode(object $message): array
    {
        if (!$message instanceof ManagedPoolProbeMessage) {
            throw new InvalidArgumentException('Invalid managed pool message type.');
        }

        return ['value' => $message->value];
    }

    #[\Override]
    public function type(): string
    {
        return ManagedPoolProbeMessage::class;
    }
}

final readonly class ManagedPoolProbeHandler
{
    public function __construct(private Application $application) {}

    /** @throws \Throwable */
    public function __invoke(ManagedPoolProbeMessage $message): void
    {
        $pid = getmypid();
        if (!is_int($pid)) {
            throw new RuntimeException('Unable to identify managed child.');
        }
        $line = json_encode(['pid' => $pid, 'value' => $message->value], JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($this->application->basePath('deliveries.jsonl'), $line, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Unable to record managed delivery.');
        }

        if ($message->value === 'second') {
            new RuntimeControl($this->application)->signal('worker', 'probe');
        }
    }
}

$arguments = ProbeInput::fromServer($_SERVER);
$root = ProbeInput::project(ProbeInput::argument($arguments, 1));
$phase = ProbeInput::argument($arguments, 2);
$config = [
    'base_path' => $root,
    '_config_cache' => false,
    'app' => ['env' => 'testing'],
    'database' => [
        'default' => 'main',
        'connections' => ['main' => ['driver' => 'sqlite', 'database' => $root . '/queue.sqlite']],
    ],
    'operations' => [
        'runtime_control' => ['driver' => 'file', 'path' => $root . '/control.json'],
        'runtime_registry' => ['path' => $root . '/registry'],
    ],
    'messaging' => [
        'durable' => ['enabled' => true, 'connection' => 'main', 'failure_store' => 'database'],
        'serialization' => ['message_codecs' => [ManagedPoolProbeCodec::class]],
        'default_route' => ['transport' => 'database', 'queue' => 'probe'],
        'handlers' => [ManagedPoolProbeMessage::class => ManagedPoolProbeHandler::class],
        'consumer' => ['transport' => 'database'],
        'retry' => ['maximum_attempts' => 1],
        'workers' => [
            'probe' => [
                'transport' => 'database',
                'queue' => 'probe',
                'prefetch' => 1,
                'max_messages' => 1,
                'idle_sleep_seconds' => 0.01,
                'max_idle_sleep_seconds' => 0.05,
                'handle_signals' => false,
                'pool' => [
                    'enabled' => true,
                    'concurrency' => 1,
                    'maximum_restarts' => 2,
                    'restart_backoff_seconds' => 0.01,
                    'shutdown_grace_seconds' => 2.0,
                ],
            ],
        ],
    ],
];
$app = Foundation::worker($config);

if ($phase === 'seed') {
    $app->boot();
    $app->make(MessagingDatabaseSchema::class)->install();
    $bus = $app->make(MessageBus::class);
    $bus->dispatch(new ManagedPoolProbeMessage('first'));
    $bus->dispatch(new ManagedPoolProbeMessage('second'));
} elseif ($phase === 'run') {
    $status = new WorkerManager($app)->run('probe');
    if ($status !== 0) {
        throw new RuntimeException('Managed pool did not exit successfully.');
    }
} else {
    throw new InvalidArgumentException('Unknown managed pool probe phase.');
}
