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
 * Built-in functions of awk that only depend on their arguments.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class awk_functions {
    /** @var array<string, int[]> Names with the least and greatest number of arguments. */
    private const ARITY = ['length' => [0, 1], 'substr' => [2, 3], 'index' => [2, 2], 'split' => [2, 3], 'sub' => [2, 3],
        'gsub' => [2, 3], 'gensub' => [3, 4], 'match' => [2, 3], 'sprintf' => [1, 100], 'sin' => [1, 1], 'cos' => [1, 1],
        'atan2' => [2, 2], 'exp' => [1, 1], 'log' => [1, 1], 'sqrt' => [1, 1], 'int' => [1, 1], 'rand' => [0, 0],
        'srand' => [0, 1], 'tolower' => [1, 1], 'toupper' => [1, 1], 'system' => [1, 1], 'close' => [1, 2],
        'fflush' => [0, 1], 'asort' => [1, 2], 'asorti' => [1, 2]];

    /**
     * Whether a name is a built-in function.
     *
     * @param string $name
     * @return bool
     */
    public static function has(string $name): bool {
        return isset(self::ARITY[$name]);
    }

    /**
     * Check the number of arguments of a call.
     *
     * @param string $name
     * @param int $count
     * @return void
     * @throws shell_error
     */
    public static function check(string $name, int $count): void {
        [$min, $max] = self::ARITY[$name];
        if ($count < $min || $count > $max) {
            throw new shell_error('wrong number of arguments to ' . $name, 2);
        }
    }

    /**
     * Numeric functions.
     *
     * @param string $name
     * @param float $x
     * @param float $y Second argument of atan2.
     * @return float
     */
    public static function math(string $name, float $x, float $y): float {
        return match ($name) {
            'sin' => sin($x),
            'cos' => cos($x),
            'atan2' => atan2($x, $y),
            'exp' => exp($x),
            'log' => $x == 0.0 ? -INF : log($x),
            'sqrt' => sqrt($x),
            default => is_finite($x) ? ($x < 0 ? ceil($x) : floor($x)) : $x,
        };
    }

    /**
     * Cut off the fraction of a number.
     *
     * @param float $value
     * @return float
     */
    private static function truncate(float $value): float {
        return $value < 0 ? ceil($value) : floor($value);
    }

    /**
     * The substr function. Fractions are cut off, and a start before the first character means the first one.
     *
     * @param string $text
     * @param float $start
     * @param float|null $length
     * @return string
     */
    public static function substr(string $text, float $start, ?float $length): string {
        if (is_nan($start) || ($length !== null && is_nan($length))) {
            return '';
        }
        $size = mb_strlen($text, 'UTF-8');
        $from = max(1, self::truncate($start));
        $to = min($size + 1, $length === null ? INF : $from + self::truncate($length));
        return $to <= $from ? '' : mb_substr($text, (int)$from - 1, (int)($to - $from), 'UTF-8');
    }

    /**
     * The index function.
     *
     * @param string $text
     * @param string $search
     * @param callable $check Throws when a limit is reached.
     * @return float Position in characters, 0 when not found.
     */
    public static function index(string $text, string $search, callable $check): float {
        $pos = command::find($text, $search, 0, $check);
        return $pos === false ? 0.0 : (float)(mb_strlen(substr($text, 0, $pos), 'UTF-8') + 1);
    }

    /**
     * Split text into fields.
     *
     * @param string $text
     * @param regex|string $separator A pattern, " " for blanks, one literal character or "" for single characters.
     * @param bool $paragraph Whether newlines separate fields too (RS = "").
     * @return string[]
     */
    public static function split(string $text, regex|string $separator, bool $paragraph = false): array {
        if ($text === '') {
            return [];
        }
        if ($separator === ' ') {
            return preg_split('/[ \t\n]+/', trim($text, " \t\n"), -1, PREG_SPLIT_NO_EMPTY);
        }
        if ($separator === '') {
            return command::chars($text);
        }
        if (is_string($separator)) {
            $text = $paragraph ? str_replace("\n", $separator, $text) : $text;
            return explode($separator, $text);
        }
        $text = regex::valid_utf8($text);
        $fields = [];
        $last = 0;
        foreach ($separator->matches($text) as [$start, $length]) {
            if ($length > 0) {
                array_push($fields, ...self::pieces(substr($text, $last, $start - $last), $paragraph));
                $last = $start + $length;
            }
        }
        array_push($fields, ...self::pieces(substr($text, $last), $paragraph));
        return $fields;
    }

    /**
     * Split a field at newlines in paragraph mode.
     *
     * @param string $text
     * @param bool $paragraph
     * @return string[]
     */
    private static function pieces(string $text, bool $paragraph): array {
        return $paragraph ? explode("\n", $text) : [$text];
    }

    /**
     * The gensub function of gawk.
     *
     * @param regex $regex
     * @param string $replacement
     * @param string $how "g" for all matches or the number of the match to replace.
     * @param string $text
     * @return string
     */
    public static function gensub(regex $regex, string $replacement, string $how, string $text): string {
        $all = $how !== '' && ($how[0] === 'g' || $how[0] === 'G');
        $which = $all ? 1 : max(1, (int)format::to_number($how));
        return $regex->replace($text, $replacement, $which, $all, true)[0];
    }
}
