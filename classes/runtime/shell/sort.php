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
 * The sort utility with key definitions, comparing in the C locale.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sort {
    /** @var array<string, int> Month names for -M. */
    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8,
        'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];

    /**
     * Run the utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function run(command $cmd): void {
        $cmd->parse_options('bdfghiMnrRVuscCk:t:o:zmS:T:', ['ignore-leading-blanks' => 'b', 'dictionary-order' => 'd',
            'ignore-case' => 'f', 'general-numeric-sort' => 'g', 'human-numeric-sort' => 'h', 'month-sort' => 'M',
            'numeric-sort' => 'n', 'reverse' => 'r', 'version-sort' => 'V', 'unique' => 'u', 'stable' => 's', 'check' => 'c',
            'key' => 'k', 'field-separator' => 't', 'output' => 'o'], 2);
        if ($cmd->has('RzST')) {
            throw new shell_error('options -R, -z, -S and -T are not supported', 2);
        }
        $separator = $cmd->value('t');
        $separator = $separator === '\0' ? "\0" : $separator;
        if ($separator !== null && strlen($separator) !== 1) {
            throw new shell_error($separator === '' ? 'empty tab' : "multi-character tab '" . $separator . "'", 2);
        }
        $global = implode('', array_filter(str_split('bdfghiMnrV'), fn($letter): bool => $cmd->has($letter)));
        $keys = [];
        foreach ($cmd->values('k') as $spec) {
            $keys[] = self::parse_key($spec, $global);
        }
        $keys = $keys ?: [['start' => [0, 0], 'end' => null, 'options' => $global, 'b' => str_contains($global, 'b'),
            'eb' => false]];
        $lines = [];
        foreach ($cmd->read_operands('cannot read: %1$s: %2$s', 2) as [, $content]) {
            $cmd->shell->check_time();
            array_push($lines, ...command::lines($content));
        }
        if ($cmd->status !== 0) {
            return;
        }
        $items = [];
        foreach ($lines as $line) {
            $cmd->pulse();
            $values = [];
            foreach ($keys as $key) {
                $values[] = self::key_value(self::extract($line, $key, $separator), $key['options']);
            }
            $items[] = [$line, $values];
        }
        $bykeys = function (array $a, array $b) use ($keys, $cmd): int {
            $cmd->pulse();
            foreach ($keys as $i => $key) {
                $result = self::compare($a[1][$i], $b[1][$i]);
                if ($result !== 0) {
                    return str_contains($key['options'], 'r') ? -$result : $result;
                }
            }
            return 0;
        };
        // Lines with equal keys are ordered by the whole line, unless -s or -u is given.
        $lastresort = !$cmd->has('su');
        $compare = function (array $a, array $b) use ($bykeys, $lastresort, $cmd): int {
            $result = $bykeys($a, $b);
            if ($result === 0 && $lastresort) {
                $result = strcmp($a[0], $b[0]) <=> 0;
                $result = $cmd->has('r') ? -$result : $result;
            }
            return $result;
        };
        if ($cmd->has('cC')) {
            self::check($cmd, $items, $compare);
            return;
        }
        usort($items, $compare);
        $out = '';
        $previous = null;
        foreach ($items as $item) {
            if ($cmd->has('u') && $previous !== null && $bykeys($previous, $item) === 0) {
                continue;
            }
            $previous = $item;
            $out .= $item[0] . "\n";
        }
        $target = $cmd->value('o');
        if ($target === null) {
            $cmd->out($out);
        } else {
            $cmd->fs->write($cmd->fs->resolve($target), $out, false, $target);
        }
    }

    /**
     * Report the first line that is out of order.
     *
     * @param command $cmd
     * @param array $items
     * @param callable $compare
     * @return void
     */
    private static function check(command $cmd, array $items, callable $compare): void {
        for ($i = 1; $i < count($items); $i++) {
            $result = $compare($items[$i - 1], $items[$i]);
            if ($result > 0 || ($result === 0 && $cmd->has('u'))) {
                $cmd->status = 1;
                if ($cmd->has('c')) {
                    $cmd->error(($cmd->args[0] ?? '-') . ':' . ($i + 1) . ': disorder: ' . $items[$i][0]);
                }
                return;
            }
        }
    }

    /**
     * Parse a key definition such as 2,2nr or 1.3b,1.5.
     *
     * @param string $spec
     * @param string $global Ordering options that apply to keys without their own.
     * @return array
     * @throws shell_error When the definition is invalid.
     */
    private static function parse_key(string $spec, string $global): array {
        if (!preg_match('/^(\d{1,9})(?:\.(\d{1,9}))?([bdfghiMnrV]*)(?:,(\d{1,9})(?:\.(\d{1,9}))?([bdfghiMnrV]*))?$/', $spec, $m)) {
            throw new shell_error("invalid field specification '" . $spec . "'", 2);
        }
        if ((int)$m[1] === 0 || (isset($m[4]) && (int)$m[4] === 0)) {
            throw new shell_error("field number is zero: invalid field specification '" . $spec . "'", 2);
        }
        $own = $m[3] . ($m[6] ?? '');
        $inherit = $own === '';
        return [
            'start' => [(int)$m[1] - 1, max(0, (int)($m[2] ?? 0) - 1)],
            'end' => isset($m[4]) ? [(int)$m[4], (int)($m[5] ?? 0)] : null,
            'options' => $inherit ? $global : $own,
            'b' => str_contains($inherit ? $global : $m[3], 'b'),
            'eb' => str_contains($inherit ? $global : ($m[6] ?? ''), 'b'),
        ];
    }

    /**
     * Text of a key within a line.
     *
     * @param string $line
     * @param array $key
     * @param string|null $separator Null for blank-separated fields.
     * @return string
     */
    private static function extract(string $line, array $key, ?string $separator): string {
        [$field, $char] = $key['start'];
        $length = strlen($line);
        $start = self::field_offset($line, $field, $separator);
        if ($key['b']) {
            $start += strspn($line, " \t", $start);
        }
        $start = min($length, $start + $char);
        if ($key['end'] === null) {
            return substr($line, $start);
        }
        [$field, $char] = $key['end'];
        if ($char === 0) {
            // The whole field, without the separator after it.
            $end = self::field_offset($line, $field - 1, $separator);
            if ($separator === null) {
                $end += strspn($line, " \t", $end);
                $end += strcspn($line, " \t", $end);
            } else {
                $end += strcspn($line, $separator, $end);
            }
        } else {
            $end = self::field_offset($line, $field - 1, $separator);
            if ($key['eb']) {
                $end += strspn($line, " \t", $end);
            }
            $end = min($length, $end + $char);
        }
        return $end > $start ? substr($line, $start, $end - $start) : '';
    }

    /**
     * Offset where a field starts; blank-separated fields include their leading blanks.
     *
     * @param string $line
     * @param int $field Zero-based field number.
     * @param string|null $separator
     * @return int
     */
    private static function field_offset(string $line, int $field, ?string $separator): int {
        $pos = 0;
        $length = strlen($line);
        while ($field-- > 0 && $pos < $length) {
            if ($separator === null) {
                $pos += strspn($line, " \t", $pos);
                $pos += strcspn($line, " \t", $pos);
            } else {
                $pos = min($length, $pos + strcspn($line, $separator, $pos) + 1);
            }
        }
        return $pos;
    }

    /**
     * Precompute the comparable value of a key.
     *
     * @param string $text
     * @param string $options
     * @return array [kind, value]
     */
    private static function key_value(string $text, string $options): array {
        if (str_contains($options, 'n')) {
            return ['n', self::decimal($text)];
        }
        if (str_contains($options, 'h')) {
            $order = preg_match('/^[ \t]*-?[\d.]+([KkMGTPEZY])/', $text, $m) ? strpos('KMGTPEZY', strtoupper($m[1])) + 1 : 0;
            return ['h', [$order, self::decimal($text)]];
        }
        if (str_contains($options, 'g')) {
            $isnumber = preg_match('/^\s*[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?/', $text, $m);
            return ['g', $isnumber ? (float)trim($m[0]) : -INF];
        }
        if (str_contains($options, 'M')) {
            return ['g', self::MONTHS[strtoupper(substr(ltrim($text, " \t"), 0, 3))] ?? 0];
        }
        if (str_contains($options, 'V')) {
            return ['V', $text];
        }
        if (str_contains($options, 'd')) {
            $text = (string)preg_replace('/[^A-Za-z0-9 \t]/', '', $text);
        }
        if (str_contains($options, 'i')) {
            $text = (string)preg_replace('/[^ -~]/', '', $text);
        }
        return ['s', str_contains($options, 'f') ? regex::upper($text) : $text];
    }

    /**
     * Parse a decimal number of any length for sort -n.
     *
     * @param string $text
     * @return array [sign, integer digits, fraction digits]
     */
    private static function decimal(string $text): array {
        preg_match('/^[ \t]*(-?)(\d*)(?:\.(\d*))?/', $text, $m);
        $integer = ltrim($m[2] ?? '', '0');
        $fraction = rtrim($m[3] ?? '', '0');
        $sign = $integer === '' && $fraction === '' ? 0 : (($m[1] ?? '') === '-' ? -1 : 1);
        return [$sign, $integer, $fraction];
    }

    /**
     * Compare two precomputed key values.
     *
     * @param array $a
     * @param array $b
     * @return int Negative, zero or positive.
     */
    private static function compare(array $a, array $b): int {
        switch ($a[0]) {
            case 'n':
                return self::compare_decimal($a[1], $b[1]);
            case 'h':
                [$aorder, $anumber] = $a[1];
                [$border, $bnumber] = $b[1];
                $scale = $anumber[0] * $aorder <=> $bnumber[0] * $border;
                return $anumber[0] === $bnumber[0] && $scale !== 0 ? $scale : self::compare_decimal($anumber, $bnumber);
            case 'g':
                return $a[1] <=> $b[1];
            case 'V':
                return self::compare_versions($a[1], $b[1]);
        }
        return strcmp($a[1], $b[1]) <=> 0;
    }

    /**
     * Compare two parsed decimals.
     *
     * @param array $a
     * @param array $b
     * @return int
     */
    private static function compare_decimal(array $a, array $b): int {
        if ($a[0] !== $b[0]) {
            return $a[0] <=> $b[0];
        }
        $result = strlen($a[1]) <=> strlen($b[1]) ?: strcmp($a[1], $b[1]) <=> 0 ?: strcmp($a[2], $b[2]) <=> 0;
        return $a[0] < 0 ? -$result : $result;
    }

    /**
     * Compare two version strings: digit runs by value, everything else by character.
     *
     * @param string $a
     * @param string $b
     * @return int
     */
    private static function compare_versions(string $a, string $b): int {
        preg_match_all('/\d+|\D+/', $a, $first);
        preg_match_all('/\d+|\D+/', $b, $second);
        foreach ($first[0] as $i => $left) {
            $right = $second[0][$i] ?? null;
            if ($right === null) {
                return 1;
            }
            if (ctype_digit($left) && ctype_digit($right)) {
                $result = self::compare_decimal(self::decimal($left), self::decimal($right));
            } else {
                $result = strcmp($left, $right) <=> 0;
            }
            if ($result !== 0) {
                return $result;
            }
        }
        return count($first[0]) <=> count($second[0]);
    }
}
