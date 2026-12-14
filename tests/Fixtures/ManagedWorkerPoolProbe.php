<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Messaging\MessagingDatabaseSchema;
use Infocyph\Foundation\Tests\Fixtures\ManagedPoolProbeCodec;
use Infocyph\Foundation\Tests\Fixtures\ManagedPoolProbeHandler;
use Infocyph\Foundation\Tests\Fixtures\ManagedPoolProbeMessage;
use Infocyph\Foundation\Tests\Fixtures\ProbeInput;
use Infocyph\Foundation\Worker\WorkerManager;
use Infocyph\Omnibus\MessageBus;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/ProbeInput.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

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
