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

use qtype_sandbox\runtime\sql\sql_error;
use qtype_sandbox\runtime\sql\statement_splitter;

/**
 * Compares the final state of a database or filesystem with the state the reference solution leaves behind.
 *
 * Only changes count: each thing the reference solution changed is worth the same, and each thing the answer damaged although
 * the reference solution left it alone counts as one more thing that is wrong. An answer that does nothing scores zero.
 * Additional tables and files are ignored, because they are often leftovers of a correct way to the result.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class state_comparator {
    /** @var float[] Score of each thing that was compared. */
    private array $scores = [];

    /** @var array Issues by key and name. */
    private array $issues = [];

    /**
     * Create a comparator.
     *
     * @param table_matcher $matcher
     */
    public function __construct(
        /** @var table_matcher Compares table rows. */
        private readonly table_matcher $matcher
    ) {
    }

    /**
     * Compare databases.
     *
     * @param array $expected State after the reference solution, see sqlite_runner.
     * @param array $actual State after the answer.
     * @param array $initial State after the seed.
     * @return array [score, issues]
     */
    public function compare_databases(array $expected, array $actual, array $initial): array {
        $this->scores = [];
        $this->issues = [];
        [$expected, $actual, $initial] = array_map(fn(array $state): array => [
            'tables' => array_change_key_case($state['tables'] ?? []),
            'objects' => array_map(self::normalise_sql(...), array_change_key_case($state['objects'] ?? [])),
        ], [$expected, $actual, $initial]);
        foreach (array_keys($expected['tables'] + $initial['tables']) as $name) {
            $this->compare_table(
                (string)$name,
                $expected['tables'][$name] ?? null,
                $actual['tables'][$name] ?? null,
                $initial['tables'][$name] ?? null
            );
        }
        foreach (array_keys($expected['objects'] + $initial['objects']) as $name) {
            $wanted = $expected['objects'][$name] ?? null;
            $this->compare_value(
                'object',
                (string)$name,
                $wanted,
                $actual['objects'][$name] ?? null,
                $initial['objects'][$name] ?? null
            );
        }
        return $this->result();
    }

    /**
     * Compare filesystems.
     *
     * @param array $expected Snapshot after the reference solution, see filesystem::snapshot().
     * @param array $actual Snapshot after the answer.
     * @param array $initial Snapshot of the seed.
     * @return array [score, issues]
     */
    public function compare_filesystems(array $expected, array $actual, array $initial): array {
        $this->scores = [];
        $this->issues = [];
        [$expected, $actual, $initial] = array_map(
            fn(array $state): array => array_column($state['files'] ?? [], null, 'path'),
            [$expected, $actual, $initial]
        );
        foreach (array_keys($expected + $initial) as $path) {
            $this->compare_file((string)$path, $expected[$path] ?? null, $actual[$path] ?? null, $initial[$path] ?? null);
        }
        return $this->result();
    }

    /**
     * Compare a table.
     *
     * @param string $name
     * @param array|null $expected Null when the table does not exist.
     * @param array|null $actual
     * @param array|null $initial
     * @return void
     */
    private function compare_table(string $name, ?array $expected, ?array $actual, ?array $initial): void {
        if ($expected === null) {
            $this->add($actual === null ? 1.0 : 0.0, 'tablenotdropped', $name);
            return;
        }
        if ($actual === null) {
            $this->add(0.0, 'tablemissing', $name);
            return;
        }
        foreach (['definition', 'foreignkeys', 'indexes'] as $part) {
            $this->compare_value(
                'table' . $part,
                $name,
                self::structure($part, $expected),
                self::structure($part, $actual),
                self::structure($part, $initial ?? [])
            );
        }
        $columns = array_map(\core_text::strtolower(...), $expected['columns'] ?? []);
        $score = $this->compare_changes(
            self::project($expected, $columns),
            self::project($actual, $columns),
            self::project($initial ?? [], $columns)
        );
        if (($expected['truncated'] ?? false) !== ($actual['truncated'] ?? false)) {
            $score = 0.0;
        }
        if ($score !== null) {
            $this->add($score, 'tablerows', $name);
        }
    }

    /**
     * Compare what happened to the rows of a table.
     *
     * @param array $expected
     * @param array $actual
     * @param array $initial
     * @return float|null Share of the row changes that are right, null when the rows did not and should not change.
     */
    private function compare_changes(array $expected, array $actual, array $initial): ?float {
        $same = $this->matcher->compare_rows($expected, $actual, false)[0] >= 1.0;
        [$added, $removed] = $this->difference($expected, $initial);
        if (!$added && !$removed) {
            return $same ? null : 0.0;
        }
        if ($same) {
            return 1.0;
        }
        [$addedtoo, $removedtoo] = $this->difference($actual, $initial);
        $right = count($this->matcher->pair($added, $addedtoo)) + count($this->matcher->pair($removed, $removedtoo));
        $all = count($added) + count($removed) + count($addedtoo) + count($removedtoo);
        return 2 * $right / $all;
    }

    /**
     * Rows that were added and removed.
     *
     * @param array $rows
     * @param array $initial
     * @return array [added, removed]
     */
    private function difference(array $rows, array $initial): array {
        $pairs = $this->matcher->pair($rows, $initial);
        return [array_diff_key($rows, $pairs), array_diff_key($initial, array_flip($pairs))];
    }

    /**
     * Rows of a table with the given columns; columns the table does not have are null.
     *
     * @param array $table
     * @param string[] $columns Names in lower case.
     * @return array
     */
    private static function project(array $table, array $columns): array {
        $positions = array_flip(array_map(\core_text::strtolower(...), $table['columns'] ?? []));
        return array_map(
            fn(array $row): array => array_map(
                fn(string $column): mixed => isset($positions[$column]) ? $row[$positions[$column]] : null,
                $columns
            ),
            $table['rows'] ?? []
        );
    }

    /**
     * Part of the structure of a table in a form that does not depend on the order or on index names.
     *
     * @param string $part definition, foreignkeys or indexes.
     * @param array $table
     * @return array
     */
    private static function structure(string $part, array $table): array {
        $items = array_map(function (array $item) use ($part): string {
            if ($part === 'definition') {
                // Default values are case-sensitive, names are not.
                $item['name'] = \core_text::strtolower($item['name']);
                return json_encode($item, JSON_INVALID_UTF8_SUBSTITUTE);
            }
            $item = $part === 'indexes' ? [$item['unique'], $item['partial'], $item['columns']] : $item;
            return \core_text::strtolower(json_encode($item, JSON_INVALID_UTF8_SUBSTITUTE));
        }, $table[$part] ?? []);
        sort($items, SORT_STRING);
        return array_values(array_unique($items));
    }

    /**
     * SQL of a view or trigger without differences in case, white space and comments.
     *
     * @param string|null $sql
     * @return string
     */
    private static function normalise_sql(?string $sql): string {
        try {
            $tokens = statement_splitter::tokens((string)$sql);
        } catch (sql_error $e) {
            return (string)$sql;
        }
        return implode(' ', array_map(fn(array $token): string => $token[0] === 'string' ? $token[1]
            : \core_text::strtolower($token[1]), $tokens));
    }

    /**
     * Compare a file or directory.
     *
     * @param string $path
     * @param array|null $expected Null when the path does not exist.
     * @param array|null $actual
     * @param array|null $initial
     * @return void
     */
    private function compare_file(string $path, ?array $expected, ?array $actual, ?array $initial): void {
        if ($expected === null) {
            $this->add($actual === null ? 1.0 : 0.0, 'filenotremoved', $path);
            return;
        }
        if ($actual === null) {
            $this->add(0.0, 'filemissing', $path);
            return;
        }
        $parts = fn(?array $file): array => $file === null ? [null, null, null] : [
            [$file['type'], rtrim($file['content'] ?? '', "\n")], $file['mode'], $file['owner'] . ':' . $file['group'],
        ];
        [$expected, $actual, $before] = [$parts($expected), $parts($actual), $parts($initial)];
        if ($initial === null) {
            // A new file is one thing. Its mode and owner are worth nothing when the content is wrong.
            $wrong = array_keys(array_diff_assoc(array_map('serialize', $expected), array_map('serialize', $actual)));
            $score = in_array(0, $wrong, true) ? 0.0 : 1 - count($wrong) / 3;
            $this->add($score, ['filecontent', 'filemode', 'fileowner'][$wrong[0] ?? 0], $path);
            return;
        }
        foreach (['filecontent', 'filemode', 'fileowner'] as $i => $key) {
            $this->compare_value($key, $path, $expected[$i], $actual[$i], $before[$i]);
        }
    }

    /**
     * Compare a value that is either right or wrong.
     *
     * @param string $key Issue to report.
     * @param string $name
     * @param mixed $expected
     * @param mixed $actual
     * @param mixed $initial
     * @return void
     */
    private function compare_value(string $key, string $name, mixed $expected, mixed $actual, mixed $initial): void {
        if ($expected !== $actual) {
            $this->add(0.0, $key, $name);
        } else if ($expected !== $initial) {
            $this->add(1.0, $key, $name);
        }
    }

    /**
     * Record the score of one thing.
     *
     * @param float $score
     * @param string $key Issue to report when the score is not 1.
     * @param string $name
     * @return void
     */
    private function add(float $score, string $key, string $name): void {
        $this->scores[] = $score;
        if ($score < 1.0) {
            $this->issues[] = ['key' => $key, 'a' => $name];
        }
    }

    /**
     * Result of the comparison.
     *
     * @return array [score, issues]
     */
    private function result(): array {
        if (!$this->issues) {
            return [1.0, []];
        }
        return [array_sum($this->scores) / count($this->scores), $this->issues];
    }
}
