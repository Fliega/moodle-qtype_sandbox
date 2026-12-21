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

use qtype_sandbox\local\config;
use qtype_sandbox\local\pattern;
use qtype_sandbox\runtime\shell\filesystem;
use qtype_sandbox\runtime\shell\shell_error;

/**
 * Reads the fixed expected output an author can store with a dataset instead of relying on the reference solution.
 *
 * Terminal output is stored as it is. Tables and states are JSON in the form in which the runtime returns them; files may
 * also have the shorter form of a seed.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class fixed_output {
    /**
     * Read fixed expected output.
     *
     * @param string $mode Sandbox mode.
     * @param string $text
     * @param string $stdoutmode Element of config::STDOUT_MODES.
     * @return array|null The same keys as in a run, null when the text is not valid.
     */
    public static function parse(string $mode, string $text, string $stdoutmode): ?array {
        if ($mode === config::MODE_CLI_READ) {
            return $stdoutmode === 'regex' && !pattern::is_valid(trim($text)) ? null : ['stdout' => $text];
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            return null;
        }
        return match ($mode) {
            config::MODE_SQL_QUERY => self::table($data),
            config::MODE_SQL_DML => self::database($data),
            default => self::files($data),
        };
    }

    /**
     * Result table.
     *
     * @param array $data
     * @return array|null
     */
    private static function table(array $data): ?array {
        return self::is_table($data) ? ['columns' => $data['columns'], 'rows' => $data['rows'], 'truncated' => false] : null;
    }

    /**
     * State of a database.
     *
     * @param array $data
     * @return array|null
     */
    private static function database(array $data): ?array {
        $tables = $data['tables'] ?? null;
        $valid = is_array($tables) && count(array_filter($tables, self::is_table(...))) === count($tables);
        return $valid ? ['state' => $data] : null;
    }

    /**
     * State of a filesystem.
     *
     * @param array $data
     * @return array|null
     */
    private static function files(array $data): ?array {
        try {
            return isset($data['files']) ? ['state' => filesystem::from_seed($data)->snapshot()] : null;
        } catch (shell_error $e) {
            return null;
        }
    }

    /**
     * Whether data from JSON has columns and matching rows.
     *
     * @param mixed $data
     * @return bool
     */
    private static function is_table(mixed $data): bool {
        [$columns, $rows] = is_array($data) ? [$data['columns'] ?? null, $data['rows'] ?? null] : [null, null];
        if (!is_array($columns) || !is_array($rows) || array_filter($columns, is_string(...)) !== $columns) {
            return false;
        }
        $valid = fn(mixed $row): bool => is_array($row) && array_is_list($row) && count($row) === count($columns);
        return array_is_list($columns) && array_is_list($rows) && count(array_filter($rows, $valid)) === count($rows);
    }
}
