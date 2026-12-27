<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace qtype_sandbox\runtime\shell;

/**
 * One running utility: its arguments, input, output chunks and exit status.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class command {
    /** @var int Maximum number of lines a utility holds in memory. */
    public const MAX_LINES = 400000;

    /** @var int Bytes one utility reads from all its operands together. */
    private const MAX_INPUT = 33554432;

    /** @var int Number of bytes a search may compare before the limits are checked again. */
    private const MAX_COMPARISONS = 50000000;

    /** @var filesystem The virtual filesystem. */
    public readonly filesystem $fs;

    /** @var int Exit status. */
    public int $status = 0;

    /** @var array Output so far as a list of [fd, text]. */
    public array $chunks = [];

    /** @var int Size of the output so far. */
    private int $size = 0;

    /** @var int Counter behind pulse(). */
    private int $pulses = 0;

    /** @var array<string, array> Values of the parsed options, in the order given. */
    private array $options = [];

    /**
     * Create a command.
     *
     * @param interpreter $shell
     * @param string $name
     * @param string[] $args Arguments; parse_options() leaves only the operands.
     * @param input $stdin
     */
    public function __construct(
        /** @var interpreter The shell running the command. */
        public readonly interpreter $shell,
        /** @var string Command name. */
        public readonly string $name,
        /** @var string[] Arguments. */
        public array $args,
        /** @var input Standard input. */
        public readonly input $stdin
    ) {
        $this->fs = $shell->fs;
    }

    /**
     * Write to standard output.
     *
     * @param string $text
     * @return void
     */
    public function out(string $text): void {
        $this->emit(1, $text);
    }

    /**
     * Report an error and set the exit status.
     *
     * @param string $message Message without the command name and newline.
     * @param int $status
     * @return void
     */
    public function error(string $message, int $status = 1): void {
        $this->emit(2, $this->name . ': ' . $message . "\n");
        $this->status = max($this->status, $status);
    }

    /**
     * Add output to a stream.
     *
     * @param int $fd
     * @param string $text
     * @return void
     * @throws limit_error When the output grows too large.
     */
    public function emit(int $fd, string $text): void {
        if ($text === '') {
            return;
        }
        $this->size += strlen($text);
        if ($this->size > interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
        $last = count($this->chunks) - 1;
        if ($last >= 0 && $this->chunks[$last][0] === $fd) {
            $this->chunks[$last][1] .= $text;
        } else {
            $this->chunks[] = [$fd, $text];
        }
    }

    /**
     * Check the time limit now and then; for use in inner loops.
     *
     * @return void
     */
    public function pulse(): void {
        if ((++$this->pulses & 255) === 0) {
            $this->shell->check_time();
        }
    }

    /**
     * Parse GNU-style options and leave the operands in $args.
     *
     * @param string $short Accepted letters; a colon after a letter means it takes a value.
     * @param array $long Long names mapped to a letter; a colon marks a value when the letter has no short form.
     * @param int $status Exit status of a usage error.
     * @param bool $permute Whether options may follow operands.
     * @param bool $numbers Whether only a letter after the dash makes an option, so -1 is an operand.
     * @return void
     * @throws shell_error On unknown options and missing values.
     */
    public function parse_options(
        string $short,
        array $long = [],
        int $status = 1,
        bool $permute = true,
        bool $numbers = false
    ): void {
        $operands = [];
        $args = $this->args;
        while ($args) {
            $arg = array_shift($args);
            if ($arg === '--') {
                array_push($operands, ...$args);
                break;
            }
            if ($arg === '-' || $arg === '' || $arg[0] !== '-' || $numbers && !preg_match('/^-[a-zA-Z-]/', $arg)) {
                $operands[] = $arg;
                if (!$permute) {
                    array_push($operands, ...$args);
                    break;
                }
                continue;
            }
            if (str_starts_with($arg, '--')) {
                [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
                $letter = $long[$name] ?? null;
                if ($letter === null) {
                    throw new shell_error("unrecognized option '--" . $name . "'", $status);
                }
                $takesvalue = str_contains($short, $letter . ':') || str_ends_with($letter, ':');
                $letter = rtrim($letter, ':');
                if ($takesvalue && $value === null) {
                    if (!$args) {
                        throw new shell_error("option '--" . $name . "' requires an argument", $status);
                    }
                    $value = array_shift($args);
                }
                $this->options[$letter][] = $value ?? '';
                continue;
            }
            for ($i = 1; $i < strlen($arg); $i++) {
                $letter = $arg[$i];
                $pos = $letter === ':' ? false : strpos($short, $letter);
                if ($pos === false) {
                    throw new shell_error("invalid option -- '" . $letter . "'", $status);
                }
                if (($short[$pos + 1] ?? '') !== ':') {
                    $this->options[$letter][] = '';
                    continue;
                }
                $value = substr($arg, $i + 1);
                if ($value === '') {
                    if (!$args) {
                        throw new shell_error("option requires an argument -- '" . $letter . "'", $status);
                    }
                    $value = array_shift($args);
                }
                $this->options[$letter][] = $value;
                break;
            }
        }
        $this->args = $operands;
    }

    /**
     * Whether any of the given options was used.
     *
     * @param string $letters
     * @return bool
     */
    public function has(string $letters): bool {
        foreach (str_split($letters) as $letter) {
            if (isset($this->options[$letter])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Last value of an option.
     *
     * @param string $letter
     * @param string|null $default
     * @return string|null
     */
    public function value(string $letter, ?string $default = null): ?string {
        return isset($this->options[$letter]) ? end($this->options[$letter]) : $default;
    }

    /**
     * All values of a repeatable option.
     *
     * @param string $letter
     * @return string[]
     */
    public function values(string $letter): array {
        return $this->options[$letter] ?? [];
    }

    /**
     * Value of a numeric option.
     *
     * @param string $letter
     * @param int $default
     * @param string $what Description used in the error message.
     * @param int $status Exit status of a usage error.
     * @return int
     * @throws shell_error When the value is not a number.
     */
    public function number(string $letter, int $default, string $what, int $status = 1): int {
        $value = $this->value($letter);
        if ($value === null) {
            return $default;
        }
        if (!preg_match('/^[+-]?\d{1,9}$/', $value)) {
            throw new shell_error('invalid ' . $what . ": '" . $value . "'", $status);
        }
        return (int)$value;
    }

    /**
     * Read a file operand; "-" is standard input.
     *
     * @param string $file
     * @param string $format Error format with %1$s for the name and %2$s for the reason.
     * @param int $status Exit status when the file cannot be read.
     * @return string|null Null after reporting an error.
     */
    public function read(string $file, string $format = '%1$s: %2$s', int $status = 1): ?string {
        $this->shell->check_time();
        if ($file === '-') {
            return $this->stdin->read_all();
        }
        try {
            return $this->fs->read($this->fs->resolve($file), $file);
        } catch (shell_error $e) {
            $this->error(sprintf($format, $file, substr($e->getMessage(), strlen($file) + 2)), $status);
            return null;
        }
    }

    /**
     * Contents of all file operands, or of standard input when there are none.
     *
     * @param string $format Error format, see read().
     * @param int $status Exit status when a file cannot be read.
     * @return array List of [name, content].
     */
    public function read_operands(string $format = '%1$s: %2$s', int $status = 1): array {
        $contents = [];
        $size = 0;
        foreach ($this->args ?: ['-'] as $file) {
            $content = $this->read($file, $format, $status);
            if ($content !== null) {
                // The same file can be named a thousand times, and some utilities join what they read.
                $size += strlen($content);
                if ($size > self::MAX_INPUT) {
                    throw new limit_error('too much input');
                }
                $contents[] = [$file, $content];
            }
        }
        return $contents;
    }

    /**
     * Find a string in another one like strpos(), but check the limits in between when the search could take long.
     *
     * @param string $text
     * @param string $search
     * @param int $offset
     * @param callable $check Throws when a limit is reached.
     * @return int|false
     */
    public static function find(string $text, string $search, int $offset, callable $check): int|false {
        $length = strlen($search);
        $size = strlen($text) - $offset;
        // In the worst case every position is compared with the whole search string.
        if ($length < 2 || $size / 1000 * $length < self::MAX_COMPARISONS / 1000) {
            return strpos($text, $search, $offset);
        }
        $window = max(1, intdiv(self::MAX_COMPARISONS, $length));
        for ($last = strlen($text) - $length; $offset <= $last; $offset += $window) {
            $check();
            $pos = strpos(substr($text, $offset, $window + $length - 1), $search);
            if ($pos !== false) {
                return $offset + $pos;
            }
        }
        return false;
    }

    /**
     * Split text into lines without their newlines.
     *
     * @param string $text
     * @param string $separator
     * @return string[]
     * @throws limit_error When there are too many lines.
     */
    public static function lines(string $text, string $separator = "\n"): array {
        if ($text === '') {
            return [];
        }
        if (substr_count($text, $separator) > self::MAX_LINES) {
            throw new limit_error('too many lines');
        }
        $lines = explode($separator, $text);
        if (end($lines) === '') {
            array_pop($lines);
        }
        return $lines;
    }

    /**
     * Join texts like implode(), but refuse a result that is longer than the output limit before it is built.
     *
     * @param string $separator
     * @param string[] $parts
     * @return string
     * @throws limit_error
     */
    public static function join(string $separator, array $parts): string {
        if (strlen($separator) * max(0, count($parts) - 1) + array_sum(array_map('strlen', $parts)) > interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
        return implode($separator, $parts);
    }

    /**
     * Lines of all operands (missing final newlines are added).
     *
     * @return string[]
     */
    public function operand_lines(): array {
        $lines = [];
        foreach ($this->read_operands() as [, $content]) {
            $this->shell->check_time();
            foreach (self::lines($content) as $line) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /**
     * Split a string into characters; invalid UTF-8 is replaced first.
     *
     * @param string $text
     * @return string[]
     */
    public static function chars(string $text): array {
        return $text === '' ? [] : mb_str_split(regex::valid_utf8($text), 1, 'UTF-8');
    }

    /**
     * Require a minimum number of operands.
     *
     * @param int $count
     * @param int $status
     * @return void
     * @throws shell_error When operands are missing.
     */
    public function need_operands(int $count, int $status = 1): void {
        $given = count($this->args);
        if ($given >= $count) {
            return;
        }
        throw new shell_error($given === 0 ? 'missing operand' : "missing operand after '" . end($this->args) . "'", $status);
    }
}
