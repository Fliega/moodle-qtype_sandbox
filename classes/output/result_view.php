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

namespace qtype_sandbox\output;

/**
 * Template data for tables, output and database or filesystem overviews.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class result_view {
    /**
     * Data for the template result_table.
     *
     * @param string[] $columns
     * @param array $rows
     * @param int $total Number of rows including those that are not shown.
     * @param int[] $marked Numbers of rows that differ.
     * @return array
     */
    public static function table(array $columns, array $rows, int $total, array $marked = []): array {
        $left = $total - count($rows);
        return [
            'columns' => array_values($columns),
            'rows' => array_map(fn(int $i): array => [
                'cells' => array_map(self::cell(...), $rows[$i]),
                'marked' => in_array($i, $marked, true),
            ], array_keys($rows)),
            'hasmarks' => (bool)$marked,
            'empty' => !$rows,
            'more' => $left > 0 ? get_string('morerows', 'qtype_sandbox', $left) : '',
        ];
    }

    /**
     * Data for the template result_text.
     *
     * @param string $text
     * @param bool $truncated
     * @param int[] $marked Numbers of lines that differ.
     * @return array
     */
    public static function text(string $text, bool $truncated, array $marked = []): array {
        $lines = self::lines($text);
        return [
            'lines' => array_map(
                fn(int $i): array => ['text' => $lines[$i], 'marked' => in_array($i, $marked, true)],
                array_keys($lines)
            ),
            'hasmarks' => (bool)$marked,
            'empty' => !$lines,
            'truncated' => $truncated,
        ];
    }

    /**
     * Lines of an output.
     *
     * @param string $text
     * @return string[]
     */
    public static function lines(string $text): array {
        return $text === '' ? [] : explode("\n", preg_replace('/\n\z/', '', $text));
    }

    /**
     * Data for the template explorer.
     *
     * @param array $description See explorer::describe_state().
     * @param string $id Prefix for element ids.
     * @return array
     */
    public static function explorer(array $description, string $id): array {
        $tables = [];
        foreach ($description['tables'] as $i => $table) {
            $count = $table['count'] . ($table['truncated'] ? '+' : '');
            $tables[] = ['id' => $id . '-table-' . $i, 'rowcount' => get_string('rowcount', 'qtype_sandbox', $count),
                'sample' => self::table($table['headers'], $table['rows'], $table['count'])] + $table;
        }
        $files = array_map(
            fn(array $file): array => ['size' => $file['dir'] ? '' : (string)$file['size']] + $file,
            $description['files']
        );
        $more = $description['more'];
        return [
            'hastables' => (bool)$tables,
            'tables' => $tables,
            'hasfiles' => (bool)$files,
            'files' => $files,
            'empty' => !$tables && !$files,
            'more' => $more ? get_string('moreitems', 'qtype_sandbox', $more) : '',
        ];
    }

    /**
     * Text of a cell in the way SQLite prints it.
     *
     * @param mixed $value See connection::value().
     * @return array
     */
    private static function cell(mixed $value): array {
        $text = match (true) {
            $value === null => 'NULL',
            is_float($value) => self::float($value),
            is_array($value) => isset($value['blob']) ? "x'" . $value['blob'] . "'" : trim(reset($value), '+') . 'Inf',
            default => (string)$value,
        };
        return ['text' => $text, 'isnull' => $value === null, 'isnumber' => is_int($value) || is_float($value)];
    }

    /**
     * Text of a number with 15 digits, which hides the noise of floating point sums.
     *
     * @param float $value
     * @return string
     */
    private static function float(float $value): string {
        $text = sprintf('%.15G', $value);
        return preg_match('/^-?\d+$/', $text) ? $text . '.0' : $text;
    }
}
