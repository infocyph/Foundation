<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Command\System;

use Infocyph\Foundation\Command\Command;
use Infocyph\Foundation\Command\CommandDefinition;
use Infocyph\Foundation\Command\ExitCode;

abstract class SystemCommand extends Command
{
    /**
     * @throws \LogicException
     */
    #[\Override]
    final public static function define(CommandDefinition $command): void
    {
        unset($command);

        throw new \LogicException('Foundation system command definitions are owned by CommandCatalog.');
    }

    final protected static function tableValue(mixed $value): bool|float|int|string|null
    {
        return $value === null || is_scalar($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
    }

    final protected function canonicalName(): string
    {
        return $this->context()->definition()->commandName();
    }

    /**
     * @psalm-param array<int<0, max>|string, mixed> $data
     */
    final protected function emit(array $data, ?string $message = null): int
    {
        if ($this->io()->machineReadable()) {
            $this->io()->json($data);
        } elseif ($message !== null) {
            $this->io()->writeln($message);
        } else {
            $this->io()->json($data);
        }

        return ExitCode::SUCCESS;
    }

    /** @throws \InvalidArgumentException */
    final protected function unsignedInt(string $name, string $value, int $minimum = 0, int $maximum = PHP_INT_MAX): int
    {
        if (preg_match('/^\d+$/D', $value) === 1) {
            $normalized = ltrim($value, '0');
            $number = filter_var($normalized === '' ? '0' : $normalized, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => $minimum, 'max_range' => $maximum],
            ]);
            if (is_int($number)) {
                return $number;
            }
        }

        throw new \InvalidArgumentException(sprintf('--%s must be an integer between %d and %d.', $name, $minimum, $maximum));
    }
}
