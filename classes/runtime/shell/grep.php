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
 * The grep utility, also available as egrep and fgrep.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grep {
    /** @var regex[] Patterns; a line matches when any of them does. */
    private array $patterns = [];

    /** @var int Number of selected lines in the current file. */
    private int $count = 0;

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
     * Parse the arguments and search all files.
     *
     * @return void
     */
    private function execute(): void {
        $cmd = $this->cmd;
        // Context may be given as -3.
        foreach ($cmd->args as $i => $arg) {
            if ($arg === '--') {
                break;
            }
            if (preg_match('/^-\d+$/D', $arg) && !preg_match('/^-[a-zA-Z]*[efmABC]$/D', $cmd->args[$i - 1] ?? '')) {
                $cmd->args[$i] = '-C' . substr($arg, 1);
            }
        }
        $cmd->parse_options('EFGPivclLnoqswxrRhHUZe:f:m:A:B:C:aIy1:2:3:', ['extended-regexp' => 'E', 'fixed-strings' => 'F',
            'basic-regexp' => 'G', 'perl-regexp' => 'P', 'ignore-case' => 'i', 'invert-match' => 'v', 'count' => 'c',
            'files-with-matches' => 'l', 'files-without-match' => 'L', 'line-number' => 'n', 'only-matching' => 'o',
            'quiet' => 'q', 'silent' => 'q', 'no-messages' => 's', 'word-regexp' => 'w', 'line-regexp' => 'x',
            'recursive' => 'r', 'no-filename' => 'h', 'with-filename' => 'H', 'regexp' => 'e', 'file' => 'f',
            'max-count' => 'm', 'after-context' => 'A', 'before-context' => 'B', 'context' => 'C', 'text' => 'a',
            'color' => 'y', 'colour' => 'y', 'include' => '1', 'exclude' => '2', 'exclude-dir' => '3'], 2);
        $this->compile_patterns();
        $recursive = $cmd->has('rR');
        $operands = $cmd->args ?: [$recursive ? '.' : '-'];
        $files = [];
        foreach ($operands as $name) {
            $path = $cmd->fs->resolve($name);
            if ($name !== '-' && $recursive && $cmd->fs->is_dir($path)) {
                array_push($files, ...$this->tree($path, $cmd->args ? rtrim($name, '/') . '/' : ''));
            } else {
                $files[] = $name;
            }
        }
        $named = $cmd->has('H') || (!$cmd->has('h') && (count($operands) > 1 || $recursive));
        $selected = false;
        foreach ($files as $file) {
            $text = $this->read($file);
            if ($text === null) {
                continue;
            }
            $this->search($text, $file === '-' ? '(standard input)' : $file, $named);
            $selected = $selected || ($this->count > 0) !== $cmd->has('L');
            if ($selected && $cmd->has('q')) {
                $cmd->status = 0;
                return;
            }
        }
        $cmd->status = $cmd->status ?: ($selected ? 0 : 1);
    }

    /**
     * Compile the patterns given as operand, with -e or in a file.
     *
     * @return void
     * @throws shell_error When there is no pattern or one is invalid.
     */
    private function compile_patterns(): void {
        $cmd = $this->cmd;
        $sources = $cmd->values('e');
        foreach ($cmd->values('f') as $file) {
            $text = $cmd->read($file, '%1$s: %2$s', 2);
            if ($text === null) {
                throw new shell_error('no pattern file', 2);
            }
            $cmd->shell->check_time();
            array_push($sources, ...command::lines($text));
        }
        if (!$cmd->has('ef')) {
            if (!$cmd->args) {
                throw new shell_error("usage: grep [OPTION]... PATTERNS [FILE]...", 2);
            }
            $sources[] = array_shift($cmd->args);
        }
        $flags = $cmd->has('E') || $cmd->name === 'egrep' ? regex::EXTENDED : 0;
        $flags = $cmd->has('P') ? regex::PERL : $flags;
        $flags = $cmd->has('F') || $cmd->name === 'fgrep' ? regex::FIXED : $flags;
        $flags |= $cmd->has('iy') && $cmd->has('i') ? regex::ICASE : 0;
        $flags |= $cmd->has('w') ? regex::WORD : 0;
        $flags |= $cmd->has('x') ? regex::LINE : 0;
        foreach ($sources as $source) {
            foreach (explode("\n", $source) as $pattern) {
                try {
                    $this->patterns[] = new regex($pattern, $flags);
                } catch (shell_error $e) {
                    throw new shell_error($e->getMessage(), 2);
                }
            }
        }
    }

    /**
     * Files below a directory that pass --include, --exclude and --exclude-dir.
     *
     * @param string $dir Normalised path.
     * @param string $prefix Text shown before the relative path.
     * @return string[]
     */
    private function tree(string $dir, string $prefix): array {
        $matches = function (string $letter, string $name): bool {
            foreach ($this->cmd->values($letter) as $glob) {
                if (@preg_match(interpreter::glob_regex($glob), $name) === 1) {
                    return true;
                }
            }
            return false;
        };
        $files = [];
        $skipped = [];
        foreach ($this->cmd->fs->walk($dir) as $path) {
            $name = filesystem::basename($path);
            if (isset($skipped[filesystem::dirname($path)])) {
                $skipped[$path] = true;
                continue;
            }
            if ($this->cmd->fs->is_dir($path)) {
                if ($matches('3', $name)) {
                    $skipped[$path] = true;
                }
                continue;
            }
            if (!$matches('2', $name) && (!$this->cmd->has('1') || $matches('1', $name))) {
                $files[] = $prefix . ltrim(substr($path, strlen($dir)), '/');
            }
        }
        return $files;
    }

    /**
     * Read a file, honouring -s.
     *
     * @param string $file
     * @return string|null
     */
    private function read(string $file): ?string {
        if (!$this->cmd->has('s')) {
            return $this->cmd->read($file, '%1$s: %2$s', 2);
        }
        try {
            return $file === '-' ? $this->cmd->stdin->read_all() : $this->cmd->fs->read($this->cmd->fs->resolve($file), $file);
        } catch (shell_error $e) {
            $this->cmd->status = 2;
            return null;
        }
    }

    /**
     * Search one text and print what the options ask for.
     *
     * @param string $text
     * @param string $name Name to show.
     * @param bool $named Whether to print the name before each line.
     * @return void
     */
    private function search(string $text, string $name, bool $named): void {
        $cmd = $this->cmd;
        $this->count = 0;
        $limit = $cmd->number('m', PHP_INT_MAX, 'max count', 2);
        $context = $cmd->number('C', 0, 'context length argument', 2);
        $before = $cmd->number('B', $context, 'context length argument', 2);
        $after = $cmd->number('A', $context, 'context length argument', 2);
        $quiet = $cmd->has('qclL');
        $lines = command::lines($text);
        $printed = -1;
        $until = -1;
        foreach ($lines as $i => $line) {
            $cmd->pulse();
            if ($this->count >= $limit && $i > $until) {
                break;
            }
            $hit = $this->count < $limit && $this->matches($line) !== $cmd->has('v');
            if (!$hit) {
                if ($i <= $until && !$quiet) {
                    $this->print_line($line, $i, $name, $named, '-');
                    $printed = $i;
                }
                continue;
            }
            $this->count++;
            if ($quiet) {
                if (!$cmd->has('c')) {
                    break;
                }
                continue;
            }
            $start = max($printed + 1, $i - $before);
            if (($before || $after) && $printed >= 0 && $start > $printed + 1) {
                $cmd->out("--\n");
            }
            for ($j = $start; $j < $i; $j++) {
                $this->print_line($lines[$j], $j, $name, $named, '-');
            }
            $this->print_line($line, $i, $name, $named, ':');
            $printed = $i;
            $until = $i + $after;
        }
        if ($cmd->has('q')) {
            return;
        }
        if ($cmd->has('lL')) {
            $cmd->out(($this->count > 0) === $cmd->has('l') ? $name . "\n" : '');
        } else if ($cmd->has('c')) {
            $cmd->out(($named ? $name . ':' : '') . $this->count . "\n");
        }
    }

    /**
     * Whether any pattern matches a line.
     *
     * @param string $line
     * @return bool
     */
    private function matches(string $line): bool {
        foreach ($this->patterns as $pattern) {
            if ($pattern->test($line)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Print a selected or context line, or its matching parts with -o.
     *
     * @param string $line
     * @param int $index Zero-based line number.
     * @param string $name
     * @param bool $named
     * @param string $mark ":" for selected lines, "-" for context.
     * @return void
     */
    private function print_line(string $line, int $index, string $name, bool $named, string $mark): void {
        $prefix = ($named ? $name . $mark : '') . ($this->cmd->has('n') ? ($index + 1) . $mark : '');
        if (!$this->cmd->has('o')) {
            $this->cmd->out($prefix . $line . "\n");
            return;
        }
        if ($mark === '-' || $this->cmd->has('v')) {
            return;
        }
        $line = regex::valid_utf8($line);
        $offset = 0;
        while (true) {
            $best = null;
            foreach ($this->patterns as $pattern) {
                foreach ($pattern->matches_from($line, $offset) as $m) {
                    if ($m[1] === 0) {
                        continue;
                    }
                    if ($best === null || $m[0] < $best[0] || ($m[0] === $best[0] && $m[1] > $best[1])) {
                        $best = $m;
                    }
                    break;
                }
            }
            if ($best === null) {
                return;
            }
            $this->cmd->out($prefix . substr($line, $best[0], $best[1]) . "\n");
            $offset = $best[0] + $best[1];
        }
    }
}
