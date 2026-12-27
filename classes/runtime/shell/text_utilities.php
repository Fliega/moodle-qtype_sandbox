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
 * Line-oriented text utilities.
 *
 * Sorting and character classes follow the C locale. cut -c and tr work on characters, not bytes, so that UTF-8 text
 * stays valid in the browser.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class text_utilities {
    /**
     * The cat utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function cat(command $cmd): void {
        $cmd->parse_options('nbsvETAetu', ['number' => 'n', 'number-nonblank' => 'b', 'squeeze-blank' => 's', 'show-ends' => 'E',
            'show-tabs' => 'T', 'show-all' => 'A']);
        $text = implode('', array_column($cmd->read_operands(), 1));
        if (!$cmd->has('nbsETAetv')) {
            $cmd->out($text);
            return;
        }
        $terminated = str_ends_with($text, "\n");
        $lines = command::lines($text);
        $number = 0;
        $blank = false;
        foreach ($lines as $i => $line) {
            if ($line === '' && $blank && $cmd->has('s')) {
                continue;
            }
            $blank = $line === '';
            $prefix = '';
            if ($cmd->has('b') ? $line !== '' : $cmd->has('n')) {
                $prefix = str_pad((string)++$number, 6, ' ', STR_PAD_LEFT) . "\t";
            }
            if ($cmd->has('TAt')) {
                $line = str_replace("\t", '^I', $line);
            }
            if ($cmd->has('vAet')) {
                $line = self::visible($line);
            }
            $newline = $i < count($lines) - 1 || $terminated;
            $cmd->out($prefix . $line . ($newline && $cmd->has('EAe') ? '$' : '') . ($newline ? "\n" : ''));
        }
    }

    /**
     * Show control characters and bytes outside ASCII the way cat -v does. Tabs stay as they are.
     *
     * @param string $line
     * @return string
     */
    private static function visible(string $line): string {
        return (string)preg_replace_callback('/[^\t -~]/', function (array $m): string {
            $code = ord($m[0]);
            $prefix = $code >= 128 ? 'M-' : '';
            $code &= 127;
            return $prefix . ($code < 32 || $code === 127 ? '^' . chr($code ^ 64) : chr($code));
        }, $line);
    }

    /**
     * Accept the historic "-5" and "+5" forms of head and tail.
     *
     * @param command $cmd
     * @return void
     */
    private static function historic_count(command $cmd): void {
        if (
            isset($cmd->args[0]) && preg_match('/^(-|\+)(\d+)$/', $cmd->args[0], $m)
                && ($m[1] === '-' || $cmd->name === 'tail')
        ) {
            array_splice($cmd->args, 0, 1, ['-n', ($m[1] === '+' ? '+' : '') . $m[2]]);
        }
        $cmd->parse_options('n:c:qvf', ['lines' => 'n', 'bytes' => 'c', 'quiet' => 'q', 'silent' => 'q', 'verbose' => 'v',
            'follow' => 'f']);
    }

    /**
     * Run head or tail over all operands.
     *
     * @param command $cmd
     * @param callable $select Receives the text, the count, its sign and whether it counts bytes.
     * @return void
     */
    private static function head_tail(command $cmd, callable $select): void {
        self::historic_count($cmd);
        $bytes = $cmd->has('c');
        $count = $cmd->value($bytes ? 'c' : 'n', '10');
        if (!preg_match('/^([-+]?)(\d{1,9})$/', $count, $m)) {
            throw new shell_error('invalid number of ' . ($bytes ? 'bytes' : 'lines') . ": '" . $count . "'");
        }
        $headers = $cmd->has('v') || (count($cmd->args) > 1 && !$cmd->has('q'));
        $separator = '';
        foreach ($cmd->args ?: ['-'] as $file) {
            $text = $cmd->read($file, "cannot open '%1\$s' for reading: %2\$s");
            if ($text === null) {
                continue;
            }
            if ($headers) {
                $cmd->out($separator . '==> ' . ($file === '-' ? 'standard input' : $file) . " <==\n");
                $separator = "\n";
            }
            $cmd->out($select($text, (int)$m[2], $m[1], $bytes));
        }
    }

    /**
     * Offset just after the n-th line.
     *
     * @param string $text
     * @param int $count
     * @return int
     */
    private static function line_offset(string $text, int $count): int {
        $pos = 0;
        while ($count-- > 0) {
            $end = strpos($text, "\n", $pos);
            if ($end === false) {
                return strlen($text);
            }
            $pos = $end + 1;
        }
        return $pos;
    }

    /**
     * Number of lines, counting an unterminated last line.
     *
     * @param string $text
     * @return int
     */
    private static function count_lines(string $text): int {
        return substr_count($text, "\n") + ($text !== '' && !str_ends_with($text, "\n") ? 1 : 0);
    }

    /**
     * The head utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function head(command $cmd): void {
        self::head_tail($cmd, function (string $text, int $count, string $sign, bool $bytes): string {
            if ($sign === '-') {
                $count = max(0, ($bytes ? strlen($text) : self::count_lines($text)) - $count);
            }
            return substr($text, 0, $bytes ? $count : self::line_offset($text, $count));
        });
    }

    /**
     * The tail utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function tail(command $cmd): void {
        self::head_tail($cmd, function (string $text, int $count, string $sign, bool $bytes): string {
            if ($sign === '+') {
                $skip = max(0, $count - 1);
            } else {
                $skip = max(0, ($bytes ? strlen($text) : self::count_lines($text)) - $count);
            }
            return substr($text, $bytes ? $skip : self::line_offset($text, $skip));
        });
    }

    /**
     * The wc utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function wc(command $cmd): void {
        $cmd->parse_options('lwcmL', ['lines' => 'l', 'words' => 'w', 'bytes' => 'c', 'chars' => 'm', 'max-line-length' => 'L']);
        $columns = array_values(array_filter(['l', 'w', 'm', 'c', 'L'], fn($c): bool => $cmd->has($c))) ?: ['l', 'w', 'c'];
        $rows = [];
        $total = array_fill_keys($columns, 0);
        $size = 0;
        $piped = !$cmd->args;
        foreach ($cmd->read_operands() as [$name, $text]) {
            $row = [];
            foreach ($columns as $column) {
                $row[$column] = self::count($text, $column);
                $total[$column] = $column === 'L' ? max($total[$column], $row[$column]) : $total[$column] + $row[$column];
            }
            $rows[] = [$row, $cmd->args ? ' ' . $name : ''];
            $size += strlen($text);
            $piped = $piped || $name === '-';
        }
        if (count($cmd->args) > 1) {
            $rows[] = [$total, ' total'];
        }
        // GNU wc sizes the columns from the file sizes, or uses 7 when it cannot know them.
        $width = count($columns) === 1 && count($cmd->args) < 2 ? 1 : ($piped ? 7 : strlen((string)$size));
        foreach ($rows as [$row, $name]) {
            $cells = array_map(fn($n): string => str_pad((string)$n, $width, ' ', STR_PAD_LEFT), $row);
            $cmd->out(implode(' ', $cells) . $name . "\n");
        }
    }

    /**
     * One count of the wc utility.
     *
     * @param string $text
     * @param string $column One of l, w, c, m, L.
     * @return int
     */
    private static function count(string $text, string $column): int {
        switch ($column) {
            case 'l':
                return substr_count($text, "\n");
            case 'w':
                return (int)preg_match_all('/[^ \t\n\r\f\x0b]+/', $text);
            case 'm':
                return mb_strlen($text, 'UTF-8');
            case 'L':
                return array_reduce(command::lines($text), fn($max, $line): int => max($max, mb_strlen($line, 'UTF-8')), 0);
        }
        return strlen($text);
    }

    /**
     * The uniq utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function uniq(command $cmd): void {
        $cmd->parse_options('cdDuif:s:w:', ['count' => 'c', 'repeated' => 'd', 'unique' => 'u', 'ignore-case' => 'i',
            'skip-fields' => 'f', 'skip-chars' => 's', 'check-chars' => 'w', 'all-repeated' => 'D']);
        $skipfields = $cmd->number('f', 0, 'number of fields to skip');
        $skipchars = $cmd->number('s', 0, 'number of bytes to skip');
        $width = $cmd->has('w') ? $cmd->number('w', 0, 'number of bytes to compare') : null;
        $target = $cmd->args[1] ?? null;
        $cmd->args = array_slice($cmd->args, 0, 1);
        $groups = [];
        $last = null;
        foreach ($cmd->operand_lines() as $line) {
            $key = $skipfields > 0 ? (string)preg_replace('/^([ \t]*[^ \t]+){0,' . $skipfields . '}/', '', $line) : $line;
            $key = substr($key, $skipchars, $width);
            $key = $cmd->has('i') ? regex::lower($key) : $key;
            if ($key === $last) {
                $groups[count($groups) - 1][1]++;
            } else {
                $groups[] = [$line, 1];
                $last = $key;
            }
        }
        $out = '';
        foreach ($groups as [$line, $count]) {
            if (($cmd->has('dD') && $count < 2) || ($cmd->has('u') && $count > 1)) {
                continue;
            }
            $row = ($cmd->has('c') ? str_pad((string)$count, 7, ' ', STR_PAD_LEFT) . ' ' : '') . $line . "\n";
            $out .= $cmd->has('D') ? str_repeat($row, $count) : $row;
        }
        if ($target === null) {
            $cmd->out($out);
        } else {
            $cmd->fs->write($cmd->fs->resolve($target), $out, false, $target);
        }
    }

    /**
     * The cut utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function cut(command $cmd): void {
        $cmd->parse_options('d:f:c:b:snC', ['delimiter' => 'd', 'fields' => 'f', 'characters' => 'c', 'bytes' => 'b',
            'only-delimited' => 's', 'complement' => 'C', 'output-delimiter' => 'o:']);
        $kinds = array_values(array_filter(['f', 'c', 'b'], fn($k): bool => $cmd->has($k)));
        if (!$kinds) {
            throw new shell_error('you must specify a list of bytes, characters, or fields');
        }
        if (count($kinds) > 1) {
            throw new shell_error('only one type of list may be specified');
        }
        $byfield = $kinds[0] === 'f';
        if (!$byfield && $cmd->has('d')) {
            throw new shell_error('an input delimiter may be specified only when operating on fields');
        }
        $delimiter = $cmd->value('d', "\t");
        if (mb_strlen($delimiter, 'UTF-8') > 1) {
            throw new shell_error('the delimiter must be a single character');
        }
        $delimiter = $delimiter === '' ? "\0" : $delimiter;
        $ranges = self::cut_ranges($cmd->value($kinds[0]), $byfield);
        $glue = $cmd->value('o', $byfield ? $delimiter : '');
        foreach ($cmd->operand_lines() as $line) {
            $cmd->pulse();
            if ($byfield && !str_contains($line, $delimiter)) {
                $cmd->out($cmd->has('s') ? '' : $line . "\n");
                continue;
            }
            $parts = $byfield ? explode($delimiter, $line) : command::chars($line);
            $chosen = [];
            foreach ($parts as $i => $part) {
                if (self::in_ranges($ranges, $i + 1) !== $cmd->has('C')) {
                    $chosen[] = $part;
                }
            }
            $cmd->out(command::join($glue, $chosen) . "\n");
        }
    }

    /**
     * Parse a cut list such as 1,3-5,7-.
     *
     * @param string $list
     * @param bool $byfield
     * @return array List of [first, last].
     * @throws shell_error When the list is invalid.
     */
    private static function cut_ranges(string $list, bool $byfield): array {
        $what = $byfield ? 'field' : 'byte/character position';
        $ranges = [];
        foreach (preg_split('/[, \t]/', $list) as $item) {
            if (!preg_match('/^(\d{0,9})(-?)(\d{0,9})$/', $item, $m) || $item === '' || $item === '-') {
                throw new shell_error('invalid ' . $what . " value '" . $item . "'");
            }
            $first = $m[1] === '' ? 1 : (int)$m[1];
            $last = $m[2] === '' ? $first : ($m[3] === '' ? PHP_INT_MAX : (int)$m[3]);
            if ($first === 0) {
                throw new shell_error($byfield ? 'fields are numbered from 1' : 'byte/character positions are numbered from 1');
            }
            if ($last < $first) {
                throw new shell_error('invalid decreasing range');
            }
            $ranges[] = [$first, $last];
        }
        return $ranges;
    }

    /**
     * Whether a position is part of a cut list.
     *
     * @param array $ranges
     * @param int $position
     * @return bool
     */
    private static function in_ranges(array $ranges, int $position): bool {
        foreach ($ranges as [$first, $last]) {
            if ($position >= $first && $position <= $last) {
                return true;
            }
        }
        return false;
    }

    /**
     * The tr utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function tr(command $cmd): void {
        $cmd->parse_options(
            'cCdst',
            ['complement' => 'c', 'delete' => 'd', 'squeeze-repeats' => 's', 'truncate-set1' => 't'],
            1,
            false
        );
        $cmd->need_operands($cmd->has('d') !== $cmd->has('s') ? 1 : 2);
        if (count($cmd->args) > ($cmd->has('d') && !$cmd->has('s') ? 1 : 2)) {
            throw new shell_error("extra operand '" . end($cmd->args) . "'");
        }
        $from = self::tr_set($cmd->args[0], 0);
        $to = isset($cmd->args[1]) ? self::tr_set($cmd->args[1], count($from)) : null;
        $complement = $cmd->has('cC');
        $member = array_fill_keys($from, true);
        $map = [];
        if (!$cmd->has('d') && $to !== null) {
            if (!$to) {
                throw new shell_error('when not truncating set1, string2 must be non-empty');
            }
            foreach ($complement ? [] : $from as $i => $c) {
                if (isset($to[$i]) || !$cmd->has('t')) {
                    $map[$c] = $to[$i] ?? end($to);
                }
            }
        }
        $squeeze = [];
        if ($cmd->has('s')) {
            $squeeze = $to === null ? $member : array_fill_keys($to, true);
        }
        $out = '';
        $previous = null;
        foreach (command::chars($cmd->stdin->read_all()) as $c) {
            $cmd->pulse();
            $inset = isset($member[$c]) !== $complement;
            if ($inset && $cmd->has('d')) {
                continue;
            }
            if ($inset && $to !== null && !$cmd->has('d')) {
                $c = $complement ? end($to) : ($map[$c] ?? $c);
            }
            $squeezable = $to === null ? isset($squeeze[$c]) !== $complement : isset($squeeze[$c]);
            if ($cmd->has('s') && $c === $previous && $squeezable) {
                continue;
            }
            $previous = $c;
            $out .= $c;
        }
        $cmd->out($out);
    }

    /**
     * Expand a tr set with escapes, ranges, classes and repeats.
     *
     * @param string $spec
     * @param int $length Length of the first set, for [c*]; 0 for the first set itself.
     * @return string[]
     * @throws shell_error When a range is reversed.
     */
    private static function tr_set(string $spec, int $length): array {
        $classes = ['alpha' => 'A-Za-z', 'digit' => '0-9', 'alnum' => '0-9A-Za-z', 'upper' => 'A-Z', 'lower' => 'a-z',
            'space' => "\t-\r ", 'blank' => "\t ", 'punct' => "!-/:-@[-\x60{-~", 'cntrl' => "\0-\x1f\x7f", 'print' => ' -~',
            'graph' => '!-~', 'xdigit' => '0-9A-Fa-f'];
        $spec = (string)preg_replace_callback('/\[:([a-z]+):\]/', function (array $m) use ($classes): string {
            return $classes[$m[1]] ?? throw new shell_error("invalid character class '" . $m[1] . "'");
        }, $spec);
        // Each item is [character, escaped].
        $items = [];
        $chars = command::chars($spec);
        $n = count($chars);
        $escapes = ['n' => "\n", 't' => "\t", 'r' => "\r", 'a' => "\x07", 'b' => "\x08", 'f' => "\f", 'v' => "\x0b"];
        for ($i = 0; $i < $n; $i++) {
            if ($chars[$i] !== '\\' || $i + 1 >= $n) {
                $items[] = [$chars[$i], false];
                continue;
            }
            $octal = '';
            while (strlen($octal) < 3 && preg_match('/^[0-7]$/', $chars[$i + 1] ?? '')) {
                $octal .= $chars[++$i];
            }
            $items[] = [$octal !== '' ? chr(octdec($octal) & 127) : ($escapes[$chars[++$i]] ?? $chars[$i]), true];
        }
        $set = [];
        $n = count($items);
        for ($i = 0; $i < $n; $i++) {
            if ($items[$i] === ['[', false] && ($items[$i + 2] ?? null) === ['*', false]) {
                $count = '';
                $j = $i + 3;
                while (ctype_digit($items[$j][0] ?? '')) {
                    $count .= $items[$j++][0];
                }
                if (($items[$j] ?? null) === [']', false]) {
                    $times = (int)$count > 0 ? (int)$count : max(0, $length - count($set) - ($n - $j - 1));
                    $set = array_merge($set, array_fill(0, min($times, 65536), $items[$i + 1][0]));
                    $i = $j;
                    continue;
                }
            }
            if (isset($items[$i + 2]) && $items[$i + 1] === ['-', false]) {
                $first = mb_ord($items[$i][0], 'UTF-8');
                $last = mb_ord($items[$i + 2][0], 'UTF-8');
                if ($last < $first) {
                    throw new shell_error("range-endpoints of '" . $items[$i][0] . '-' . $items[$i + 2][0]
                        . "' are in reverse collating sequence order");
                }
                for ($code = $first; $code <= min($last, $first + 65536); $code++) {
                    $set[] = (string)mb_chr($code, 'UTF-8');
                }
                $i += 2;
                continue;
            }
            $set[] = $items[$i][0];
        }
        return $set;
    }

    /**
     * The rev utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function rev(command $cmd): void {
        $cmd->parse_options('');
        foreach ($cmd->read_operands('cannot open %1$s: %2$s') as [, $text]) {
            $reversed = array_map(fn($line): string => implode('', array_reverse(command::chars($line))), command::lines($text));
            $cmd->out(implode("\n", $reversed) . (str_ends_with($text, "\n") ? "\n" : ''));
        }
    }

    /**
     * The tac utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function tac(command $cmd): void {
        $cmd->parse_options('');
        foreach ($cmd->read_operands("failed to open '%1\$s' for reading: %2\$s") as [, $text]) {
            $lines = preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY);
            $cmd->out(implode('', array_reverse($lines)));
        }
    }

    /**
     * The paste utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function paste(command $cmd): void {
        $cmd->parse_options('d:s', ['delimiters' => 'd', 'serial' => 's']);
        $delimiters = command::chars(format::escapes($cmd->value('d', "\t"), false)[0]) ?: [''];
        $columns = [];
        foreach ($cmd->args ?: ['-'] as $file) {
            $text = $file === '-' ? null : $cmd->read($file);
            if ($file !== '-' && $text === null) {
                return;
            }
            $columns[] = $file === '-' ? null : command::lines($text);
        }
        // Several "-" operands take turns reading standard input.
        $shared = array_keys($columns, null, true);
        if ($shared) {
            $lines = command::lines($cmd->stdin->read_all());
            foreach ($shared as $offset => $column) {
                $columns[$column] = [];
                $step = $cmd->has('s') ? 1 : count($shared);
                for ($i = $offset; $i < count($lines); $i += $step) {
                    $columns[$column][] = $lines[$i];
                }
            }
        }
        if (!$cmd->has('s')) {
            $rows = [];
            $height = max(array_map('count', $columns));
            for ($i = 0; $i < $height; $i++) {
                $rows[] = array_map(fn($column): string => $column[$i] ?? '', $columns);
            }
            $columns = $rows;
        }
        foreach ($columns as $cells) {
            $row = '';
            foreach ($cells as $i => $cell) {
                $row .= ($i > 0 ? $delimiters[($i - 1) % count($delimiters)] : '') . $cell;
            }
            $cmd->out($row . "\n");
        }
    }

    /**
     * The seq utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function seq(command $cmd): void {
        $cmd->parse_options('ws:f:', ['equal-width' => 'w', 'separator' => 's', 'format' => 'f'], 1, true, true);
        $cmd->need_operands(1);
        foreach ($cmd->args as $arg) {
            if (!preg_match('/^[+-]?(\d+\.?\d*|\.\d+)$/', $arg)) {
                throw new shell_error("invalid floating point argument: '" . $arg . "'");
            }
        }
        if (count($cmd->args) > 3) {
            throw new shell_error("extra operand '" . $cmd->args[3] . "'");
        }
        $last = array_pop($cmd->args);
        $first = $cmd->args[0] ?? '1';
        $step = $cmd->args[1] ?? '1';
        if ((float)$step === 0.0) {
            throw new shell_error("invalid Zero increment value: '" . $step . "'");
        }
        $digits = max(strlen(explode('.', $first)[1] ?? ''), strlen(explode('.', $step)[1] ?? ''));
        // Count in units of the last decimal so rounding errors do not add up.
        $scale = 10 ** min($digits, 9);
        $count = (int)floor(((float)$last - (float)$first) / (float)$step + 1e-9);
        if ($count > interpreter::MAX_OUTPUT) {
            throw new limit_error('output limit reached');
        }
        $values = [];
        $separator = $cmd->value('s', "\n");
        $size = 0;
        for ($i = 0; $i <= $count; $i++) {
            $value = round((float)$first * $scale + $i * round((float)$step * $scale)) / $scale;
            $values[] = $cmd->has('f') ? format::sprintf($cmd->value('f'), [$value]) : sprintf('%.' . $digits . 'F', $value);
            $size += strlen($values[$i]) + strlen($separator);
            if ($size > interpreter::MAX_OUTPUT + strlen($separator)) {
                throw new limit_error('output limit reached');
            }
        }
        if ($cmd->has('w') && $values) {
            $width = max(array_map('strlen', $values));
            $values = array_map(fn($v): string => format::sprintf('%0' . $width . '.' . $digits . 'f', [$v]), $values);
        }
        $cmd->out($values ? implode($separator, $values) . "\n" : '');
    }

    /**
     * The nl utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function nl(command $cmd): void {
        $cmd->parse_options('b:w:s:n:v:i:', ['body-numbering' => 'b', 'number-width' => 'w', 'number-separator' => 's',
            'number-format' => 'n', 'starting-line-number' => 'v', 'line-increment' => 'i']);
        $style = $cmd->value('b', 't');
        $width = max(1, min(1000, $cmd->number('w', 6, 'line number field width')));
        $separator = $cmd->value('s', "\t");
        $format = $cmd->value('n', 'rn');
        $number = $cmd->number('v', 1, 'starting line number');
        $step = $cmd->number('i', 1, 'line number increment');
        if (!in_array($format, ['ln', 'rn', 'rz'], true) || !preg_match('/^([atn]|p.*)$/', $style)) {
            throw new shell_error('invalid numbering format or style');
        }
        $regex = $style[0] === 'p' ? new regex(substr($style, 1)) : null;
        foreach ($cmd->operand_lines() as $line) {
            $numbered = $regex ? $regex->test($line) : ($style === 'a' || ($style === 't' && $line !== ''));
            if (!$numbered) {
                $cmd->out(str_repeat(' ', $width + strlen($separator)) . $line . "\n");
                continue;
            }
            $pad = $format === 'ln' ? STR_PAD_RIGHT : STR_PAD_LEFT;
            $cmd->out(str_pad((string)$number, $width, $format === 'rz' ? '0' : ' ', $pad) . $separator . $line . "\n");
            $number += $step;
        }
    }

    /**
     * The xargs utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function xargs(command $cmd): void {
        $cmd->parse_options('n:I:d:0rtL:P:', ['max-args' => 'n', 'delimiter' => 'd', 'null' => '0', 'no-run-if-empty' => 'r',
            'max-lines' => 'L', 'replace' => 'I', 'max-procs' => 'P'], 1, false);
        $base = $cmd->args ?: ['echo'];
        $input = $cmd->stdin->read_all();
        $replace = $cmd->value('I');
        if ($cmd->has('0d')) {
            $items = command::lines($input, $cmd->has('0') ? "\0" : (format::escapes($cmd->value('d'), false)[0] ?: "\0"));
        } else if ($replace !== null || $cmd->has('L')) {
            $items = array_values(array_filter(array_map('trim', command::lines($input)), fn($line): bool => $line !== ''));
        } else {
            $items = self::xargs_words($input);
        }
        $batch = $replace !== null ? 1 : $cmd->number('n', $cmd->number('L', 5000, 'number'), 'number');
        if ($batch < 1) {
            throw new shell_error('value for -n option should be >= 1');
        }
        if (!$items && $replace === null && !$cmd->has('r')) {
            $items = [null];
        }
        foreach (array_chunk($items, $batch) as $chunk) {
            $cmd->shell->tick();
            if ($replace !== null) {
                $argv = array_map(fn($arg): string => str_replace($replace, $chunk[0], $arg), $base);
            } else {
                $words = $cmd->has('L') ? array_merge(...array_map([self::class, 'xargs_words'], $chunk)) : $chunk;
                $argv = array_merge($base, array_filter($words, fn($word): bool => $word !== null));
            }
            [$chunks, $status] = $cmd->shell->call($argv);
            foreach ($chunks as [$fd, $text]) {
                $cmd->emit($fd, $text);
            }
            if ($status === 127 || $status === 126) {
                $cmd->status = $status;
                return;
            }
            $cmd->status = $status !== 0 ? 123 : $cmd->status;
        }
    }

    /**
     * Split xargs input into words, honouring quotes and backslashes.
     *
     * @param string|null $input
     * @return array
     * @throws shell_error When a quote is not closed.
     */
    private static function xargs_words(?string $input): array {
        if ($input === null) {
            return [null];
        }
        $words = [];
        preg_match_all('/(?:[^\s\'"\\\\]+|\'[^\'\n]*\'|"[^"\n]*"|\\\\[\s\S]|[\'"])+/', $input, $matches);
        foreach ($matches[0] as $word) {
            $quotes = '/\'([^\'\n]*)\'|"([^"\n]*)"|\\\\([\s\S])|([\'"])/';
            $words[] = (string)preg_replace_callback($quotes, function (array $m): string {
                if (isset($m[4])) {
                    throw new shell_error('unmatched ' . ($m[4] === '"' ? 'double' : 'single') . ' quote');
                }
                return $m[3] ?? $m[2] ?? $m[1];
            }, $word);
        }
        return $words;
    }
}
