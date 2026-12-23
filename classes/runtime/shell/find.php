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
 * The find utility: tests, operators and the actions print, printf, delete, exec and prune.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class find {
    /** @var int Largest number of arguments that make up an expression. */
    private const MAX_TOKENS = 10000;

    /** @var string[] Tokens of the expression. */
    private array $tokens = [];

    /** @var int Current token. */
    private int $pos = 0;

    /** @var bool Whether the expression has an action, so nothing is printed by default. */
    private bool $hasaction = false;

    /** @var bool Set by -prune to skip the current directory's contents. */
    private bool $pruned = false;

    /** @var int Greatest depth to visit. */
    private int $maxdepth = PHP_INT_MAX;

    /** @var int Smallest depth to test. */
    private int $mindepth = 0;

    /** @var bool Visit contents before the directory itself. */
    private bool $depthfirst = false;

    /** @var array Collected paths for "-exec ... +", keyed by token position. */
    private array $batches = [];

    /** @var bool Whether -quit was reached. */
    private bool $stopped = false;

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
     * Parse the arguments and walk all starting points.
     *
     * @return void
     */
    private function execute(): void {
        $args = $this->cmd->args;
        $roots = [];
        while ($args && !preg_match('/^(-.|[()!]$)/', $args[0])) {
            $roots[] = array_shift($args);
        }
        if (count($args) > self::MAX_TOKENS) {
            throw new limit_error('find expression is too long');
        }
        $this->tokens = $args;
        $expression = $this->tokens ? $this->parse_or() : ['true'];
        if ($this->pos < count($this->tokens)) {
            throw new shell_error('paths must precede expression: \'' . $this->tokens[$this->pos] . "'");
        }
        foreach ($roots ?: ['.'] as $root) {
            $path = $this->cmd->fs->resolve($root);
            if (!$this->cmd->fs->exists($path) || $this->cmd->fs->is_blocked($path)) {
                $this->cmd->error("'" . $root . "': " . ($this->cmd->fs->is_blocked($path) ? 'Permission denied'
                    : 'No such file or directory'));
                continue;
            }
            $this->visit($path, $root, 0, $expression);
        }
        foreach ($this->batches as [$argv, $paths]) {
            $this->execute_command(array_merge($argv, $paths));
        }
    }

    /**
     * Test one path and descend into it.
     *
     * @param string $path Normalised path.
     * @param string $shown Path as printed.
     * @param int $depth
     * @param array $expression
     * @return void
     */
    private function visit(string $path, string $shown, int $depth, array $expression): void {
        if ($this->stopped) {
            return;
        }
        $this->cmd->pulse();
        $node = $this->cmd->fs->get($path);
        $isdir = $node['type'] === 'dir';
        $this->pruned = false;
        $test = function () use ($path, $shown, $depth, $expression): void {
            if ($depth >= $this->mindepth && $this->evaluate($expression, $path, $shown, $depth) && !$this->hasaction) {
                $this->cmd->out($shown . "\n");
            }
        };
        if (!$this->depthfirst) {
            $test();
        }
        if ($isdir && !$this->pruned && !$this->stopped && $depth < $this->maxdepth && $this->cmd->fs->exists($path)) {
            if (!$this->cmd->fs->can($node, 'r')) {
                $this->cmd->error("'" . $shown . "': Permission denied");
            } else {
                foreach ($this->cmd->fs->list($path) as $name) {
                    $this->visit(filesystem::normalize($name, $path), rtrim($shown, '/') . '/' . $name, $depth + 1, $expression);
                }
            }
        }
        if ($this->depthfirst) {
            $test();
        }
    }

    /**
     * Parse alternatives joined by -o.
     *
     * @return array
     */
    private function parse_or(): array {
        $left = $this->parse_and();
        while (in_array($this->tokens[$this->pos] ?? '', ['-o', '-or'], true)) {
            $this->pos++;
            $left = ['or', $left, $this->parse_and()];
        }
        return $left;
    }

    /**
     * Parse tests joined by -a or nothing.
     *
     * @return array
     */
    private function parse_and(): array {
        $left = $this->parse_primary();
        while (isset($this->tokens[$this->pos]) && !in_array($this->tokens[$this->pos], ['-o', '-or', ')'], true)) {
            if (in_array($this->tokens[$this->pos], ['-a', '-and'], true)) {
                $this->pos++;
            }
            $left = ['and', $left, $this->parse_primary()];
        }
        return $left;
    }

    /**
     * Parse one test, action or parenthesised expression.
     *
     * @return array
     * @throws shell_error On unknown predicates and invalid arguments.
     */
    private function parse_primary(): array {
        $token = $this->tokens[$this->pos++] ?? throw new shell_error('expected an expression');
        switch ($token) {
            case '!':
            case '-not':
                return ['not', $this->parse_primary()];
            case '(':
                $inner = $this->parse_or();
                if (($this->tokens[$this->pos++] ?? '') !== ')') {
                    throw new shell_error("invalid expression; expected to find a ')'");
                }
                return $inner;
            case '-depth':
                $this->depthfirst = true;
                return ['true'];
            case '-true':
            case '-false':
            case '-empty':
            case '-readable':
            case '-writable':
            case '-executable':
            case '-prune':
                return [substr($token, 1)];
            case '-print':
            case '-print0':
            case '-ls':
            case '-delete':
            case '-quit':
                $this->hasaction = true;
                $this->depthfirst = $this->depthfirst || $token === '-delete';
                return [substr($token, 1)];
            case '-exec':
            case '-execdir':
                return $this->parse_exec();
        }
        $argument = $this->tokens[$this->pos] ?? null;
        $known = ['-name', '-iname', '-path', '-wholename', '-ipath', '-regex', '-type', '-user', '-group', '-size', '-perm',
            '-maxdepth', '-mindepth', '-printf'];
        if (!in_array($token, $known, true)) {
            throw new shell_error(str_starts_with($token, '-') ? "unknown predicate '" . $token . "'"
                : 'paths must precede expression: \'' . $token . "'");
        }
        if ($argument === null) {
            throw new shell_error("missing argument to '" . $token . "'");
        }
        $this->pos++;
        return $this->with_argument($token, $argument);
    }

    /**
     * Build the node of a predicate that takes an argument.
     *
     * @param string $token
     * @param string $argument
     * @return array
     * @throws shell_error When the argument is invalid.
     */
    private function with_argument(string $token, string $argument): array {
        switch ($token) {
            case '-maxdepth':
            case '-mindepth':
                if (!ctype_digit($argument)) {
                    throw new shell_error('Expected a positive decimal integer argument to ' . $token . ", but got '" . $argument
                        . "'");
                }
                $this->{substr($token, 1)} = (int)$argument;
                return ['true'];
            case '-type':
                if (!preg_match('/^[fdlbcps](,[fdlbcps])*$/', $argument)) {
                    throw new shell_error('Unknown argument to -type: ' . $argument);
                }
                return ['type', explode(',', $argument)];
            case '-size':
                if (!preg_match('/^([-+]?)(\d{1,12})([bcwkMG]?)$/', $argument, $m)) {
                    throw new shell_error("Invalid argument '" . $argument . "' to -size");
                }
                $units = ['' => 512, 'b' => 512, 'c' => 1, 'w' => 2, 'k' => 1024, 'M' => 1048576, 'G' => 1073741824];
                return ['size', $m[1], (int)$m[2], $units[$m[3]]];
            case '-perm':
                if (!preg_match('/^([-\/]?)([0-7]{1,4}|[ugoa]*[-+=][rwxst]+(,[ugoa]*[-+=][rwxst]+)*)$/', $argument, $m)) {
                    throw new shell_error("invalid mode '" . $argument . "'");
                }
                return ['perm', $m[1], file_utilities::apply_mode($m[2], ['type' => 'file', 'mode' => 0])];
            case '-regex':
                return ['regex', new regex($argument, regex::LINE)];
            case '-printf':
                $this->hasaction = true;
                return ['printf', $argument];
            case '-user':
            case '-group':
                return ['meta', $token === '-user' ? 'owner' : 'group', $argument];
        }
        $icase = str_starts_with($token, '-i');
        $pattern = interpreter::glob_regex($argument) . ($icase ? 'i' : '');
        return [str_ends_with($token, 'name') && $token !== '-wholename' ? 'name' : 'path', $pattern];
    }

    /**
     * Parse the command of -exec up to ; or +.
     *
     * @return array
     * @throws shell_error When the terminator is missing.
     */
    private function parse_exec(): array {
        $this->hasaction = true;
        $start = $this->pos;
        $argv = [];
        while (isset($this->tokens[$this->pos])) {
            $token = $this->tokens[$this->pos++];
            if ($token === ';' && $argv) {
                return ['exec', $argv];
            }
            if ($token === '+' && count($argv) > 1 && end($argv) === '{}') {
                array_pop($argv);
                return ['batch', $argv, $start];
            }
            $argv[] = $token;
        }
        throw new shell_error("missing argument to '-exec'");
    }

    /**
     * Evaluate an expression for one path.
     *
     * @param array $e
     * @param string $path
     * @param string $shown
     * @param int $depth
     * @return bool
     */
    private function evaluate(array $e, string $path, string $shown, int $depth): bool {
        switch ($e[0]) {
            case 'or':
                return $this->evaluate($e[1], $path, $shown, $depth) || $this->evaluate($e[2], $path, $shown, $depth);
            case 'and':
                return $this->evaluate($e[1], $path, $shown, $depth) && $this->evaluate($e[2], $path, $shown, $depth);
            case 'not':
                return !$this->evaluate($e[1], $path, $shown, $depth);
        }
        $fs = $this->cmd->fs;
        $node = $fs->get($path);
        if ($node === null) {
            return false;
        }
        switch ($e[0]) {
            case 'true':
                return true;
            case 'name':
                return @preg_match($e[1], filesystem::basename($fs->resolve($shown === '.' ? '/.' : $shown)) === '/'
                    ? $shown : filesystem::basename($path)) === 1;
            case 'path':
                return @preg_match($e[1], $shown) === 1;
            case 'regex':
                return $e[1]->test($shown);
            case 'type':
                return in_array($node['type'][0], $e[1], true);
            case 'meta':
                return $node[$e[1]] === $e[2];
            case 'empty':
                return $node['type'] === 'dir' ? !$fs->list($path) : $node['content'] === '';
            case 'readable':
            case 'writable':
            case 'executable':
                return $fs->can($node, ['readable' => 'r', 'writable' => 'w', 'executable' => 'x'][$e[0]]);
            case 'size':
                $size = (int)ceil(file_utilities::size($node) / $e[3]);
                return $e[1] === '+' ? $size > $e[2] : ($e[1] === '-' ? $size < $e[2] : $size === $e[2]);
            case 'perm':
                $bits = $node['mode'] & $e[2];
                return $e[1] === '-' ? $bits === $e[2] : ($e[1] === '/' ? $bits !== 0 || $e[2] === 0 : $node['mode'] === $e[2]);
        }
        return $this->act($e, $node, $path, $shown, $depth);
    }

    /**
     * Perform an action for one path.
     *
     * @param array $e
     * @param array $node
     * @param string $path
     * @param string $shown
     * @param int $depth
     * @return bool
     */
    private function act(array $e, array $node, string $path, string $shown, int $depth): bool {
        switch ($e[0]) {
            case 'prune':
                $this->pruned = true;
                return true;
            case 'quit':
                $this->stopped = true;
                return true;
            case 'print':
            case 'print0':
                $this->cmd->out($shown . ($e[0] === 'print' ? "\n" : "\0"));
                return true;
            case 'ls':
                return $this->execute_command(['ls', '-ld', $shown]) === 0;
            case 'printf':
                $slash = strrpos($shown, '/');
                $values = ['%p' => $shown, '%f' => $slash === false ? $shown : (substr($shown, $slash + 1) ?: '/'),
                    '%h' => $slash === false ? '.' : substr($shown, 0, $slash), '%s' => (string)file_utilities::size($node),
                    '%m' => decoct($node['mode']), '%M' => filesystem::mode_string($node), '%u' => $node['owner'],
                    '%g' => $node['group'], '%d' => (string)$depth, '%y' => $node['type'][0], '%%' => '%'];
                $this->cmd->out(strtr(format::escapes($e[1], false)[0], $values));
                return true;
            case 'delete':
                if ($path === $this->cmd->fs->cwd) {
                    return true;
                }
                try {
                    if ($node['type'] === 'dir') {
                        $this->cmd->fs->rmdir($path, $shown);
                    } else {
                        $this->cmd->fs->remove($path, false, $shown);
                    }
                    return true;
                } catch (shell_error $err) {
                    $reason = (string)preg_replace('/^.*: /s', '', $err->getMessage());
                    $this->cmd->error("cannot delete '" . $shown . "': " . $reason);
                    return false;
                }
            case 'exec':
                return $this->execute_command(array_map(fn($arg): string => str_replace('{}', $shown, $arg), $e[1])) === 0;
            case 'batch':
                $this->batches[$e[2]] ??= [$e[1], []];
                $this->batches[$e[2]][1][] = $shown;
                return true;
        }
        return false;
    }

    /**
     * Run a command for -exec and pass on its output.
     *
     * @param string[] $argv
     * @return int Exit status.
     */
    private function execute_command(array $argv): int {
        $this->cmd->shell->tick();
        [$chunks, $status] = $this->cmd->shell->call($argv);
        foreach ($chunks as [$fd, $text]) {
            $this->cmd->emit($fd, $text);
        }
        return $status;
    }
}
