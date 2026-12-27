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
 * Executes parsed shell scripts against a virtual filesystem.
 *
 * Execution is deterministic and bounded: every command counts against a step budget, output is capped
 * and a wall-clock deadline stops runaway loops. amd/src/shell/interpreter.js mirrors this class line by line.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class interpreter {
    /** @var int Maximum number of commands one run may execute. */
    public const MAX_STEPS = 20000;

    /** @var int Maximum size of any stream in bytes. */
    public const MAX_OUTPUT = 2097152;

    /** @var int Maximum nesting of scripts and command substitutions. */
    public const MAX_DEPTH = 16;

    /** @var int Largest amount of memory one run may add, in bytes. */
    public const MAX_MEMORY = 134217728;

    /** @var int Largest number of arguments that the words of a command may expand to. */
    public const MAX_FIELDS = 100000;

    /** @var string[] Builtins handled by the interpreter itself. */
    public const BUILTINS = ['cd', 'pwd', 'echo', 'printf', 'export', 'unset', 'true', 'false', 'test', '[', 'exit',
        'sh', 'bash', 'source', '.', 'clear', 'history', 'help', 'whoami', 'id', 'hostname', 'sudo', 'env', 'which',
        'type', 'read', ':', 'break', 'continue', 'shift', 'sleep'];

    /** @var filesystem The virtual filesystem. */
    public filesystem $fs;

    /** @var array<string, string> Shell variables. */
    public array $vars = [];

    /** @var array<string, bool> Names of the exported variables. */
    private array $exported = [];

    /** @var bool Whether a command substitution ran since the flag was reset. */
    private bool $substituted = false;

    /** @var string Error output of command substitutions that was not shown yet. */
    private string $pending = '';

    /** @var string[] Positional parameters ($1...). */
    private array $positional = [];

    /** @var int Exit status of the last command. */
    private int $status = 0;

    /** @var int Executed steps. */
    private int $steps = 0;

    /** @var float Deadline (hrtime seconds). */
    private float $deadline;

    /** @var int Memory usage at which a run is stopped, in bytes. */
    private int $ceiling = PHP_INT_MAX;

    /** @var int Current nesting depth. */
    private int $depth = 0;

    /** @var bool Whether sudo may be used. */
    public bool $sudo = false;

    /** @var bool Set when the clear command ran (the terminal clears its screen). */
    public bool $clear = false;

    /** @var bool Exit was requested. */
    private bool $exiting = false;

    /** @var int Number of enclosing loops break or continue still has to leave. */
    private int $jump = 0;

    /** @var bool Whether the pending jump is a continue. */
    private bool $continue = false;

    /** @var string Name of the running script ($0). */
    private string $scriptname = 'bash';

    /**
     * Create an interpreter.
     *
     * @param filesystem $fs
     * @param float $timelimit Seconds per run.
     */
    public function __construct(
        filesystem $fs,
        /** @var float Seconds per run. */
        private readonly float $timelimit = 2.0
    ) {
        $this->fs = $fs;
        $this->deadline = 0.0;
    }

    /**
     * Run a script and collect its output.
     *
     * @param string $script
     * @return array stdout, stderr, output (interleaved as the terminal shows it), exit, clear, cwd.
     */
    public function run(string $script): array {
        $this->deadline = hrtime(true) / 1e9 + $this->timelimit;
        $this->ceiling = memory_get_usage() + self::memory_allowance();
        $this->steps = 0;
        $this->clear = false;
        $this->exiting = false;
        $this->jump = 0;
        $this->depth = 0;
        $this->pending = '';
        $chunks = [];
        try {
            $ast = parser::parse($script);
            $chunks = $this->exec_list($ast, new input(''));
        } catch (limit_error $e) {
            $chunks[] = [2, 'sandbox: ' . $e->getMessage() . "\n"];
            $this->status = 124;
        } catch (shell_error $e) {
            $chunks[] = [2, 'bash: ' . $e->getMessage() . "\n"];
            $this->status = 2;
        }
        $chunks[] = [2, $this->pending];
        return ['stdout' => self::stream($chunks, 1), 'stderr' => self::stream($chunks, 2),
            'output' => implode('', array_column($chunks, 1)), 'exit' => $this->status, 'clear' => $this->clear,
            'cwd' => $this->fs->cwd];
    }

    /**
     * Memory a run may add: at most half of what PHP has left, so that no single step can exceed the PHP limit.
     *
     * @return int Bytes.
     */
    private static function memory_allowance(): int {
        if (!preg_match('/^(\d+)([KMG]?)/i', (string)ini_get('memory_limit'), $m)) {
            return self::MAX_MEMORY;
        }
        $limit = (int)$m[1] * ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper($m[2])];
        return max(0, min(self::MAX_MEMORY, intdiv($limit - memory_get_usage(), 2)));
    }

    /**
     * Concatenate the chunks of one stream.
     *
     * @param array $chunks List of [fd, text].
     * @param int $fd 1 for stdout, 2 for stderr.
     * @return string
     */
    private static function stream(array $chunks, int $fd): string {
        $out = '';
        foreach ($chunks as [$f, $text]) {
            if ($f === $fd) {
                $out .= $text;
            }
        }
        return $out;
    }

    /**
     * Count one step and enforce the limits.
     *
     * @return void
     * @throws limit_error
     */
    public function tick(): void {
        $this->steps++;
        if ($this->steps > self::MAX_STEPS) {
            throw new limit_error('execution limit reached (too many commands)');
        }
        $this->check_time();
    }

    /**
     * Check the deadline from long-running utilities.
     *
     * @return void
     * @throws limit_error
     */
    public function check_time(): void {
        if (hrtime(true) / 1e9 > $this->deadline) {
            throw new limit_error('execution time limit reached');
        }
        if (memory_get_usage() > $this->ceiling) {
            throw new limit_error('memory limit reached');
        }
    }

    /**
     * Execute a list node.
     *
     * @param array $list
     * @param input $stdin
     * @return array Output chunks.
     */
    private function exec_list(array $list, input $stdin): array {
        $output = new output();
        foreach ($list['items'] as $item) {
            if ($this->exiting || $this->jump > 0) {
                break;
            }
            $output->add($this->exec_andor($item, $stdin));
        }
        return $output->chunks;
    }

    /**
     * Execute an and-or node.
     *
     * @param array $node
     * @param input $stdin
     * @return array Output chunks.
     */
    private function exec_andor(array $node, input $stdin): array {
        $chunks = $this->exec_pipeline($node['first'], $stdin);
        foreach ($node['rest'] as [$op, $pipeline]) {
            if ($this->exiting || $this->jump > 0) {
                break;
            }
            if (($op === '&&' && $this->status === 0) || ($op === '||' && $this->status !== 0)) {
                array_push($chunks, ...$this->exec_pipeline($pipeline, $stdin));
            }
        }
        return $chunks;
    }

    /**
     * Execute a pipeline, feeding each stdout to the next command.
     *
     * @param array $node
     * @param input $stdin
     * @return array Output chunks.
     */
    private function exec_pipeline(array $node, input $stdin): array {
        $chunks = [];
        $count = count($node['commands']);
        if ($count === 1) {
            $chunks = $this->exec_command($node['commands'][0], $stdin);
        } else {
            $data = $stdin;
            foreach ($node['commands'] as $i => $command) {
                // Every part of a pipeline runs in its own subshell, so variables and cd do not leak out.
                $result = $this->in_subshell(fn(): array => $this->exec_command($command, $data));
                if ($i === $count - 1) {
                    array_push($chunks, ...$result);
                    break;
                }
                $data = new input(self::stream($result, 1));
                array_push($chunks, ...array_values(array_filter($result, fn($chunk): bool => $chunk[0] === 2)));
            }
        }
        if ($node['negate']) {
            $this->status = $this->status === 0 ? 1 : 0;
        }
        return $chunks;
    }

    /**
     * Run a callable and restore variables, working directory, parameters and pending jumps afterwards.
     *
     * @param callable $run
     * @return array Output chunks.
     */
    private function in_subshell(callable $run): array {
        $saved = [$this->vars, $this->exported, $this->fs->cwd, $this->positional, $this->scriptname];
        try {
            return $run();
        } finally {
            [$this->vars, $this->exported, $this->fs->cwd, $this->positional, $this->scriptname] = $saved;
            $this->exiting = false;
            $this->jump = 0;
        }
    }

    /**
     * Run a callable as a new process, which sees only the exported variables.
     *
     * @param callable $run Returns output chunks.
     * @return array Output chunks.
     */
    private function in_process(callable $run): array {
        return $this->in_subshell(function () use ($run): array {
            $this->vars = array_intersect_key($this->vars, $this->exported);
            return $run();
        });
    }

    /**
     * Whether a loop has to stop after its body, taking break, continue and exit into account.
     *
     * @return bool
     */
    private function loop_stops(): bool {
        if ($this->exiting) {
            return true;
        }
        if ($this->jump === 0) {
            return false;
        }
        $this->jump--;
        return $this->jump > 0 || !$this->continue;
    }

    /**
     * Execute any command node with its redirections.
     *
     * @param array $node
     * @param input $stdin
     * @return array Output chunks.
     */
    private function exec_command(array $node, input $stdin): array {
        $this->tick();
        try {
            if ($node['type'] === 'simple') {
                return $this->exec_simple($node, $stdin);
            }
            return $this->with_redirects($node['redirects'], $stdin, function (input $in) use ($node): array {
                return $this->exec_compound($node, $in);
            });
        } catch (limit_error $e) {
            throw $e;
        } catch (shell_error $e) {
            $this->status = 1;
            $this->exiting = $this->exiting || $e instanceof expansion_error;
            return [[2, 'bash: ' . $e->getMessage() . "\n"]];
        }
    }

    /**
     * Execute a compound command.
     *
     * @param array $node
     * @param input $stdin
     * @return array Output chunks.
     */
    private function exec_compound(array $node, input $stdin): array {
        $output = new output();
        switch ($node['type']) {
            case 'if':
                foreach ($node['branches'] as [$cond, $body]) {
                    $output->add($this->exec_list($cond, $stdin));
                    if ($this->status === 0) {
                        $output->add($this->exec_list($body, $stdin));
                        return $output->chunks;
                    }
                }
                if ($node['else'] !== null) {
                    $output->add($this->exec_list($node['else'], $stdin));
                    return $output->chunks;
                }
                $this->status = 0;
                return $output->chunks;
            case 'for':
                $items = [];
                if ($node['words'] === null) {
                    $items = $this->positional;
                } else {
                    foreach ($node['words'] as $word) {
                        array_push($items, ...$this->expand_word($word));
                    }
                }
                $this->status = 0;
                foreach ($items as $item) {
                    $this->tick();
                    $this->vars[$node['var']] = $item;
                    $output->add($this->exec_list($node['body'], $stdin));
                    if ($this->loop_stops()) {
                        break;
                    }
                }
                return $output->chunks;
            case 'while':
                $last = 0;
                while (true) {
                    $this->tick();
                    $output->add($this->exec_list($node['cond'], $stdin));
                    if ($this->exiting) {
                        return $output->chunks;
                    }
                    $ok = $this->status === 0;
                    if ($node['until'] ? $ok : !$ok) {
                        break;
                    }
                    $output->add($this->exec_list($node['body'], $stdin));
                    $last = $this->status;
                    if ($this->loop_stops()) {
                        break;
                    }
                }
                $this->status = $last;
                return $output->chunks;
            case 'group':
                return $this->exec_list($node['body'], $stdin);
            case 'subshell':
                return $this->in_subshell(fn(): array => $this->exec_list($node['body'], $stdin));
        }
        return [];
    }

    /**
     * Execute a simple command.
     *
     * @param array $node
     * @param input $stdin
     * @return array Output chunks.
     */
    private function exec_simple(array $node, input $stdin): array {
        $argv = [];
        foreach ($node['words'] as $word) {
            array_push($argv, ...$this->expand_word($word));
        }
        if (!$argv) {
            // The status is that of the last command substitution, if there is one.
            $this->substituted = false;
            foreach ($node['assigns'] as $assign) {
                $this->vars[$assign['name']] = $this->expand_string($assign['value']);
            }
            $this->status = $this->substituted ? $this->status : 0;
            if ($node['redirects']) {
                return $this->with_redirects($node['redirects'], $stdin, fn(input $in): array => []);
            }
            return [];
        }
        // VAR=value cmd sets the variable for this command only.
        $saved = [];
        foreach ($node['assigns'] as $assign) {
            $value = $this->expand_string($assign['value']);
            $saved[$assign['name']] ??= [$this->vars[$assign['name']] ?? null, isset($this->exported[$assign['name']])];
            $this->vars[$assign['name']] = $value;
            $this->exported[$assign['name']] = true;
        }
        try {
            $errors = $this->pending;
            $this->pending = '';
            $chunks = $this->with_redirects($node['redirects'], $stdin, function (input $in) use ($argv): array {
                return $this->invoke($argv, $in);
            });
            return $errors === '' ? $chunks : array_merge([[2, $errors]], $chunks);
        } finally {
            foreach ($saved as $name => [$value, $exported]) {
                if (!$exported) {
                    unset($this->exported[$name]);
                }
                if ($value === null) {
                    unset($this->vars[$name]);
                } else {
                    $this->vars[$name] = $value;
                }
            }
        }
    }

    /**
     * Apply redirections around a callable that produces output chunks.
     *
     * @param array $redirects
     * @param input $stdin
     * @param callable $run
     * @return array Output chunks.
     */
    private function with_redirects(array $redirects, input $stdin, callable $run): array {
        // Where each descriptor points: 1 or 2 for the original streams, or a path.
        $targets = [1 => 1, 2 => 2];
        foreach ($redirects as $redirect) {
            $op = $redirect['op'];
            if ($op === '2>&1') {
                $targets[2] = $targets[1];
                continue;
            }
            if ($op === '>&2') {
                $targets[1] = $targets[2];
                continue;
            }
            if ($op === '<<<') {
                $stdin = new input($this->expand_string($redirect['target']) . "\n");
                continue;
            }
            $words = $this->expand_word($redirect['target']);
            if (count($words) !== 1) {
                throw new shell_error($this->display_word($redirect['target']) . ': ambiguous redirect');
            }
            $target = $words[0];
            $path = $this->fs->resolve($target);
            if ($op === '<') {
                $stdin = new input($this->fs->read($path, $target));
                continue;
            }
            // Like a real shell, the file is created or truncated before the command runs.
            $append = str_ends_with($op, '>>');
            $this->fs->write($path, '', $append, $target);
            if ($op[0] !== '2') {
                $targets[1] = $path;
            }
            if ($op[0] !== '>') {
                $targets[2] = $path;
            }
        }
        $chunks = $run($stdin);
        if ($targets === [1 => 1, 2 => 2]) {
            return $chunks;
        }
        $kept = [];
        $files = [];
        foreach ($chunks as [$fd, $text]) {
            if (is_int($targets[$fd])) {
                $kept[] = [$targets[$fd], $text];
            } else {
                $files[$targets[$fd]] = ($files[$targets[$fd]] ?? '') . $text;
            }
        }
        foreach ($files as $path => $text) {
            $this->fs->append((string)$path, $text);
        }
        return $kept;
    }

    /**
     * Run a command by name: builtin, utility or script file.
     *
     * @param string[] $argv
     * @param input $stdin
     * @return array Output chunks.
     */
    public function invoke(array $argv, input $stdin): array {
        $name = $argv[0];
        $args = array_slice($argv, 1);
        try {
            if (in_array($name, self::BUILTINS, true)) {
                $result = $this->builtin($name, $args, $stdin);
            } else if (utilities::has($name)) {
                $command = new command($this, $name, $args, $stdin);
                utilities::run($command);
                $result = $command->chunks;
                $this->status = $command->status;
            } else if (str_contains($name, '/')) {
                $result = $this->in_process(fn(): array => $this->run_file($name, $args, true, $stdin));
            } else {
                $result = [[2, $name . ": command not found\n"]];
                $this->status = 127;
            }
        } catch (limit_error $e) {
            throw $e;
        } catch (shell_error $e) {
            // Keep what the command printed before it failed.
            $result = isset($command) ? $command->chunks : [];
            $result[] = [2, $name . ': ' . $e->getMessage() . "\n"];
            $this->status = $e->getCode() ?: 1;
        }
        $output = new output();
        $output->add($result);
        return $output->chunks;
    }

    /**
     * Run a command on behalf of xargs or find, with empty input and without changing the shell itself.
     *
     * @param string[] $argv
     * @return array [output chunks, exit status]
     */
    public function call(array $argv): array {
        return $this->nested(fn(): array => $this->invoke($argv, new input('')));
    }

    /**
     * Run a script on behalf of awk, without changing the shell itself.
     *
     * @param string $script
     * @param input $stdin
     * @return array [output chunks, exit status]
     */
    public function evaluate(string $script, input $stdin): array {
        return $this->nested(fn(): array => $this->exec_list(parser::parse($script), $stdin));
    }

    /**
     * Run a callable one level deeper in a subshell.
     *
     * @param callable $run
     * @return array [output chunks, exit status]
     */
    private function nested(callable $run): array {
        if ($this->depth >= self::MAX_DEPTH) {
            throw new limit_error('maximum nesting depth reached');
        }
        $this->tick();
        $this->depth++;
        try {
            $chunks = $this->in_subshell($run);
        } finally {
            $this->depth--;
        }
        return [$chunks, $this->status];
    }

    /**
     * Execute a builtin command and set the status.
     *
     * @param string $name
     * @param string[] $args
     * @param input $stdin
     * @return array Output chunks.
     */
    private function builtin(string $name, array $args, input $stdin): array {
        if (in_array($name, ['sh', 'bash', 'source', '.'], true)) {
            if (!$args) {
                if ($name === 'sh' || $name === 'bash') {
                    return $this->in_process(fn(): array => $this->run_script_text($stdin->read_all(), 'bash', [], $stdin));
                }
                $this->status = 2;
                return [[2, $name . ": filename argument required\n"]];
            }
            if (($name === 'sh' || $name === 'bash') && $args[0] === '-c') {
                return $this->in_process(fn(): array => $this->run_script_text(
                    $args[1] ?? '',
                    $args[2] ?? 'bash',
                    array_slice($args, 3),
                    $stdin
                ));
            }
            $run = fn(): array => $this->run_file($args[0], array_slice($args, 1), false, $stdin);
            return $name === 'sh' || $name === 'bash' ? $this->in_process($run) : $run();
        }
        if ($name === 'sudo') {
            if (!$args) {
                $this->status = 1;
                return [[2, "usage: sudo command\n"]];
            }
            if (!$this->sudo) {
                $this->status = 1;
                return [[2, $this->fs->user . " is not in the sudoers file.\n"]];
            }
            $user = $this->fs->user;
            $groups = $this->fs->groups;
            $this->fs->user = 'root';
            $this->fs->groups = ['root'];
            try {
                return $this->invoke($args, $stdin);
            } finally {
                $this->fs->user = $user;
                $this->fs->groups = $groups;
            }
        }
        [$out, $err, $code] = $this->simple_builtin($name, $args, $stdin);
        $this->status = $code;
        return [[2, $err], [1, $out]];
    }

    /**
     * Execute a builtin that does not run other commands.
     *
     * @param string $name
     * @param string[] $args
     * @param input $stdin
     * @return array [stdout, stderr, exit code]
     */
    private function simple_builtin(string $name, array $args, input $stdin): array {
        switch ($name) {
            case 'cd':
                $target = $args[0] ?? $this->fs->home;
                if ($target === '-') {
                    $target = $this->vars['OLDPWD'] ?? $this->fs->cwd;
                }
                $path = $this->fs->resolve($target);
                $node = $this->fs->get($path);
                if ($node === null) {
                    return ['', 'cd: ' . $target . ": No such file or directory\n", 1];
                }
                if ($node['type'] !== 'dir') {
                    return ['', 'cd: ' . $target . ": Not a directory\n", 1];
                }
                if (!$this->fs->can($node, 'x')) {
                    return ['', 'cd: ' . $target . ": Permission denied\n", 1];
                }
                $this->vars['OLDPWD'] = $this->fs->cwd;
                $this->fs->cwd = $path;
                return [($args[0] ?? '') === '-' ? $path . "\n" : '', '', 0];
            case 'pwd':
                return [$this->fs->cwd . "\n", '', 0];
            case 'echo':
                $newline = true;
                $escapes = false;
                while ($args && preg_match('/^-[neE]+$/', $args[0])) {
                    $flag = array_shift($args);
                    $newline = $newline && !str_contains($flag, 'n');
                    if (str_contains($flag, 'e')) {
                        $escapes = true;
                    }
                    if (str_contains($flag, 'E')) {
                        $escapes = false;
                    }
                }
                $text = command::join(' ', $args);
                if ($escapes) {
                    [$text, $stopped] = format::escapes($text, true);
                    if ($stopped) {
                        return [$text, '', 0];
                    }
                }
                return [$text . ($newline ? "\n" : ''), '', 0];
            case 'printf':
                if (($args[0] ?? '') === '--') {
                    array_shift($args);
                }
                if (!$args) {
                    return ['', "printf: usage: printf format [arguments]\n", 2];
                }
                [$fmt] = format::escapes(array_shift($args), false);
                $invalid = [];
                $text = format::sprintf($fmt, $args, true, $invalid);
                $errors = implode('', array_map(fn($arg): string => 'printf: ' . $arg . ": invalid number\n", $invalid));
                return [$text, $errors, $invalid ? 1 : 0];
            case 'export':
                foreach ($args as $arg) {
                    if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=(.*)$/s', $arg, $m)) {
                        $this->vars[$m[1]] = $m[2];
                    }
                    $this->exported[$m[1] ?? $arg] = true;
                }
                return ['', '', 0];
            case 'unset':
                foreach ($args as $arg) {
                    unset($this->vars[$arg], $this->exported[$arg]);
                }
                return ['', '', 0];
            case 'sleep':
                // Waiting would only use up the time limit.
                return $args ? ['', '', 0] : ['', "sleep: missing operand\n", 1];
            case 'true':
            case ':':
                return ['', '', 0];
            case 'break':
            case 'continue':
                $this->jump = max(1, (int)($args[0] ?? 1));
                $this->continue = $name === 'continue';
                return ['', '', 0];
            case 'shift':
                $count = (int)($args[0] ?? 1);
                if ($count < 0 || $count > count($this->positional)) {
                    return ['', '', 1];
                }
                $this->positional = array_slice($this->positional, $count);
                return ['', '', 0];
            case 'false':
                return ['', '', 1];
            case 'test':
            case '[':
                if ($name === '[') {
                    if (end($args) !== ']') {
                        return ['', "[: missing ']'\n", 2];
                    }
                    array_pop($args);
                }
                try {
                    return ['', '', $this->test($args) ? 0 : 1];
                } catch (shell_error $e) {
                    return ['', $name . ': ' . $e->getMessage() . "\n", 2];
                }
            case 'exit':
                $this->exiting = true;
                return ['', '', isset($args[0]) ? ((int)$args[0] & 255) : $this->status];
            case 'clear':
                $this->clear = true;
                return ['', '', 0];
            case 'history':
                // The browser keeps the history; replaying it on the server has no output.
                return ['', '', 0];
            case 'help':
                return [self::help_text(), '', 0];
            case 'whoami':
                return [$this->fs->user . "\n", '', 0];
            case 'id':
                return $this->identity($args);
            case 'hostname':
                return [$this->fs->hostname . "\n", '', 0];
            case 'env':
                $lines = '';
                $vars = $this->environment();
                ksort($vars, SORT_STRING);
                foreach ($vars as $key => $value) {
                    $lines .= $key . '=' . $value . "\n";
                }
                return [$lines, '', 0];
            case 'which':
            case 'type':
                $out = '';
                $code = 0;
                foreach ($args as $arg) {
                    if (in_array($arg, self::BUILTINS, true) && $name === 'type') {
                        $out .= $arg . " is a shell builtin\n";
                    } else if (utilities::has($arg) || in_array($arg, self::BUILTINS, true)) {
                        $out .= ($name === 'type' ? $arg . ' is ' : '') . '/usr/bin/' . $arg . "\n";
                    } else {
                        $code = 1;
                    }
                }
                return [$out, '', $code];
            case 'read':
                return ['', '', $this->read_variables($args, $stdin)];
        }
        return ['', '', 0];
    }

    /**
     * The id builtin.
     *
     * @param string[] $args
     * @return array [stdout, stderr, exit code]
     */
    private function identity(array $args): array {
        $options = ltrim(implode('', array_map(fn($arg): string => ltrim($arg, '-'), $args)));
        if (!preg_match('/^([ugG]?n?|n[ugG])$/D', $options)) {
            return ['', "id: only the options -u, -g, -G and -n are supported\n", 1];
        }
        // The virtual system has no numeric ids; root is 0 and everybody else starts at 1000.
        $number = fn(string $name, int $i): int => $name === 'root' ? 0 : 1000 + $i;
        $groups = $this->fs->groups ?: [$this->fs->user];
        $names = str_contains($options, 'n');
        if (str_contains($options, 'u')) {
            return [($names ? $this->fs->user : $number($this->fs->user, 0)) . "\n", '', 0];
        }
        $ids = array_map($number, $groups, array_keys($groups));
        if (str_contains($options, 'g')) {
            return [($names ? $groups[0] : $ids[0]) . "\n", '', 0];
        }
        if (str_contains($options, 'G')) {
            return [implode(' ', $names ? $groups : $ids) . "\n", '', 0];
        }
        $shown = array_map(fn(int $id, string $name): string => $id . '(' . $name . ')', $ids, $groups);
        return ['uid=' . $number($this->fs->user, 0) . '(' . $this->fs->user . ') gid=' . $shown[0] . ' groups='
            . implode(',', $shown) . "\n", '', 0];
    }

    /**
     * The read builtin: take one line from the input and split it into variables.
     *
     * @param string[] $args
     * @param input $stdin
     * @return int Exit status, 1 at the end of the input.
     */
    private function read_variables(array $args, input $stdin): int {
        $raw = false;
        while ($args && $args[0] !== '' && $args[0][0] === '-') {
            $flag = array_shift($args);
            $raw = $raw || str_contains($flag, 'r');
            if ($flag === '-p') {
                array_shift($args);
            }
        }
        $names = $args ?: ['REPLY'];
        [$line, $complete] = $stdin->read_line();
        if (!$raw) {
            $line = (string)preg_replace('/\\\\(.)/s', '$1', $line);
        }
        $ifs = $this->vars['IFS'] ?? " \t\n";
        if ($args) {
            $line = trim($line, self::blank_part($ifs));
        }
        $fields = [$line];
        if ($ifs !== '' && count($names) > 1) {
            $blank = preg_quote(self::blank_part($ifs), '/');
            $other = preg_quote(str_replace([' ', "\t", "\n"], '', $ifs), '/');
            $space = $blank === '' ? '' : '[' . $blank . ']*';
            $separator = $other === '' ? '[' . $blank . ']+' : $space . '[' . $other . ']' . $space
                . ($blank === '' ? '' : '|[' . $blank . ']+');
            $fields = $line === '' ? [''] : preg_split('/' . $separator . '/', $line, count($names));
        }
        foreach ($names as $i => $varname) {
            $this->vars[$varname] = $fields[$i] ?? '';
        }
        return $complete ? 0 : 1;
    }

    /**
     * Whitespace characters of an IFS value.
     *
     * @param string $ifs
     * @return string
     */
    private static function blank_part(string $ifs): string {
        return (string)preg_replace('/[^ \t\n]/', '', $ifs);
    }

    /**
     * Help text listing the available commands.
     *
     * @return string
     */
    public static function help_text(): string {
        $commands = array_merge(self::BUILTINS, utilities::names());
        sort($commands, SORT_STRING);
        return "Available commands:\n" . wordwrap(implode(' ', array_unique($commands)), 72) . "\n"
            . "Pipes (|), redirections (> >> < 2> 2>&1), && || ; and if/for/while are supported.\n";
    }

    /**
     * Run a script file.
     *
     * @param string $path
     * @param string[] $args
     * @param bool $needexec Whether the execute bit is required (./script.sh).
     * @param input $stdin
     * @return array Output chunks.
     */
    private function run_file(string $path, array $args, bool $needexec, input $stdin): array {
        $resolved = $this->fs->resolve($path);
        $node = $this->fs->get($resolved);
        if ($node === null) {
            $this->status = 127;
            return [[2, $path . ": No such file or directory\n"]];
        }
        if ($node['type'] === 'dir') {
            $this->status = 126;
            return [[2, $path . ": Is a directory\n"]];
        }
        if ($needexec && !$this->fs->can($node, 'x')) {
            $this->status = 126;
            return [[2, $path . ": Permission denied\n"]];
        }
        $text = $this->fs->read($resolved, $path);
        return $this->run_script_text($text, $path, $args, $stdin);
    }

    /**
     * Run script text in the current shell with new positional parameters.
     *
     * @param string $text
     * @param string $name Value of $0.
     * @param string[] $args
     * @param input $stdin
     * @return array Output chunks.
     */
    private function run_script_text(string $text, string $name, array $args, input $stdin): array {
        if ($this->depth >= self::MAX_DEPTH) {
            throw new limit_error('maximum nesting depth reached');
        }
        $this->depth++;
        $saved = [$this->positional, $this->scriptname];
        $this->positional = $args;
        $this->scriptname = $name;
        try {
            return $this->exec_list(parser::parse($text), $stdin);
        } finally {
            [$this->positional, $this->scriptname] = $saved;
            $this->depth--;
        }
    }

    /**
     * Evaluate a test expression.
     *
     * @param string[] $args
     * @return bool
     * @throws shell_error
     */
    private function test(array $args): bool {
        return $this->test_range($args, 0, count($args));
    }

    /**
     * Evaluate a part of a test expression.
     *
     * An expression can have many thousand operands, so this works through them in a loop and does not copy them.
     *
     * @param string[] $args
     * @param int $from
     * @param int $to Offset after the last argument.
     * @return bool
     * @throws shell_error
     */
    private function test_range(array $args, int $from, int $to): bool {
        // Operators whose right side is still being evaluated, as [operator, value of the left side].
        $open = [];
        $next = ['-o' => -1, '-a' => -1];
        while (true) {
            if ($from < $to && $args[$from] === '!') {
                $open[] = ['!', false];
                $from++;
                continue;
            }
            $found = null;
            foreach (['-o', '-a'] as $logical) {
                if ($from < $to && $args[$from] === $logical) {
                    // The first argument is a text to compare, not an operator.
                    continue;
                }
                if ($next[$logical] <= $from) {
                    $pos = $from + 1;
                    while ($pos < $to && $args[$pos] !== $logical) {
                        $pos++;
                    }
                    $next[$logical] = $pos;
                }
                if ($next[$logical] < $to) {
                    $found = $logical;
                    break;
                }
            }
            if ($found === null) {
                break;
            }
            $open[] = [$found, $this->test_range($args, $from, $next[$found])];
            $from = $next[$found] + 1;
        }
        $result = $this->test_simple(array_slice($args, $from, min(4, max(0, $to - $from))));
        foreach (array_reverse($open) as [$logical, $left]) {
            $result = match ($logical) {
                '!' => !$result,
                '-o' => $left || $result,
                default => $left && $result,
            };
        }
        return $result;
    }

    /**
     * Evaluate a test expression without logical operators.
     *
     * @param string[] $args
     * @return bool
     * @throws shell_error
     */
    private function test_simple(array $args): bool {
        $n = count($args);
        if ($n === 0) {
            return false;
        }
        if ($n === 1) {
            return $args[0] !== '';
        }
        if ($n === 2) {
            $path = $this->fs->resolve($args[1]);
            $node = $this->fs->get($path);
            switch ($args[0]) {
                case '-e':
                    return $node !== null;
                case '-f':
                    return $node !== null && $node['type'] === 'file';
                case '-d':
                    return $node !== null && $node['type'] === 'dir';
                case '-s':
                    return $node !== null && $node['content'] !== '';
                case '-r':
                    return $node !== null && $this->fs->can($node, 'r');
                case '-w':
                    return $node !== null && $this->fs->can($node, 'w');
                case '-x':
                    return $node !== null && $this->fs->can($node, 'x');
                case '-z':
                    return $args[1] === '';
                case '-n':
                    return $args[1] !== '';
            }
            throw new shell_error($args[0] . ': unary operator expected');
        }
        if ($n === 3) {
            [$a, $op, $b] = $args;
            switch ($op) {
                case '=':
                case '==':
                    return $a === $b;
                case '!=':
                    return $a !== $b;
                case '<':
                    return strcmp($a, $b) < 0;
                case '>':
                    return strcmp($a, $b) > 0;
                case '-eq':
                    return self::integer($a) === self::integer($b);
                case '-ne':
                    return self::integer($a) !== self::integer($b);
                case '-lt':
                    return self::integer($a) < self::integer($b);
                case '-le':
                    return self::integer($a) <= self::integer($b);
                case '-gt':
                    return self::integer($a) > self::integer($b);
                case '-ge':
                    return self::integer($a) >= self::integer($b);
            }
            throw new shell_error($op . ': binary operator expected');
        }
        throw new shell_error('too many arguments');
    }

    /**
     * Integer operand of a test expression.
     *
     * @param string $text
     * @return int
     * @throws shell_error When the text is not an integer.
     */
    private static function integer(string $text): int {
        if (!preg_match('/^\s*[+-]?\d+\s*$/', $text)) {
            throw new shell_error($text . ': integer expression expected');
        }
        return (int)$text;
    }

    /**
     * Variables visible to commands.
     *
     * @param bool $exported Whether to leave out variables that are not exported.
     * @return array<string, string>
     */
    public function environment(bool $exported = true): array {
        return array_merge([
            'HOME' => $this->fs->home,
            'USER' => $this->fs->user,
            'PWD' => $this->fs->cwd,
            'SHELL' => '/bin/bash',
            'HOSTNAME' => $this->fs->hostname,
        ], $exported ? array_intersect_key($this->vars, $this->exported) : $this->vars);
    }

    /**
     * Value of a variable or special parameter.
     *
     * @param string $name
     * @return string|string[]
     */
    private function variable(string $name): string|array {
        switch ($name) {
            case '?':
                return (string)$this->status;
            case '#':
                return (string)count($this->positional);
            case '@':
                return $this->positional;
            case '$':
                return '4242';
        }
        if (ctype_digit($name)) {
            $i = (int)$name;
            return $i === 0 ? $this->scriptname : ($this->positional[$i - 1] ?? '');
        }
        return $this->environment(false)[$name] ?? '';
    }

    /**
     * Expand a word into zero or more fields: brace, tilde, variable, command and arithmetic expansion,
     * field splitting and pathname expansion.
     *
     * @param array $segments
     * @return string[]
     */
    public function expand_word(array $segments): array {
        $results = [];
        foreach ($this->brace_expand($segments) as $variant) {
            array_push($results, ...$this->expand_fields($variant));
        }
        return $results;
    }

    /**
     * Expand a word into a single string (assignments and here-strings: no splitting, no globbing).
     *
     * @param array $segments
     * @return string
     */
    private function expand_string(array $segments): string {
        $out = '';
        foreach ($segments as $i => $seg) {
            $value = $this->segment_value($seg, $i === 0);
            $out .= is_array($value) ? implode(' ', $value) : $value;
            if (strlen($out) > self::MAX_OUTPUT) {
                throw new limit_error('value is too long');
            }
        }
        return $out;
    }

    /**
     * Value of one segment before splitting.
     *
     * @param array $seg
     * @param bool $first Whether it is the first segment (tilde expansion).
     * @return string|string[]
     */
    private function segment_value(array $seg, bool $first): string|array {
        switch ($seg['k']) {
            case 'lit':
                if ($first && !$seg['q'] && ($seg['v'] === '~' || str_starts_with($seg['v'], '~/'))) {
                    return $this->fs->home . substr($seg['v'], 1);
                }
                return $seg['v'];
            case 'var':
                return $this->variable($seg['v']);
            case 'cmd':
                return $this->command_substitution($seg['v']);
            case 'arith':
                return (string)$this->arithmetic($seg['v']);
        }
        return '';
    }

    /**
     * Run a command substitution and return its output without trailing newlines.
     *
     * Errors of the inner command are kept and shown with the output of the next command.
     *
     * @param string $script
     * @return string
     */
    private function command_substitution(string $script): string {
        if ($this->depth >= self::MAX_DEPTH) {
            throw new limit_error('maximum nesting depth reached');
        }
        $this->depth++;
        try {
            $chunks = $this->in_subshell(fn(): array => $this->exec_list(parser::parse($script), new input('')));
        } finally {
            $this->depth--;
        }
        $this->substituted = true;
        $this->pending .= self::stream($chunks, 2);
        return rtrim(self::stream($chunks, 1), "\n");
    }

    /**
     * Evaluate $((...)) integer arithmetic.
     *
     * @param string $expr
     * @return int
     * @throws shell_error
     */
    private function arithmetic(string $expr): int {
        // The text is expanded like a double-quoted string first, so $x, ${x} and $(command) work inside.
        $expanded = $this->expand_string(parser::quoted($expr));
        return arithmetic::evaluate(
            $expanded,
            fn(string $name): string => $this->environment(false)[$name] ?? '',
            function (string $name, string $value): void {
                $this->vars[$name] = $value;
            }
        );
    }

    /**
     * Brace expansion of unquoted {a,b} and {1..3} forms.
     *
     * @param array $segments
     * @return array List of segment lists.
     */
    private function brace_expand(array $segments): array {
        $this->check_time();
        foreach ($segments as $i => $seg) {
            if ($seg['k'] !== 'lit' || $seg['q']) {
                continue;
            }
            [$start, $end, $options] = $this->brace_options($seg['v']);
            if ($options === null) {
                continue;
            }
            $before = substr($seg['v'], 0, $start);
            $after = substr($seg['v'], $end);
            $results = [];
            foreach ($options as $option) {
                $copy = $segments;
                $copy[$i] = ['k' => 'lit', 'v' => $before . $option . $after, 'q' => false];
                array_push($results, ...$this->brace_expand($copy));
                if (count($results) > self::MAX_STEPS) {
                    throw new limit_error('brace expansion is too long');
                }
            }
            return $results;
        }
        return [$segments];
    }

    /**
     * Find the first brace expression of a text.
     *
     * @param string $text
     * @return array [offset, offset behind the closing brace, alternatives or null when there is none]
     */
    private function brace_options(string $text): array {
        for ($start = strpos($text, '{'); $start !== false; $start = strpos($text, '{', $start + 1)) {
            $this->check_time();
            $depth = 0;
            $options = [''];
            for ($i = $start; $i < strlen($text); $i++) {
                $c = $text[$i];
                $depth += ['{' => 1, '}' => -1][$c] ?? 0;
                if ($depth === 0) {
                    $options = count($options) > 1 ? $options : self::brace_range($options[0]);
                    if ($options !== null) {
                        return [$start, $i + 1, $options];
                    }
                    break;
                }
                if ($c === ',' && $depth === 1) {
                    $options[] = '';
                } else if ($i > $start) {
                    $options[count($options) - 1] .= $c;
                }
            }
        }
        return [0, 0, null];
    }

    /**
     * Alternatives of a range such as 1..5, 01..10 or a..e.
     *
     * @param string $range
     * @return string[]|null Null when the text is not a range.
     */
    private static function brace_range(string $range): ?array {
        if (preg_match('/^([a-zA-Z])\.\.([a-zA-Z])$/D', $range, $m)) {
            return array_map('chr', range(ord($m[1]), ord($m[2])));
        }
        if (!preg_match('/^(-?\d{1,9})\.\.(-?\d{1,9})(?:\.\.-?(\d{1,9}))?$/D', $range, $m)) {
            return null;
        }
        [$from, $to, $step] = [(int)$m[1], (int)$m[2], max(1, (int)($m[3] ?? 1))];
        if (abs($to - $from) / $step > self::MAX_STEPS) {
            throw new limit_error('brace expansion is too long');
        }
        $padded = preg_match('/^-?0\d/', $m[1]) || preg_match('/^-?0\d/', $m[2]);
        $width = $padded ? max(strlen($m[1]), strlen($m[2])) : 0;
        $values = [];
        for ($i = $from; $from <= $to ? $i <= $to : $i >= $to; $i += $from <= $to ? $step : -$step) {
            $values[] = $i < 0 ? '-' . str_pad((string)-$i, $width - 1, '0', STR_PAD_LEFT)
                : str_pad((string)$i, $width, '0', STR_PAD_LEFT);
        }
        return $values;
    }

    /**
     * Expand segments into fields with splitting and globbing.
     *
     * @param array $segments
     * @return string[]
     */
    private function expand_fields(array $segments): array {
        // Each field is a list of [text, globbable] pieces.
        $fields = [[]];
        $size = 0;
        foreach ($segments as $i => $seg) {
            $value = $this->segment_value($seg, $i === 0);
            $size += is_string($value) ? strlen($value) : 0;
            if ($size > self::MAX_OUTPUT) {
                throw new limit_error('value is too long');
            }
            $quoted = $seg['q'];
            if ($seg['k'] === 'lit') {
                $fields[count($fields) - 1][] = [$value, !$quoted];
                continue;
            }
            if (is_array($value)) {
                // Each parameter of "$@" stays its own field.
                foreach ($value as $j => $part) {
                    if ($j > 0) {
                        $fields[] = [];
                    }
                    $fields[count($fields) - 1][] = [$part, false];
                }
                continue;
            }
            if ($quoted) {
                $fields[count($fields) - 1][] = [$value, false];
                continue;
            }
            $parts = preg_split('/[ \t\n]+/', $value);
            $parts = $parts === false ? [] : $parts;
            if (count($parts) + count($fields) > self::MAX_FIELDS) {
                throw new limit_error('argument list too long');
            }
            $n = count($parts);
            foreach ($parts as $j => $part) {
                if ($j > 0) {
                    $fields[] = [];
                }
                if ($part !== '' || ($j > 0 && $j < $n - 1)) {
                    $fields[count($fields) - 1][] = [$part, true];
                }
            }
        }
        $out = [];
        foreach ($fields as $pieces) {
            if (!$pieces) {
                continue;
            }
            $text = '';
            $pattern = '';
            $globbable = false;
            foreach ($pieces as [$piece, $canglob]) {
                $text .= $piece;
                if ($canglob && preg_match('/[*?\[]/', $piece)) {
                    $globbable = true;
                    $pattern .= $piece;
                } else {
                    $pattern .= $canglob ? $piece : self::glob_escape($piece);
                }
            }
            if ($globbable) {
                $matches = $this->glob($pattern);
                if ($matches) {
                    array_push($out, ...$matches);
                    continue;
                }
            }
            $out[] = $text;
        }
        return $out;
    }

    /**
     * Escape glob characters in quoted text.
     *
     * @param string $text
     * @return string
     */
    private static function glob_escape(string $text): string {
        return (string)preg_replace('/([*?\[\]\\\\])/', '\\\\$1', $text);
    }

    /**
     * Pathname expansion against the virtual filesystem.
     *
     * @param string $pattern
     * @return string[] Sorted matches, relative or absolute like the pattern.
     */
    public function glob(string $pattern): array {
        $absolute = str_starts_with($pattern, '/');
        $parts = array_values(array_filter(explode('/', $pattern), fn($p) => $p !== ''));
        $bases = [[$absolute ? '/' : $this->fs->cwd, $absolute ? '/' : '']];
        // A trailing slash selects directories only and is kept in the results.
        $dirsonly = str_ends_with($pattern, '/');
        foreach ($parts as $index => $part) {
            $lastpart = $index === count($parts) - 1 && !$dirsonly;
            $next = [];
            foreach ($bases as [$dir, $shown]) {
                if (!preg_match('/(?<!\\\\)[*?\[]/', $part)) {
                    $literal = (string)preg_replace('/\\\\(.)/', '$1', $part);
                    $path = filesystem::normalize($literal, $dir);
                    if ($this->fs->exists($path) && ($lastpart || $this->fs->is_dir($path))) {
                        $next[] = [$path, $shown . $literal . ($lastpart ? '' : '/')];
                    }
                    continue;
                }
                if (!$this->fs->is_dir($dir)) {
                    continue;
                }
                $regex = self::glob_regex($part);
                foreach ($this->fs->list($dir) as $name) {
                    if ($name[0] === '.' && $part[0] !== '.') {
                        continue;
                    }
                    if (@preg_match($regex, $name) === 1) {
                        $path = ($dir === '/' ? '' : $dir) . '/' . $name;
                        if ($lastpart || $this->fs->is_dir($path)) {
                            $next[] = [$path, $shown . $name . ($lastpart ? '' : '/')];
                        }
                    }
                }
            }
            $bases = $next;
            if (!$bases) {
                return [];
            }
        }
        $out = array_map(fn($b) => $b[1], $bases);
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Convert a glob segment to a PCRE pattern.
     *
     * @param string $glob
     * @return string
     */
    public static function glob_regex(string $glob): string {
        $out = '';
        $n = strlen($glob);
        for ($i = 0; $i < $n; $i++) {
            $c = $glob[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $out .= preg_quote($glob[++$i], '/');
            } else if ($c === '*') {
                $out .= '.*';
            } else if ($c === '?') {
                $out .= '.';
            } else if ($c === '[') {
                $end = $i + 2 < $n ? strpos($glob, ']', $i + 2) : false;
                if ($end === false) {
                    $out .= '\[';
                    continue;
                }
                $body = substr($glob, $i + 1, $end - $i - 1);
                $negate = $body !== '' && ($body[0] === '!' || $body[0] === '^');
                if ($negate) {
                    $body = substr($body, 1);
                }
                $out .= '[' . ($negate ? '^' : '') . str_replace(['\\', '/', ']'], ['\\\\', '\/', '\]'], $body) . ']';
                $i = $end;
            } else {
                $out .= preg_quote($c, '/');
            }
        }
        return '/^' . $out . '$/sDu';
    }

    /**
     * Human-readable text of a word for error messages.
     *
     * @param array $segments
     * @return string
     */
    private function display_word(array $segments): string {
        return implode('', array_map(fn($s) => $s['k'] === 'var' ? '$' . $s['v'] : (string)$s['v'], $segments));
    }
}
