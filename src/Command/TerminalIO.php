<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Command;

/** @api */
final readonly class TerminalIO implements CommandIO
{
    private bool $interactiveMode;

    public function __construct(
        private bool $quietMode = false,
        bool $interactive = true,
        private bool $jsonMode = false,
        private bool $silentMode = false,
    ) {
        $this->interactiveMode = $interactive && !$silentMode && self::isTty(STDIN);
    }

    public static function fromInput(ParsedInput $input): self
    {
        $silent = $input->flag('silent');

        return new self(
            quietMode: $input->flag('quiet') || $silent,
            interactive: !$input->flag('no-interaction') && !$silent,
            jsonMode: $input->flag('json'),
            silentMode: $silent,
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function choice(string $question, array $choices, ?string $default = null): string
    {
        if ($choices === [] || array_any($choices, static fn(string $choice): bool => $choice === '')) {
            throw new \InvalidArgumentException('Choice prompts require non-empty string choices.');
        }
        if ($default !== null && !in_array($default, $choices, true)) {
            throw new \InvalidArgumentException('Choice prompt default must be one of the choices.');
        }

        $this->assertInteractive();
        foreach ($choices as $index => $choice) {
            $this->writeln(sprintf('  %d) %s', $index + 1, $choice));
        }

        while (true) {
            $answer = $this->read($question, $default);
            if (in_array($answer, $choices, true)) {
                return $answer;
            }
            $selected = $this->numberedChoice($answer, $choices);
            if ($selected !== null) {
                return $selected;
            }
            $this->error('Select one of the listed choices.');
        }
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function confirm(string $question, bool $default = false): bool
    {
        $this->assertInteractive();
        $suffix = $default ? ' [Y/n] ' : ' [y/N] ';

        while (true) {
            $answer = strtolower(trim($this->readRaw($question . $suffix)));
            if ($answer === '') {
                return $default;
            }
            if (in_array($answer, ['y', 'yes'], true)) {
                return true;
            }
            if (in_array($answer, ['n', 'no'], true)) {
                return false;
            }
            $this->error('Answer yes or no.');
        }
    }

    #[\Override]
    public function error(string $message): void
    {
        if ($this->silentMode) {
            return;
        }
        if ($this->jsonMode) {
            $encoded = json_encode(
                ['level' => 'error', 'message' => $message],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
            fwrite(STDERR, $encoded . PHP_EOL);

            return;
        }

        fwrite(STDERR, $message . PHP_EOL);
    }

    #[\Override]
    public function info(string $message): void
    {
        $this->semantic('INFO', $message);
    }

    #[\Override]
    public function interactive(): bool
    {
        return $this->interactiveMode;
    }

    /**
     * Encode a structured command result; nested values follow JSON encoding rules.
     *
     * @param array<array-key, mixed> $value
     */
    #[\Override]
    public function json(array $value): void
    {
        if ($this->quietMode || $this->silentMode) {
            return;
        }

        $encoded = json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        fwrite(STDOUT, $encoded . PHP_EOL);
    }

    #[\Override]
    public function machineReadable(): bool
    {
        return $this->jsonMode;
    }

    #[\Override]
    public function note(string $message): void
    {
        $this->semantic('NOTE', $message);
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function password(string $question): string
    {
        $this->assertInteractive();
        if (PHP_OS_FAMILY === 'Windows') {
            throw new \RuntimeException('Secure hidden password input is unavailable on this Windows runtime.');
        }

        if (!$this->stty('-echo')) {
            throw new \RuntimeException('Unable to disable terminal echo for password input.');
        }

        try {
            return $this->readRaw($question . ' ');
        } finally {
            $this->stty('echo');
            fwrite(STDOUT, PHP_EOL);
        }
    }

    #[\Override]
    public function quiet(): bool
    {
        return $this->quietMode || $this->silentMode;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function read(string $question, ?string $default = null): string
    {
        $this->assertInteractive();
        $suffix = $default === null ? ' ' : sprintf(' [%s] ', $default);
        $value = $this->readRaw($question . $suffix);

        return $value === '' && $default !== null ? $default : $value;
    }

    #[\Override]
    public function success(string $message): void
    {
        $this->semantic('OK', $message);
    }

    /**
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function table(array $headers, array $rows): void
    {
        if ($this->quietMode || $this->silentMode) {
            return;
        }
        if ($headers === []) {
            throw new \InvalidArgumentException('Table headers must be a non-empty string list.');
        }
        if (array_any($rows, static fn(array $row): bool => count($row) !== count($headers))) {
            throw new \InvalidArgumentException('Every table row must match the header column count.');
        }

        if ($this->jsonMode) {
            $this->json($this->jsonTable($headers, $rows));

            return;
        }

        $rendered = $this->renderedTable($headers, $rows);
        $this->writeTable($rendered, $this->widths($rendered));
    }

    #[\Override]
    public function warning(string $message): void
    {
        $this->semantic('WARN', $message);
    }

    #[\Override]
    public function write(string $message): void
    {
        if (!$this->quietMode && !$this->silentMode) {
            fwrite(STDOUT, $message);
        }
    }

    #[\Override]
    public function writeln(string $message = ''): void
    {
        if (!$this->quietMode && !$this->silentMode) {
            fwrite(STDOUT, $message . PHP_EOL);
        }
    }

    private static function displayWidth(string $value): int
    {
        $plain = preg_replace('/\x1B\[[0-?]*[ -\/]*[@-~]/', '', $value) ?? $value;
        if (function_exists('mb_strwidth')) {
            return mb_strwidth($plain, 'UTF-8');
        }
        if (function_exists('grapheme_strlen')) {
            $length = grapheme_strlen($plain);
            if (is_int($length)) {
                return $length;
            }
        }

        return strlen($plain);
    }

    /**
     * @param resource|closed-resource $stream
     */
    private static function isTty(mixed $stream): bool
    {
        return is_resource($stream)
            && function_exists('stream_isatty')
            && stream_isatty($stream);
    }

    private static function padDisplay(string $value, int $width): string
    {
        return $value . str_repeat(' ', max(0, $width - self::displayWidth($value)));
    }

    private static function scalarText(bool|float|int|string|null $value): string
    {
        return match ($value) {
            null => '',
            true => 'true',
            false => 'false',
            default => (string) $value,
        };
    }

    /**
     * @throws \RuntimeException
     */
    private function assertInteractive(): void
    {
        if (!$this->interactiveMode) {
            throw new \RuntimeException('Interactive input is disabled or unavailable.');
        }
    }

    /**
     * @param list<string> $headers
     * @param list<list<bool|float|int|string|null>> $rows
     * @return list<array<string,string>>
     */
    private function jsonTable(array $headers, array $rows): array
    {
        $data = [];
        foreach ($rows as $row) {
            $combined = array_combine($headers, array_map(self::scalarText(...), $row));
            $data[] = $combined;
        }

        return $data;
    }

    /** @param list<string> $choices */
    private function numberedChoice(string $answer, array $choices): ?string
    {
        if (preg_match('/^\d+$/D', $answer) !== 1) {
            return null;
        }

        $selected = $choices[(int) $answer - 1] ?? null;

        return is_string($selected) ? $selected : null;
    }

    /**
     * @throws \RuntimeException
     */
    private function readRaw(string $prompt): string
    {
        fwrite(STDOUT, $prompt);
        $value = fgets(STDIN);
        if ($value === false) {
            throw new \RuntimeException('Unable to read terminal input.');
        }

        return rtrim($value, "\r\n");
    }

    /**
     * @param list<string> $headers
     * @param list<list<bool|float|int|string|null>> $rows
     * @return non-empty-list<list<string>>
     */
    private function renderedTable(array $headers, array $rows): array
    {
        $rendered = [$headers];
        foreach ($rows as $row) {
            $rendered[] = array_map(self::scalarText(...), $row);
        }

        return $rendered;
    }

    private function semantic(string $role, string $message): void
    {
        if ($this->quietMode || $this->silentMode) {
            return;
        }
        if ($this->jsonMode) {
            $this->json(['level' => strtolower($role), 'message' => $message]);

            return;
        }

        $this->writeln(sprintf('[%s] %s', $role, $message));
    }

    private function stty(string $mode): bool
    {
        $process = proc_open(
            ['stty', $mode],
            [STDIN, STDOUT, STDERR],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            return false;
        }

        return proc_close($process) === 0;
    }

    /**
     * @param non-empty-list<list<string>> $rendered
     * @return list<int>
     */
    private function widths(array $rendered): array
    {
        $widths = array_fill(0, count($rendered[0]), 0);
        foreach ($rendered as $row) {
            foreach ($row as $index => $value) {
                $widths[$index] = max($widths[$index], self::displayWidth($value));
            }
        }

        return [...$widths];
    }

    /**
     * @param non-empty-list<list<string>> $rendered
     * @param list<int> $widths
     */
    private function writeTable(array $rendered, array $widths): void
    {
        foreach ($rendered as $index => $row) {
            $cells = [];
            foreach ($row as $column => $value) {
                $cells[] = self::padDisplay($value, $widths[$column]);
            }
            $this->writeln(implode('  ', $cells));
            if ($index === 0) {
                $this->writeln(implode(
                    '  ',
                    array_map(static fn(int $width): string => str_repeat('-', $width), $widths),
                ));
            }
        }
    }
}
