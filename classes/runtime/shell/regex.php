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
 * POSIX regular expressions (BRE and ERE) translated into a pattern both PCRE and JavaScript understand.
 *
 * The browser emulator (amd/src/shell/regex.js) uses the same translation rules, so a pattern matches the
 * same lines in the student's terminal and in the server-side replay. Only constructs that behave the same
 * in PCRE with the u modifier and in JavaScript with the u flag are emitted.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class regex {
    /** @var array<string, string> POSIX character classes and their explicit equivalents. */
    private const CLASSES = [
        'alpha' => 'a-zA-Z',
        'digit' => '0-9',
        'alnum' => 'a-zA-Z0-9',
        'upper' => 'A-Z',
        'lower' => 'a-z',
        'space' => ' \t\n\r\f\x0b',
        'blank' => ' \t',
        'punct' => '!-\/:-@\[-\x60{-~',
        'xdigit' => '0-9A-Fa-f',
        'word' => 'a-zA-Z0-9_',
        'cntrl' => '\x00-\x1f\x7f',
        'print' => ' -~',
        'graph' => '!-~',
    ];

    /** @var string Characters that must be escaped to be literal outside a bracket expression. */
    private const SYNTAX = '^$\\.*+?()[]{}|/';

    /** @var int Flag: extended syntax (grep -E, awk, sed -E) instead of basic. */
    public const EXTENDED = 1;

    /** @var int Flag: ignore case. */
    public const ICASE = 2;

    /** @var int Flag: the pattern is a fixed string (grep -F). */
    public const FIXED = 4;

    /** @var int Flag: match whole words only (grep -w). */
    public const WORD = 8;

    /** @var int Flag: match whole lines only (grep -x). */
    public const LINE = 16;

    /** @var int Flag: \n and \t are escapes inside bracket expressions (sed). */
    public const SEDCLASS = 32;

    /** @var int Flag: every backslash is an escape inside bracket expressions (awk). */
    public const AWKCLASS = 64;

    /** @var int Flag: Perl syntax (grep -P), limited to what JavaScript understands as well. */
    public const PERL = 128;

    /** @var string A word character, spelled out because \w depends on Unicode settings. */
    private const WORDCHAR = '[a-zA-Z0-9_]';

    /** @var string Whitespace, spelled out for the same reason. */
    private const SPACES = ' \t\n\r\f\x0b';

    /** @var string The translated pattern source. */
    public readonly string $source;

    /** @var string The compiled PCRE pattern including delimiters and modifiers. */
    private string $pcre;

    /**
     * Create a regular expression from a POSIX pattern.
     *
     * @param string $pattern The pattern as typed by the user.
     * @param int $flags Combination of the class constants.
     * @throws shell_error When the pattern is invalid.
     */
    public function __construct(string $pattern, int $flags = 0) {
        $source = ($flags & self::FIXED) ? self::escape_literal($pattern) : self::translate($pattern, $flags);
        if ($flags & self::WORD) {
            $source = '(?<!' . self::WORDCHAR . ')(?:' . $source . ')(?!' . self::WORDCHAR . ')';
        }
        if ($flags & self::LINE) {
            $source = '^(?:' . $source . ')$';
        }
        $this->source = $source;
        // The D modifier makes $ match only at the very end, as in JavaScript.
        $this->pcre = '/' . $source . '/uD' . (($flags & self::ICASE) ? 'i' : '');
        if (@preg_match($this->pcre, '') === false) {
            throw new shell_error('Invalid regular expression');
        }
    }

    /**
     * Number of groups in the pattern.
     *
     * @return int
     */
    public function groups(): int {
        // The added empty alternative always matches, and unmatched groups are listed as null.
        preg_match('/(?:' . $this->source . ')|/u', '', $m, PREG_UNMATCHED_AS_NULL);
        return count($m) - 1;
    }

    /**
     * Test whether the pattern matches anywhere in the subject.
     *
     * @param string $subject
     * @return bool
     */
    public function test(string $subject): bool {
        $result = @preg_match($this->pcre, self::valid_utf8($subject));
        if ($result === false) {
            throw new limit_error('regular expression is too complex');
        }
        return $result === 1;
    }

    /**
     * Find the first match at or after an offset.
     *
     * Offsets are native string offsets (bytes here, UTF-16 units in the JavaScript twin). Callers that show an
     * offset to the user convert it to characters first.
     *
     * @param string $subject Valid UTF-8, see valid_utf8().
     * @param int $offset
     * @return array|null [start, length, groups (list of string|null)] or null.
     */
    public function exec(string $subject, int $offset = 0): ?array {
        $result = @preg_match($this->pcre, $subject, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset);
        if ($result === false) {
            throw new limit_error('regular expression is too complex');
        }
        if ($result === 0) {
            return null;
        }
        return [$m[0][1], strlen($m[0][0]), array_column($m, 0)];
    }

    /**
     * Iterate over all non-overlapping matches.
     *
     * Like the GNU tools, an empty match right after the previous match is skipped.
     *
     * @param string $subject Valid UTF-8, see valid_utf8().
     * @return \Generator Yields [start, length, groups].
     */
    public function matches(string $subject): \Generator {
        return $this->matches_from($subject, 0);
    }

    /**
     * Iterate over the matches from an offset on.
     *
     * @param string $subject Valid UTF-8, see valid_utf8().
     * @param int $offset
     * @return \Generator Yields [start, length, groups].
     */
    public function matches_from(string $subject, int $offset): \Generator {
        $lastend = -1;
        $length = strlen($subject);
        while ($offset <= $length) {
            $m = $this->exec($subject, $offset);
            if ($m === null) {
                return;
            }
            [$start, $len] = $m;
            if ($len > 0) {
                yield $m;
                $offset = $lastend = $start + $len;
                continue;
            }
            if ($start !== $lastend) {
                yield $m;
            }
            $offset = $start + self::char_length($subject, $start);
        }
    }

    /**
     * Length of the character at an offset, at least 1.
     *
     * @param string $subject
     * @param int $offset
     * @return int
     */
    private static function char_length(string $subject, int $offset): int {
        $byte = ord($subject[$offset] ?? "\0");
        if ($byte < 0xC0) {
            return 1;
        }
        return $byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4);
    }

    /**
     * Replace matches using sed or awk replacement syntax.
     *
     * @param string $subject
     * @param string $replacement Replacement text: & is the match, \1 to \9 are groups (sed).
     * @param int $which First match to replace, counted from 1.
     * @param bool $all Replace the following matches too.
     * @param bool $sedstyle True for sed (\1..\9, \n, \U...), false for awk sub/gsub (only & and \&).
     * @return array [new string, number of replacements]
     */
    public function replace(string $subject, string $replacement, int $which, bool $all, bool $sedstyle): array {
        $subject = self::valid_utf8($subject);
        $result = '';
        $count = 0;
        $last = 0;
        $index = 0;
        foreach ($this->matches($subject) as [$start, $len, $groups]) {
            $index++;
            if ($index < $which) {
                continue;
            }
            $result .= substr($subject, $last, $start - $last);
            $result .= $sedstyle ? self::sed_replacement($replacement, $groups) : self::awk_replacement($replacement, $groups);
            if (strlen($result) > interpreter::MAX_OUTPUT) {
                throw new limit_error('output limit reached');
            }
            $last = $start + $len;
            $count++;
            if (!$all) {
                break;
            }
        }
        return [$count === 0 ? $subject : $result . substr($subject, $last), $count];
    }

    /**
     * Expand & in an awk replacement.
     *
     * @param string $replacement
     * @param array $groups
     * @return string
     */
    private static function awk_replacement(string $replacement, array $groups): string {
        if (!str_contains($replacement, '&') && !str_contains($replacement, '\\')) {
            return $replacement;
        }
        $out = '';
        $n = strlen($replacement);
        for ($i = 0; $i < $n; $i++) {
            $c = $replacement[$i];
            $next = $replacement[$i + 1] ?? '';
            if ($c === '\\' && ($next === '&' || $next === '\\')) {
                $out .= $next;
                $i++;
            } else {
                $out .= $c === '&' ? $groups[0] : $c;
            }
            self::check_length($out);
        }
        return $out;
    }

    /**
     * Expand &, backreferences, escapes and case conversions in a sed replacement.
     *
     * @param string $replacement
     * @param array $groups
     * @return string
     */
    private static function sed_replacement(string $replacement, array $groups): string {
        $out = '';
        $case = '';
        $once = '';
        $n = strlen($replacement);
        for ($i = 0; $i < $n; $i++) {
            $piece = $replacement[$i];
            if ($piece === '&') {
                $piece = (string)$groups[0];
            } else if ($piece === '\\' && $i + 1 < $n) {
                $next = $replacement[++$i];
                if (str_contains('ULE', $next)) {
                    $case = $next === 'E' ? '' : $next;
                    $once = '';
                    continue;
                }
                if ($next === 'u' || $next === 'l') {
                    $once = $next;
                    continue;
                }
                if ($next === 'x' && preg_match('/\G[0-9a-fA-F]{1,2}/', $replacement, $m, 0, $i + 1)) {
                    $out .= self::valid_utf8(chr((int)hexdec($m[0])));
                    $i += strlen($m[0]);
                    continue;
                }
                $piece = ctype_digit($next) ? (string)($groups[(int)$next] ?? '') : (['n' => "\n", 't' => "\t"][$next] ?? $next);
            }
            if ($piece === '') {
                continue;
            }
            // Only ASCII letters change case, so the result does not depend on the locale.
            if ($case !== '') {
                $piece = $case === 'U' ? self::upper($piece) : self::lower($piece);
            }
            if ($once !== '') {
                $piece = ($once === 'u' ? self::upper($piece[0]) : self::lower($piece[0])) . substr($piece, 1);
                $once = '';
            }
            $out .= $piece;
            self::check_length($out);
        }
        return $out;
    }

    /**
     * Stop a replacement that repeats a long match many times.
     *
     * @param string $text
     * @return void
     * @throws limit_error
     */
    private static function check_length(string $text): void {
        if (strlen($text) > interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
    }

    /**
     * Upper-case ASCII letters.
     *
     * @param string $text
     * @return string
     */
    public static function upper(string $text): string {
        return strtr($text, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    }

    /**
     * Lower-case ASCII letters.
     *
     * @param string $text
     * @return string
     */
    public static function lower(string $text): string {
        return strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /**
     * Escape a fixed string so it matches literally.
     *
     * @param string $text
     * @return string
     */
    public static function escape_literal(string $text): string {
        $out = '';
        foreach (self::chars($text) as $c) {
            $out .= self::literal($c);
        }
        return $out;
    }

    /**
     * Escape one character for use outside a bracket expression.
     *
     * @param string $c
     * @return string
     */
    private static function literal(string $c): string {
        if ($c === "\n") {
            return '\n';
        }
        if ($c === "\t") {
            return '\t';
        }
        return (strlen($c) === 1 && str_contains(self::SYNTAX, $c)) ? '\\' . $c : $c;
    }

    /**
     * Escape one character for use inside a bracket expression.
     *
     * @param string $c
     * @return string
     */
    private static function class_literal(string $c): string {
        return (strlen($c) === 1 && str_contains('\\]-[^/', $c)) ? '\\' . $c : $c;
    }

    /**
     * Split a string into UTF-8 characters.
     *
     * @param string $text
     * @return string[]
     */
    private static function chars(string $text): array {
        if ($text === '') {
            return [];
        }
        return mb_str_split(self::valid_utf8($text), 1, 'UTF-8');
    }

    /**
     * Replace invalid UTF-8 so PCRE with the u modifier never fails on binary input.
     *
     * @param string $text
     * @return string
     */
    public static function valid_utf8(string $text): string {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /**
     * Translate a POSIX pattern into the shared PCRE/JavaScript dialect.
     *
     * @param string $pattern
     * @param int $flags
     * @return string
     * @throws shell_error On unbalanced brackets or parentheses.
     */
    public static function translate(string $pattern, int $flags): string {
        if ($flags & self::PERL) {
            if (preg_match('/^(?:[^\\\\]|\\\\.)*?(?:\(\*|\(\?(?![:=!]|<[=!a-zA-Z])|\\\\[QEAZzGRXpPhHvVN]|[*+?}]\+)/s', $pattern)) {
                throw new shell_error('this Perl syntax is not supported');
            }
            return (string)preg_replace('/\\\\.(*SKIP)(*FAIL)|\//s', '\/', $pattern);
        }
        $extended = (bool)($flags & self::EXTENDED);
        $c = self::chars($pattern);
        $n = count($c);
        $out = '';
        // Output offsets of the open groups.
        $open = [];
        // Output offset of the last item a quantifier can apply to, or null.
        $atom = null;
        $repeated = false;
        for ($i = 0; $i < $n; $i++) {
            $ch = $c[$i];
            $escaped = false;
            if ($ch === '\\') {
                if ($i + 1 >= $n) {
                    throw new shell_error('Trailing backslash');
                }
                $ch = $c[++$i];
                $escaped = true;
            }
            // In basic syntax \( \) \| \+ \? \{ are operators; in extended syntax the bare characters are.
            $operator = $escaped !== $extended && str_contains('()|+?{', $ch);
            if ($operator && $ch === '(') {
                $open[] = strlen($out);
                $out .= '(';
                $atom = null;
                continue;
            }
            if ($operator && $ch === ')') {
                if (!$open) {
                    throw new shell_error('Unmatched ) or \\)');
                }
                $out .= ')';
                $atom = array_pop($open);
                $repeated = false;
                continue;
            }
            if ($operator && $ch === '|') {
                $out .= '|';
                $atom = null;
                continue;
            }
            $quantifier = null;
            if (($ch === '*' && !$escaped) || ($operator && ($ch === '+' || $ch === '?'))) {
                $quantifier = $ch;
            } else if ($operator && $ch === '{') {
                [$quantifier, $end] = self::interval($c, $i, !$extended);
                if (!$extended && ($quantifier === null || $atom === null)) {
                    throw new shell_error('Invalid preceding regular expression');
                }
                if ($quantifier !== null && $atom !== null) {
                    $i = $end;
                }
            }
            if ($quantifier !== null && $atom === null && $extended && $ch !== '{') {
                // Extended syntax ignores a quantifier that has nothing to repeat.
                continue;
            }
            if ($quantifier !== null && $atom !== null) {
                if ($repeated) {
                    // A second quantifier would mean lazy or possessive matching in PCRE.
                    $out = substr($out, 0, $atom) . '(?:' . substr($out, $atom) . ')';
                }
                $out .= $quantifier;
                $repeated = true;
                continue;
            }
            if (
                !$escaped && $ch === '^' && ($extended || $i === 0 || ($i >= 2 && $c[$i - 2] === '\\'
                    && ($c[$i - 1] === '(' || $c[$i - 1] === '|')))
            ) {
                $out .= '^';
                $atom = null;
                continue;
            }
            if (
                !$escaped && $ch === '$' && ($extended || $i === $n - 1 || ($c[$i + 1] === '\\'
                    && in_array($c[$i + 2] ?? '', [')', '|'], true)))
            ) {
                $out .= '$';
                $atom = null;
                continue;
            }
            $atom = strlen($out);
            $repeated = false;
            if ($escaped) {
                $out .= self::escape($ch);
            } else if ($ch === '[') {
                [$class, $i] = self::bracket($c, $i, $flags);
                $out .= $class;
            } else {
                $out .= $ch === '.' ? '[\s\S]' : self::literal($ch);
            }
        }
        if ($open) {
            throw new shell_error('Unmatched ( or \\(');
        }
        return $out;
    }

    /**
     * Translate a backslash escape that is not an operator.
     *
     * @param string $ch The character after the backslash.
     * @return string
     */
    private static function escape(string $ch): string {
        $w = self::WORDCHAR;
        $map = [
            '<' => "(?<!$w)(?=$w)",
            '>' => "(?<=$w)(?!$w)",
            'b' => "(?:(?<!$w)(?=$w)|(?<=$w)(?!$w))",
            'B' => "(?:(?<!$w)(?!$w)|(?<=$w)(?=$w))",
            'w' => $w,
            'W' => '[^a-zA-Z0-9_]',
            's' => '[' . self::SPACES . ']',
            'S' => '[^' . self::SPACES . ']',
            'n' => '\n',
            't' => '\t',
        ];
        if ($ch >= '1' && $ch <= '9') {
            return '(?:\\' . $ch . ')';
        }
        return $map[$ch] ?? self::literal($ch);
    }

    /**
     * Parse an interval expression such as {2,5}.
     *
     * @param string[] $c Pattern characters.
     * @param int $i Index of the opening brace.
     * @param bool $bre True when the closing brace is written as \}.
     * @return array [interval or null, index of the last consumed character]
     */
    private static function interval(array $c, int $i, bool $bre): array {
        $j = $i + 1;
        $body = '';
        $n = count($c);
        while ($j < $n && (ctype_digit($c[$j]) || $c[$j] === ',')) {
            $body .= $c[$j];
            $j++;
        }
        if ($bre) {
            if ($j + 1 >= $n || $c[$j] !== '\\' || $c[$j + 1] !== '}') {
                return [null, $i];
            }
            $end = $j + 1;
        } else {
            if ($j >= $n || $c[$j] !== '}') {
                return [null, $i];
            }
            $end = $j;
        }
        if (!preg_match('/^(\d+)(,(\d*))?$/', $body, $m)) {
            if (preg_match('/^,(\d+)$/', $body, $m2)) {
                return ['{0,' . $m2[1] . '}', $end];
            }
            return [null, $i];
        }
        return ['{' . $body . '}', $end];
    }

    /**
     * Translate a bracket expression starting at index $i.
     *
     * @param string[] $c
     * @param int $i Index of the opening bracket.
     * @param int $flags
     * @return array [class source, index of the closing bracket]
     * @throws shell_error When the bracket is not closed.
     */
    private static function bracket(array $c, int $i, int $flags): array {
        $n = count($c);
        $j = $i + 1;
        $negate = false;
        if ($j < $n && $c[$j] === '^') {
            $negate = true;
            $j++;
        }
        $items = '';
        $first = true;
        while ($j < $n) {
            $ch = $c[$j];
            if ($ch === ']' && !$first) {
                return ['[' . ($negate ? '^' : '') . $items . ']', $j];
            }
            $first = false;
            if ($ch === '[' && $j + 1 < $n && $c[$j + 1] === ':') {
                $close = $j + 2;
                $name = '';
                while ($close < $n && $c[$close] !== ':') {
                    $name .= $c[$close];
                    $close++;
                }
                if ($close + 1 < $n && $c[$close + 1] === ']' && isset(self::CLASSES[$name])) {
                    $items .= self::CLASSES[$name];
                    $j = $close + 2;
                    continue;
                }
                throw new shell_error('Invalid character class name');
            }
            [$from, $j] = self::bracket_char($c, $j, $flags);
            if ($j + 1 < $n && $c[$j] === '-' && $c[$j + 1] !== ']') {
                [$to, $j] = self::bracket_char($c, $j + 1, $flags);
                if (mb_ord($to, 'UTF-8') < mb_ord($from, 'UTF-8')) {
                    throw new shell_error('Invalid range end');
                }
                $items .= self::class_literal($from) . '-' . self::class_literal($to);
                continue;
            }
            $items .= self::class_literal($from);
        }
        throw new shell_error('Unmatched [, [^, [:, [., or [=');
    }

    /**
     * Read one character of a bracket expression, resolving the escapes sed and awk allow there.
     *
     * @param string[] $c
     * @param int $j
     * @param int $flags
     * @return array [character, index after it]
     */
    private static function bracket_char(array $c, int $j, int $flags): array {
        $next = $c[$j + 1] ?? '';
        if ($c[$j] === '\\' && $next !== '' && ($flags & (self::SEDCLASS | self::AWKCLASS))) {
            $escapes = ['n' => "\n", 't' => "\t"];
            if (isset($escapes[$next])) {
                return [$escapes[$next], $j + 2];
            }
            if ($flags & self::AWKCLASS) {
                return [$next, $j + 2];
            }
        }
        return [$c[$j], $j + 1];
    }
}
