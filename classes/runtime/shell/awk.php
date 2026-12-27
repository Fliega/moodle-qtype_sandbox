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
 * The awk utility: runs programs parsed by awk_parser.
 *
 * Values are null (uninitialised), float, string or awk_strnum. Arrays are objects, so functions receive them by reference.
 * Array order is insertion order; rand() uses a fixed generator so the browser and the server agree.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class awk {
    /** @var int Continue with the next statement. */
    public const SIGNAL_NONE = 0;

    /** @var int The break statement. */
    public const SIGNAL_BREAK = 1;

    /** @var int The continue statement. */
    public const SIGNAL_CONTINUE = 2;

    /** @var int The next statement. */
    public const SIGNAL_NEXT = 3;

    /** @var int The nextfile statement. */
    public const SIGNAL_NEXTFILE = 4;

    /** @var int The exit statement. */
    public const SIGNAL_EXIT = 5;

    /** @var int The return statement. */
    public const SIGNAL_RETURN = 6;

    /** @var int Greatest number of statements one run may execute. */
    private const MAX_STATEMENTS = 3000000;

    /** @var int Longest program in bytes. */
    private const MAX_PROGRAM = 65536;

    /** @var int Greatest nesting of function calls. */
    private const MAX_CALLS = 200;

    /** @var int Greatest field number. */
    private const MAX_FIELDS = 100000;

    /** @var array Parsed program. */
    private array $program = [];

    /** @var array Global variables; arrays are \ArrayObject. */
    private array $vars = [];

    /** @var array|null Variables of the running function, by parameter name. */
    private ?array $locals = null;

    /** @var int Current nesting of function calls. */
    private int $calls = 0;

    /** @var mixed Value of the last return statement. */
    private mixed $returned = null;

    /** @var string Current record. */
    private string $record = '';

    /** @var array|null Fields counted from 1, or null until they are needed. */
    private ?array $fields = [];

    /** @var bool Whether $0 has to be rebuilt from the fields. */
    private bool $stale = false;

    /** @var awk_reader|null Current main input. */
    private ?awk_reader $reader = null;

    /** @var int Next element of ARGV. */
    private int $argument = 1;

    /** @var bool Whether any input file was opened. */
    private bool $opened = false;

    /** @var array<string, awk_reader> Files and commands read with getline. */
    private array $readers = [];

    /** @var array Output files and pipes: key => [kind, target, text]. */
    private array $outputs = [];

    /** @var array<string, regex> Compiled dynamic patterns. */
    private array $regexes = [];

    /** @var array<int, bool> Active range patterns by rule number. */
    private array $active = [];

    /** @var int Executed statements. */
    private int $statements = 0;

    /** @var float State of the random generator. */
    private float $random = 1.0;

    /** @var float Last seed given to srand. */
    private float $seed = 0.0;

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
        $cmd->parse_options('F:v:f:', ['field-separator' => 'F', 'assign' => 'v', 'file' => 'f'], 2, false);
        $sources = [];
        foreach ($cmd->values('f') as $file) {
            $text = $cmd->read($file, 'cannot open %1$s (%2$s)', 2);
            if ($text === null) {
                return;
            }
            $sources[] = $text;
        }
        if (!$sources) {
            if (!$cmd->args) {
                throw new shell_error('usage: awk [-F fs][-v var=value][prog | -f progfile][file ...]', 1);
            }
            $sources[] = array_shift($cmd->args);
        }
        $awk = new self($cmd);
        try {
            $awk->start(implode("\n", $sources));
        } catch (limit_error $e) {
            throw $e;
        } catch (shell_error $e) {
            $awk->flush();
            throw new shell_error($e->getMessage(), $e->getCode() ?: 2);
        }
    }

    /**
     * Set up the variables and run all parts of the program.
     *
     * @param string $source
     * @return void
     */
    private function start(string $source): void {
        $cmd = $this->cmd;
        if (strlen($source) > self::MAX_PROGRAM) {
            throw new limit_error('awk program is too long');
        }
        $this->program = awk_parser::parse($source);
        $this->vars = ['FS' => ' ', 'OFS' => ' ', 'RS' => "\n", 'ORS' => "\n", 'NR' => 0.0, 'FNR' => 0.0, 'SUBSEP' => "\x1c",
            'CONVFMT' => '%.6g', 'OFMT' => '%.6g', 'RSTART' => 0.0, 'RLENGTH' => -1.0, 'FILENAME' => null,
            'ENVIRON' => new \ArrayObject(array_map([awk_strnum::class, 'wrap'], $cmd->shell->environment())),
            'ARGV' => new \ArrayObject(array_map([awk_strnum::class, 'wrap'], array_merge(['awk'], $cmd->args))),
            'ARGC' => (float)(count($cmd->args) + 1)];
        $fs = $cmd->value('F');
        if ($fs !== null) {
            $this->vars['FS'] = $fs === 't' ? "\t" : format::escapes($fs, false)[0];
        }
        foreach ($cmd->values('v') as $assignment) {
            if (!$this->assign_operand($assignment)) {
                throw new shell_error("invalid variable assignment '" . $assignment . "'", 2);
            }
        }
        $signal = $this->run_actions($this->program['begin']);
        if ($signal !== self::SIGNAL_EXIT && ($this->program['rules'] || $this->program['end'])) {
            $signal = $this->run_rules();
        }
        // An exit in BEGIN or a rule still runs END; an exit in END stops at once.
        $this->run_actions($this->program['end']);
        $this->flush();
    }

    /**
     * Apply a command line assignment such as name=value.
     *
     * @param string $text
     * @return bool False when it is not an assignment.
     */
    private function assign_operand(string $text): bool {
        if (!preg_match('/^([A-Za-z_]\w*)=(.*)$/s', $text, $m)) {
            return false;
        }
        $this->set_variable($m[1], awk_strnum::wrap(format::escapes($m[2], false)[0]));
        return true;
    }

    /**
     * Run BEGIN or END actions.
     *
     * @param array $actions
     * @return int Signal.
     */
    private function run_actions(array $actions): int {
        foreach ($actions as $action) {
            if ($this->guarded($action) === self::SIGNAL_EXIT) {
                return self::SIGNAL_EXIT;
            }
        }
        return self::SIGNAL_NONE;
    }

    /**
     * Execute a statement and turn jumps out of functions into signals.
     *
     * @param array $statement
     * @return int Signal.
     */
    private function guarded(array $statement): int {
        try {
            return $this->execute($statement);
        } catch (awk_jump $jump) {
            $this->locals = null;
            $this->calls = 0;
            return $jump->signal;
        }
    }

    /**
     * Run the pattern-action rules over the main input.
     *
     * @return int Signal.
     */
    private function run_rules(): int {
        while (($record = $this->next_record()) !== null) {
            $this->set_record($record);
            foreach ($this->program['rules'] as $i => [$pattern, $until, $body]) {
                try {
                    $selected = $this->selects($i, $pattern, $until);
                    $signal = $selected ? $this->guarded($body) : self::SIGNAL_NONE;
                } catch (awk_jump $jump) {
                    $signal = $jump->signal;
                }
                if ($signal === self::SIGNAL_EXIT) {
                    return $signal;
                }
                if ($signal === self::SIGNAL_NEXTFILE) {
                    $this->reader = null;
                }
                if ($signal === self::SIGNAL_NEXT || $signal === self::SIGNAL_NEXTFILE) {
                    break;
                }
            }
        }
        return self::SIGNAL_NONE;
    }

    /**
     * Whether a rule applies to the current record.
     *
     * @param int $rule
     * @param array|null $pattern
     * @param array|null $until End of a range pattern.
     * @return bool
     */
    private function selects(int $rule, ?array $pattern, ?array $until): bool {
        if ($pattern === null) {
            return true;
        }
        if ($until === null) {
            return $this->truth($this->evaluate($pattern));
        }
        if (empty($this->active[$rule])) {
            if (!$this->truth($this->evaluate($pattern))) {
                return false;
            }
        }
        $this->active[$rule] = !$this->truth($this->evaluate($until));
        return true;
    }

    /**
     * Read the next record of the main input, opening files as needed.
     *
     * @return string|null Null at the end of the input.
     */
    private function next_record(): ?string {
        while (true) {
            if ($this->reader !== null) {
                $record = $this->reader->next($this->to_string($this->vars['RS']));
                if ($record !== null) {
                    $this->vars['NR'] = $this->to_number($this->vars['NR']) + 1;
                    $this->vars['FNR'] = $this->to_number($this->vars['FNR']) + 1;
                    return $record;
                }
                $this->reader = null;
            }
            if (!$this->open_next()) {
                return null;
            }
        }
    }

    /**
     * Open the next file named in ARGV, or standard input when there is none.
     *
     * @return bool False when there is nothing left.
     */
    private function open_next(): bool {
        while ($this->argument < $this->to_number($this->vars['ARGC'])) {
            $name = $this->to_string($this->vars['ARGV'][(string)$this->argument++] ?? null);
            if ($name === '' || $this->assign_operand($name)) {
                continue;
            }
            $this->opened = true;
            $this->flush_files();
            $text = $this->cmd->read($name, 'cannot open %1$s (%2$s)', 2);
            if ($text !== null) {
                $this->vars['FILENAME'] = $name;
                $this->vars['FNR'] = 0.0;
                $this->reader = new awk_reader($text);
                return true;
            }
        }
        if ($this->opened) {
            return false;
        }
        $this->opened = true;
        $this->reader = new awk_reader($this->cmd->stdin->read_all());
        return true;
    }

    /**
     * Execute a statement.
     *
     * @param array $s
     * @return int Signal.
     */
    private function execute(array $s): int {
        $this->count_statement();
        switch ($s[0]) {
            case 'block':
                foreach ($s[1] as $statement) {
                    $signal = $this->execute($statement);
                    if ($signal !== self::SIGNAL_NONE) {
                        return $signal;
                    }
                }
                return self::SIGNAL_NONE;
            case 'expr':
                $this->evaluate($s[1]);
                return self::SIGNAL_NONE;
            case 'print':
                $this->execute_print($s);
                return self::SIGNAL_NONE;
            case 'printf':
                $args = array_map(fn(array $e): mixed => $this->evaluate($e), $s[1]);
                $this->write($this->format($args), $s[2], $s[3]);
                return self::SIGNAL_NONE;
            case 'if':
                if ($this->truth($this->evaluate($s[1]))) {
                    return $this->execute($s[2]);
                }
                return $s[3] === null ? self::SIGNAL_NONE : $this->execute($s[3]);
            case 'while':
                return $this->loop(null, $s[1], null, $s[2]);
            case 'for':
                return $this->loop($s[1], $s[2], $s[3], $s[4]);
            case 'do':
                $signal = $this->execute($s[1]);
                if ($signal === self::SIGNAL_NONE || $signal === self::SIGNAL_CONTINUE) {
                    return $this->loop(null, $s[2], null, $s[1]);
                }
                return $signal === self::SIGNAL_BREAK ? self::SIGNAL_NONE : $signal;
            case 'forin':
                return $this->loop_keys($s);
            case 'delete':
                $array = $this->array($s[1]);
                if ($s[2] === null) {
                    $array->exchangeArray([]);
                } else {
                    unset($array[$this->subscript($s[2])]);
                }
                return self::SIGNAL_NONE;
            case 'break':
                return self::SIGNAL_BREAK;
            case 'continue':
                return self::SIGNAL_CONTINUE;
            case 'next':
                return self::SIGNAL_NEXT;
            case 'nextfile':
                return self::SIGNAL_NEXTFILE;
            case 'exit':
                if ($s[1] !== null) {
                    $this->cmd->status = format::to_integer($this->to_number($this->evaluate($s[1]))) & 255;
                }
                return self::SIGNAL_EXIT;
        }
        $this->returned = $s[1] === null ? null : $this->evaluate($s[1]);
        return self::SIGNAL_RETURN;
    }

    /**
     * Count a statement and enforce the limits.
     *
     * @return void
     * @throws limit_error
     */
    private function count_statement(): void {
        if (++$this->statements > self::MAX_STATEMENTS) {
            throw new limit_error('execution limit reached (awk program runs too long)');
        }
        $this->cmd->pulse();
    }

    /**
     * Execute a while or for loop.
     *
     * @param array|null $first
     * @param array|null $condition
     * @param array|null $step
     * @param array $body
     * @return int Signal.
     */
    private function loop(?array $first, ?array $condition, ?array $step, array $body): int {
        if ($first !== null) {
            $this->execute($first);
        }
        while ($condition === null || $this->truth($this->evaluate($condition))) {
            $signal = $this->execute($body);
            if ($signal === self::SIGNAL_BREAK) {
                break;
            }
            if ($signal !== self::SIGNAL_NONE && $signal !== self::SIGNAL_CONTINUE) {
                return $signal;
            }
            if ($step !== null) {
                $this->execute($step);
            }
        }
        return self::SIGNAL_NONE;
    }

    /**
     * Execute a loop over the keys of an array.
     *
     * @param array $s
     * @return int Signal.
     */
    private function loop_keys(array $s): int {
        $array = $this->array($s[2]);
        foreach (array_keys($array->getArrayCopy()) as $key) {
            if (!isset($array[$key]) && !$array->offsetExists($key)) {
                continue;
            }
            $this->set_variable($s[1], awk_strnum::wrap((string)$key));
            $signal = $this->execute($s[3]);
            if ($signal === self::SIGNAL_BREAK) {
                break;
            }
            if ($signal !== self::SIGNAL_NONE && $signal !== self::SIGNAL_CONTINUE) {
                return $signal;
            }
        }
        return self::SIGNAL_NONE;
    }

    /**
     * Execute a print statement.
     *
     * @param array $s
     * @return void
     */
    private function execute_print(array $s): void {
        if (!$s[1]) {
            $text = $this->record();
        } else {
            $parts = [];
            foreach ($s[1] as $e) {
                $parts[] = $this->to_string($this->evaluate($e), 'OFMT');
            }
            $text = command::join($this->to_string($this->vars['OFS']), $parts);
        }
        $this->write($text . $this->to_string($this->vars['ORS']), $s[2], $s[3]);
    }

    /**
     * Format printf arguments.
     *
     * @param array $args Format followed by its arguments.
     * @return string
     */
    private function format(array $args): string {
        $format = $this->to_string(array_shift($args));
        return format::sprintf($format, array_map(
            fn($arg): mixed => is_float($arg) || $arg instanceof awk_strnum ? $arg : $this->to_string($arg),
            $args
        ));
    }

    /**
     * Write to standard output, a file or a pipe.
     *
     * @param string $text
     * @param string|null $op One of >, >>, | or null.
     * @param array|null $target Expression naming the file or command.
     * @return void
     */
    private function write(string $text, ?string $op, ?array $target): void {
        if ($op === null) {
            $this->cmd->out($text);
            return;
        }
        $name = $this->to_string($this->evaluate($target));
        if ($op !== '|' && ($name === '/dev/stdout' || $name === '/dev/stderr')) {
            $this->cmd->emit($name === '/dev/stdout' ? 1 : 2, $text);
            return;
        }
        if (!isset($this->outputs[$name])) {
            if ($op !== '|') {
                $this->cmd->fs->write($this->cmd->fs->resolve($name), '', $op === '>>', $name);
            }
            $this->outputs[$name] = [$op === '|' ? 'pipe' : 'file', ''];
        }
        $this->outputs[$name][1] .= $text;
        if (strlen($this->outputs[$name][1]) > interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
    }

    /**
     * Append buffered file output, so other commands and getline see it.
     *
     * @return void
     */
    private function flush_files(): void {
        foreach ($this->outputs as $name => [$kind, $text]) {
            if ($kind === 'file' && $text !== '') {
                $this->cmd->fs->append($this->cmd->fs->resolve((string)$name), $text);
                $this->outputs[$name][1] = '';
            }
        }
    }

    /**
     * Close all output files and pipes.
     *
     * @return void
     */
    private function flush(): void {
        $this->flush_files();
        foreach (array_keys($this->outputs) as $name) {
            $this->close((string)$name);
        }
    }

    /**
     * Close a file or pipe.
     *
     * @param string $name
     * @return float Exit status, or -1 when it was not open.
     */
    private function close(string $name): float {
        $status = isset($this->readers[$name]) ? 0.0 : -1.0;
        unset($this->readers[$name]);
        if (isset($this->outputs[$name])) {
            $this->flush_files();
            [$kind, $text] = $this->outputs[$name];
            unset($this->outputs[$name]);
            $status = $kind === 'pipe' ? (float)$this->shell($name, $text) : 0.0;
        }
        return $status;
    }

    /**
     * Run a shell command and pass on its output.
     *
     * @param string $script
     * @param string $stdin
     * @return int Exit status.
     */
    private function shell(string $script, string $stdin): int {
        [$chunks, $status] = $this->cmd->shell->evaluate($script, new input($stdin));
        foreach ($chunks as [$fd, $text]) {
            $this->cmd->emit($fd, $text);
        }
        return $status;
    }

    /**
     * Evaluate an expression.
     *
     * @param array $e
     * @return mixed null, float, string or awk_strnum.
     */
    private function evaluate(array $e): mixed {
        switch ($e[0]) {
            case 'const':
                return $e[1];
            case 'var':
                return $this->variable($e[1]);
            case 'field':
                return $this->field($this->field_number($e[1]));
            case 'index':
                $array = $this->array($e[1]);
                $key = $this->subscript($e[2]);
                if (!$array->offsetExists($key)) {
                    // Like every awk, looking at an element creates it.
                    $array[$key] = null;
                }
                return $array[$key];
            case 'paren':
                return $this->evaluate($e[1]);
            case 'group':
                throw new shell_error('syntax error at or near ,', 1);
            case 'assign':
                return $this->assign($e);
            case 'cond':
                return $this->evaluate($this->truth($this->evaluate($e[1])) ? $e[2] : $e[3]);
            case 'and':
                return $this->truth($this->evaluate($e[1])) && $this->truth($this->evaluate($e[2])) ? 1.0 : 0.0;
            case 'or':
                return $this->truth($this->evaluate($e[1])) || $this->truth($this->evaluate($e[2])) ? 1.0 : 0.0;
            case 'not':
                return $this->truth($this->evaluate($e[1])) ? 0.0 : 1.0;
            case 'negate':
                return -$this->to_number($this->evaluate($e[1]));
            case 'number':
                return $this->to_number($this->evaluate($e[1]));
            case 'binary':
                $left = $this->to_number($this->evaluate($e[2]));
                return self::calculate($e[1], $left, $this->to_number($this->evaluate($e[3])));
            case 'compare':
                $left = $this->evaluate($e[2]);
                return $this->compare($e[1], $left, $this->evaluate($e[3])) ? 1.0 : 0.0;
            case 'concat':
                $left = $this->to_string($this->evaluate($e[1]));
                $text = $left . $this->to_string($this->evaluate($e[2]));
                if (strlen($text) > interpreter::MAX_OUTPUT) {
                    throw new limit_error('output limit reached');
                }
                return $text;
        }
        return $this->evaluate_special($e);
    }

    /**
     * Evaluate matches, membership, increments, calls and getline.
     *
     * @param array $e
     * @return mixed
     */
    private function evaluate_special(array $e): mixed {
        switch ($e[0]) {
            case 'regex':
                return $e[1]->test($this->record()) ? 1.0 : 0.0;
            case 'match':
                $text = $this->to_string($this->evaluate($e[2]));
                return $this->regex($e[3])->test($text) !== $e[1] ? 1.0 : 0.0;
            case 'in':
                return $this->array($e[2])->offsetExists($this->subscript($e[1])) ? 1.0 : 0.0;
            case 'pre':
            case 'post':
                $target = $this->fix_target($e[2]);
                $old = $this->to_number($this->evaluate($target));
                $this->store($target, $old + $e[1]);
                return $e[0] === 'pre' ? $old + $e[1] : $old;
            case 'call':
                return $this->call($e[1], $e[2]);
            case 'builtin':
                return $this->builtin($e[1], $e[2]);
        }
        return $this->getline($e);
    }

    /**
     * Evaluate the subscripts of an assignment target once, so side effects do not happen twice.
     *
     * @param array $target
     * @return array
     */
    private function fix_target(array $target): array {
        if ($target[0] === 'field') {
            return ['field', ['const', (float)$this->field_number($target[1])]];
        }
        if ($target[0] === 'index') {
            return ['index', $target[1], [['const', $this->subscript($target[2])]]];
        }
        return $target;
    }

    /**
     * Evaluate an assignment.
     *
     * @param array $e
     * @return mixed
     */
    private function assign(array $e): mixed {
        [, $op, $target, $expression] = $e;
        if ($op === '=') {
            $value = $this->evaluate($expression);
            $this->store($target, $value);
            return $value;
        }
        $target = $this->fix_target($target);
        $right = $this->to_number($this->evaluate($expression));
        $value = self::calculate($op[0], $this->to_number($this->evaluate($target)), $right);
        $this->store($target, $value);
        return $value;
    }

    /**
     * Store a value in a variable, field or array element.
     *
     * @param array $target
     * @param mixed $value
     * @return void
     */
    private function store(array $target, mixed $value): void {
        if ($target[0] === 'var') {
            $this->set_variable($target[1], $value);
        } else if ($target[0] === 'field') {
            $this->set_field($this->field_number($target[1]), $this->to_string($value));
        } else {
            $array = $this->array($target[1]);
            $array[$this->subscript($target[2])] = $value;
            if (count($array) > interpreter::MAX_OUTPUT / 8) {
                throw new limit_error('awk array is too large');
            }
        }
    }

    /**
     * Apply an arithmetic operator.
     *
     * @param string $op
     * @param float $a
     * @param float $b
     * @return float
     * @throws shell_error On division by zero.
     */
    private static function calculate(string $op, float $a, float $b): float {
        if (($op === '/' || $op === '%') && $b == 0.0) {
            throw new shell_error('fatal: division by zero attempted', 2);
        }
        return match ($op) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
            '/' => $a / $b,
            '%' => fmod($a, $b),
            default => $a == 0.0 && $b < 0 ? fdiv(1, $a ** -$b) : (float)($a ** $b),
        };
    }

    /**
     * Compare two values as numbers when both are numeric, otherwise as strings.
     *
     * @param string $op
     * @param mixed $a
     * @param mixed $b
     * @return bool
     */
    private function compare(string $op, mixed $a, mixed $b): bool {
        if (is_string($a) || is_string($b)) {
            $order = strcmp($this->to_string($a), $this->to_string($b)) <=> 0;
        } else {
            [$a, $b] = [$this->to_number($a), $this->to_number($b)];
            if (is_nan($a) || is_nan($b)) {
                return $op === '!=';
            }
            $order = $a <=> $b;
        }
        return match ($op) {
            '<' => $order < 0,
            '<=' => $order <= 0,
            '==' => $order === 0,
            '!=' => $order !== 0,
            '>' => $order > 0,
            default => $order >= 0,
        };
    }

    /**
     * Truth value.
     *
     * @param mixed $value
     * @return bool
     */
    private function truth(mixed $value): bool {
        return is_string($value) ? $value !== '' : $this->to_number($value) != 0.0;
    }

    /**
     * Convert a value to a number.
     *
     * @param mixed $value
     * @return float
     */
    private function to_number(mixed $value): float {
        if (is_float($value)) {
            return $value;
        }
        if ($value === null) {
            return 0.0;
        }
        if ($value instanceof \ArrayObject) {
            throw new shell_error('attempt to use an array in a scalar context', 2);
        }
        return $value instanceof awk_strnum ? $value->number : (float)format::to_number($value);
    }

    /**
     * Convert a value to a string.
     *
     * @param mixed $value
     * @param string $format Name of the variable with the number format.
     * @return string
     */
    private function to_string(mixed $value, string $format = 'CONVFMT'): string {
        if (is_string($value)) {
            return $value;
        }
        if ($value === null) {
            return '';
        }
        if ($value instanceof awk_strnum) {
            return $value->text;
        }
        if ($value instanceof \ArrayObject) {
            throw new shell_error('attempt to use an array in a scalar context', 2);
        }
        $pattern = $this->vars[$format];
        if ($pattern === '%.6g' || !is_finite($value) || $value == floor($value)) {
            return format::number($value);
        }
        return format::sprintf($this->to_string($pattern), [$value]);
    }

    /**
     * Value of a variable.
     *
     * @param string $name
     * @return mixed
     */
    private function variable(string $name): mixed {
        if ($this->locals !== null && array_key_exists($name, $this->locals)) {
            return $this->locals[$name];
        }
        if ($name === 'NF') {
            return (float)count($this->fields());
        }
        return $this->vars[$name] ?? null;
    }

    /**
     * Set a variable.
     *
     * @param string $name
     * @param mixed $value
     * @return void
     */
    private function set_variable(string $name, mixed $value): void {
        if ($value instanceof \ArrayObject || $this->variable($name) instanceof \ArrayObject) {
            throw new shell_error('attempt to use array \'' . $name . "' in a scalar context", 2);
        }
        if ($this->locals !== null && array_key_exists($name, $this->locals)) {
            $this->locals[$name] = $value;
            return;
        }
        if ($name === 'NF') {
            $this->resize($this->to_number($value));
            return;
        }
        if ($name === 'FS') {
            // The current record keeps the separator it was read with.
            $this->fields();
        }
        $this->vars[$name] = $value;
    }

    /**
     * The array with a name, created when it does not exist.
     *
     * @param string $name
     * @return \ArrayObject
     * @throws shell_error When the name is a scalar.
     */
    private function array(string $name): \ArrayObject {
        $value = $this->variable($name);
        if ($value instanceof \ArrayObject) {
            return $value;
        }
        if ($value !== null) {
            throw new shell_error('attempt to use scalar \'' . $name . "' as an array", 2);
        }
        $array = new \ArrayObject();
        if ($this->locals !== null && array_key_exists($name, $this->locals)) {
            $this->locals[$name] = $array;
        } else {
            $this->vars[$name] = $array;
        }
        return $array;
    }

    /**
     * Key of an array element.
     *
     * @param array $expressions
     * @return string
     */
    private function subscript(array $expressions): string {
        $parts = [];
        foreach ($expressions as $e) {
            $parts[] = $this->to_string($this->evaluate($e));
        }
        return command::join($this->to_string($this->vars['SUBSEP']), $parts);
    }

    /**
     * Replace the current record.
     *
     * @param string $record
     * @return void
     */
    private function set_record(string $record): void {
        $this->record = $record;
        $this->fields = null;
        $this->stale = false;
    }

    /**
     * The current record, rebuilt after a field was changed.
     *
     * @return string
     */
    private function record(): string {
        if ($this->stale) {
            $this->record = command::join($this->to_string($this->vars['OFS']), $this->fields);
            $this->stale = false;
        }
        return $this->record;
    }

    /**
     * Fields of the current record, counted from 1.
     *
     * @return array
     */
    private function fields(): array {
        if ($this->fields === null) {
            $paragraph = $this->to_string($this->vars['RS']) === '';
            $fields = awk_functions::split($this->record, $this->separator($this->vars['FS']), $paragraph);
            $this->fields = $fields ? array_combine(range(1, count($fields)), $fields) : [];
        }
        return $this->fields;
    }

    /**
     * Turn a field separator into the form awk_functions::split() expects.
     *
     * @param mixed $value
     * @return regex|string
     */
    private function separator(mixed $value): regex|string {
        $text = $this->to_string($value);
        return strlen($text) < 2 ? $text : $this->compile($text);
    }

    /**
     * Compile a dynamic pattern, keeping it for the next use.
     *
     * @param string $pattern
     * @return regex
     */
    private function compile(string $pattern): regex {
        if (count($this->regexes) > 500) {
            $this->regexes = [];
        }
        return $this->regexes[$pattern] ??= new regex($pattern, regex::EXTENDED | regex::AWKCLASS);
    }

    /**
     * Pattern given by an expression.
     *
     * @param array $e
     * @return regex
     */
    private function regex(array $e): regex {
        while ($e[0] === 'paren') {
            $e = $e[1];
        }
        return $e[0] === 'regex' ? $e[1] : $this->compile($this->to_string($this->evaluate($e)));
    }

    /**
     * Evaluate a field number.
     *
     * @param array $e
     * @return int
     * @throws shell_error When it is negative.
     */
    private function field_number(array $e): int {
        $number = $this->to_number($this->evaluate($e));
        if ($number < 0) {
            throw new shell_error('attempt to access field ' . format::number($number), 2);
        }
        if (!($number <= self::MAX_FIELDS)) {
            throw new limit_error('awk field number is too large');
        }
        return (int)$number;
    }

    /**
     * Value of a field.
     *
     * @param int $number
     * @return mixed
     */
    private function field(int $number): mixed {
        if ($number === 0) {
            return awk_strnum::wrap($this->record());
        }
        $fields = $this->fields();
        return isset($fields[$number]) ? awk_strnum::wrap($fields[$number]) : null;
    }

    /**
     * Change a field or the whole record.
     *
     * @param int $number
     * @param string $value
     * @return void
     */
    private function set_field(int $number, string $value): void {
        if ($number === 0) {
            $this->set_record($value);
            return;
        }
        $this->resize((float)max($number, count($this->fields())));
        $this->fields[$number] = $value;
    }

    /**
     * Change the number of fields.
     *
     * @param float $count
     * @return void
     */
    private function resize(float $count): void {
        if (!($count >= 0 && $count <= self::MAX_FIELDS)) {
            throw new shell_error('NF set to an invalid value', 2);
        }
        $fields = array_slice($this->fields(), 0, (int)$count);
        $fields = array_pad($fields, (int)$count, '');
        $this->fields = $fields ? array_combine(range(1, count($fields)), $fields) : [];
        $this->stale = true;
    }

    /**
     * Call a user-defined function.
     *
     * @param string $name
     * @param array $args
     * @return mixed
     * @throws shell_error When the function does not exist or gets too many arguments.
     */
    private function call(string $name, array $args): mixed {
        [$params, $body] = $this->program['functions'][$name]
            ?? throw new shell_error('function \'' . $name . "' not defined", 2);
        if (count($args) > count($params)) {
            throw new shell_error('function \'' . $name . "' called with more arguments than declared", 2);
        }
        $locals = [];
        foreach ($params as $i => $param) {
            if (!isset($args[$i])) {
                $locals[$param] = null;
                continue;
            }
            if ($args[$i][0] === 'var' && $this->variable($args[$i][1]) === null && $this->uses_array($name, $i, [])) {
                $locals[$param] = $this->array($args[$i][1]);
                continue;
            }
            $locals[$param] = $this->evaluate($args[$i]);
        }
        if (++$this->calls > self::MAX_CALLS) {
            throw new limit_error('awk functions are nested too deeply');
        }
        $saved = $this->locals;
        $this->locals = $locals;
        $this->returned = null;
        $signal = $this->execute($body);
        $this->locals = $saved;
        $this->calls--;
        if ($signal !== self::SIGNAL_NONE && $signal !== self::SIGNAL_RETURN) {
            throw new awk_jump($signal);
        }
        $value = $this->returned;
        $this->returned = null;
        return $value;
    }

    /**
     * Whether a function uses one of its parameters as an array.
     *
     * An uninitialised variable passed for such a parameter becomes an array that the caller sees.
     *
     * @param string $name
     * @param int $position
     * @param array $seen Functions that are already being examined.
     * @return bool
     */
    private function uses_array(string $name, int $position, array $seen): bool {
        $param = $this->program['functions'][$name][0][$position] ?? null;
        if ($param === null || isset($seen[$name . $position])) {
            return false;
        }
        $seen[$name . $position] = true;
        $search = function (array $node) use (&$search, $param, $seen): bool {
            $kind = $node[0] ?? null;
            $isarray = match ($kind) {
                'index', 'delete' => $node[1] === $param,
                'in', 'forin' => $node[2] === $param,
                'builtin' => in_array($node[1], ['split', 'asort', 'asorti', 'match'], true)
                    && in_array(['var', $param], array_slice($node[2], $node[1] === 'match' ? 2 : 0), true)
                    && ($node[1] !== 'split' || ($node[2][1] ?? null) === ['var', $param]),
                default => false,
            };
            if ($isarray) {
                return true;
            }
            if ($kind === 'call') {
                foreach ($node[2] as $i => $arg) {
                    if ($arg === ['var', $param] && $this->uses_array($node[1], $i, $seen)) {
                        return true;
                    }
                }
            }
            foreach ($node as $child) {
                if (is_array($child) && $search($child)) {
                    return true;
                }
            }
            return false;
        };
        return $search($this->program['functions'][$name][1]);
    }

    /**
     * Call a built-in function.
     *
     * @param string $name
     * @param array $args Unevaluated arguments.
     * @return mixed
     */
    private function builtin(string $name, array $args): mixed {
        awk_functions::check($name, count($args));
        $this->cmd->pulse();
        switch ($name) {
            case 'length':
                if (isset($args[0]) && $args[0][0] === 'var' && $this->variable($args[0][1]) instanceof \ArrayObject) {
                    return (float)count($this->array($args[0][1]));
                }
                $text = $args ? $this->to_string($this->evaluate($args[0])) : $this->record();
                return (float)mb_strlen($text, 'UTF-8');
            case 'split':
                return $this->split($args);
            case 'sub':
            case 'gsub':
                return $this->substitute($args, $name === 'gsub');
            case 'match':
                return $this->match($args);
            case 'asort':
            case 'asorti':
                return $this->sort($args, $name === 'asort');
            case 'gensub':
                $text = isset($args[3]) ? $this->to_string($this->evaluate($args[3])) : $this->record();
                return awk_functions::gensub(
                    $this->regex($args[0]),
                    $this->to_string($this->evaluate($args[1])),
                    $this->to_string($this->evaluate($args[2])),
                    $text
                );
        }
        $values = array_map(fn(array $e): mixed => $this->evaluate($e), $args);
        switch ($name) {
            case 'substr':
                return awk_functions::substr(
                    $this->to_string($values[0]),
                    $this->to_number($values[1]),
                    isset($args[2]) ? $this->to_number($values[2]) : null
                );
            case 'index':
                $check = fn() => $this->cmd->shell->check_time();
                return awk_functions::index($this->to_string($values[0]), $this->to_string($values[1]), $check);
            case 'sprintf':
                return $this->format($values);
            case 'tolower':
                return regex::lower($this->to_string($values[0]));
            case 'toupper':
                return regex::upper($this->to_string($values[0]));
            case 'rand':
                $this->random = fmod($this->random * 16807, 2147483647);
                return $this->random / 2147483647;
            case 'srand':
                $old = $this->seed;
                $this->seed = $values ? $this->to_number($values[0]) : 1.0;
                $this->random = fmod(abs(floor($this->seed)), 2147483646) + 1;
                return $old;
            case 'system':
                $this->flush_files();
                return (float)$this->shell($this->to_string($values[0]), '');
            case 'close':
                return $this->close($this->to_string($values[0]));
            case 'fflush':
                $this->flush_files();
                return 0.0;
        }
        return awk_functions::math($name, $this->to_number($values[0]), $this->to_number($values[1] ?? null));
    }

    /**
     * Name of an array passed to a built-in function.
     *
     * @param array $e
     * @return string
     * @throws shell_error When the argument is not a name.
     */
    private static function array_name(array $e): string {
        if ($e[0] !== 'var') {
            throw new shell_error('argument is not an array', 2);
        }
        return $e[1];
    }

    /**
     * The split function.
     *
     * @param array $args
     * @return float Number of elements.
     */
    private function split(array $args): float {
        $text = $this->to_string($this->evaluate($args[0]));
        if (!isset($args[2])) {
            $separator = $this->separator($this->vars['FS']);
        } else {
            $separator = $args[2][0] === 'regex' ? $args[2][1] : $this->separator($this->evaluate($args[2]));
        }
        $parts = array_map([awk_strnum::class, 'wrap'], awk_functions::split($text, $separator));
        $this->array(self::array_name($args[1]))->exchangeArray($parts ? array_combine(range(1, count($parts)), $parts) : []);
        return (float)count($parts);
    }

    /**
     * The sub and gsub functions.
     *
     * @param array $args
     * @param bool $all
     * @return float Number of replacements.
     */
    private function substitute(array $args, bool $all): float {
        $regex = $this->regex($args[0]);
        $replacement = $this->to_string($this->evaluate($args[1]));
        $target = $args[2] ?? ['field', ['const', 0.0]];
        $assignable = in_array($target[0], ['var', 'field', 'index'], true);
        $target = $assignable ? $this->fix_target($target) : $target;
        [$text, $count] = $regex->replace($this->to_string($this->evaluate($target)), $replacement, 1, $all, false);
        if ($count > 0 && $assignable) {
            $this->store($target, $text);
        }
        return (float)$count;
    }

    /**
     * The match function, with the optional array of gawk.
     *
     * @param array $args
     * @return float Position of the match in characters, or 0.
     */
    private function match(array $args): float {
        $text = regex::valid_utf8($this->to_string($this->evaluate($args[0])));
        $m = $this->regex($args[1])->exec($text);
        $this->vars['RSTART'] = $m === null ? 0.0 : (float)(mb_strlen(substr($text, 0, $m[0]), 'UTF-8') + 1);
        $this->vars['RLENGTH'] = $m === null ? -1.0 : (float)mb_strlen($m[2][0], 'UTF-8');
        if (isset($args[2])) {
            $groups = array_filter($m[2] ?? [], fn($group): bool => $group !== null);
            $this->array(self::array_name($args[2]))->exchangeArray(array_map([awk_strnum::class, 'wrap'], $groups));
        }
        return $this->vars['RSTART'];
    }

    /**
     * The asort and asorti functions of gawk.
     *
     * @param array $args
     * @param bool $byvalue Sort the values rather than the keys.
     * @return float Number of elements.
     */
    private function sort(array $args, bool $byvalue): float {
        $source = $this->array(self::array_name($args[0]))->getArrayCopy();
        $items = $byvalue ? array_values($source) : array_map('strval', array_keys($source));
        usort($items, function (mixed $a, mixed $b): int {
            $this->cmd->pulse();
            // Numbers sort before strings.
            if (is_string($a) !== is_string($b)) {
                return is_string($a) ? 1 : -1;
            }
            return $this->compare('<', $a, $b) ? -1 : ($this->compare('==', $a, $b) ? 0 : 1);
        });
        $target = $this->array(self::array_name($args[1] ?? $args[0]));
        $target->exchangeArray($items ? array_combine(range(1, count($items)), $items) : []);
        return (float)count($items);
    }

    /**
     * Evaluate getline in all its forms.
     *
     * @param array $e
     * @return float 1 for a record, 0 at the end, -1 on errors.
     */
    private function getline(array $e): float {
        [, $kind, $target, $source] = $e;
        $this->count_statement();
        if ($kind === 'input') {
            $record = $this->next_record();
        } else {
            $name = $this->to_string($this->evaluate($source));
            if (!isset($this->readers[$name])) {
                $this->flush_files();
                $text = $kind === 'command' ? $this->capture($name) : $this->read_file($name);
                if ($text === null) {
                    return -1.0;
                }
                $this->readers[$name] = new awk_reader($text);
            }
            $record = $this->readers[$name]->next($this->to_string($this->vars['RS']));
            if ($record !== null && $kind === 'command') {
                $this->vars['NR'] = $this->to_number($this->vars['NR']) + 1;
            }
        }
        if ($record === null) {
            return 0.0;
        }
        if ($target === null) {
            $this->set_record($record);
        } else {
            $this->store($target, awk_strnum::wrap($record));
        }
        return 1.0;
    }

    /**
     * Text of a file for getline.
     *
     * @param string $name
     * @return string|null Null when it cannot be read.
     */
    private function read_file(string $name): ?string {
        if ($name === '-') {
            return $this->cmd->stdin->read_all();
        }
        try {
            return $this->cmd->fs->read($this->cmd->fs->resolve($name), $name);
        } catch (shell_error $e) {
            return null;
        }
    }

    /**
     * Standard output of a shell command; its errors are passed on.
     *
     * @param string $script
     * @return string
     */
    private function capture(string $script): string {
        [$chunks] = $this->cmd->shell->evaluate($script, new input(''));
        $text = '';
        foreach ($chunks as [$fd, $part]) {
            if ($fd === 1) {
                $text .= $part;
            } else {
                $this->cmd->emit($fd, $part);
            }
        }
        return $text;
    }
}
