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
 * C-style number and printf formatting shared by printf, awk and the comparators.
 *
 * PHP's own %e and %g output differs from C ("1.0e+20" instead of "1e+20"), so the conversions are built
 * here from correctly rounded %F and %e digits. amd/src/shell/format.js produces identical output.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class format {
    /**
     * Format a number the way awk prints it (integers without decimals, otherwise %.6g).
     *
     * @param float|int $value
     * @return string
     */
    public static function number(float|int $value): string {
        if (is_int($value)) {
            return (string)$value;
        }
        if (is_nan($value)) {
            return '+nan';
        }
        if (is_infinite($value)) {
            return $value < 0 ? '-inf' : '+inf';
        }
        if ($value == floor($value)) {
            return $value == 0.0 ? '0' : sprintf('%.0F', $value);
        }
        return self::conv_g($value, 6, false, false);
    }

    /**
     * Correctly rounded fixed notation with $prec decimals.
     *
     * @param float $value
     * @param int $prec
     * @return string
     */
    public static function conv_f(float $value, int $prec): string {
        if (is_nan($value)) {
            return 'nan';
        }
        if (is_infinite($value)) {
            return $value < 0 ? '-inf' : 'inf';
        }
        $prec = max(0, min($prec, 40));
        return sprintf('%.' . $prec . 'F', $value);
    }

    /**
     * Correctly rounded exponent notation with $prec decimals and a two-digit exponent.
     *
     * @param float $value
     * @param int $prec
     * @param bool $upper Use E instead of e.
     * @return string
     */
    public static function conv_e(float $value, int $prec, bool $upper = false): string {
        if (is_nan($value)) {
            return $upper ? 'NAN' : 'nan';
        }
        if (is_infinite($value)) {
            return ($value < 0 ? '-' : '') . ($upper ? 'INF' : 'inf');
        }
        $prec = max(0, min($prec, 40));
        $raw = sprintf('%.' . $prec . 'e', $value);
        if (!preg_match('/^(-?)(\d)(?:\.(\d+))?e([+-])(\d+)$/', $raw, $m)) {
            return $raw;
        }
        $mantissa = $m[2] . ($prec > 0 ? '.' . str_pad($m[3] ?? '', $prec, '0') : '');
        $exp = str_pad($m[5], 2, '0', STR_PAD_LEFT);
        return $m[1] . $mantissa . ($upper ? 'E' : 'e') . $m[4] . $exp;
    }

    /**
     * The %g conversion.
     *
     * @param float $value
     * @param int $prec Significant digits (0 means 1).
     * @param bool $alt The # flag keeps trailing zeros.
     * @param bool $upper Use E instead of e.
     * @return string
     */
    public static function conv_g(float $value, int $prec, bool $alt, bool $upper): string {
        if (is_nan($value) || is_infinite($value)) {
            return self::conv_e($value, 0, $upper);
        }
        $p = $prec === 0 ? 1 : $prec;
        if ($value == 0.0) {
            $x = 0;
        } else {
            $e = self::conv_e($value, $p - 1);
            $x = (int)substr($e, strpos($e, 'e') + 1);
        }
        if ($p > $x && $x >= -4) {
            $out = self::conv_f($value, $p - 1 - $x);
        } else {
            $out = self::conv_e($value, $p - 1, $upper);
        }
        if (!$alt) {
            if (preg_match('/^([^eE]*)([eE].*)?$/', $out, $m)) {
                $mant = $m[1];
                if (str_contains($mant, '.')) {
                    $mant = rtrim(rtrim($mant, '0'), '.');
                }
                $out = $mant . ($m[2] ?? '');
            }
        }
        return $out;
    }

    /**
     * Convert a value to a number the way awk and printf do (leading numeric prefix, otherwise 0).
     *
     * @param mixed $value
     * @return float|int
     */
    public static function to_number(mixed $value): float|int {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        $s = ltrim((string)$value, " \t\n\r");
        if (preg_match('/^0[xX][0-9a-fA-F]+/', $s, $m)) {
            return 0;
        }
        if (preg_match('/^[+-]?(\d+\.?\d*([eE][+-]?\d+)?|\.\d+([eE][+-]?\d+)?)/', $s, $m)) {
            $num = $m[0];
            if (preg_match('/^[+-]?\d+$/', $num) && strlen(ltrim($num, '+-')) < 16) {
                return (int)$num;
            }
            return (float)$num;
        }
        return 0;
    }

    /**
     * Truncate a number to an integer within the range both PHP and JavaScript represent exactly.
     *
     * @param float|int $num
     * @return int
     */
    public static function to_integer(float|int $num): int {
        if (is_nan((float)$num)) {
            return 0;
        }
        return (int)max(-9007199254740991, min(9007199254740991, $num));
    }

    /**
     * C printf with the conversions awk and the printf command support.
     *
     * @param string $fmt Format string (escape sequences already processed).
     * @param array $args Arguments (strings or numbers).
     * @param bool $reuse Behave like the printf command: reuse the format while arguments remain, allow missing arguments
     *     and check numbers.
     * @param string[] $invalid Receives the arguments of the printf command that are not numbers.
     * @return string
     * @throws shell_error When an argument is missing, except for the printf command.
     */
    public static function sprintf(string $fmt, array $args, bool $reuse = false, array &$invalid = []): string {
        $out = '';
        $argi = 0;
        $nargs = count($args);
        do {
            $consumed = false;
            $len = strlen($fmt);
            for ($i = 0; $i < $len; $i++) {
                $ch = $fmt[$i];
                if ($ch !== '%') {
                    $out .= $ch;
                    continue;
                }
                if ($i + 1 < $len && $fmt[$i + 1] === '%') {
                    $out .= '%';
                    $i++;
                    continue;
                }
                if (!preg_match('/\G%([-+ 0#\']*)(\*|\d+)?(?:\.(\*|\d*))?([diouxXcsbfFeEgG])/', $fmt, $m, 0, $i)) {
                    $out .= '%';
                    continue;
                }
                $i += strlen($m[0]) - 1;
                $flags = $m[1];
                $width = $m[2] ?? '';
                $prec = $m[3] ?? null;
                if (!isset($m[3]) || ($m[3] === '' && !str_contains($m[0], '.'))) {
                    $prec = null;
                }
                if ($width === '*') {
                    $width = (string)(int)self::to_number($args[$argi++] ?? 0);
                    $consumed = true;
                    if ((int)$width < 0) {
                        $flags .= '-';
                        $width = (string)abs((int)$width);
                    }
                }
                if ($prec === '*') {
                    $prec = (string)(int)self::to_number($args[$argi++] ?? 0);
                    $consumed = true;
                }
                $conv = $m[4];
                $arg = $args[$argi] ?? null;
                if (!$reuse && $argi >= $nargs) {
                    throw new shell_error('not enough arguments to satisfy format string', 2);
                }
                if ($reuse && $arg !== null && str_contains('diouxXfFeEgG', $conv)) {
                    $arg = self::shell_number((string)$arg, $invalid);
                }
                if ($argi < $nargs) {
                    $consumed = true;
                }
                $argi++;
                $out .= self::one($conv, $flags, $width === '' ? 0 : (int)$width, $prec === null ? null : (int)$prec, $arg);
            }
            if (strlen($out) > interpreter::MAX_OUTPUT) {
                throw new limit_error('output limit reached');
            }
        } while ($reuse && $consumed && $argi < $nargs);
        return $out;
    }

    /**
     * Numeric argument of the printf command: decimal, octal, hexadecimal or a quoted character.
     *
     * @param string $text
     * @param string[] $invalid Receives the text when it is not a number.
     * @return int|float|string
     */
    private static function shell_number(string $text, array &$invalid): int|float|string {
        if (preg_match('/^["\'](.)/su', $text, $m)) {
            return mb_ord($m[1], 'UTF-8');
        }
        if (preg_match('/^\s*([-+]?)(0[xX][0-9a-fA-F]+|0[0-7]+)$/D', $text, $m)) {
            return ($m[1] === '-' ? -1 : 1) * (int)arithmetic::number($m[2]);
        }
        if (!preg_match('/^\s*[-+]?(\d+\.?\d*|\.\d+)([eE][-+]?\d+)?$/D', $text)) {
            $invalid[] = $text;
        }
        return $text;
    }

    /**
     * Format one conversion.
     *
     * @param string $conv
     * @param string $flags
     * @param int $width
     * @param int|null $prec
     * @param mixed $arg
     * @return string
     */
    private static function one(string $conv, string $flags, int $width, ?int $prec, mixed $arg): string {
        $left = str_contains($flags, '-');
        $zero = str_contains($flags, '0') && !$left;
        $plus = str_contains($flags, '+');
        $space = str_contains($flags, ' ');
        $alt = str_contains($flags, '#');
        $sign = '';
        switch ($conv) {
            case 'b':
                return self::pad(self::escapes((string)$arg, true)[0], $width, $left, false, '');
            case 's':
                $s = $arg === null ? '' : (is_float($arg) || is_int($arg) ? self::number($arg) : (string)$arg);
                if ($prec !== null) {
                    $s = mb_substr($s, 0, $prec, 'UTF-8');
                }
                return self::pad($s, $width, $left, false, '');
            case 'c':
                $arg = $arg instanceof awk_strnum ? $arg->number : $arg;
                if (is_int($arg) || is_float($arg)) {
                    $s = mb_chr((int)$arg, 'UTF-8') ?: '';
                } else {
                    $s = mb_substr((string)($arg ?? ''), 0, 1, 'UTF-8');
                }
                return self::pad($s, $width, $left, false, '');
            case 'd':
            case 'i':
            case 'u':
                $num = self::to_number($arg ?? 0);
                $int = self::to_integer($num);
                $digits = is_float($num) && is_finite($num) && abs($num) > 9007199254740991 ? sprintf('%.0F', abs($num))
                    : (string)abs($int);
                if ($int < 0) {
                    $sign = '-';
                } else if ($plus) {
                    $sign = '+';
                } else if ($space) {
                    $sign = ' ';
                }
                if ($prec !== null) {
                    $digits = str_pad($digits, $prec, '0', STR_PAD_LEFT);
                    if ($prec === 0 && $int === 0) {
                        $digits = '';
                    }
                    $zero = false;
                }
                return self::pad($digits, $width, $left, $zero, $sign);
            case 'o':
            case 'x':
            case 'X':
                $num = self::to_number($arg ?? 0);
                $int = self::to_integer($num);
                $digits = $conv === 'o' ? decoct($int) : dechex($int);
                if ($conv === 'X') {
                    $digits = strtoupper($digits);
                }
                if ($prec !== null) {
                    $digits = str_pad($digits, $prec, '0', STR_PAD_LEFT);
                    $zero = false;
                }
                if ($alt && $int !== 0) {
                    $sign = $conv === 'o' ? '0' : ($conv === 'x' ? '0x' : '0X');
                }
                return self::pad($digits, $width, $left, $zero, $sign);
            default:
                $num = (float)self::to_number($arg ?? 0);
                $p = $prec ?? 6;
                if ($conv === 'f' || $conv === 'F') {
                    $s = self::conv_f(abs($num), $p);
                    if ($alt && $p === 0) {
                        $s .= '.';
                    }
                } else if ($conv === 'e' || $conv === 'E') {
                    $s = self::conv_e(abs($num), $p, $conv === 'E');
                } else {
                    $s = self::conv_g(abs($num), $p, $alt, $conv === 'G');
                }
                if ($num < 0) {
                    $sign = '-';
                } else if ($plus) {
                    $sign = '+';
                } else if ($space) {
                    $sign = ' ';
                }
                if (!is_finite($num)) {
                    $zero = false;
                }
                return self::pad($s, $width, $left, $zero, $sign);
        }
    }

    /**
     * Pad a converted value to the requested width.
     *
     * @param string $body
     * @param int $width
     * @param bool $left
     * @param bool $zero
     * @param string $sign
     * @return string
     */
    private static function pad(string $body, int $width, bool $left, bool $zero, string $sign): string {
        if ($width > interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
        $len = mb_strlen($sign . $body, 'UTF-8');
        if ($len >= $width) {
            return $sign . $body;
        }
        $fill = $width - $len;
        if ($left) {
            return $sign . $body . str_repeat(' ', $fill);
        }
        if ($zero) {
            return $sign . str_repeat('0', $fill) . $body;
        }
        return str_repeat(' ', $fill) . $sign . $body;
    }

    /**
     * Process backslash escapes as echo -e and printf do.
     *
     * @param string $text
     * @param bool $stopatc Whether \c stops output (echo -e).
     * @return array [processed text, stopped]
     */
    public static function escapes(string $text, bool $stopatc = true): array {
        $out = '';
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            $c = $text[$i];
            if ($c !== '\\' || $i + 1 >= $n) {
                $out .= $c;
                continue;
            }
            $next = $text[++$i];
            switch ($next) {
                case 'n':
                    $out .= "\n";
                    break;
                case 't':
                    $out .= "\t";
                    break;
                case 'r':
                    $out .= "\r";
                    break;
                case '\\':
                    $out .= '\\';
                    break;
                case 'a':
                    $out .= "\x07";
                    break;
                case 'b':
                    $out .= "\x08";
                    break;
                case 'f':
                    $out .= "\f";
                    break;
                case 'v':
                    $out .= "\v";
                    break;
                case 'e':
                    $out .= "\x1b";
                    break;
                case 'c':
                    if ($stopatc) {
                        return [$out, true];
                    }
                    $out .= '\\c';
                    break;
                case 'x':
                    if (!preg_match('/\G[0-9a-fA-F]{1,2}/', $text, $m, 0, $i + 1)) {
                        $out .= '\\x';
                        break;
                    }
                    $out .= chr((int)hexdec($m[0]));
                    $i += strlen($m[0]);
                    break;
                case '0':
                case '1':
                case '2':
                case '3':
                case '4':
                case '5':
                case '6':
                case '7':
                    // An octal code, with an extra leading zero for echo -e.
                    $digits = $next === '0' ? '' : $next;
                    while ($i + 1 < $n && strlen($digits) < 3 && $text[$i + 1] >= '0' && $text[$i + 1] <= '7') {
                        $digits .= $text[++$i];
                    }
                    $out .= chr(octdec($digits === '' ? '0' : $digits) & 255);
                    break;
                default:
                    $out .= '\\' . $next;
            }
        }
        return [$out, false];
    }
}
