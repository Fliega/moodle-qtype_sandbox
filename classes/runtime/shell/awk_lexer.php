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
 * Splits an awk program into tokens.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class awk_lexer {
    /** @var string[] Reserved words. */
    private const KEYWORDS = ['BEGIN', 'END', 'function', 'func', 'if', 'else', 'while', 'for', 'do', 'break', 'continue',
        'next', 'nextfile', 'exit', 'return', 'delete', 'in', 'getline', 'print', 'printf'];

    /** @var string[] Operators, longest first. */
    private const OPERATORS = ['**=', '&&', '||', '++', '--', '+=', '-=', '*=', '/=', '%=', '^=', '**', '==', '<=', '>=', '!=',
        '!~', '>>', '{', '}', '(', ')', '[', ']', ';', ',', '+', '-', '*', '/', '%', '^', '!', '<', '>', '|', '?', ':', '~',
        '$', '='];

    /**
     * Tokenise a program.
     *
     * Token types: num, str, regex, name, call (a name directly followed by a parenthesis), builtin, key, op, eof.
     *
     * @param string $src
     * @return array List of [type, value].
     * @throws shell_error On characters awk does not know.
     */
    public static function tokens(string $src): array {
        $tokens = [];
        $pos = 0;
        $length = strlen($src);
        while ($pos < $length) {
            if (preg_match('/\G(?:[ \t\r]+|\\\\\r?\n|#[^\n]*)/', $src, $m, 0, $pos)) {
                $pos += strlen($m[0]);
                continue;
            }
            $c = $src[$pos];
            if ($c === "\n") {
                $tokens[] = ['op', "\n"];
                $pos++;
            } else if ($c === '"') {
                [$text, $pos] = self::string($src, $pos + 1);
                $tokens[] = ['str', $text];
            } else if ($c === '/' && self::regex_allowed($tokens)) {
                [$text, $pos] = self::regex($src, $pos + 1);
                $tokens[] = ['regex', $text];
            } else if (preg_match('/\G(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/', $src, $m, 0, $pos)) {
                // A leading zero marks an octal number in program text.
                $tokens[] = ['num', (float)(preg_match('/^0[0-7]+$/D', $m[0]) ? octdec($m[0]) : $m[0])];
                $pos += strlen($m[0]);
            } else if (preg_match('/\G[A-Za-z_]\w*/', $src, $m, 0, $pos)) {
                $pos += strlen($m[0]);
                $tokens[] = self::word($m[0], ($src[$pos] ?? '') === '(');
            } else {
                $op = self::operator($src, $pos);
                $tokens[] = ['op', ['**' => '^', '**=' => '^='][$op] ?? $op];
                $pos += strlen($op);
            }
        }
        $tokens[] = ['eof', ''];
        return $tokens;
    }

    /**
     * Classify a word.
     *
     * @param string $word
     * @param bool $called Whether a parenthesis follows directly.
     * @return array
     */
    private static function word(string $word, bool $called): array {
        if (in_array($word, self::KEYWORDS, true)) {
            return ['key', $word === 'func' ? 'function' : $word];
        }
        if (awk_functions::has($word)) {
            return ['builtin', $word];
        }
        return [$called ? 'call' : 'name', $word];
    }

    /**
     * Match an operator.
     *
     * @param string $src
     * @param int $pos
     * @return string
     * @throws shell_error
     */
    private static function operator(string $src, int $pos): string {
        foreach (self::OPERATORS as $op) {
            if (substr_compare($src, $op, $pos, strlen($op)) === 0) {
                return $op;
            }
        }
        throw new shell_error('syntax error near ' . substr($src, $pos, 10), 1);
    }

    /**
     * Whether a slash starts a regular expression rather than a division.
     *
     * @param array $tokens Tokens so far.
     * @return bool
     */
    private static function regex_allowed(array $tokens): bool {
        if (!$tokens) {
            return true;
        }
        [$type, $value] = end($tokens);
        if ($type === 'op') {
            return !in_array($value, [')', ']', '$', '++', '--'], true);
        }
        return $type === 'key';
    }

    /**
     * Read a string literal.
     *
     * @param string $src
     * @param int $pos Offset after the opening quote.
     * @return array [text, offset after the closing quote]
     * @throws shell_error When the string is not closed.
     */
    private static function string(string $src, int $pos): array {
        $escapes = ['n' => "\n", 't' => "\t", 'r' => "\r", '\\' => '\\', '"' => '"', '/' => '/', 'a' => "\x07", 'b' => "\x08",
            'f' => "\f", 'v' => "\x0b"];
        $out = '';
        $length = strlen($src);
        while ($pos < $length) {
            $c = $src[$pos++];
            if ($c === '"') {
                return [$out, $pos];
            }
            if ($c === "\n") {
                break;
            }
            if ($c !== '\\' || $pos >= $length) {
                $out .= $c;
                continue;
            }
            if (preg_match('/\G[0-7]{1,3}/', $src, $m, 0, $pos)) {
                $out .= chr(octdec($m[0]) & 255);
                $pos += strlen($m[0]);
                continue;
            }
            $next = $src[$pos++];
            // An unknown escape keeps its backslash, so "\." still works as a regular expression.
            $out .= $next === "\n" ? '' : ($escapes[$next] ?? '\\' . $next);
        }
        throw new shell_error('unterminated string', 1);
    }

    /**
     * Read a regular expression literal.
     *
     * @param string $src
     * @param int $pos Offset after the opening slash.
     * @return array [pattern, offset after the closing slash]
     * @throws shell_error When the expression is not closed.
     */
    private static function regex(string $src, int $pos): array {
        $out = '';
        $length = strlen($src);
        $inclass = false;
        while ($pos < $length && $src[$pos] !== "\n") {
            $c = $src[$pos++];
            if ($c === '/' && !$inclass) {
                return [$out, $pos];
            }
            if ($c === '\\' && $pos < $length) {
                $next = $src[$pos++];
                $out .= $next === '/' ? '/' : '\\' . $next;
                continue;
            }
            if ($c === '[' && !$inclass) {
                $inclass = true;
                // A bracket that comes first in the class is literal.
                preg_match('/\G\^?\]?/', $src, $m, 0, $pos);
                $c .= $m[0];
                $pos += strlen($m[0]);
            } else if ($c === '[' && preg_match('/\G:[a-z]+:\]/', $src, $m, 0, $pos)) {
                $c .= $m[0];
                $pos += strlen($m[0]);
            } else if ($c === ']') {
                $inclass = false;
            }
            $out .= $c;
        }
        throw new shell_error('unterminated regexp', 1);
    }
}
