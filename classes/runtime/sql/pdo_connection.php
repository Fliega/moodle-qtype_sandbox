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

namespace qtype_sandbox\runtime\sql;

/**
 * SQLite database opened with the pdo_sqlite extension, used when sqlite3 is not available.
 *
 * PDO has no authorizer, so names are checked in the statement text and the query plan reveals recursive queries.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdo_connection extends connection {
    /** @var \PDO */
    private \PDO $db;

    /**
     * Open an empty database.
     */
    public function __construct() {
        $this->db = new \PDO('sqlite::memory:', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    }

    /**
     * Run one statement.
     *
     * @param string $sql
     * @return array 'columns' and 'rows'.
     * @throws sql_error
     */
    public function query(string $sql): array {
        $this->guard?->check_names($sql);
        try {
            $statement = $this->db->prepare($sql);
            $statement->execute();
            $columns = [];
            for ($i = 0; $i < $statement->columnCount(); $i++) {
                $columns[] = $statement->getColumnMeta($i)['name'] ?? '';
            }
        } catch (\PDOException $e) {
            throw self::error($e);
        }
        return ['columns' => $columns, 'rows' => $columns ? self::rows($statement) : new \EmptyIterator()];
    }

    /**
     * PDO cannot ask the guard about single actions.
     *
     * @return bool
     */
    public function has_authorizer(): bool {
        return false;
    }

    /**
     * Read the rows of a result.
     *
     * @param \PDOStatement $statement
     * @return \Generator
     * @throws sql_error
     */
    private static function rows(\PDOStatement $statement): \Generator {
        while (true) {
            try {
                $row = $statement->fetch(\PDO::FETCH_NUM);
            } catch (\PDOException $e) {
                throw self::error($e);
            }
            if ($row === false) {
                break;
            }
            foreach ($row as $i => $value) {
                $row[$i] = self::value($value, is_string($value) && self::is_blob($statement, $i));
            }
            yield $row;
        }
        $statement->closeCursor();
    }

    /**
     * Whether a column of the current row holds a blob.
     *
     * @param \PDOStatement $statement
     * @param int $column
     * @return bool
     */
    private static function is_blob(\PDOStatement $statement, int $column): bool {
        return in_array('blob', $statement->getColumnMeta($column)['flags'] ?? [], true);
    }

    /**
     * Convert a PDO error.
     *
     * @param \PDOException $e
     * @return sql_error
     */
    private static function error(\PDOException $e): sql_error {
        $message = (string)($e->errorInfo[2] ?? $e->getMessage());
        if (str_contains($message, 'attempt to write a readonly database')) {
            return new sql_error(sqlite_runner::STATUS_BLOCKED, 'readonly');
        }
        return sql_error::from_sqlite($message);
    }
}
