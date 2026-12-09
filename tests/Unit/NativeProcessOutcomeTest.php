<?php

declare(strict_types=1);

use Infocyph\Foundation\Command\CommandStatus;
use Infocyph\Foundation\Process\ProcessRunner;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\ProcessResult;

it('retains Foundation CLI outcomes and persisted history metadata for native process results', function (): void {
    $result = new ProcessResult(0, 'partial', '', 7, 0, true, false, TerminationReason::EXITED, null, 0.25);
    expect($result->successful())->toBeTrue()
        ->and(ProcessRunner::exitCode($result))->toBe(1)
        ->and(CommandStatus::fromProcess($result))->toBe(CommandStatus::Failed)
        ->and(ProcessRunner::historyMetadata($result))->toBe([
            'reason' => 'output_limit',
            'signal' => null,
            'duration_ns' => 250_000_000,
        ]);

    $timeout = new ProcessResult(null, '', '', 0, 0, false, false, TerminationReason::IDLE_TIMEOUT, 15, 0.5);
    expect(ProcessRunner::exitCode($timeout))->toBe(124)
        ->and(CommandStatus::fromProcess($timeout))->toBe(CommandStatus::TimedOut)
        ->and(ProcessRunner::historyMetadata($timeout))->toBe([
            'reason' => 'idle_timed_out',
            'signal' => 15,
            'duration_ns' => 500_000_000,
        ]);

    $interrupt = new ProcessResult(null, '', '', 0, 0, false, false, TerminationReason::INTERRUPTED, 15, 0.5, 2);
    expect(ProcessRunner::exitCode($interrupt))->toBe(130)
        ->and(CommandStatus::fromProcess($interrupt))->toBe(CommandStatus::Cancelled)
        ->and(ProcessRunner::historyMetadata($interrupt)['signal'])->toBe(2);
});
