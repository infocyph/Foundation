<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Command;

use Infocyph\Foundation\Process\ProcessResult;
use Infocyph\Foundation\Process\ProcessTerminationReason;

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
        return match ($result->reason) {
            ProcessTerminationReason::TimedOut,
            ProcessTerminationReason::IdleTimedOut => self::TimedOut,
            ProcessTerminationReason::Cancelled,
            ProcessTerminationReason::Interrupted => self::Cancelled,
            default => $result->successful() ? self::Succeeded : self::Failed,
        };
    }
}
