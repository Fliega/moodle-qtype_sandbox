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
 * The jq utility: runs programs parsed by jq_parser.
 *
 * Every node is evaluated by a generator that yields [value, path]. The path is only tracked while a path expression is
 * evaluated (path(), assignments, del()); otherwise it is null.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jq {
    /** @var string Functions defined in jq itself. */
    private const LIBRARY = <<<'JQ'
def map(f): [.[] | f];
def select(f): if f then . else empty end;
def recurse(f): def r: ., (f | r); r;
def recurse(f; cond): def r: ., (f | select(cond) | r); r;
def recurse: recurse(.[]?);
def values: select(. != null);
def nulls: select(. == null);
def booleans: select(type == "boolean");
def numbers: select(type == "number");
def strings: select(type == "string");
def arrays: select(type == "array");
def objects: select(type == "object");
def iterables: select(type == "array" or type == "object");
def scalars: select(type != "array" and type != "object");
def add: reduce .[] as $x (null; . + $x);
def add(f): reduce f as $x (null; . + $x);
def to_entries: [keys_unsorted[] as $k | {key: $k, value: .[$k]}];
def from_entries: reduce .[] as $x ({}; . + {($x | if type == "object" then
    (if has("key") then .key elif has("k") then .k elif has("name") then .name elif has("Name") then .Name
    elif has("Key") then .Key else .K end) else . end | if type == "string" then . else tojson end):
    ($x | if has("value") then .value elif has("v") then .v else .Value end)});
def with_entries(f): to_entries | map(f) | from_entries;
def map_values(f): .[] |= f;
def del(f): delpaths([path(f)]);
def paths: path(..) | select(length > 0);
def paths(f): . as $dot | paths | select(. as $p | $dot | getpath($p) | f);
def leaf_paths: paths(scalars);
def isempty(g): first((g | false), true);
def any(g; c): isempty(first(g | c or empty)) | not;
def all(g; c): isempty(first(g | c and empty));
def any(f): any(.[]; f);
def all(f): all(.[]; f);
def any: any(.);
def all: all(.);
def in(xs): . as $x | xs | has($x);
def inside(xs): . as $x | xs | contains($x);
def first(f): limit(1; f);
def first: .[0];
def last: .[-1];
def last(f): reduce f as $x (null; $x);
def nth($n): .[$n];
def nth($n; f): last(limit($n + 1; f));
def until(cond; update): def r: if cond then . else (update | r) end; r;
def while(cond; update): def r: if cond then ., (update | r) else empty end; r;
def repeat(f): def r: ., (f | r); r;
def range($n): range(0; $n; 1);
def range($from; $to): range($from; $to; 1);
def sort_by(f): _sort_by([f]);
def group_by(f): _group_by([f]);
def unique_by(f): [_group_by([f])[] | .[0]];
def min_by(f): _sort_by([f])[0];
def max_by(f): _sort_by([f])[-1];
def unique: unique_by(.);
def min: min_by(.);
def max: max_by(.);
def sort: sort_by(.);
def index($i): indices($i) | .[0];
def rindex($i): indices($i) | .[-1];
def splits($re): splits($re; null);
def splits($re; flags): split($re; flags) | .[];
def match($re): match($re; null);
def test($re): test($re; null);
def capture($re): capture($re; null);
def capture($re; flags): match($re; flags) | [.captures[] | select(.name != null) | {key: .name, value: .string}] | from_entries;
def scan($re): match($re; "g") | if (.captures | length) > 0 then [.captures[].string] else .string end;
def sub($re; f): sub($re; f; "");
def gsub($re; f): sub($re; f; "g");
def gsub($re; f; $flags): sub($re; f; $flags + "g");
def walk(f): def w: if type == "object" then map_values(w) elif type == "array" then map(w) else . end | f; w;
def transpose: if . == [] then [] else . as $in | (map(length) | max) as $max
    | [range(0; $max) as $j | [range(0; $in | length) as $i | $in[$i][$j]]] end;
def env: $ENV;
def combinations: if length == 0 then [] else .[0][] as $x | (.[1:] | combinations) as $w | [$x] + $w end;
def INDEX(f): INDEX(.[]; f);
def INDEX(s; f): reduce s as $row ({}; .[$row | f | tostring] = $row);
def IN(s): any(s == .; .);
def IN(source; s): any(source == s; .);
def todate: todateiso8601;
def fromdate: fromdateiso8601;
def tostream: path(def r: (.[]? | r), .; r) as $p | getpath($p)
    | reduce path(.[]?) as $q ([$p, .]; [$p + $q]);
JQ;

    /** @var int Error code of a program that stops itself; the exit status is added. */
    private const HALT = 1000;

    /** @var int Deepest nesting of expressions whose results are used by other expressions, as in a recursive function. */
    private const MAX_NESTING = 1000;

    /** @var int Longest program in bytes. */
    private const MAX_PROGRAM = 65536;

    /** @var array Definitions of the library, keyed by name and number of arguments. */
    private static array $library = [];

    /** @var \Generator|null Remaining inputs. */
    private ?\Generator $inputs = null;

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
        $previous = jq_json::set_running($cmd);
        try {
            (new self($cmd))->execute();
        } finally {
            jq_json::set_running($previous);
        }
    }

    /**
     * Decode a JSON text given on the command line.
     *
     * @param string $text
     * @param string $name Name for the error message.
     * @return mixed
     * @throws shell_error When the text is invalid.
     */
    private static function argument(string $text, string $name): mixed {
        try {
            return jq_json::decode($text);
        } catch (shell_error $e) {
            throw new shell_error('Invalid JSON text passed to --argjson ' . $name, 2);
        }
    }

    /**
     * Take --arg and similar options, which have two values, out of the arguments.
     *
     * @return array Variables.
     * @throws shell_error When a value is missing or invalid.
     */
    private function named_arguments(): array {
        $cmd = $this->cmd;
        $named = new \stdClass();
        $positional = [];
        $rest = [];
        $args = $cmd->args;
        $kind = null;
        while ($args) {
            $arg = array_shift($args);
            if (in_array($arg, ['--arg', '--argjson', '--slurpfile', '--rawfile'], true)) {
                if (count($args) < 2) {
                    throw new shell_error($arg . ' takes two parameters (e.g. ' . $arg . ' name value)', 2);
                }
                $name = array_shift($args);
                $value = array_shift($args);
                if ($arg === '--argjson') {
                    $value = self::argument($value, $name);
                } else if ($arg !== '--arg') {
                    $value = $cmd->fs->read($cmd->fs->resolve($value), $value);
                    $value = $arg === '--rawfile' ? $value : iterator_to_array(jq_json::decode_stream($value), false);
                }
                $named->$name = $value;
            } else if ($arg === '--args' || $arg === '--jsonargs') {
                $kind = $arg;
            } else if ($kind !== null && ($arg === '' || $arg[0] !== '-') && $rest) {
                $positional[] = $kind === '--args' ? $arg : self::argument($arg, '--jsonargs');
            } else {
                $rest[] = $arg;
            }
        }
        $cmd->args = $rest;
        $environment = (object)$cmd->shell->environment();
        return (array)$named + ['ARGS' => (object)['positional' => $positional, 'named' => $named], 'ENV' => $environment];
    }

    /**
     * Parse the arguments and run the program over all inputs.
     *
     * @return void
     */
    private function execute(): void {
        $cmd = $this->cmd;
        $variables = $this->named_arguments();
        $cmd->parse_options('nrcsejSRaCMf:I:', ['null-input' => 'n', 'raw-output' => 'r', 'compact-output' => 'c', 'slurp' => 's',
            'exit-status' => 'e', 'join-output' => 'j', 'sort-keys' => 'S', 'raw-input' => 'R', 'ascii-output' => 'a',
            'tab' => 'T', 'indent' => 'I', 'from-file' => 'f', 'color-output' => 'C', 'monochrome-output' => 'M'], 2, true, true);
        if ($cmd->has('f')) {
            $source = $cmd->read($cmd->value('f'), 'error: Could not open %1$s: %2$s', 2);
        } else {
            $source = array_shift($cmd->args) ?? throw new shell_error('usage: jq [OPTIONS] FILTER [FILES...]', 2);
        }
        if ($source === null) {
            return;
        }
        if (strlen($source) > self::MAX_PROGRAM) {
            throw new limit_error('jq program is too long');
        }
        $program = jq_parser::parse($source);
        $scope = ['vars' => $variables, 'functions' => self::library()];
        $this->inputs = $this->read_inputs();
        $last = null;
        $printed = false;
        try {
            foreach ($cmd->has('n') ? [null] : $this->remaining_inputs() as $input) {
                try {
                    foreach ($this->evaluate($program, $input, $scope, null) as [$value]) {
                        $this->print_value($value);
                        $last = $value;
                        $printed = true;
                    }
                } catch (jq_error $e) {
                    $cmd->error('error (at <stdin>:0): ' . $e->getMessage(), 5);
                } catch (jq_break $e) {
                    $cmd->error('error (at <stdin>:0): break', 5);
                }
            }
        } catch (jq_error | limit_error $e) {
            throw $e;
        } catch (shell_error $e) {
            if ($e->getCode() >= self::HALT) {
                $cmd->status = $e->getCode() - self::HALT;
                return;
            }
            if ($e->getCode() === 3) {
                // The real program finds undefined names before it runs anything.
                $cmd->chunks = [];
            }
            $cmd->error($e->getMessage(), $e->getCode() ?: 5);
        }
        if ($cmd->has('e') && $cmd->status === 0) {
            $cmd->status = $printed ? ($last === null || $last === false ? 1 : 0) : 4;
        }
    }

    /**
     * Inputs that were not consumed yet.
     *
     * @return \Generator
     */
    private function remaining_inputs(): \Generator {
        while ($this->inputs->valid()) {
            $value = $this->inputs->current();
            $this->inputs->next();
            yield $value;
        }
    }

    /**
     * Read the inputs as the options ask for.
     *
     * @return \Generator
     */
    private function read_inputs(): \Generator {
        $cmd = $this->cmd;
        $text = implode('', array_column($cmd->read_operands('error: Could not open %1$s: %2$s', 2), 1));
        if ($cmd->has('R')) {
            if ($cmd->has('s')) {
                yield $text;
            } else {
                yield from command::lines($text);
            }
            return;
        }
        if ($cmd->has('s')) {
            yield iterator_to_array(jq_json::decode_stream($text), false);
        } else {
            yield from jq_json::decode_stream($text);
        }
    }

    /**
     * Print a result.
     *
     * @param mixed $value
     * @return void
     */
    private function print_value(mixed $value): void {
        $cmd = $this->cmd;
        if (is_string($value) && $cmd->has('rj')) {
            $text = $value;
        } else {
            $width = max(0, min(7, $cmd->number('I', 2, 'indentation', 2)));
            $indent = $cmd->has('c') ? '' : ($cmd->has('T') ? "\t" : str_repeat(' ', $width));
            $text = jq_json::encode($value, $indent, $cmd->has('S'));
        }
        if ($cmd->has('a')) {
            $text = (string)preg_replace_callback('/[^\x00-\x7f]/u', fn(array $m): string => trim(json_encode($m[0]), '"'), $text);
        }
        $cmd->out($text . ($cmd->has('j') ? '' : "\n"));
    }

    /**
     * Functions defined in jq itself.
     *
     * @return array
     */
    private static function library(): array {
        if (!self::$library) {
            foreach (jq_parser::parse_definitions(self::LIBRARY) as $definition) {
                self::$library[$definition[0] . '/' . count($definition[1])] = ['library', $definition];
            }
        }
        return self::$library;
    }

    /**
     * Scope for an expression whose results the current expression waits for.
     *
     * PHP has only a small stack for generators that run each other, so their nesting is limited.
     *
     * @param array $scope
     * @return array
     * @throws limit_error When expressions are nested too deeply.
     */
    private static function deeper(array $scope): array {
        $scope['depth'] = ($scope['depth'] ?? 0) + 1;
        if ($scope['depth'] > self::MAX_NESTING) {
            throw new limit_error('jq functions are nested too deeply');
        }
        return $scope;
    }

    /**
     * Evaluate a node.
     *
     * @param array $e Node.
     * @param mixed $input
     * @param array $scope Keys vars, functions and depth.
     * @param array|null $path Path of the input, or null when paths are not tracked.
     * @return \Generator Yields [value, path].
     */
    private function evaluate(array $e, mixed $input, array $scope, ?array $path): \Generator {
        $this->cmd->pulse();
        switch ($e[0]) {
            case 'identity':
                yield [$input, $path];
                return;
            case 'pipe':
                foreach ($this->evaluate($e[1], $input, self::deeper($scope), $path) as [$value, $at]) {
                    yield from $this->evaluate($e[2], $value, $scope, $at);
                }
                return;
            case 'comma':
                yield from $this->evaluate($e[1], $input, $scope, $path);
                yield from $this->evaluate($e[2], $input, $scope, $path);
                return;
            case 'index':
                foreach ($this->evaluate($e[1], $input, self::deeper($scope), $path) as [$value, $at]) {
                    foreach ($this->values($e[2], $input, $scope) as $key) {
                        yield [jq_values::get($value, $key), $at === null ? null : array_merge($at, [$key])];
                    }
                }
                return;
            case 'slice':
                yield from $this->slice($e, $input, $scope, $path);
                return;
            case 'iterate':
                foreach ($this->evaluate($e[1], $input, self::deeper($scope), $path) as [$value, $at]) {
                    if (!is_array($value) && !($value instanceof \stdClass)) {
                        throw new jq_error('Cannot iterate over ' . jq_values::describe($value));
                    }
                    $isobject = !is_array($value);
                    foreach ((array)$value as $key => $item) {
                        yield [$item, $at === null ? null : array_merge($at, [$isobject ? (string)$key : $key])];
                    }
                }
                return;
            case 'if':
                foreach ($this->values($e[1], $input, $scope) as $condition) {
                    if ($condition !== null && $condition !== false) {
                        yield from $this->evaluate($e[2], $input, $scope, $path);
                    } else if ($e[3] !== null) {
                        yield from $this->evaluate($e[3], $input, $scope, $path);
                    } else {
                        yield [$input, $path];
                    }
                }
                return;
            case 'alternative':
                yield from $this->alternative($e, $input, $scope, $path);
                return;
            case 'try':
                yield from $this->try($e, $input, $scope, $path);
                return;
            case 'def':
                $scope['functions'][$e[1][0] . '/' . count($e[1][1])] = ['function', $e[1], $scope];
                yield from $this->evaluate($e[2], $input, $scope, $path);
                return;
            case 'bind':
                foreach ($this->values($e[1], $input, $scope) as $value) {
                    foreach ($this->destructure($e[2], $value, $scope) as $bound) {
                        yield from $this->evaluate($e[3], $input, $bound, $path);
                    }
                }
                return;
            case 'label':
                $label = new \stdClass();
                $scope['vars']['*' . $e[1]] = $label;
                try {
                    yield from $this->evaluate($e[2], $input, $scope, $path);
                } catch (jq_break $jump) {
                    if ($jump->label !== $label) {
                        throw $jump;
                    }
                }
                return;
            case 'break':
                throw new jq_break($scope['vars']['*' . $e[1]] ?? throw new shell_error('error: $*label-' . $e[1]
                    . ' is not defined', 3));
            case 'reduce':
            case 'foreach':
                yield from $this->fold($e, $input, $scope, $path);
                return;
            case 'call':
                yield from $this->call($e, $input, $scope, $path);
                return;
        }
        foreach ($this->compute($e, $input, $scope) as $value) {
            yield [$value, $path === null ? null : $this->no_path($e, $value)];
        }
    }

    /**
     * Path of a computed value: literal null is allowed, everything else is an error.
     *
     * @param array $e
     * @param mixed $value
     * @return array
     * @throws jq_error
     */
    private function no_path(array $e, mixed $value): array {
        if ($e === ['literal', null]) {
            return [];
        }
        throw new jq_error('Invalid path expression with result ' . jq_values::shorten($value));
    }

    /**
     * Values of a node, without paths.
     *
     * @param array $e
     * @param mixed $input
     * @param array $scope
     * @return \Generator Yields values.
     */
    private function values(array $e, mixed $input, array $scope): \Generator {
        if ($e[0] === 'literal') {
            yield $e[1];
            return;
        }
        foreach ($this->evaluate($e, $input, self::deeper($scope), null) as [$value]) {
            yield $value;
        }
    }

    /**
     * Evaluate nodes that produce new values.
     *
     * @param array $e
     * @param mixed $input
     * @param array $scope
     * @return \Generator Yields values.
     */
    private function compute(array $e, mixed $input, array $scope): \Generator {
        switch ($e[0]) {
            case 'literal':
                yield $e[1];
                return;
            case 'var':
                if (!array_key_exists($e[1], $scope['vars'])) {
                    throw new shell_error('error: $' . $e[1] . ' is not defined', 3);
                }
                yield $scope['vars'][$e[1]];
                return;
            case 'string':
                yield from $this->interpolate($e[2], $e[1], $input, $scope);
                return;
            case 'format':
                yield jq_values::format($e[1], $input);
                return;
            case 'array':
                yield $e[1] === null ? [] : jq_json::guard(iterator_to_array($this->values($e[1], $input, $scope), false));
                return;
            case 'object':
                yield from $this->construct($e[1], $input, $scope, new \stdClass());
                return;
            case 'negate':
                foreach ($this->values($e[1], $input, $scope) as $value) {
                    if (!is_int($value) && !is_float($value)) {
                        throw new jq_error(jq_values::describe($value) . ' cannot be negated');
                    }
                    yield -$value;
                }
                return;
            case 'binary':
                foreach ($this->values($e[3], $input, $scope) as $right) {
                    foreach ($this->values($e[2], $input, $scope) as $left) {
                        yield jq_values::binary($e[1], $left, $right);
                    }
                }
                return;
            case 'and':
            case 'or':
                foreach ($this->values($e[1], $input, $scope) as $left) {
                    $truth = $left !== null && $left !== false;
                    if ($truth === ($e[0] === 'or')) {
                        yield $truth;
                        continue;
                    }
                    foreach ($this->values($e[2], $input, $scope) as $right) {
                        yield $right !== null && $right !== false;
                    }
                }
                return;
            case 'update':
                yield from $this->update($e, $input, $scope);
                return;
        }
        throw new shell_error('error: unknown syntax', 3);
    }

    /**
     * Evaluate a slice such as .[2:4].
     *
     * @param array $e
     * @param mixed $input
     * @param array $scope
     * @param array|null $path
     * @return \Generator
     */
    private function slice(array $e, mixed $input, array $scope, ?array $path): \Generator {
        foreach ($this->evaluate($e[1], $input, self::deeper($scope), $path) as [$value, $at]) {
            foreach ($e[3] === null ? [null] : $this->values($e[3], $input, $scope) as $to) {
                foreach ($e[2] === null ? [null] : $this->values($e[2], $input, $scope) as $from) {
                    $key = (object)['start' => $from, 'end' => $to];
                    yield [jq_values::get($value, $key), $at === null ? null : array_merge($at, [$key])];
                }
            }
        }
    }

    /**
     * Evaluate the // operator.
     *
     * @param array $e
     * @param mixed $input
     * @param array $scope
     * @param array|null $path
     * @return \Generator
     */
    private function alternative(array $e, mixed $input, array $scope, ?array $path): \Generator {
        $found = false;
        try {
            foreach ($this->evaluate($e[1], $input, self::deeper($scope), $path) as $result) {
                if ($result[0] !== null && $result[0] !== false) {
                    $found = true;
                    yield $result;
                }
            }
        } catch (jq_error $error) {
            // Errors on the left count as "no value".
            if ($found) {
                return;
            }
        }
        if (!$found) {
            yield from $this->evaluate($e[2], $input, $scope, $path);
        }
    }

    /**
     * Evaluate try and ?.
     *
     * @param array $e
     * @param mixed $input
     * @param array $scope
     * @param array|null $path
     * @return \Generator
     */
    private function try(array $e, mixed $input, array $scope, ?array $path): \Generator {
        $results = $this->evaluate($e[1], $input, self::deeper($scope), $path);
        while (true) {
            // Only errors of the body are caught, not those raised by whoever consumes the results.
            try {
                if (!$results->valid()) {
                    return;
                }
                $result = $results->current();
            } catch (jq_error $error) {
                break;
            }
            yield $result;
            try {
                $results->next();
            } catch (jq_error $error) {
                break;
            }
        }
        if ($e[2] !== null) {
            yield from $this->evaluate($e[2], $error->value, $scope, $path === null ? null : []);
        }
    }

    /**
     * Evaluate reduce and foreach.
     *
     * @param array $e
     * @param mixed $input
     * @param array $scope
     * @param array|null $path
     * @return \Generator
     */
    private function fold(array $e, mixed $input, array $scope, ?array $path): \Generator {
        foreach ($this->evaluate($e[3], $input, self::deeper($scope), $path) as $state) {
            foreach ($this->values($e[1], $input, $scope) as $item) {
                foreach ($this->destructure($e[2], $item, $scope) as $bound) {
                    $next = [null, $state[1]];
                    foreach ($this->evaluate($e[4], $state[0], self::deeper($bound), $state[1]) as $next) {
                        if ($e[0] === 'foreach' && $e[5] === null) {
                            yield $next;
                        } else if ($e[0] === 'foreach') {
                            yield from $this->evaluate($e[5], $next[0], $bound, $next[1]);
                        }
                    }
                    $state = $next;
                }
            }
            if ($e[0] === 'reduce') {
                yield $state;
            }
        }
    }

    /**
     * Bind a pattern to a value.
     *
     * @param array $pattern
     * @param mixed $value
     * @param array $scope
     * @return \Generator Yields scopes.
     */
    private function destructure(array $pattern, mixed $value, array $scope): \Generator {
        if ($pattern[0] === 'var') {
            $scope['vars'][$pattern[1]] = $value;
            yield $scope;
            return;
        }
        $scopes = [$scope];
        foreach ($pattern[1] as $i => $item) {
            $next = [];
            foreach ($scopes as $current) {
                if ($pattern[0] === 'array') {
                    array_push($next, ...iterator_to_array($this->destructure($item, jq_values::get($value, $i), $current), false));
                    continue;
                }
                foreach ($this->values($item[0], $value, $current) as $key) {
                    $member = jq_values::get($value, $key);
                    $inner = $current;
                    if ($item[1] !== null) {
                        $inner['vars'][$item[1]] = $member;
                    }
                    array_push($next, ...($item[2] === null ? [$inner]
                        : iterator_to_array($this->destructure($item[2], $member, $inner), false)));
                }
            }
            $scopes = $next;
        }
        yield from $scopes;
    }

    /**
     * Evaluate a string with interpolations.
     *
     * @param array $parts
     * @param string|null $format Format applied to the interpolated values.
     * @param mixed $input
     * @param array $scope
     * @return \Generator Yields strings.
     */
    private function interpolate(array $parts, ?string $format, mixed $input, array $scope): \Generator {
        if (!$parts) {
            yield '';
            return;
        }
        $last = array_pop($parts);
        $values = is_string($last) ? [$last] : $this->values($last, $input, $scope);
        foreach ($values as $value) {
            $text = is_string($last) ? $last : jq_values::format($format ?? 'text', $value);
            foreach ($this->interpolate($parts, $format, $input, self::deeper($scope)) as $before) {
                yield $before . $text;
            }
        }
    }

    /**
     * Evaluate an object construction.
     *
     * @param array $items List of [key node, value node].
     * @param mixed $input
     * @param array $scope
     * @param \stdClass $object Members so far.
     * @return \Generator Yields objects.
     */
    private function construct(array $items, mixed $input, array $scope, \stdClass $object): \Generator {
        if (!$items) {
            yield $object;
            return;
        }
        [$keynode, $valuenode] = array_shift($items);
        foreach ($this->values($keynode, $input, $scope) as $key) {
            if (!is_string($key)) {
                throw new jq_error('Object keys must be strings');
            }
            foreach ($this->values($valuenode, $input, $scope) as $value) {
                yield from $this->construct($items, $input, $scope, jq_values::set($object, $key, jq_json::guard($value)));
            }
        }
    }

    /**
     * Evaluate assignments.
     *
     * @param array $e
     * @param mixed $input
     * @param array $scope
     * @return \Generator Yields values.
     */
    private function update(array $e, mixed $input, array $scope): \Generator {
        [, $op, $target, $expression] = $e;
        $paths = [];
        foreach ($this->evaluate($target, $input, self::deeper($scope), []) as [, $path]) {
            $paths[] = $path;
        }
        if ($op === '|=') {
            $result = $input;
            $deleted = [];
            foreach ($paths as $path) {
                $new = $this->values($expression, jq_values::get_path($result, $path), $scope);
                if ($new->valid()) {
                    $result = jq_values::set_path($result, $path, $new->current());
                } else {
                    $deleted[] = $path;
                }
            }
            yield $deleted ? jq_values::delete_paths($result, $deleted) : $result;
            return;
        }
        foreach ($this->values($expression, $input, $scope) as $value) {
            $result = $input;
            foreach ($paths as $path) {
                $new = $value;
                if ($op !== '=') {
                    $old = jq_values::get_path($result, $path);
                    $new = $op !== '//=' ? jq_values::binary($op[0], $old, $value)
                        : ($old === null || $old === false ? $value : $old);
                }
                $result = jq_values::set_path($result, $path, $new);
            }
            yield $result;
        }
    }

    /**
     * Call a function: a parameter, a user-defined or library function, or a builtin.
     *
     * @param array $e
     * @param mixed $input
     * @param array $scope
     * @param array|null $path
     * @return \Generator
     */
    private function call(array $e, mixed $input, array $scope, ?array $path): \Generator {
        [, $name, $args] = $e;
        $id = $name . '/' . count($args);
        $function = $scope['functions'][$id] ?? null;
        if ($function === null) {
            yield from $this->builtin($id, $args, $input, $scope, $path);
            return;
        }
        if ($function[0] === 'closure') {
            yield from $this->evaluate($function[1], $input, ['depth' => $scope['depth'] ?? 0] + $function[2], $path);
            return;
        }
        [, $params, $body] = $function[1];
        $inner = $function[0] === 'library' ? ['vars' => ['ENV' => $scope['vars']['ENV']], 'functions' => self::library()]
            : $function[2];
        // The function itself is visible in its body, so it can recurse.
        $inner['functions'][$id] = $function;
        $inner['depth'] = $scope['depth'] ?? 0;
        $scopes = [$inner];
        foreach ($params as $i => $param) {
            $isvalue = $param[0] === '$';
            $param = ltrim($param, '$');
            $next = [];
            foreach ($scopes as $current) {
                if (!$isvalue) {
                    $current['functions'][$param . '/0'] = ['closure', $args[$i], $scope];
                    $next[] = $current;
                    continue;
                }
                foreach ($this->values($args[$i], $input, $scope) as $value) {
                    $current['vars'][$param] = $value;
                    $current['functions'][$param . '/0'] = ['closure', ['literal', $value], $scope];
                    $next[] = $current;
                }
            }
            $scopes = $next;
        }
        foreach ($scopes as $current) {
            yield from $this->evaluate($body, $input, $current, $path);
        }
    }

    /**
     * Call a builtin that needs its arguments unevaluated or works with paths; the rest is in jq_values.
     *
     * @param string $id Name and number of arguments.
     * @param array $args
     * @param mixed $input
     * @param array $scope
     * @param array|null $path
     * @return \Generator
     */
    private function builtin(string $id, array $args, mixed $input, array $scope, ?array $path): \Generator {
        switch ($id) {
            case 'empty/0':
                return;
            case 'error/0':
                throw new jq_error($input);
            case 'error/1':
                foreach ($this->values($args[0], $input, $scope) as $value) {
                    throw new jq_error($value);
                }
                return;
            case 'path/1':
                foreach ($this->evaluate($args[0], $input, self::deeper($scope), []) as [, $at]) {
                    yield [$at, $path === null ? null : $this->no_path(['call'], $at)];
                }
                return;
            case 'getpath/1':
                foreach ($this->values($args[0], $input, $scope) as $keys) {
                    if (!is_array($keys)) {
                        throw new jq_error('Path must be specified as an array');
                    }
                    yield [jq_values::get_path($input, $keys), $path === null ? null : array_merge($path, $keys)];
                }
                return;
            case 'limit/2':
                foreach ($this->values($args[0], $input, $scope) as $count) {
                    if ($count === true) {
                        // Like the real program, which finds that true is not zero and does not count.
                        $count = INF;
                    } else if ($count !== null && $count !== false) {
                        // Anything but a number is refused like in the real program, which counts down.
                        jq_values::binary('-', $count, 1);
                    }
                    if ($count <= 0) {
                        continue;
                    }
                    foreach ($this->evaluate($args[1], $input, self::deeper($scope), $path) as $result) {
                        yield $result;
                        if (--$count <= 0) {
                            break;
                        }
                    }
                }
                return;
        }
        foreach ($this->builtin_values($id, $args, $input, $scope) as $value) {
            yield [$value, $path === null ? null : $this->no_path(['call'], $value)];
        }
    }

    /**
     * Call a builtin that only yields values.
     *
     * @param string $id
     * @param array $args
     * @param mixed $input
     * @param array $scope
     * @return \Generator Yields values.
     */
    private function builtin_values(string $id, array $args, mixed $input, array $scope): \Generator {
        switch ($id) {
            case 'input/0':
                if (!$this->inputs->valid()) {
                    throw new jq_error('No more inputs');
                }
                $value = $this->inputs->current();
                $this->inputs->next();
                yield $value;
                return;
            case 'halt/0':
                throw new shell_error('', self::HALT);
            case 'halt_error/0':
                $this->cmd->emit(2, is_string($input) ? $input : jq_json::encode($input) . "\n");
                throw new shell_error('', self::HALT + 5);
            case 'inputs/0':
                yield from $this->remaining_inputs();
                return;
            case 'debug/0':
                $this->cmd->emit(2, '["DEBUG:",' . jq_json::encode($input) . "]\n");
                yield $input;
                return;
            case '_sort_by/1':
            case '_group_by/1':
                yield $this->sort_by($id === '_group_by/1', $args[0], $input, $scope);
                return;
            case 'sub/3':
                foreach ($this->values($args[2], $input, $scope) as $flags) {
                    foreach ($this->values($args[0], $input, $scope) as $pattern) {
                        yield $this->substitute($pattern, $args[1], jq_values::flags($flags), $input, $scope);
                    }
                }
                return;
            case 'range/3':
                foreach ($this->arguments($args, $input, $scope) as [$from, $to, $step]) {
                    foreach ([$from, $to, $step] as $bound) {
                        if (!is_int($bound) && !is_float($bound)) {
                            throw new jq_error('Range bounds must be numeric');
                        }
                    }
                    for ($i = $from; $step > 0 ? $i < $to : ($step < 0 && $i > $to); $i += $step) {
                        $this->cmd->pulse();
                        yield $i;
                    }
                }
                return;
        }
        if (!jq_values::has_function($id)) {
            throw new shell_error('error: ' . $id . ' is not defined', 3);
        }
        foreach ($this->arguments($args, $input, $scope) as $values) {
            yield from jq_values::call($id, $input, $values);
        }
    }

    /**
     * All combinations of argument values; the last argument varies slowest.
     *
     * @param array $args
     * @param mixed $input
     * @param array $scope
     * @return \Generator Yields lists of values.
     */
    private function arguments(array $args, mixed $input, array $scope): \Generator {
        if (!$args) {
            yield [];
            return;
        }
        $last = array_pop($args);
        foreach ($this->values($last, $input, $scope) as $value) {
            foreach ($this->arguments($args, $input, $scope) as $before) {
                yield array_merge($before, [$value]);
            }
        }
    }

    /**
     * Sort or group an array by a key.
     *
     * @param bool $group
     * @param array $key Node that yields the key of an item.
     * @param mixed $input
     * @param array $scope
     * @return array
     * @throws jq_error When the input is not an array.
     */
    private function sort_by(bool $group, array $key, mixed $input, array $scope): array {
        if (!is_array($input)) {
            throw new jq_error(jq_values::describe($input) . ' cannot be sorted, as it is not an array');
        }
        $items = [];
        foreach ($input as $item) {
            $items[] = [$this->values($key, $item, $scope)->current(), $item];
        }
        usort($items, function (array $a, array $b): int {
            $this->cmd->pulse();
            return jq_json::compare($a[0], $b[0]);
        });
        if (!$group) {
            return array_column($items, 1);
        }
        $groups = [];
        foreach ($items as $i => [$value, $item]) {
            if ($i > 0 && jq_json::compare($items[$i - 1][0], $value) === 0) {
                $groups[count($groups) - 1][] = $item;
            } else {
                $groups[] = [jq_json::guard($item)];
            }
        }
        return $groups;
    }

    /**
     * Replace matches of a regular expression.
     *
     * @param mixed $pattern
     * @param array $replacement Node evaluated with the named captures as input.
     * @param string $flags
     * @param mixed $input
     * @param array $scope
     * @return string
     */
    private function substitute(mixed $pattern, array $replacement, string $flags, mixed $input, array $scope): string {
        $out = '';
        $last = 0;
        $spans = [];
        $matches = jq_values::matches($input, $pattern, $flags, $spans);
        $input = regex::valid_utf8($input);
        foreach ($matches as $i => $match) {
            $captures = new \stdClass();
            foreach ($match->captures as $capture) {
                if ($capture->name !== null) {
                    $captures->{$capture->name} = $capture->string;
                }
            }
            $new = $this->values($replacement, $captures, $scope)->current();
            if (!is_string($new)) {
                throw new jq_error(jq_values::describe($captures) . ' cannot be added to a string');
            }
            [$start, $end] = $spans[$i];
            $out .= substr($input, $last, $start - $last) . $new;
            $last = $end;
            if (strlen($out) > interpreter::MAX_OUTPUT) {
                throw new limit_error('output limit reached');
            }
        }
        return $out . substr($input, $last);
    }
}
