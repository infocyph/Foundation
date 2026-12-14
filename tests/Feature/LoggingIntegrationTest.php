<?php

declare(strict_types=1);

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Logging\ExceptionReporter;
use Infocyph\Foundation\Logging\HttpExceptionLogger;
use Infocyph\Foundation\Logging\JsonLogger;
use Infocyph\Foundation\Logging\LogTailer;
use Infocyph\InterMix\DI\ContainerBuilder;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

final class FoundationCollectingLogger extends AbstractLogger
{
    /** @var list<array{level:mixed,message:string,context:array<array-key,mixed>}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

it('writes structured records at the configured level and redacts nested secrets', function (): void {
    $directory = sys_get_temp_dir() . '/foundation-logging-' . bin2hex(random_bytes(6));
    $path = $directory . '/foundation.log';
    $logger = new JsonLogger(
        driver: 'file',
        minimumLevel: 'warning',
        path: $path,
        redactedKeys: ['PASSWORD', '', 'ToKeN'],
    );

    try {
        $logger->info('ignored');
        $logger->error('request failed', [
            'credentials' => [
                'password' => 'do-not-write',
                'access_TOKEN' => 'also-secret',
                'label' => 'public',
            ],
            'exception' => new RuntimeException('exception-secret'),
        ]);

        $records = array_values(array_filter(explode("\n", trim((string) file_get_contents($path)))));
        $record = json_decode($records[0], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($record) || !is_array($record['context'] ?? null) || !is_array($record['context']['exception'] ?? null)) {
            throw new \UnexpectedValueException('Expected a structured JSON error record.');
        }

        expect($records)->toHaveCount(1)
            ->and($record['level'])->toBe('error')
            ->and($record['context']['credentials'])->toBe([
                'password' => '[REDACTED]',
                'access_TOKEN' => '[REDACTED]',
                'label' => 'public',
            ])
            ->and($record['context']['exception']['class'])->toBe(RuntimeException::class)
            ->and(json_encode($record, JSON_THROW_ON_ERROR))->not->toContain('do-not-write')
            ->not->toContain('also-secret')
            ->not->toContain('exception-secret')
            ->not->toContain('trace');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});

it('preserves JSONL framing for multiline and control-character log input', function (): void {
    $path = sys_get_temp_dir() . '/foundation-jsonl-' . bin2hex(random_bytes(6)) . '.log';
    $logger = new JsonLogger('file', 'info', $path, ['cookie']);

    try {
        $message = "first\nsecond\rthird\t\0";
        $logger->info($message, ['cookie' => 'synthetic-private-cookie', 'detail' => "line\nbreak"]);
        $logger->info('next', ['id' => 2]);
        $raw = file_get_contents($path);
        \PHPUnit\Framework\Assert::assertIsString($raw);
        expect(substr_count($raw, "\n"))->toBe(2)
            ->and($raw)->not->toContain("\0")
            ->not->toContain('synthetic-private-cookie');
        $rows = explode("\n", rtrim($raw, "\n"));
        expect($rows)->toHaveCount(2)
            ->and(json_decode($rows[0], true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
                'message' => $message,
                'context' => ['cookie' => '[REDACTED]', 'detail' => "line\nbreak"],
            ])
            ->and(json_decode($rows[1], true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
                'message' => 'next',
                'context' => ['id' => 2],
            ]);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

it('uses an application supplied PSR logger at the HTTP reporting boundary', function (): void {
    $logger = new FoundationCollectingLogger();
    $provider = new class($logger) extends ServiceProvider {
        public function __construct(private readonly LoggerInterface $logger) {}

        /**
         * @throws \Infocyph\InterMix\Exceptions\ContainerException
         * @throws \InvalidArgumentException
         */
        #[\Override]
        public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
        {
            unset($context);

            $builder->unbind(LoggerInterface::class);
            $builder->value(LoggerInterface::class, $this->logger);
        }
    };
    $app = Foundation::web([
        'providers' => ['web' => [$provider]],
        'logging' => [
            'exceptions' => [
                'include_message' => false,
            ],
        ],
    ]);

    $app->make(HttpExceptionLogger::class)->error('ignored', [
        'status' => 503,
        'method' => 'GET',
        'path' => '/health',
        'exception' => new RuntimeException('database-password=secret'),
    ]);

    expect($app->make(LoggerInterface::class))->toBe($logger)
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toBe('[http:503] ' . RuntimeException::class)
        ->and($logger->records[0]['context']['path'])->toBe('/health')
        ->and($logger->records[0]['context']['exception'])->not->toHaveKey('message')
        ->and(json_encode($logger->records, JSON_THROW_ON_ERROR))
        ->not->toContain('database-password=secret');
});

it('resolves relative log paths from the application and includes exception detail only when enabled', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-logging-app-' . bin2hex(random_bytes(6));
    mkdir($basePath, 0775, true);
    $path = $basePath . '/storage/logs/runtime.log';
    $app = Foundation::web([
        'app' => ['base_path' => $basePath],
        'logging' => [
            'driver' => 'file',
            'level' => 'error',
            'path' => 'storage/logs/runtime.log',
            'exceptions' => [
                'include_message' => true,
                'include_trace' => true,
            ],
        ],
    ]);

    try {
        $app->make(LoggerInterface::class)->error('request failed', [
            'exception' => new RuntimeException('safe-in-this-test'),
        ]);

        $record = json_decode(trim((string) file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($record) || !is_array($record['context'] ?? null) || !is_array($record['context']['exception'] ?? null)) {
            throw new \UnexpectedValueException('Expected an error log with structured exception context.');
        }

        expect($record['context']['exception']['message'])->toBe('safe-in-this-test')
            ->and($record['context']['exception'])->toHaveKey('trace');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
        if (is_dir($basePath . '/storage/logs')) {
            rmdir($basePath . '/storage/logs');
        }
        if (is_dir($basePath . '/storage')) {
            rmdir($basePath . '/storage');
        }
        if (is_dir($basePath)) {
            rmdir($basePath);
        }
    }
});

it('keeps web-only logging out of the CLI graph', function (): void {
    $app = Foundation::cli();
    expect($app->has(LoggerInterface::class))->toBeFalse();
});

it('supports exception exclusions, sampling, and bounded repeated reporting', function (): void {
    $logger = new FoundationCollectingLogger();
    $reporter = new ExceptionReporter(
        logger: $logger,
        ignoredExceptions: [InvalidArgumentException::class],
        sampleRate: 1.0,
        throttleSeconds: 60,
        throttleLimit: 1,
    );
    $ignored = new InvalidArgumentException('expected');
    $repeated = new RuntimeException('repeat');

    $reporter->report('error', ['exception' => $ignored, 'status' => 422]);
    $reporter->report('error', ['exception' => $repeated, 'status' => 500]);
    $reporter->report('error', ['exception' => $repeated, 'status' => 500]);

    expect($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toBe('[http:500] ' . RuntimeException::class);

    $sampledOut = new ExceptionReporter(logger: $logger, sampleRate: 0.0);
    $sampledOut->report('error', ['exception' => new RuntimeException('discarded')]);

    expect($logger->records)->toHaveCount(1);
});

it('saturates exception throttle counts at the configured limit', function (): void {
    $logger = new FoundationCollectingLogger();
    $reporter = new ExceptionReporter(logger: $logger, throttleSeconds: 60, throttleLimit: 2);
    $context = ['exception' => new RuntimeException('repeat'), 'status' => 500];
    for ($index = 0; $index < 10; ++$index) {
        $reporter->report('error', $context);
    }

    $windows = new ReflectionProperty(ExceptionReporter::class, 'throttleWindows')->getValue($reporter);
    expect($logger->records)->toHaveCount(2)
        ->and(is_array($windows))->toBeTrue();
    \PHPUnit\Framework\Assert::assertIsArray($windows);
    $window = array_values($windows)[0] ?? null;
    \PHPUnit\Framework\Assert::assertIsArray($window);
    expect($window['count'] ?? null)->toBe(2);
});

it('reopens a rotated log before relinquishing the original descriptor', function (): void {
    $directory = sys_get_temp_dir() . '/foundation-log-rotation-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $path = $directory . '/app.log';
    $archived = $directory . '/app.log.1';
    file_put_contents($path, "original\n");
    $original = fopen($path, 'rb');
    expect(is_resource($original))->toBeTrue();

    $replacement = null;
    try {
        rename($path, $archived);
        file_put_contents($path, "replacement\n");

        $refresh = new ReflectionMethod(LogTailer::class, 'refreshStream');
        $replacement = $refresh->invoke(new LogTailer(), $original, $path);

        expect(is_resource($original))->toBeFalse()
            ->and(is_resource($replacement))->toBeTrue();

        if (!is_resource($replacement)) {
            throw new \UnexpectedValueException('Log stream refresh must return an open stream.');
        }
        expect(fgets($replacement))->toBe("replacement\n");
    } finally {
        if (is_resource($replacement)) {
            fclose($replacement);
        }
        if (is_resource($original)) {
            fclose($original);
        }
        if (is_file($archived)) {
            unlink($archived);
        }
        if (is_file($path)) {
            unlink($path);
        }
        rmdir($directory);
    }
});

it('tails long log lines across chunk boundaries without changing ordering or framing', function (): void {
    $path = sys_get_temp_dir() . '/foundation-log-tail-' . bin2hex(random_bytes(6)) . '.log';
    $long = str_repeat('x', 32769);
    file_put_contents($path, "old\r\n" . $long . "\r\nlast\n");

    try {
        $tailer = new LogTailer();
        expect($tailer->tail($path, 2))->toBe([$long, 'last'])
            ->and($tailer->tail($path, 1))->toBe(['last'])
            ->and($tailer->tail($path, 10))->toBe(['old', $long, 'last']);
    } finally {
        unlink($path);
    }
});

it('refuses oversized log reads instead of returning a partial record', function (): void {
    $path = sys_get_temp_dir() . '/foundation-log-tail-limit-' . bin2hex(random_bytes(6)) . '.log';
    file_put_contents($path, str_repeat('x', 8 * 1024 * 1024 + 1) . "\nlast\n");

    try {
        $tailer = new LogTailer();
        expect($tailer->tail($path, 1))->toBe(['last'])
            ->and(fn() => $tailer->tail($path, 2))->toThrow(RuntimeException::class, 'maximum readable size');
    } finally {
        unlink($path);
    }
});
