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
 * The sed utility.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sed {
    /** @var array Instructions from sed_parser. */
    private array $program = [];

    /** @var array Input as a list of [line, terminated by a newline]. */
    private array $lines = [];

    /** @var int Number of lines read so far. */
    private int $line = 0;

    /** @var string Pattern space. */
    private string $pattern = '';

    /** @var string Hold space. */
    private string $hold = '';

    /** @var string Newline of the current line, empty when the input ends without one. */
    private string $newline = "\n";

    /** @var string Text queued by a and r until the end of the cycle. */
    private string $queue = '';

    /** @var string Output of the current file or stream. */
    private string $out = '';

    /** @var array<int, int> Last line of the active range per instruction, or -1 for an open end. */
    private array $ranges = [];

    /** @var bool Whether a substitution was made since the last input line or t command. */
    private bool $replaced = false;

    /** @var bool Whether to stop reading input. */
    private bool $quit = false;

    /** @var regex|null Last regular expression used, for empty patterns. */
    private ?regex $lastregex = null;

    /** @var array<string, string> Output files of the w command. */
    private array $files = [];

    /** @var bool Whether automatic printing is off. */
    private bool $silent = false;

    /**
     * Create a run of the utility.
     *
     * @param command $cmd
     */
    private function __construct(
        /** @var command The running command. */
        private readonly command $cmd
    ) {
    }

    /**
     * Run the utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function run(command $cmd): void {
        (new self($cmd))->execute();
    }

    /**
     * Parse the arguments and process the input.
     *
     * @return void
     */
    private function execute(): void {
        $cmd = $this->cmd;
        // The suffix of -i is optional, so it must be attached to the option.
        $suffix = null;
        foreach ($cmd->args as $i => $arg) {
            if ($arg === '--') {
                break;
            }
            if (preg_match('/^(-[nErsz]*)i(.*)$/s', $arg, $m) || preg_match('/^(-)-in-place(?:=(.*))?$/s', $arg, $m)) {
                $suffix = $m[2] ?? '';
                $cmd->args[$i] = $m[1] === '-' ? '-s' : $m[1];
            }
        }
        $cmd->parse_options('nEre:f:su', ['quiet' => 'n', 'silent' => 'n', 'regexp-extended' => 'E', 'expression' => 'e',
            'file' => 'f', 'separate' => 's']);
        $scripts = $cmd->values('e');
        foreach ($cmd->values('f') as $file) {
            $text = $cmd->read($file, "couldn't open file %1\$s: %2\$s");
            if ($text === null) {
                return;
            }
            $scripts[] = rtrim($text, "\n");
        }
        if (!$cmd->has('ef')) {
            if (!$cmd->args) {
                throw new shell_error('no script specified');
            }
            $scripts[] = array_shift($cmd->args);
        }
        $script = implode("\n", $scripts);
        $this->silent = $cmd->has('n') || str_starts_with($script, "#n\n");
        $this->program = sed_parser::parse($script, $cmd->has('Er'));
        $inputs = [];
        foreach ($cmd->args ?: ['-'] as $file) {
            $text = $cmd->fs->is_dir($cmd->fs->resolve($file)) && $file !== '-' ? null
                : $cmd->read($file, "can't read %1\$s: %2\$s", 2);
            if ($text !== null) {
                $inputs[] = [$file, $text];
            } else if ($cmd->fs->is_dir($cmd->fs->resolve($file))) {
                $cmd->error("couldn't edit " . $file . ': not a regular file', $suffix === null ? 2 : 4);
            }
        }
        if ($suffix === null && !$cmd->has('s')) {
            $this->process(array_column($inputs, 1));
            $cmd->out($this->out);
        } else {
            $this->edit($inputs, $suffix);
        }
        foreach ($this->files as $path => $text) {
            $cmd->fs->write((string)$path, $text, false, (string)$path);
        }
    }

    /**
     * Process files separately, writing them back with -i.
     *
     * @param array $inputs List of [name, text].
     * @param string|null $suffix Backup suffix, or null to print the result.
     * @return void
     */
    private function edit(array $inputs, ?string $suffix): void {
        foreach ($inputs as [$file, $text]) {
            $this->out = '';
            $this->line = 0;
            $this->process([$text]);
            if ($suffix === null || $file === '-') {
                $this->cmd->out($this->out);
            } else {
                $path = $this->cmd->fs->resolve($file);
                if ($suffix !== '') {
                    $backup = str_contains($suffix, '*') ? str_replace('*', filesystem::basename($path), $suffix)
                        : filesystem::basename($path) . $suffix;
                    $this->cmd->fs->write(filesystem::normalize($backup, filesystem::dirname($path)), $text, false, $backup);
                }
                $this->cmd->fs->write($path, $this->out, false, $file);
            }
            if ($this->quit) {
                return;
            }
        }
    }

    /**
     * Run the script over the concatenation of some texts.
     *
     * @param string[] $texts
     * @return void
     */
    private function process(array $texts): void {
        $this->lines = [];
        foreach ($texts as $text) {
            // A missing newline at the end of a file that is not the last one is added.
            if ($this->lines) {
                $this->lines[count($this->lines) - 1][1] = "\n";
            }
            $lines = command::lines($text);
            foreach ($lines as $i => $line) {
                $this->cmd->pulse();
                $this->lines[] = [$line, $i < count($lines) - 1 || str_ends_with($text, "\n") ? "\n" : ''];
            }
        }
        $this->lines = array_reverse($this->lines);
        while (!$this->quit && $this->next_line()) {
            $restart = true;
            $print = true;
            while ($restart) {
                [$print, $restart] = $this->run_cycle();
                if ($restart) {
                    $this->flush_queue();
                }
            }
            if ($print && !$this->silent) {
                $this->print_line($this->pattern);
            }
            $this->flush_queue();
        }
    }

    /**
     * Read the next line into the pattern space.
     *
     * @param bool $append Whether to append it after a newline.
     * @return bool False at the end of the input.
     */
    private function next_line(bool $append = false): bool {
        $next = array_pop($this->lines);
        if ($next === null) {
            return false;
        }
        $this->pattern = $append ? $this->pattern . "\n" . $next[0] : $next[0];
        $this->newline = $next[1];
        $this->line++;
        return true;
    }

    /**
     * Print text followed by the newline of the current line.
     *
     * @param string $text
     * @return void
     */
    private function print_line(string $text): void {
        // Output that follows an unterminated line starts on a new line.
        if ($this->out !== '' && !str_ends_with($this->out, "\n")) {
            $this->out .= "\n";
        }
        $this->out .= $text . $this->newline;
        if (strlen($this->out) > interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
    }

    /**
     * Print the text queued by a and r.
     *
     * @return void
     */
    private function flush_queue(): void {
        if ($this->queue !== '') {
            $this->out .= ($this->out !== '' && !str_ends_with($this->out, "\n") ? "\n" : '') . $this->queue;
            $this->queue = '';
        }
    }

    /**
     * Run the script once over the pattern space.
     *
     * @return array [print the pattern space, restart without reading a line]
     */
    private function run_cycle(): array {
        $count = count($this->program);
        $this->replaced = false;
        $i = 0;
        while ($i < $count) {
            $this->cmd->pulse();
            $command = $this->program[$i];
            if ($this->selects($i, $command) === $command['negate']) {
                $i = $command['name'] === '{' ? $command['end'] : $i + 1;
                continue;
            }
            $i++;
            switch ($command['name']) {
                case 'b':
                    $i = $command['target'];
                    break;
                case 't':
                case 'T':
                    $i = $this->replaced === ($command['name'] === 't') ? $command['target'] : $i;
                    $this->replaced = false;
                    break;
                case 'd':
                    return [false, false];
                case 'D':
                    $end = strpos($this->pattern, "\n");
                    if ($end === false) {
                        return [false, false];
                    }
                    $this->pattern = substr($this->pattern, $end + 1);
                    return [false, true];
                case 'c':
                    // A changed range prints the text once, at its end.
                    if ($command['to'] === null || $command['negate'] || !isset($this->ranges[$i - 1])) {
                        $this->print_text($command['text']);
                    }
                    return [false, false];
                case 'n':
                    if (!$this->lines) {
                        return [true, false];
                    }
                    if (!$this->silent) {
                        $this->print_line($this->pattern);
                    }
                    $this->flush_queue();
                    $this->next_line();
                    break;
                case 'N':
                    if (!$this->lines) {
                        return [true, false];
                    }
                    $this->flush_queue();
                    $this->next_line(true);
                    break;
                case 'q':
                case 'Q':
                    $this->quit = true;
                    $this->cmd->status = max($this->cmd->status, $command['code'] & 255);
                    return [$command['name'] === 'q', false];
                default:
                    $this->perform($command);
            }
        }
        return [true, false];
    }

    /**
     * Print a text block of i or c.
     *
     * @param string $text
     * @return void
     */
    private function print_text(string $text): void {
        $this->out .= ($this->out !== '' && !str_ends_with($this->out, "\n") ? "\n" : '') . $text;
    }

    /**
     * Perform a command that does not change the control flow.
     *
     * @param array $command
     * @return void
     */
    private function perform(array $command): void {
        switch ($command['name']) {
            case 's':
                $this->substitute($command);
                break;
            case 'y':
                $this->pattern = $command['map'] ? strtr($this->pattern, $command['map']) : $this->pattern;
                break;
            case 'p':
                $this->print_line($this->pattern);
                break;
            case 'P':
                $this->print_text(explode("\n", $this->pattern, 2)[0] . "\n");
                break;
            case 'a':
                $this->queue .= $command['text'];
                break;
            case 'i':
                $this->print_text($command['text']);
                break;
            case 'r':
                try {
                    $this->queue .= $this->cmd->fs->read($this->cmd->fs->resolve($command['file']), $command['file']);
                } catch (shell_error $e) {
                    // A file that cannot be read counts as empty.
                    break;
                }
                break;
            case 'w':
                $this->write_file($command['file']);
                break;
            case 'g':
                $this->pattern = $this->hold;
                break;
            case 'G':
                $this->pattern .= "\n" . $this->hold;
                break;
            case 'h':
                $this->hold = $this->pattern;
                break;
            case 'H':
                $this->hold .= "\n" . $this->pattern;
                break;
            case 'x':
                [$this->pattern, $this->hold] = [$this->hold, $this->pattern];
                break;
            case 'z':
                $this->pattern = '';
                break;
            case '=':
                $this->print_text($this->line . "\n");
                break;
            case 'l':
                $escapes = ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r', "\x07" => '\\a', "\x08" => '\\b',
                    "\f" => '\\f', "\x0b" => '\\v'];
                $shown = preg_replace_callback(
                    '/[^ -~]/',
                    fn($m): string => sprintf('\\%03o', ord($m[0])),
                    strtr($this->pattern, $escapes)
                );
                $this->print_text($shown . "$\n");
                break;
        }
        if (strlen($this->pattern) + strlen($this->hold) + strlen($this->out) > 2 * interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
    }

    /**
     * Append the pattern space to an output file.
     *
     * @param string $file
     * @return void
     */
    private function write_file(string $file): void {
        if ($file === '/dev/stdout') {
            $this->print_line($this->pattern);
            return;
        }
        $path = $this->cmd->fs->resolve($file);
        $this->files[$path] = ($this->files[$path] ?? '') . $this->pattern . "\n";
        if (strlen($this->files[$path]) > interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
    }

    /**
     * Perform the s command.
     *
     * @param array $command
     * @return void
     */
    private function substitute(array $command): void {
        $regex = $this->regex($command['regex']);
        [$this->pattern, $count] = $regex->replace(
            $this->pattern,
            $command['replacement'],
            $command['which'],
            $command['global'],
            true
        );
        if ($count === 0) {
            return;
        }
        $this->replaced = true;
        if ($command['print']) {
            $this->print_line($this->pattern);
        }
        if ($command['file'] !== null) {
            $this->write_file($command['file']);
        }
    }

    /**
     * Resolve an empty pattern to the last one used.
     *
     * @param regex|null $regex
     * @return regex
     * @throws shell_error When there is no previous pattern.
     */
    private function regex(?regex $regex): regex {
        $this->lastregex = $regex ?? $this->lastregex ?? throw new shell_error('no previous regular expression');
        return $this->lastregex;
    }

    /**
     * Whether the addresses of an instruction select the current line.
     *
     * @param int $index Index of the instruction.
     * @param array $command
     * @return bool
     */
    private function selects(int $index, array $command): bool {
        [$from, $to] = [$command['from'], $command['to']];
        if ($from === null) {
            return true;
        }
        if ($to === null) {
            return $this->matches($from);
        }
        if (isset($this->ranges[$index])) {
            return $this->continue_range($index, $to);
        }
        $zero = $from === ['line', 0];
        if ($zero && $this->line === 1) {
            return $this->continue_range($index, $to);
        }
        if ($zero || !$this->matches($from)) {
            return false;
        }
        $end = match ($to[0]) {
            'line' => $to[1],
            'plus' => $this->line + $to[1],
            'multiple' => $to[1] > 0 ? (int)ceil($this->line / $to[1]) * $to[1] : $this->line,
            default => -1,
        };
        // A range that would already be over selects just this line.
        if (($end === -1 && !($to[0] === 'last' && !$this->lines)) || $end > $this->line) {
            $this->ranges[$index] = $end;
        }
        return true;
    }

    /**
     * Continue an active range and close it on its last line.
     *
     * @param int $index
     * @param array $to
     * @return bool
     */
    private function continue_range(int $index, array $to): bool {
        $end = $this->ranges[$index] ?? -1;
        if ($end !== -1 && $this->line > $end) {
            // The script skipped past the end, for example with n; the start address counts again.
            unset($this->ranges[$index]);
            return $this->selects($index, $this->program[$index]);
        }
        $this->ranges[$index] = $end;
        if ($end === -1 ? $this->matches($to) : $this->line >= $end) {
            unset($this->ranges[$index]);
        }
        return true;
    }

    /**
     * Whether a single address matches the current line.
     *
     * @param array $address
     * @return bool
     */
    private function matches(array $address): bool {
        switch ($address[0]) {
            case 'line':
                return $this->line === $address[1];
            case 'last':
                return !$this->lines;
            case 'step':
                return $address[2] === 0 ? $this->line === $address[1]
                    : $this->line >= $address[1] && ($this->line - $address[1]) % $address[2] === 0;
        }
        return $this->regex($address[1])->test($this->pattern);
    }
}
