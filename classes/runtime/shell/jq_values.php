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
 * Operators, paths and plain functions on JSON values for jq.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jq_values {
    /** @var int Largest array that may be built and greatest index that may be assigned to. */
    private const MAX_INDEX = 500000;

    /** @var string[] Functions handled by call(), with their number of arguments. */
    private const FUNCTIONS = ['not/0', 'length/0', 'utf8bytelength/0', 'keys/0', 'keys_unsorted/0', 'has/1', 'contains/1',
        'type/0', 'tostring/0', 'tonumber/0', 'tojson/0', 'fromjson/0', 'reverse/0', 'flatten/0', 'flatten/1', 'join/1',
        'split/1', 'split/2', 'match/2', 'test/2', 'startswith/1', 'endswith/1', 'ltrimstr/1', 'rtrimstr/1', 'trim/0',
        'ltrim/0', 'rtrim/0', 'ascii_downcase/0', 'ascii_upcase/0', 'explode/0', 'implode/0', 'indices/1', 'setpath/2',
        'delpaths/1', 'floor/0', 'ceil/0', 'round/0', 'sqrt/0', 'fabs/0', 'abs/0', 'exp/0', 'log/0', 'log2/0', 'log10/0',
        'exp10/0', 'exp2/0', 'pow/2', 'infinite/0', 'nan/0', 'isnan/0', 'isinfinite/0', 'isnormal/0', 'toarray/0',
        'todateiso8601/0', 'fromdateiso8601/0'];

    /**
     * Whether call() knows a function.
     *
     * @param string $id Name and number of arguments.
     * @return bool
     */
    public static function has_function(string $id): bool {
        return in_array($id, self::FUNCTIONS, true);
    }

    /**
     * Shortened JSON text of a value for error messages.
     *
     * @param mixed $value
     * @return string
     */
    public static function shorten(mixed $value): string {
        $text = jq_json::encode($value);
        return strlen($text) > 11 ? mb_strcut($text, 0, 10, 'UTF-8') . '...' : $text;
    }

    /**
     * Type and value for error messages.
     *
     * @param mixed $value
     * @return string
     */
    public static function describe(mixed $value): string {
        return jq_json::type($value) . ' (' . self::shorten($value) . ')';
    }

    /**
     * Whether a value is a number.
     *
     * @param mixed $value
     * @return bool
     */
    private static function is_number(mixed $value): bool {
        return is_int($value) || is_float($value);
    }

    /**
     * Turn a slice key into offsets.
     *
     * @param \stdClass $key Members start and end.
     * @param int $length
     * @return array [start, end]
     * @throws jq_error When the bounds are not numbers.
     */
    private static function bounds(\stdClass $key, int $length): array {
        $start = $key->start ?? 0;
        $end = $key->end ?? $length;
        if (!self::is_number($start) || !self::is_number($end)) {
            throw new jq_error('Start and end indices of an array slice must be numbers');
        }
        $start = max(0, min($length, (int)floor($start < 0 ? $start + $length : $start)));
        $end = max($start, min($length, (int)ceil($end < 0 ? $end + $length : $end)));
        return [$start, $end];
    }

    /**
     * Look up a member, element or slice.
     *
     * @param mixed $value
     * @param mixed $key
     * @return mixed
     * @throws jq_error When the value cannot be indexed this way.
     */
    public static function get(mixed $value, mixed $key): mixed {
        if ($value === null && ($key === null || is_string($key) || self::is_number($key) || $key instanceof \stdClass)) {
            return null;
        }
        if ($value instanceof \stdClass && is_string($key)) {
            return $value->$key ?? null;
        }
        if (is_array($value) && self::is_number($key)) {
            $index = is_nan((float)$key) ? -1 : (int)floor($key);
            return $value[$index < 0 ? $index + count($value) : $index] ?? null;
        }
        if ($key instanceof \stdClass && is_array($value)) {
            [$start, $end] = self::bounds($key, count($value));
            return array_slice($value, $start, $end - $start);
        }
        if ($key instanceof \stdClass && is_string($value)) {
            [$start, $end] = self::bounds($key, mb_strlen($value, 'UTF-8'));
            return mb_substr($value, $start, $end - $start, 'UTF-8');
        }
        if (is_array($value) && is_array($key)) {
            return self::indices($value, $key);
        }
        throw new jq_error('Cannot index ' . jq_json::type($value) . ' with '
            . (is_string($key) ? 'string "' . $key . '"' : jq_json::type($key)));
    }

    /**
     * Copy a value with one member, element or slice replaced.
     *
     * @param mixed $value
     * @param mixed $key
     * @param mixed $new
     * @return mixed
     * @throws jq_error When the value cannot be changed this way.
     */
    public static function set(mixed $value, mixed $key, mixed $new): mixed {
        jq_json::check();
        if (is_string($key) && ($value === null || $value instanceof \stdClass)) {
            if ($key !== '' && $key[0] === "\0") {
                throw new jq_error('Object keys must not start with a null character');
            }
            $copy = $value === null ? new \stdClass() : clone $value;
            $copy->$key = $new;
            return $copy;
        }
        if (self::is_number($key) && ($value === null || is_array($value))) {
            $value ??= [];
            $index = (int)floor($key) + ($key < 0 ? count($value) : 0);
            if ($index < 0) {
                throw new jq_error('Out of bounds negative array index');
            }
            if ($index > self::MAX_INDEX) {
                throw new jq_error('Array index too large');
            }
            $value = $index > count($value) ? array_pad($value, $index, null) : $value;
            $value[$index] = $new;
            return $value;
        }
        if ($key instanceof \stdClass && ($value === null || is_array($value))) {
            if (!is_array($new)) {
                throw new jq_error('A slice of an array can only be assigned another array');
            }
            $value ??= [];
            [$start, $end] = self::bounds($key, count($value));
            array_splice($value, $start, $end - $start, $new);
            return $value;
        }
        throw new jq_error('Cannot index ' . jq_json::type($value) . ' with '
            . (is_string($key) ? 'string "' . $key . '"' : jq_json::type($key)));
    }

    /**
     * Value at a path.
     *
     * @param mixed $value
     * @param array $path
     * @return mixed
     */
    public static function get_path(mixed $value, array $path): mixed {
        foreach ($path as $key) {
            if ($value === null) {
                return null;
            }
            $value = self::get($value, $key);
        }
        return $value;
    }

    /**
     * Copy a value with the value at a path replaced.
     *
     * @param mixed $value
     * @param array $path
     * @param mixed $new
     * @return mixed
     * @throws limit_error When the result would be nested too deeply.
     */
    public static function set_path(mixed $value, array $path, mixed $new): mixed {
        if (count($path) > 4) {
            // A long path adds many levels at once.
            jq_json::check_nesting($new, count($path));
        } else {
            jq_json::guard($new);
        }
        self::check_path($path);
        return self::replace($value, $path, $new);
    }

    /**
     * Copy a value with the value at a path replaced, one level per call.
     *
     * @param mixed $value
     * @param array $path
     * @param mixed $new
     * @return mixed
     */
    private static function replace(mixed $value, array $path, mixed $new): mixed {
        if (!$path) {
            return $new;
        }
        $key = array_shift($path);
        return self::set($value, $key, $path ? self::replace(self::get($value, $key), $path, $new) : $new);
    }

    /**
     * Refuse paths that lead deeper than values may be nested.
     *
     * @param array $path
     * @return void
     * @throws limit_error
     */
    private static function check_path(array $path): void {
        if (count($path) > jq_json::MAX_NESTING) {
            throw new limit_error('JSON value is nested too deeply');
        }
    }

    /**
     * Copy a value without the given paths.
     *
     * @param mixed $value
     * @param array $paths
     * @return mixed
     */
    public static function delete_paths(mixed $value, array $paths): mixed {
        // The last paths go first, so earlier indexes stay valid.
        usort($paths, fn($a, $b): int => jq_json::compare($b, $a));
        foreach ($paths as $path) {
            if (!is_array($path)) {
                throw new jq_error('Path must be specified as an array');
            }
            self::check_path($path);
            jq_json::check();
            $value = self::delete_path($value, $path);
        }
        return $value;
    }

    /**
     * Copy a value without one path.
     *
     * @param mixed $value
     * @param array $path
     * @return mixed
     * @throws jq_error When the value cannot be indexed this way.
     */
    private static function delete_path(mixed $value, array $path): mixed {
        if (!$path || $value === null) {
            return null;
        }
        $key = array_shift($path);
        if ($path) {
            $child = self::get($value, $key);
            return $child === null ? $value : self::set($value, $key, self::delete_path($child, $path));
        }
        if ($value instanceof \stdClass && is_string($key)) {
            $copy = clone $value;
            unset($copy->$key);
            return $copy;
        }
        if (is_array($value) && self::is_number($key)) {
            $index = (int)floor($key) + ($key < 0 ? count($value) : 0);
            if (array_key_exists($index, $value)) {
                array_splice($value, $index, 1);
            }
            return $value;
        }
        if (is_array($value) && $key instanceof \stdClass) {
            return self::set($value, $key, []);
        }
        throw new jq_error('Cannot delete field at ' . (is_string($key) ? 'object index of ' : 'array index of ')
            . jq_json::type($value));
    }

    /**
     * Apply a binary operator.
     *
     * @param string $op
     * @param mixed $a
     * @param mixed $b
     * @return mixed
     * @throws jq_error When the types do not fit.
     */
    public static function binary(string $op, mixed $a, mixed $b): mixed {
        switch ($op) {
            case '==':
                return jq_json::compare($a, $b) === 0;
            case '!=':
                return jq_json::compare($a, $b) !== 0;
            case '<':
                return jq_json::compare($a, $b) < 0;
            case '<=':
                return jq_json::compare($a, $b) <= 0;
            case '>':
                return jq_json::compare($a, $b) > 0;
            case '>=':
                return jq_json::compare($a, $b) >= 0;
        }
        if (self::is_number($a) && self::is_number($b)) {
            return self::arithmetic($op, $a, $b);
        }
        if ($op === '+') {
            return self::add($a, $b);
        }
        if ($op === '-' && is_array($a) && is_array($b)) {
            return array_values(array_filter($a, function (mixed $item) use ($b): bool {
                foreach ($b as $other) {
                    if (jq_json::compare($item, $other) === 0) {
                        return false;
                    }
                }
                return true;
            }));
        }
        if ($op === '*' && $a instanceof \stdClass && $b instanceof \stdClass) {
            return self::merge($a, $b);
        }
        if ($op === '*' && (is_string($a) && self::is_number($b) || is_string($b) && self::is_number($a))) {
            [$text, $count] = is_string($a) ? [$a, $b] : [$b, $a];
            if ($count <= 0) {
                return null;
            }
            if (strlen($text) * $count > interpreter::MAX_OUTPUT) {
                throw new limit_error('output limit reached');
            }
            return str_repeat($text, max(1, (int)ceil($count)));
        }
        if ($op === '/' && is_string($a) && is_string($b)) {
            return self::split($a, $b);
        }
        $verb = ['-' => 'subtracted', '*' => 'multiplied', '/' => 'divided', '%' => 'divided'][$op];
        throw new jq_error(self::describe($a) . ' and ' . self::describe($b) . ' cannot be ' . $verb);
    }

    /**
     * Arithmetic on two numbers.
     *
     * @param string $op
     * @param int|float $a
     * @param int|float $b
     * @return int|float
     * @throws jq_error On division by zero.
     */
    private static function arithmetic(string $op, int|float $a, int|float $b): int|float {
        if (($op === '/' && $b == 0) || ($op === '%' && (int)$b === 0)) {
            throw new jq_error(self::describe($a) . ' and ' . self::describe($b)
                . ' cannot be divided because the divisor is zero');
        }
        return match ($op) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
            '/' => $a / $b,
            default => format::to_integer($a) % abs(format::to_integer($b)),
        };
    }

    /**
     * Add values that are not both numbers.
     *
     * @param mixed $a
     * @param mixed $b
     * @return mixed
     * @throws jq_error When the types do not fit.
     */
    private static function add(mixed $a, mixed $b): mixed {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }
        if (is_string($a) && is_string($b)) {
            if (strlen($a) + strlen($b) > interpreter::MAX_OUTPUT) {
                throw new limit_error('output limit reached');
            }
            return $a . $b;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) + count($b) > self::MAX_INDEX) {
                throw new limit_error('array is too large');
            }
            return array_merge($a, $b);
        }
        if ($a instanceof \stdClass && $b instanceof \stdClass) {
            $copy = clone $a;
            foreach ((array)$b as $key => $value) {
                $copy->{(string)$key} = $value;
            }
            return $copy;
        }
        throw new jq_error(self::describe($a) . ' and ' . self::describe($b) . ' cannot be added');
    }

    /**
     * Merge two objects recursively.
     *
     * @param \stdClass $a
     * @param \stdClass $b
     * @return \stdClass
     */
    private static function merge(\stdClass $a, \stdClass $b): \stdClass {
        $copy = clone $a;
        foreach ((array)$b as $key => $value) {
            jq_json::pulse();
            $key = (string)$key;
            $old = $copy->$key ?? null;
            $copy->$key = $old instanceof \stdClass && $value instanceof \stdClass ? self::merge($old, $value) : $value;
        }
        return $copy;
    }

    /**
     * Split a string at a fixed separator.
     *
     * @param string $text
     * @param string $separator
     * @return string[]
     */
    private static function split(string $text, string $separator): array {
        if ($text === '') {
            return [];
        }
        if ($separator === '') {
            return self::characters($text);
        }
        $parts = [];
        $last = 0;
        while (($pos = self::find($text, $separator, $last)) !== false) {
            self::check_count(count($parts));
            $parts[] = substr($text, $last, $pos - $last);
            $last = $pos + strlen($separator);
        }
        $parts[] = substr($text, $last);
        return $parts;
    }

    /**
     * Split a string into characters.
     *
     * @param string $text
     * @return string[]
     * @throws limit_error When there are too many.
     */
    private static function characters(string $text): array {
        self::check_count(mb_strlen($text, 'UTF-8'));
        return command::chars($text);
    }

    /**
     * Check the limits while an array is built.
     *
     * @param int $count Number of elements.
     * @return void
     * @throws limit_error
     */
    private static function check_count(int $count): void {
        jq_json::pulse();
        if ($count > self::MAX_INDEX) {
            throw new limit_error('array is too large');
        }
    }

    /**
     * Find a string in another one within the time limit.
     *
     * @param string $text
     * @param string $search
     * @param int $offset
     * @return int|false
     */
    private static function find(string $text, string $search, int $offset = 0): int|false {
        return command::find($text, $search, $offset, fn() => jq_json::check());
    }

    /**
     * Require a string.
     *
     * @param mixed $value
     * @param string $message Text that follows the description of the value.
     * @return string
     * @throws jq_error
     */
    private static function string(mixed $value, string $message): string {
        if (!is_string($value)) {
            throw new jq_error(self::describe($value) . ' ' . $message);
        }
        return $value;
    }

    /**
     * Require a number.
     *
     * @param mixed $value
     * @return float
     * @throws jq_error
     */
    private static function number(mixed $value): float {
        if (!self::is_number($value)) {
            throw new jq_error(self::describe($value) . ' number required');
        }
        return (float)$value;
    }

    /**
     * Turn a whole float into an integer.
     *
     * @param float $value
     * @return int|float
     */
    private static function whole(float $value): int|float {
        return abs($value) < 1e15 && $value == floor($value) ? (int)$value : $value;
    }

    /**
     * Call a function.
     *
     * @param string $id Name and number of arguments.
     * @param mixed $input
     * @param array $args
     * @return array Results, usually one.
     */
    public static function call(string $id, mixed $input, array $args): array {
        if ($id === 'match/2') {
            return self::matches($input, $args[0], self::flags($args[1]));
        }
        $name = strstr($id, '/', true);
        $math = self::math($name, $input, $args);
        if ($math !== null) {
            return [$math];
        }
        $text = self::text($id, $input, $args);
        return [$text ?? self::general($id, $input, $args)];
    }

    /**
     * Numeric functions.
     *
     * @param string $name
     * @param mixed $input
     * @param array $args
     * @return int|float|bool|null Null when the function is not numeric.
     */
    private static function math(string $name, mixed $input, array $args): int|float|bool|null {
        switch ($name) {
            case 'infinite':
                return INF;
            case 'nan':
                return NAN;
            case 'pow':
                return self::whole((float)(self::number($args[0]) ** self::number($args[1])));
            case 'isnan':
                return is_nan(self::number($input));
            case 'isinfinite':
                return is_infinite(self::number($input));
            case 'isnormal':
                return is_finite(self::number($input)) && $input != 0;
        }
        $functions = ['floor', 'ceil', 'round', 'sqrt', 'exp', 'log', 'log2', 'log10', 'exp2', 'exp10', 'fabs', 'abs'];
        if (!in_array($name, $functions, true)) {
            return null;
        }
        $x = self::number($input);
        return self::whole(match ($name) {
            'floor' => floor($x),
            'ceil' => ceil($x),
            'round' => round($x),
            'sqrt' => sqrt($x),
            'exp' => exp($x),
            'log' => $x == 0.0 ? -INF : log($x),
            'log2' => $x == 0.0 ? -INF : log($x, 2),
            'log10' => $x == 0.0 ? -INF : log10($x),
            'exp2' => 2 ** $x,
            'exp10' => 10 ** $x,
            default => abs($x),
        });
    }

    /**
     * String functions.
     *
     * @param string $id
     * @param mixed $input
     * @param array $args
     * @return mixed Null when the function is not a string function.
     */
    private static function text(string $id, mixed $input, array $args): mixed {
        switch ($id) {
            case 'ascii_downcase/0':
                return regex::lower(self::string($input, 'cannot be lowercased'));
            case 'ascii_upcase/0':
                return regex::upper(self::string($input, 'cannot be uppercased'));
            case 'explode/0':
                return array_map(fn($c): int => mb_ord($c, 'UTF-8'), self::characters(self::string($input, 'cannot be exploded')));
            case 'implode/0':
                if (!is_array($input)) {
                    throw new jq_error(self::describe($input) . ' cannot be imploded');
                }
                return implode('', array_map(fn($code): string => mb_chr((int)self::number($code), 'UTF-8') ?: "\u{FFFD}", $input));
            case 'split/1':
                if (!is_string($input) || !is_string($args[0])) {
                    throw new jq_error('split input and separator must be strings');
                }
                return self::split($input, $args[0]);
            case 'split/2':
                $spans = [];
                self::matches($input, $args[0], self::flags($args[1]) . 'g', $spans);
                $input = regex::valid_utf8($input);
                $parts = [];
                $last = 0;
                foreach ($spans as [$start, $end]) {
                    $parts[] = substr($input, $last, $start - $last);
                    $last = $end;
                }
                $parts[] = substr($input, $last);
                return $parts;
            case 'test/2':
                return (bool)self::matches($input, $args[0], self::flags($args[1]));
            case 'startswith/1':
            case 'endswith/1':
                if (!is_string($input) || !is_string($args[0])) {
                    throw new jq_error(strstr($id, '/', true) . '() requires string inputs');
                }
                return $id === 'startswith/1' ? str_starts_with($input, $args[0]) : str_ends_with($input, $args[0]);
            case 'ltrimstr/1':
                return is_string($input) && is_string($args[0]) && str_starts_with($input, $args[0])
                    ? substr($input, strlen($args[0])) : $input;
            case 'rtrimstr/1':
                return is_string($input) && is_string($args[0]) && $args[0] !== '' && str_ends_with($input, $args[0])
                    ? substr($input, 0, -strlen($args[0])) : $input;
            case 'trim/0':
                return trim(self::string($input, 'cannot be trimmed'), " \t\n\r\f\x0b");
            case 'ltrim/0':
                return ltrim(self::string($input, 'cannot be trimmed'), " \t\n\r\f\x0b");
            case 'rtrim/0':
                return rtrim(self::string($input, 'cannot be trimmed'), " \t\n\r\f\x0b");
            case 'join/1':
                return self::join($input, $args[0]);
        }
        return null;
    }

    /**
     * The join function.
     *
     * @param mixed $input
     * @param mixed $separator
     * @return string
     * @throws jq_error When an item cannot be joined.
     */
    private static function join(mixed $input, mixed $separator): string {
        if (!is_array($input)) {
            throw new jq_error('Cannot iterate over ' . self::describe($input));
        }
        $parts = [];
        foreach ($input as $item) {
            if (is_array($item) || $item instanceof \stdClass) {
                throw new jq_error('string and ' . self::describe($item) . ' cannot be added');
            }
            $parts[] = $item === null ? '' : self::format('text', $item);
        }
        return command::join(count($parts) > 1 ? self::string($separator, 'cannot be added to a string') : '', $parts);
    }

    /**
     * Functions on any type.
     *
     * @param string $id
     * @param mixed $input
     * @param array $args
     * @return mixed
     * @throws jq_error
     */
    private static function general(string $id, mixed $input, array $args): mixed {
        switch ($id) {
            case 'not/0':
                return $input === null || $input === false;
            case 'type/0':
                return jq_json::type($input);
            case 'length/0':
                if (is_bool($input)) {
                    throw new jq_error(self::describe($input) . ' has no length');
                }
                if ($input === null || self::is_number($input)) {
                    return $input === null ? 0 : abs($input);
                }
                return is_string($input) ? mb_strlen($input, 'UTF-8') : count((array)$input);
            case 'utf8bytelength/0':
                return strlen(self::string($input, 'only strings have UTF-8 byte length'));
            case 'keys/0':
            case 'keys_unsorted/0':
                if (is_array($input)) {
                    return array_keys($input);
                }
                if (!($input instanceof \stdClass)) {
                    throw new jq_error(self::describe($input) . ' has no keys');
                }
                return $id === 'keys/0' ? jq_json::keys($input) : array_map('strval', array_keys((array)$input));
            case 'has/1':
                if ($input instanceof \stdClass && is_string($args[0])) {
                    return property_exists($input, $args[0]);
                }
                if (is_array($input) && self::is_number($args[0])) {
                    return $args[0] >= 0 && $args[0] < count($input);
                }
                throw new jq_error('Cannot check whether ' . jq_json::type($input) . ' has a ' . jq_json::type($args[0]) . ' key');
            case 'contains/1':
                return self::contains($input, $args[0]);
            case 'tostring/0':
                return self::format('text', $input);
            case 'tojson/0':
                return jq_json::encode($input);
            case 'fromjson/0':
                try {
                    return jq_json::decode(self::string($input, 'only strings can be parsed'));
                } catch (jq_error $e) {
                    throw $e;
                } catch (shell_error $e) {
                    throw new jq_error($e->getMessage() . ' (while parsing \'' . $input . '\')');
                }
            case 'tonumber/0':
                if (is_string($input) && preg_match('/^\s*-?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?\s*$/D', $input)) {
                    return self::whole((float)trim($input));
                }
                if (!self::is_number($input)) {
                    throw new jq_error(self::describe($input) . ' cannot be parsed as a number');
                }
                return $input;
            case 'reverse/0':
                if (is_string($input)) {
                    return implode('', array_reverse(command::chars($input)));
                }
                if ($input !== null && !is_array($input)) {
                    throw new jq_error('Cannot reverse ' . self::describe($input));
                }
                return array_reverse($input ?? []);
            case 'flatten/0':
            case 'flatten/1':
                $depth = $args ? self::number($args[0]) : INF;
                if ($depth < 0) {
                    throw new jq_error('flatten depth must not be negative');
                }
                if (!is_array($input) && !($input instanceof \stdClass)) {
                    throw new jq_error('Cannot iterate over ' . self::describe($input));
                }
                return self::flatten(array_values((array)$input), $depth);
            case 'indices/1':
                return $input === null ? null : self::indices($input, $args[0]);
            case 'setpath/2':
                if (!is_array($args[0])) {
                    throw new jq_error('Path must be specified as an array');
                }
                return self::set_path($input, $args[0], $args[1]);
            case 'delpaths/1':
                if (!is_array($args[0])) {
                    throw new jq_error('Paths must be specified as an array');
                }
                return self::delete_paths($input, $args[0]);
            case 'todateiso8601/0':
                return gmdate('Y-m-d\TH:i:s\Z', format::to_integer(self::number($input)));
            case 'fromdateiso8601/0':
                $time = is_string($input) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $input) ? strtotime($input) : false;
                return $time !== false ? $time
                    : throw new jq_error('date ' . jq_json::encode($input) . ' does not match format "%Y-%m-%dT%H:%M:%SZ"');
            case 'toarray/0':
                return is_array($input) ? $input : [jq_json::guard($input)];
        }
        return null;
    }

    /**
     * Flatten nested arrays.
     *
     * @param array $items
     * @param float $depth
     * @return array
     */
    private static function flatten(array $items, float $depth): array {
        $out = [];
        foreach ($items as $item) {
            jq_json::pulse();
            if (is_array($item) && $depth > 0) {
                array_push($out, ...self::flatten($item, $depth - 1));
            } else {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * Whether one value contains another.
     *
     * @param mixed $a
     * @param mixed $b
     * @return bool
     * @throws jq_error When the types differ.
     */
    private static function contains(mixed $a, mixed $b): bool {
        if (jq_json::type($a) !== jq_json::type($b)) {
            throw new jq_error(self::describe($a) . ' and ' . self::describe($b) . ' cannot have their containment checked');
        }
        if (is_string($a)) {
            return $b === '' || self::find($a, $b) !== false;
        }
        jq_json::pulse();
        $inside = fn(mixed $x, mixed $y): bool => jq_json::type($x) === jq_json::type($y) && self::contains($x, $y);
        if ($a instanceof \stdClass) {
            foreach ((array)$b as $key => $value) {
                if (!property_exists($a, (string)$key) || !$inside($a->{(string)$key}, $value)) {
                    return false;
                }
            }
            return true;
        }
        if (!is_array($a)) {
            return jq_json::compare($a, $b) === 0;
        }
        foreach ($b as $wanted) {
            $found = false;
            foreach ($a as $item) {
                jq_json::pulse();
                $found = $inside($item, $wanted);
                if ($found) {
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        return true;
    }

    /**
     * Positions of a value in a string or array.
     *
     * @param mixed $input
     * @param mixed $search
     * @return array
     * @throws jq_error When the input cannot be searched.
     */
    private static function indices(mixed $input, mixed $search): array {
        $found = [];
        if (is_string($input) && is_string($search)) {
            $pos = 0;
            $chars = 0;
            $counted = 0;
            while ($search !== '' && ($pos = self::find($input, $search, $pos)) !== false) {
                self::check_count(count($found));
                $chars += mb_strlen(substr($input, $counted, $pos - $counted), 'UTF-8');
                $counted = $pos;
                $found[] = $chars;
                $pos++;
            }
            return $found;
        }
        if (!is_array($input)) {
            throw new jq_error('Cannot index ' . jq_json::type($input) . ' with ' . jq_json::type($search));
        }
        $length = is_array($search) ? count($search) : 1;
        $search = is_array($search) ? $search : [$search];
        for ($i = 0; $length > 0 && $i <= count($input) - $length; $i++) {
            $same = 0;
            while ($same < $length && jq_json::compare($input[$i + $same], $search[$same]) === 0) {
                $same++;
            }
            if ($same === $length) {
                $found[] = $i;
            }
        }
        return $found;
    }

    /**
     * Flags of a regular expression as a string. Values that cannot be flags become text that is refused later.
     *
     * @param mixed $value
     * @return string
     */
    public static function flags(mixed $value): string {
        return is_array($value) || $value instanceof \stdClass ? jq_json::encode($value) : (string)$value;
    }

    /**
     * Matches of a regular expression as match objects.
     *
     * @param mixed $input
     * @param mixed $pattern A pattern, or [pattern, flags].
     * @param string $flags Letters g, i, x, s, n and l.
     * @param array $spans Receives the offsets in bytes at which each match starts and ends in the valid UTF-8 input.
     * @return \stdClass[]
     * @throws jq_error When the pattern or a flag is invalid.
     */
    public static function matches(mixed $input, mixed $pattern, string $flags, array &$spans = []): array {
        if (is_array($pattern)) {
            $flags .= self::flags($pattern[1] ?? '');
            $pattern = $pattern[0] ?? null;
        }
        if (!is_string($input) || !is_string($pattern)) {
            throw new jq_error(self::describe(is_string($input) ? $pattern : $input)
                . ' cannot be matched, as it is not a string');
        }
        if (!preg_match('/^[gixsnlp]*$/D', $flags)) {
            throw new jq_error($flags . ' is not a valid modifier string');
        }
        $modifiers = 'uD' . (str_contains($flags, 'i') ? 'i' : '') . (str_contains($flags, 'x') ? 'x' : '')
            . (strpbrk($flags, 'sp') !== false ? 's' : '');
        $escaped = (string)preg_replace('/\\\\.(*SKIP)(*FAIL)|\//s', '\/', $pattern);
        $input = regex::valid_utf8($input);
        $results = [];
        $spans = [];
        // Byte and character offset of the latest match.
        $at = [0, 0];
        $collect = function (array $set) use ($input, $flags, &$results, &$spans, &$at): string {
            jq_json::check();
            self::check_count(count($results));
            $start = $set[0][1];
            $at = [$start, self::char_offset($input, $start, $at)];
            if (!str_contains($flags, 'n') || $set[0][0] !== '') {
                $results[] = self::match_object($input, $set, $at);
                $spans[] = [$start, $start + strlen($set[0][0])];
            }
            return '';
        };
        // Handling one match after the other keeps the time and memory of a pattern with many matches within the limits.
        $done = @preg_replace_callback(
            '/' . $escaped . '/' . $modifiers,
            $collect,
            $input,
            str_contains($flags, 'g') ? -1 : 1,
            $count,
            PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL
        );
        if ($done === null) {
            throw preg_last_error() === PREG_INTERNAL_ERROR ? new jq_error($pattern . ' (at offset 0) is not a valid regex')
                : new limit_error('regular expression is too complex');
        }
        return $results;
    }

    /**
     * Turn an offset in bytes into one in characters, counting from a known position.
     *
     * @param string $input
     * @param int $offset
     * @param array $known Offset in bytes and in characters.
     * @return int
     */
    private static function char_offset(string $input, int $offset, array $known): int {
        [$byte, $char] = $known;
        return $offset >= $byte ? $char + mb_strlen(substr($input, $byte, $offset - $byte), 'UTF-8')
            : $char - mb_strlen(substr($input, $offset, $byte - $offset), 'UTF-8');
    }

    /**
     * Build a match object.
     *
     * @param string $input
     * @param array $set Groups of one match with their offsets.
     * @param array $at Offset of the match in bytes and in characters.
     * @return \stdClass
     */
    private static function match_object(string $input, array $set, array $at): \stdClass {
        $describe = fn(array $group): array => [
            'offset' => self::char_offset($input, $group[1], $at),
            'length' => mb_strlen($group[0], 'UTF-8'),
            'string' => $group[0],
        ];
        $unmatched = ['offset' => -1, 'string' => null, 'length' => 0];
        $captures = [];
        $name = null;
        foreach ($set as $key => $group) {
            // A named group is listed under its name first and then under its number.
            if (is_string($key)) {
                $name = $key;
                continue;
            }
            if ($key > 0) {
                $captures[] = (object)(($group[0] === null ? $unmatched : $describe($group)) + ['name' => $name]);
            }
            $name = null;
        }
        return (object)($describe($set[0]) + ['captures' => $captures]);
    }

    /**
     * Apply a format such as @csv.
     *
     * @param string $format
     * @param mixed $value
     * @return string
     * @throws jq_error When the value or format is invalid.
     */
    public static function format(string $format, mixed $value): string {
        $text = is_string($value) ? $value : jq_json::encode($value);
        switch ($format) {
            case 'text':
                return $text;
            case 'json':
                return jq_json::encode($value);
            case 'html':
                return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', "'" => '&#39;', '"' => '&quot;']);
            case 'uri':
                return rawurlencode($text);
            case 'base64':
                return base64_encode($text);
            case 'base64d':
                $decoded = base64_decode($text, true);
                if ($decoded === false) {
                    throw new jq_error(self::describe($value) . ' is not valid base64 data');
                }
                return regex::valid_utf8($decoded);
            case 'csv':
            case 'tsv':
            case 'sh':
                return self::row($format, $value);
        }
        throw new jq_error($format . ' is not a valid format');
    }

    /**
     * Apply a row format: @csv, @tsv or @sh.
     *
     * @param string $format
     * @param mixed $value
     * @return string
     * @throws jq_error When the value does not fit into a row.
     */
    private static function row(string $format, mixed $value): string {
        if (!is_array($value)) {
            if ($format !== 'sh') {
                throw new jq_error(self::describe($value) . ' cannot be ' . $format . '-formatted, only an array can be');
            }
            $value = [$value];
        }
        $cells = [];
        foreach ($value as $cell) {
            if (is_array($cell) || $cell instanceof \stdClass) {
                throw new jq_error(self::describe($cell) . ($format === 'sh' ? ' can not be escaped for shell'
                    : ' is not valid in a csv row'));
            }
            if (!is_string($cell)) {
                $cells[] = $cell === null && $format !== 'sh' ? '' : jq_json::encode($cell);
                continue;
            }
            $cells[] = match ($format) {
                'csv' => '"' . str_replace('"', '""', $cell) . '"',
                'tsv' => strtr($cell, ['\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\r" => '\r']),
                default => "'" . str_replace("'", "'\\''", $cell) . "'",
            };
        }
        return implode(['csv' => ',', 'tsv' => "\t", 'sh' => ' '][$format], $cells);
    }
}
