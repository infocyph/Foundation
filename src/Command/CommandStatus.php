<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Command;

use Infocyph\Foundation\Process\ProcessRunner;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\ProcessResult;

/**
 * Public command lifecycle status values.
 *
 * @api
 */
enum CommandStatus: string
{
    case Cancelled = 'cancelled';

    case Failed = 'failed';

    case Pending = 'pending';

    case Running = 'running';

    case Succeeded = 'succeeded';

    case TimedOut = 'timed_out';

    case Waiting = 'waiting';

    public static function fromProcess(ProcessResult $result): self
    {
        return match ($result->terminationReason) {
            TerminationReason::TIMEOUT,
            TerminationReason::IDLE_TIMEOUT => self::TimedOut,
            TerminationReason::CANCELLED,
            TerminationReason::INTERRUPTED => self::Cancelled,
            default => ProcessRunner::exitCode($result) === 0 ? self::Succeeded : self::Failed,
        };
    }
}
