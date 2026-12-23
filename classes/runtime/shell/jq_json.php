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
 * JSON input, output and ordering for jq.
 *
 * Objects are \stdClass, arrays are lists. Values are never changed in place.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jq_json {
    /** @var int Flags for encoding strings. */
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
        | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var int Deepest nesting of a value that is printed or compared. */
    public const MAX_NESTING = 1000;

    /** @var command|null The running command, whose limits apply to long operations on values. */
    private static ?command $running = null;

    /**
     * Name the command whose limits apply from now on.
     *
     * @param command|null $cmd
     * @return command|null The command that was running before.
     */
    public static function set_running(?command $cmd): ?command {
        $previous = self::$running;
        self::$running = $cmd;
        return $previous;
    }

    /**
     * Check the limits now and then; for operations that are cheap but repeated very often.
     *
     * @return void
     * @throws limit_error
     */
    public static function pulse(): void {
        self::$running?->pulse();
    }

    /**
     * Check the limits at once; for operations that copy or search a whole value.
     *
     * @return void
     * @throws limit_error
     */
    public static function check(): void {
        self::$running?->shell->check_time();
    }

    /**
     * Refuse values that are nested so deeply that PHP could not release them safely.
     *
     * Looking at every new value would be slow, so only a random sample is checked. A value grows by one level at a time,
     * which means that it is caught long before it becomes dangerous.
     *
     * @param mixed $value
     * @return mixed The value.
     * @throws limit_error
     */
    public static function guard(mixed $value): mixed {
        if (mt_rand(0, 255) === 0) {
            self::check_nesting($value, 0);
        }
        return $value;
    }

    /**
     * Walk through a value and check how deeply it is nested.
     *
     * @param mixed $value
     * @param int $depth
     * @return void
     * @throws limit_error
     */
    public static function check_nesting(mixed $value, int $depth): void {
        if (!is_array($value) && !($value instanceof \stdClass)) {
            return;
        }
        if ($depth > self::MAX_NESTING) {
            throw new limit_error('JSON value is nested too deeply');
        }
        foreach ((array)$value as $item) {
            self::check_nesting($item, $depth + 1);
        }
    }

    /**
     * Decode a sequence of JSON texts separated by white space.
     *
     * @param string $text
     * @return \Generator Yields values.
     * @throws shell_error When a text is invalid.
     */
    public static function decode_stream(string $text): \Generator {
        $pos = strspn($text, " \t\r\n");
        $line = 1;
        $counted = 0;
        while ($pos < strlen($text)) {
            self::pulse();
            $length = self::scan($text, $pos);
            $line += substr_count($text, "\n", $counted, $pos - $counted);
            $counted = $pos;
            yield self::decode(substr($text, $pos, $length), $line);
            $pos += $length;
            $pos += strspn($text, " \t\r\n", $pos);
        }
    }

    /**
     * Length of the JSON text that starts at an offset.
     *
     * @param string $text
     * @param int $start
     * @return int
     */
    private static function scan(string $text, int $start): int {
        $size = strlen($text);
        if (!str_contains('{["', $text[$start])) {
            return max(1, strcspn($text, " \t\r\n{}[]\",", $start));
        }
        $depth = 0;
        $pos = $start;
        while ($pos < $size) {
            $c = $text[$pos++];
            if ($c === '"') {
                while ($pos < $size && $text[$pos] !== '"') {
                    $pos += $text[$pos] === '\\' ? 2 : 1;
                    $pos += $pos < $size ? strcspn($text, '"\\', $pos) : 0;
                }
                $pos++;
            } else if ($c === '{' || $c === '[') {
                $depth++;
            } else if ($c === '}' || $c === ']') {
                $depth--;
            }
            if ($depth === 0) {
                break;
            }
            $pos += $pos < $size ? strcspn($text, '"{}[]', $pos) : 0;
        }
        return min($pos, $size) - $start;
    }

    /**
     * Decode one JSON text.
     *
     * @param string $text
     * @param int $line Line number for the error message.
     * @return mixed
     * @throws shell_error When the text is invalid.
     */
    public static function decode(string $text, int $line = 1): mixed {
        $value = json_decode($text, false, 256);
        if ($value === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new shell_error('parse error: Invalid JSON text starting at line ' . $line, 4);
        }
        return $value;
    }

    /**
     * Encode a value.
     *
     * @param mixed $value
     * @param string $indent One level of indentation, or an empty string for compact output.
     * @param bool $sort Whether to sort object keys.
     * @param string $margin Indentation of the current level.
     * @param int $depth Current level.
     * @return string
     * @throws limit_error When the value is nested too deeply.
     */
    public static function encode(
        mixed $value,
        string $indent = '',
        bool $sort = false,
        string $margin = '',
        int $depth = 0
    ): string {
        self::pulse();
        if (is_int($value) || is_float($value)) {
            return self::number($value);
        }
        if (is_string($value)) {
            return str_replace("\x7f", '\u007f', (string)json_encode($value, self::FLAGS));
        }
        if (!is_array($value) && !($value instanceof \stdClass)) {
            return $value === null ? 'null' : ($value ? 'true' : 'false');
        }
        $isobject = !is_array($value);
        $items = (array)$value;
        if (!$items) {
            return $isobject ? '{}' : '[]';
        }
        if ($isobject && $sort) {
            ksort($items, SORT_STRING);
        }
        if ($depth > self::MAX_NESTING) {
            throw new limit_error('JSON value is nested too deeply');
        }
        $inner = $margin . $indent;
        $parts = [];
        foreach ($items as $key => $item) {
            $prefix = $isobject ? self::encode((string)$key) . ($indent === '' ? ':' : ': ') : '';
            $parts[] = $prefix . self::encode($item, $indent, $sort, $inner, $depth + 1);
        }
        [$open, $close] = $isobject ? ['{', '}'] : ['[', ']'];
        if ($indent === '') {
            return $open . implode(',', $parts) . $close;
        }
        return $open . "\n" . $inner . implode(",\n" . $inner, $parts) . "\n" . $margin . $close;
    }

    /**
     * Format a number with the fewest digits that identify it.
     *
     * @param int|float $value
     * @return string
     */
    public static function number(int|float $value): string {
        if (is_int($value) && abs($value) <= 9007199254740992) {
            return (string)$value;
        }
        $value = (float)$value;
        if (is_nan($value)) {
            return 'null';
        }
        $value = max(-PHP_FLOAT_MAX, min(PHP_FLOAT_MAX, $value));
        if ($value == 0.0) {
            return fdiv(1, $value) < 0 ? '-0' : '0';
        }
        // The shortest digits that round-trip, as JavaScript prints them.
        preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', var_export($value, true), $m);
        $integer = ltrim($m[2], '0');
        $fraction = $m[3] ?? '';
        $point = strlen($integer) + (int)($m[4] ?? 0);
        $digits = $integer . $fraction;
        $stripped = ltrim($digits, '0');
        $point -= strlen($digits) - strlen($stripped);
        $digits = rtrim($stripped, '0');
        $count = strlen($digits);
        if ($point > $count + 15 || $point <= -4) {
            $exponent = $point - 1;
            return $m[1] . $digits[0] . ($count > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($exponent < 0 ? '-' : '+')
                . str_pad((string)abs($exponent), 2, '0', STR_PAD_LEFT);
        }
        if ($point <= 0) {
            return $m[1] . '0.' . str_repeat('0', -$point) . $digits;
        }
        if ($point >= $count) {
            return $m[1] . $digits . str_repeat('0', $point - $count);
        }
        return $m[1] . substr($digits, 0, $point) . '.' . substr($digits, $point);
    }

    /**
     * Name of the JSON type of a value.
     *
     * @param mixed $value
     * @return string
     */
    public static function type(mixed $value): string {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };
    }

    /**
     * Compare two values in jq's order: null, false, true, numbers, strings, arrays, objects.
     *
     * @param mixed $a
     * @param mixed $b
     * @param int $depth Current level.
     * @return int Negative, zero or positive.
     * @throws limit_error When the values are nested too deeply.
     */
    public static function compare(mixed $a, mixed $b, int $depth = 0): int {
        self::pulse();
        if ($depth > self::MAX_NESTING + 1) {
            throw new limit_error('JSON value is nested too deeply');
        }
        $order = ['null' => 0, 'boolean' => 1, 'number' => 3, 'string' => 4, 'array' => 5, 'object' => 6];
        $type = self::type($a);
        $result = $order[$type] + ($a === true ? 1 : 0) <=> $order[self::type($b)] + ($b === true ? 1 : 0);
        if ($result !== 0) {
            return $result;
        }
        switch ($type) {
            case 'number':
                return is_nan((float)$a) ? -1 : $a <=> $b;
            case 'string':
                return strcmp($a, $b) <=> 0;
            case 'array':
                foreach ($a as $i => $item) {
                    $result = array_key_exists($i, $b) ? self::compare($item, $b[$i], $depth + 1) : 1;
                    if ($result !== 0) {
                        return $result;
                    }
                }
                return count($a) <=> count($b);
            case 'object':
                $akeys = self::keys($a);
                $result = self::compare($akeys, self::keys($b));
                foreach ($akeys as $key) {
                    $result = $result ?: self::compare($a->$key, $b->$key, $depth + 1);
                }
                return $result;
        }
        return 0;
    }

    /**
     * Sorted keys of an object.
     *
     * @param \stdClass $object
     * @return string[]
     */
    public static function keys(\stdClass $object): array {
        $keys = array_map('strval', array_keys((array)$object));
        sort($keys, SORT_STRING);
        return $keys;
    }
}
