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

namespace qtype_sandbox\grading;

/**
 * Compares tables cell by cell with a tolerance for numbers.
 *
 * Cells are the values the SQL runtime returns: null, int, float, string, ['blob' => hex] or ['infinity' => sign]. A number
 * equals a text that looks the same, because nobody can see the difference in a result table.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class table_matcher {
    /** @var int Largest number of row comparisons for rows that differ in rounding. */
    private const MAX_COMPARISONS = 2000000;

    /**
     * Create a matcher.
     *
     * @param float $tolerance Largest difference between equal numbers.
     */
    public function __construct(
        /** @var float Largest difference between equal numbers. */
        private readonly float $tolerance
    ) {
    }

    /**
     * Compare a result table with the expected one.
     *
     * @param array $expected columns and rows.
     * @param array $actual columns and rows.
     * @param array $settings strictcolumnnames, strictroworder and ignoreextracolumns.
     * @return array [score between 0 and 1, list of issues]. The score is 1 only when the tables match.
     */
    public function compare(array $expected, array $actual, array $settings): array {
        $best = [-1.0, []];
        foreach ($this->column_maps($expected, $actual, $settings['strictcolumnnames']) as $map) {
            $result = $this->compare_mapped($expected, $actual, $settings, $map);
            if ($result[0] > $best[0]) {
                $best = $result;
            }
            if ($best[0] >= 1.0) {
                break;
            }
        }
        return $best;
    }

    /**
     * Possible assignments of expected to actual columns, most likely first.
     *
     * @param array $expected
     * @param array $actual
     * @param bool $strict Whether only columns with the exact name correspond.
     * @return \Generator Yields arrays of actual column numbers by expected column number.
     */
    private function column_maps(array $expected, array $actual, bool $strict): \Generator {
        if ($strict) {
            yield self::map_equal($expected['columns'], $actual['columns']);
            return;
        }
        $common = min(count($expected['columns']), count($actual['columns']));
        yield $common ? range(0, $common - 1) : [];
        yield self::map_equal(
            array_map(\core_text::strtolower(...), $expected['columns']),
            array_map(\core_text::strtolower(...), $actual['columns'])
        );
        yield self::map_equal(self::column_contents($expected), self::column_contents($actual));
    }

    /**
     * Assign each expected value to the first unused equal actual value.
     *
     * @param string[] $expected
     * @param string[] $actual
     * @return int[]
     */
    private static function map_equal(array $expected, array $actual): array {
        $map = [];
        foreach ($expected as $i => $value) {
            $found = array_search($value, $actual, true);
            if ($found !== false) {
                $map[$i] = $found;
                unset($actual[$found]);
            }
        }
        return $map;
    }

    /**
     * A fingerprint of the values in each column, regardless of their order.
     *
     * @param array $table
     * @return string[]
     */
    private static function column_contents(array $table): array {
        $contents = [];
        foreach (array_keys($table['columns']) as $i) {
            $keys = array_map(self::cell_key(...), array_column($table['rows'], $i));
            sort($keys, SORT_STRING);
            $contents[$i] = sha1(serialize($keys));
        }
        return $contents;
    }

    /**
     * Compare tables for one assignment of columns.
     *
     * @param array $expected
     * @param array $actual
     * @param array $settings
     * @param int[] $map
     * @return array [score, issues]
     */
    private function compare_mapped(array $expected, array $actual, array $settings, array $map): array {
        $wanted = count($expected['columns']);
        $given = count($actual['columns']);
        $issues = [];
        if ($settings['ignoreextracolumns'] ? $given < $wanted : $given !== $wanted) {
            $issues[] = ['key' => 'columns', 'a' => ['expected' => $wanted, 'actual' => $given]];
        }
        $missing = array_diff_key($expected['columns'], $map);
        if ($settings['strictcolumnnames'] && $missing) {
            $issues[] = ['key' => 'columnnames', 'a' => implode(', ', $missing)];
        }
        $ordered = self::longest_increasing(array_values($map));
        if ($ordered < count($map)) {
            $issues[] = ['key' => 'columnorder', 'a' => null];
        }
        $total = $settings['ignoreextracolumns'] ? $wanted : max($wanted, $given);
        if (!$map || !$total) {
            return [0.0, $issues];
        }
        $rows = array_map(fn(array $row): array => array_intersect_key($row, $map), $expected['rows']);
        $rows = array_map(array_values(...), $rows);
        $candidates = array_map(
            fn(array $row): array => array_map(fn(int $i): mixed => $row[$i], array_values($map)),
            $actual['rows']
        );
        [$score, $rowissue] = $this->compare_rows($rows, $candidates, $settings['strictroworder']);
        if ($rowissue) {
            $issues[] = $rowissue;
        }
        return [$score * $ordered / $total, $issues];
    }

    /**
     * Compare lists of rows.
     *
     * @param array $expected
     * @param array $actual
     * @param bool $strictorder
     * @return array [score, issue or null]
     */
    public function compare_rows(array $expected, array $actual, bool $strictorder): array {
        if ($this->same_rows($expected, $actual)) {
            return [1.0, null];
        }
        $pairs = $this->pair($expected, $actual);
        $matched = count($pairs);
        $sum = count($expected) + count($actual);
        if (2 * $matched === $sum) {
            if (!$strictorder) {
                return [1.0, null];
            }
            return [self::longest_increasing($pairs) / $matched, ['key' => 'roworder', 'a' => null]];
        }
        $counts = ['expected' => count($expected), 'actual' => count($actual), 'matched' => $matched];
        $key = $counts['expected'] === $counts['actual'] ? 'rowvalues' : 'rowcount';
        $matched = $strictorder ? self::longest_increasing($pairs) : $matched;
        return [2 * $matched / $sum, ['key' => $key, 'a' => $counts]];
    }

    /**
     * Whether two lists contain equal rows in the same order.
     *
     * @param array $expected
     * @param array $actual
     * @return bool
     */
    private function same_rows(array $expected, array $actual): bool {
        if (count($expected) !== count($actual)) {
            return false;
        }
        foreach ($expected as $i => $row) {
            if (!$this->rows_equal($row, $actual[$i])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Pair equal rows of two lists. Each row is used once.
     *
     * @param array $expected
     * @param array $actual
     * @return int[] Row numbers of the second list by row number of the first, in the order of the first.
     */
    public function pair(array $expected, array $actual): array {
        $byrow = [];
        foreach ($actual as $i => $row) {
            $byrow[self::row_key($row)][] = $i;
        }
        $byrow = array_map(array_reverse(...), $byrow);
        $pairs = [];
        foreach ($expected as $i => $row) {
            $key = self::row_key($row);
            if (!empty($byrow[$key])) {
                $pairs[$i] = array_pop($byrow[$key]);
            }
        }
        $expected = array_diff_key($expected, $pairs);
        $actual = array_diff_key($actual, array_flip($pairs));
        if ($this->tolerance > 0 && $expected && $actual) {
            $pairs += $this->pair_rounded($expected, $actual);
            ksort($pairs);
        }
        return $pairs;
    }

    /**
     * Pair rows whose numbers differ within the tolerance.
     *
     * Rows are looked up by the numeric column with the most different values, so that few of them have to be compared.
     *
     * @param array $expected Rows without an exact partner.
     * @param array $actual Rows without an exact partner.
     * @return int[]
     */
    private function pair_rounded(array $expected, array $actual): array {
        $column = self::most_varied_column($expected);
        if ($column === null) {
            return [];
        }
        $groups = [];
        foreach ($actual as $i => $row) {
            $groups[$this->group_key($row, $column, 0)][$i] = $row;
        }
        $pairs = [];
        $left = self::MAX_COMPARISONS;
        foreach ($expected as $i => $row) {
            foreach ([0, -1, 1] as $shift) {
                $key = $this->group_key($row, $column, $shift);
                foreach ($groups[$key] ?? [] as $j => $candidate) {
                    if (--$left < 0) {
                        return $pairs;
                    }
                    if ($this->rows_equal($row, $candidate)) {
                        $pairs[$i] = $j;
                        unset($groups[$key][$j]);
                        continue 3;
                    }
                }
            }
        }
        return $pairs;
    }

    /**
     * The column with the most different numbers.
     *
     * @param array $rows
     * @return int|null Null when there are no numbers.
     */
    private static function most_varied_column(array $rows): ?int {
        $values = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                if (is_int($cell) || is_float($cell)) {
                    $values[$i][self::cell_key($cell)] = true;
                }
            }
        }
        if (!$values) {
            return null;
        }
        $counts = array_map('count', $values);
        return array_search(max($counts), $counts, true);
    }

    /**
     * Key of the rows that can be equal within the tolerance: the cells without numbers and an interval of one number.
     *
     * @param array $row
     * @param int $column
     * @param int $shift Number of intervals to add.
     * @return string
     */
    private function group_key(array $row, int $column, int $shift): string {
        $cells = [];
        foreach ($row as $i => $cell) {
            if (!is_int($cell) && !is_float($cell)) {
                $cells[] = self::cell_key($cell);
            } else {
                $cells[] = $i === $column ? sprintf('%.0f', floor($cell / ($this->tolerance * 2)) + $shift) : '#';
            }
        }
        return serialize($cells);
    }

    /**
     * Whether two rows are equal.
     *
     * @param array $a
     * @param array $b
     * @return bool
     */
    private function rows_equal(array $a, array $b): bool {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $i => $cell) {
            if ($cell !== $b[$i] && !$this->cells_equal($cell, $b[$i])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether two cells are equal.
     *
     * @param mixed $a
     * @param mixed $b
     * @return bool
     */
    private function cells_equal(mixed $a, mixed $b): bool {
        if (self::cell_key($a) === self::cell_key($b)) {
            return true;
        }
        $numbers = (is_int($a) || is_float($a)) && (is_int($b) || is_float($b));
        // The last digits of the tolerance itself are not exact either: 0.3 - 0.2 is less than 0.1.
        return $numbers && $this->tolerance > 0 && abs($a - $b) <= $this->tolerance * (1 + 1e-9);
    }

    /**
     * Key of a row; equal rows have the same key unless their numbers differ within the tolerance.
     *
     * @param array $row
     * @return string
     */
    private static function row_key(array $row): string {
        return serialize(array_map(self::cell_key(...), array_values($row)));
    }

    /**
     * Key of a cell.
     *
     * @param mixed $cell
     * @return string|null
     */
    private static function cell_key(mixed $cell): ?string {
        if (is_float($cell)) {
            // Fifteen digits hide the noise of floating point sums. Whole numbers look like integers.
            $cell = abs($cell) <= 9e15 && floor($cell) === $cell ? (int)$cell : sprintf('%.15G', $cell);
        }
        return is_array($cell) ? "\0" . key($cell) . reset($cell) : ($cell === null ? null : (string)$cell);
    }

    /**
     * Length of the longest increasing subsequence.
     *
     * @param int[] $numbers
     * @return int
     */
    private static function longest_increasing(array $numbers): int {
        $tails = [];
        foreach ($numbers as $number) {
            $low = 0;
            $high = count($tails);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($tails[$middle] < $number) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            $tails[$low] = $number;
        }
        return count($tails);
    }
}
