<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Process;

use Closure;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Runwire\Process\Command;
use Infocyph\Runwire\Process\Enum\IoMode;
use Infocyph\Runwire\Process\Enum\TerminationReason;
use Infocyph\Runwire\Process\ProcessControl;
use Infocyph\Runwire\Process\ProcessPolicy;
use Infocyph\Runwire\Process\ProcessResult;
use Infocyph\Runwire\Process\ProcessRunner as NativeRunner;

/**
 * Trusted application CLI policy and exit-status adapter. Runwire owns all
 * subprocess I/O, timing, cancellation, signals and descendant cleanup.
 *
 * @api
 */
final readonly class ProcessRunner
{
    /**
     * Application CLI exit policy, including truncated output from an already-exited child.
     */
    public static function exitCode(ProcessResult $result): int
    {
        return match ($result->terminationReason) {
            TerminationReason::EXITED => $result->outputLimitExceeded() ? 1 : self::normalExitCode($result),
            TerminationReason::TIMEOUT, TerminationReason::IDLE_TIMEOUT => 124,
            TerminationReason::INTERRUPTED => 128 + ($result->interruptionSignal ?? $result->terminationSignal ?? 2),
            default => 1,
        };
    }

    /**
     * Preserve persisted Foundation execution history fields and reason names.
     *
     * @return array{reason:string,signal:?int,duration_ns:int}
     */
    public static function historyMetadata(ProcessResult $result): array
    {
        $reason = match ($result->terminationReason) {
            TerminationReason::TIMEOUT => 'timed_out',
            TerminationReason::IDLE_TIMEOUT => 'idle_timed_out',
            TerminationReason::EXITED => $result->outputLimitExceeded() ? 'output_limit' : 'exited',
            default => $result->terminationReason->value,
        };

        return [
            'reason' => $reason,
            'signal' => $result->interruptionSignal ?? $result->terminationSignal,
            'duration_ns' => (int) round($result->durationSeconds * 1_000_000_000.0),
        ];
    }

    /**
     * @param array<array-key,string> $command
     * @throws \Throwable
     */
    public function run(array $command, ?ProcessOptions $options = null): ProcessResult
    {
        $options ??= new ProcessOptions();
        $executable = $command[0] ?? '';
        if ($executable === '' || !array_is_list($command)) {
            throw new \InvalidArgumentException('Process command must be a non-empty executable argument list.');
        }
        if (!$options->interactive && $options->captureOutput && $options->maxOutputBytes === null) {
            throw new \InvalidArgumentException('Process capture must have a finite output limit; use streaming instead.');
        }

        $environment = array_replace(getenv(), $options->environment);
        $stdout = $this->consumer($options, false);
        $stderr = $this->consumer($options, true);
        $native = new Command(
            executable: $executable,
            arguments: array_slice($command, 1),
            environment: $environment,
            cwd: $options->cwd,
            stdin: $options->input,
            stdoutMode: $this->mode($options, $stdout),
            stderrMode: $this->mode($options, $stderr),
            timeoutSeconds: $options->timeoutSeconds ?? 30.0,
            maxOutputBytes: $options->maxOutputBytes ?? 0,
            terminationGraceSeconds: $options->terminationGraceSeconds,
            inheritInput: $options->interactive || $options->inheritInput,
        );
        $control = new ProcessControl(
            cancelled: $options->cancelled,
            heartbeat: $options->heartbeat,
            heartbeatIntervalSeconds: 0.05,
            idleTimeoutSeconds: $options->idleTimeoutSeconds,
            handleSignals: $options->handleSignals ?? $this->canOwnSignals(),
            unlimitedTimeout: $options->timeoutSeconds === null,
            unlimitedStreaming: !$options->interactive && !$options->captureOutput && $options->maxOutputBytes === null,
        );

        return new NativeRunner($this->policy($options, $environment))->run($native, $stdout, $stderr, $control);
    }

    private static function normalExitCode(ProcessResult $result): int
    {
        if ($result->successful()) {
            return 0;
        }

        return ($result->exitCode === null || $result->exitCode === 0) ? 1 : $result->exitCode;
    }

    /**
     * Automatic mode never displaces a host-owned signal handler.
     * Explicit true remains subject to Runwire's exclusive ownership check.
     */
    private function canOwnSignals(): bool
    {
        if (!function_exists('pcntl_signal_get_handler')) {
            return false;
        }

        return in_array(pcntl_signal_get_handler(SIGINT), [SIG_DFL, SIG_IGN], true)
            && in_array(pcntl_signal_get_handler(SIGTERM), [SIG_DFL, SIG_IGN], true);
    }

    /** @return (Closure(string):void)|null */
    private function consumer(ProcessOptions $options, bool $stderr): ?Closure
    {
        $callback = $stderr ? $options->onStderr : $options->onStdout;
        if ($options->interactive || ($options->captureOutput && !$options->passthrough && $callback === null)) {
            return null;
        }

        return static function (string $chunk) use ($callback, $options, $stderr): void {
            if ($options->passthrough) {
                fwrite($stderr ? STDERR : STDOUT, $chunk);
            }
            $callback?->__invoke($chunk);
        };
    }

    private function mode(ProcessOptions $options, ?Closure $consumer): IoMode
    {
        if ($options->interactive) {
            return IoMode::INHERIT;
        }

        return $options->captureOutput
            ? ($consumer === null ? IoMode::CAPTURE : IoMode::CAPTURE_AND_STREAM)
            : IoMode::STREAM;
    }

    /**
     * The parent CLI environment is application/operator configuration,
     * not HTTP input. Snapshot its keys explicitly instead of granting an
     * unrestricted native environment or searching relative PATH entries.
     *
     * @param array<string,string> $environment
     * @throws \InvalidArgumentException
     */
    private function policy(ProcessOptions $options, array $environment): ProcessPolicy
    {
        $directories = [];
        foreach (explode(PATH_SEPARATOR, $environment['PATH'] ?? '') as $directory) {
            if (!PathManager::isAbsolute($directory) || !is_dir($directory)) {
                continue;
            }
            $directories[] = $directory;
        }

        return new ProcessPolicy(
            allowedEnvironmentKeys: array_keys($environment),
            allowedCwdRoots: $options->cwd === null ? [] : [$options->cwd],
            maxEnvironmentCount: 512,
            allowInheritedInput: $options->interactive || $options->inheritInput,
            allowUnlimitedTimeout: $options->timeoutSeconds === null,
            allowUnlimitedStreaming: !$options->interactive && !$options->captureOutput && $options->maxOutputBytes === null,
            executableSearchDirectories: $directories,
        );
    }
}
