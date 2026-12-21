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

namespace qtype_sandbox\local;

use qtype_sandbox\runtime\executor;
use qtype_sandbox\runtime\shell\filesystem;
use qtype_sandbox\runtime\sql\sqlite_runner;

/**
 * Describes the content of a dataset: tables with their columns and first rows, or the files of a virtual filesystem.
 *
 * Students see the visible dataset next to their editor, authors see what a seed or their solution produced.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class explorer {
    /** @var int Rows shown of each table. */
    private const SAMPLE_ROWS = 5;

    /** @var int Largest number of tables or files. */
    private const MAX_ITEMS = 200;

    /**
     * Describe a dataset before anything is run on it.
     *
     * The description is cached even when the seed depends on the current time, because it is only an overview and every
     * page with the question needs it.
     *
     * @param string $mode Sandbox mode.
     * @param object $dataset Visible dataset with variables replaced.
     * @return array|null See describe_state(), null when the dataset cannot be prepared.
     */
    public static function describe_seed(string $mode, object $dataset): ?array {
        $cache = \cache::make('qtype_sandbox', 'referenceresults');
        $key = sha1(serialize(['explorer', config::is_sql($mode), $dataset->seedpayload, executor::cache_salt()]));
        $description = $cache->get($key);
        if (!is_array($description)) {
            $dataset = clone($dataset);
            $dataset->assertions = [];
            $run = self::run_seeds($mode, [$dataset])[0];
            if ($run['status'] !== sqlite_runner::STATUS_OK) {
                return null;
            }
            $description = self::describe_state($run['state']);
            $cache->set($key, $description);
        }
        return $description;
    }

    /**
     * Prepare datasets and change nothing.
     *
     * @param string $mode Sandbox mode.
     * @param object[] $datasets
     * @return array Runs with state in the order of the datasets.
     */
    public static function run_seeds(string $mode, array $datasets): array {
        [$mode, $nothing] = config::is_sql($mode) ? [config::MODE_SQL_DML, 'SELECT 1'] : [config::MODE_CLI_MUTATE, ':'];
        return executor::run_reference($mode, $nothing, $datasets, config::comparison_defaults());
    }

    /**
     * Describe a final state.
     *
     * @param array $state State of a run.
     * @return array tables (name, columns, rows, count, truncated), files (path, dir, permissions, owner, group, size) and
     *     more, the number of tables or files that were left out.
     */
    public static function describe_state(array $state): array {
        $tables = $state['tables'] ?? [];
        $files = $state['files'] ?? [];
        return [
            'tables' => array_map(
                fn(string $name): array => self::describe_table($name, $tables[$name]),
                array_map(strval(...), array_keys(array_slice($tables, 0, self::MAX_ITEMS, true)))
            ),
            'files' => array_map(self::describe_file(...), array_slice($files, 0, self::MAX_ITEMS)),
            'more' => max(0, count($tables) + count($files) - self::MAX_ITEMS),
        ];
    }

    /**
     * Describe a table.
     *
     * @param string $name
     * @param array $table Element of the state of a database.
     * @return array
     */
    private static function describe_table(string $name, array $table): array {
        $references = [];
        foreach ($table['foreignkeys'] as $foreignkey) {
            $to = $foreignkey['to'] === null ? '' : '.' . $foreignkey['to'];
            $references[$foreignkey['from']] = $foreignkey['table'] . $to;
        }
        return [
            'name' => $name,
            'columns' => array_map(fn(array $column): array => ['name' => $column['name'], 'type' => $column['type'],
                'pk' => $column['pk'] > 0, 'notnull' => $column['notnull'],
                'references' => $references[$column['name']] ?? ''], $table['definition']),
            'headers' => $table['columns'],
            'rows' => array_slice($table['rows'], 0, self::SAMPLE_ROWS),
            'count' => count($table['rows']),
            'truncated' => $table['truncated'],
        ];
    }

    /**
     * Describe a file or directory.
     *
     * @param array $file Element of the snapshot of a filesystem.
     * @return array
     */
    private static function describe_file(array $file): array {
        return [
            'path' => $file['path'],
            'dir' => $file['type'] === 'dir',
            'permissions' => filesystem::mode_string(['mode' => octdec($file['mode'])] + $file),
            'owner' => $file['owner'],
            'group' => $file['group'],
            'size' => strlen($file['content'] ?? ''),
        ];
    }
}
