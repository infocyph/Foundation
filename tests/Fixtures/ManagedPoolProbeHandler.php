<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Fixtures;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Operations\RuntimeControl;
use RuntimeException;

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
        if (file_put_contents($this->application->basePath('deliveries.jsonl'), $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Unable to record managed delivery.');
        }

        if ($message->value === 'second') {
            new RuntimeControl($this->application)->signal('worker', 'probe');
        }
    }
}
