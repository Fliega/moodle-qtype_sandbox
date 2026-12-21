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
 * The diff utility with normal and unified output.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class diff {
    /** @var int Greatest number of differing lines that is compared line by line. */
    private const MAX_EDITS = 2000;

    /**
     * Run the utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function run(command $cmd): void {
        $cmd->args = array_map(fn($arg): string => (string)preg_replace('/^-(\d+)$/', '-U$1', $arg), $cmd->args);
        $cmd->parse_options('uU:qsiwbBrNa', ['unified' => 'u', 'brief' => 'q', 'report-identical-files' => 's',
            'ignore-case' => 'i', 'ignore-all-space' => 'w', 'ignore-space-change' => 'b', 'recursive' => 'r',
            'new-file' => 'N'], 2);
        if ($cmd->has('B')) {
            throw new shell_error('option -B is not supported', 2);
        }
        $cmd->need_operands(2, 2);
        if (count($cmd->args) > 2) {
            throw new shell_error("extra operand '" . $cmd->args[2] . "'", 2);
        }
        [$old, $new] = $cmd->args;
        $olddir = $old !== '-' && $cmd->fs->is_dir($cmd->fs->resolve($old));
        $newdir = $new !== '-' && $cmd->fs->is_dir($cmd->fs->resolve($new));
        if ($olddir && $newdir) {
            self::directories($cmd, rtrim($old, '/'), rtrim($new, '/'));
            return;
        }
        // A file compared with a directory means the file of the same name in it.
        $old = $olddir ? rtrim($old, '/') . '/' . filesystem::basename($cmd->fs->resolve($new)) : $old;
        $new = $newdir ? rtrim($new, '/') . '/' . filesystem::basename($cmd->fs->resolve($old)) : $new;
        self::files($cmd, $old, $new, '');
    }

    /**
     * Compare two directories.
     *
     * @param command $cmd
     * @param string $old
     * @param string $new
     * @return void
     */
    private static function directories(command $cmd, string $old, string $new): void {
        $cmd->shell->tick();
        $first = $cmd->fs->list($cmd->fs->resolve($old));
        $second = $cmd->fs->list($cmd->fs->resolve($new));
        $names = array_unique(array_merge($first, $second));
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if (!in_array($name, $second, true) || !in_array($name, $first, true)) {
                $cmd->out('Only in ' . (in_array($name, $first, true) ? $old : $new) . ': ' . $name . "\n");
                $cmd->status = max(1, $cmd->status);
                continue;
            }
            $left = $old . '/' . $name;
            $right = $new . '/' . $name;
            $isdir = $cmd->fs->is_dir($cmd->fs->resolve($left));
            if ($isdir !== $cmd->fs->is_dir($cmd->fs->resolve($right))) {
                $kinds = $isdir ? ['directory', 'regular file'] : ['regular file', 'directory'];
                $cmd->out('File ' . $left . ' is a ' . $kinds[0] . ' while file ' . $right . ' is a ' . $kinds[1] . "\n");
                $cmd->status = max(1, $cmd->status);
            } else if (!$isdir) {
                $options = implode(' ', array_map(fn($o): string => '-' . $o, array_filter(
                    ['r', 'u', 'i', 'w', 'b'],
                    fn($o): bool => $cmd->has($o)
                )));
                self::files($cmd, $left, $right, 'diff ' . ($options === '' ? '' : $options . ' ') . $left . ' ' . $right . "\n");
            } else if ($cmd->has('r')) {
                self::directories($cmd, $left, $right);
            } else {
                $cmd->out('Common subdirectories: ' . $left . ' and ' . $right . "\n");
            }
        }
    }

    /**
     * Compare two files.
     *
     * @param command $cmd
     * @param string $old
     * @param string $new
     * @param string $header Printed before the differences of a directory comparison.
     * @return void
     */
    private static function files(command $cmd, string $old, string $new, string $header): void {
        $left = $cmd->read($old, '%1$s: %2$s', 2);
        $right = $cmd->read($new, '%1$s: %2$s', 2);
        if ($left === null || $right === null) {
            return;
        }
        [$a, $akeys] = self::split($cmd, $left);
        [$b, $bkeys] = self::split($cmd, $right);
        if ($akeys === $bkeys) {
            $cmd->out($cmd->has('s') ? 'Files ' . $old . ' and ' . $new . " are identical\n" : '');
            return;
        }
        $cmd->status = max(1, $cmd->status);
        if ($cmd->has('q')) {
            $cmd->out('Files ' . $old . ' and ' . $new . " differ\n");
            return;
        }
        $changes = self::changes($cmd, $akeys, $bkeys);
        $cmd->out($header);
        if ($cmd->has('uU')) {
            $cmd->out('--- ' . $old . "\n+++ " . $new . "\n");
            self::unified($cmd, $a, $b, $changes, max(0, $cmd->number('U', 3, 'context length', 2)));
        } else {
            self::normal($cmd, $a, $b, $changes);
        }
    }

    /**
     * Split a file into display lines and comparison keys.
     *
     * @param command $cmd
     * @param string $text
     * @return array [lines including newlines, keys]
     */
    private static function split(command $cmd, string $text): array {
        $lines = array_map(fn($line): string => $line . "\n", command::lines($text));
        if ($lines && !str_ends_with($text, "\n")) {
            $lines[count($lines) - 1] = substr(end($lines), 0, -1);
        }
        $keys = $lines;
        if ($cmd->has('w')) {
            $keys = preg_replace('/\s+/', '', $keys);
        } else if ($cmd->has('b')) {
            $keys = preg_replace(['/\s+$/', '/\s+/'], ['', ' '], $keys);
        }
        return [$lines, $cmd->has('i') ? array_map([regex::class, 'lower'], $keys) : $keys];
    }

    /**
     * Find the changed ranges with the greedy algorithm of Myers.
     *
     * @param command $cmd
     * @param string[] $a
     * @param string[] $b
     * @return array List of [old start, old end, new start, new end], ends exclusive.
     * @throws limit_error When the files differ too much.
     */
    private static function changes(command $cmd, array $a, array $b): array {
        $n = count($a);
        $m = count($b);
        $prefix = 0;
        while ($prefix < $n && $prefix < $m && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        while ($n > $prefix && $m > $prefix && $a[$n - 1] === $b[$m - 1]) {
            $n--;
            $m--;
        }
        $removed = [];
        $added = [];
        foreach (self::trace($cmd, $a, $b, $prefix, $n, $m) as [$kind, $index]) {
            if ($kind === '-') {
                $removed[$index] = true;
            } else {
                $added[$index] = true;
            }
        }
        self::shift($removed, $a);
        self::shift($added, $b);
        $changes = [];
        $i = $j = 0;
        while ($i < count($a) || $j < count($b)) {
            if (!isset($removed[$i]) && !isset($added[$j])) {
                $i++;
                $j++;
                continue;
            }
            [$si, $sj] = [$i, $j];
            while (isset($removed[$i])) {
                $i++;
            }
            while (isset($added[$j])) {
                $j++;
            }
            $changes[] = [$si, $i, $sj, $j];
        }
        return $changes;
    }

    /**
     * Shortest edit script between two ranges.
     *
     * @param command $cmd
     * @param string[] $a
     * @param string[] $b
     * @param int $base First index that differs.
     * @param int $aend End of the range in $a.
     * @param int $bend End of the range in $b.
     * @return array List of ["-", index in a] and ["+", index in b].
     */
    private static function trace(command $cmd, array $a, array $b, int $base, int $aend, int $bend): array {
        $n = $aend - $base;
        $m = $bend - $base;
        $v = [1 => 0];
        $history = [];
        for ($d = 0; $d <= $n + $m; $d++) {
            if ($d > self::MAX_EDITS) {
                throw new limit_error('files differ too much');
            }
            $cmd->shell->check_time();
            $row = [];
            for ($k = -$d; $k <= $d; $k += 2) {
                $down = $k === -$d || ($k !== $d && ($v[$k - 1] ?? -1) < ($v[$k + 1] ?? -1));
                $x = $down ? ($v[$k + 1] ?? 0) : $v[$k - 1] + 1;
                $y = $x - $k;
                while ($x < $n && $y < $m && $y >= 0 && $a[$base + $x] === $b[$base + $y]) {
                    $x++;
                    $y++;
                }
                $row[$k] = [$x, $down];
                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    $history[] = $row;
                    break 2;
                }
            }
            $history[] = $row;
        }
        // Walk back from the end.
        $script = [];
        $k = $n - $m;
        for ($d = count($history) - 1; $d > 0; $d--) {
            $down = $history[$d][$k][1];
            $k = $down ? $k + 1 : $k - 1;
            $x = $history[$d - 1][$k][0];
            $script[] = $down ? ['+', $base + $x - $k] : ['-', $base + $x];
        }
        return $script;
    }

    /**
     * Move each run of changed lines down as far as possible, as GNU diff does.
     *
     * @param array $changed Changed line numbers as keys.
     * @param string[] $lines
     * @return void
     */
    private static function shift(array &$changed, array $lines): void {
        $n = count($lines);
        for ($i = $n - 1; $i >= 0; $i--) {
            if (!isset($changed[$i]) || isset($changed[$i + 1])) {
                continue;
            }
            $start = $i;
            while (isset($changed[$start - 1])) {
                $start--;
            }
            $end = $i;
            while ($end + 1 < $n && !isset($changed[$end + 1]) && $lines[$start] === $lines[$end + 1]) {
                unset($changed[$start]);
                $changed[$end + 1] = true;
                $start++;
                $end++;
            }
            $i = min($i, $start);
        }
    }

    /**
     * Print changes in the normal format.
     *
     * @param command $cmd
     * @param string[] $a
     * @param string[] $b
     * @param array $changes
     * @return void
     */
    private static function normal(command $cmd, array $a, array $b, array $changes): void {
        $range = fn(int $from, int $to): string => $to - $from > 1 ? ($from + 1) . ',' . $to : (string)$to;
        foreach ($changes as [$a1, $a2, $b1, $b2]) {
            $kind = $a1 === $a2 ? 'a' : ($b1 === $b2 ? 'd' : 'c');
            $cmd->out($range($a1, $a2) . $kind . $range($b1, $b2) . "\n");
            self::print_lines($cmd, '< ', array_slice($a, $a1, $a2 - $a1));
            $cmd->out($kind === 'c' ? "---\n" : '');
            self::print_lines($cmd, '> ', array_slice($b, $b1, $b2 - $b1));
        }
    }

    /**
     * Print lines with a marker, noting a missing final newline.
     *
     * @param command $cmd
     * @param string $marker
     * @param string[] $lines
     * @return void
     */
    private static function print_lines(command $cmd, string $marker, array $lines): void {
        foreach ($lines as $line) {
            $cmd->out($marker . $line . (str_ends_with($line, "\n") ? '' : "\n\\ No newline at end of file\n"));
        }
    }

    /**
     * Print changes in the unified format.
     *
     * @param command $cmd
     * @param string[] $a
     * @param string[] $b
     * @param array $changes
     * @param int $context
     * @return void
     */
    private static function unified(command $cmd, array $a, array $b, array $changes, int $context): void {
        $hunks = [];
        foreach ($changes as $change) {
            $last = count($hunks) - 1;
            if ($last >= 0 && $change[0] - end($hunks[$last])[1] <= 2 * $context) {
                $hunks[$last][] = $change;
            } else {
                $hunks[] = [$change];
            }
        }
        $range = fn(int $start, int $length): string => $length === 1 ? (string)($start + 1)
            : ($length === 0 ? $start : $start + 1) . ',' . $length;
        foreach ($hunks as $hunk) {
            $lead = min($context, $hunk[0][0]);
            $final = end($hunk);
            $trail = min($context, count($a) - $final[1]);
            [$astart, $bstart] = [$hunk[0][0] - $lead, $hunk[0][2] - $lead];
            $cmd->out('@@ -' . $range($astart, $final[1] + $trail - $astart) . ' +'
                . $range($bstart, $final[3] + $trail - $bstart) . " @@\n");
            $at = $astart;
            foreach ($hunk as [$a1, $a2, $b1, $b2]) {
                self::print_lines($cmd, ' ', array_slice($a, $at, $a1 - $at));
                self::print_lines($cmd, '-', array_slice($a, $a1, $a2 - $a1));
                self::print_lines($cmd, '+', array_slice($b, $b1, $b2 - $b1));
                $at = $a2;
            }
            self::print_lines($cmd, ' ', array_slice($a, $at, $trail));
        }
    }
}
