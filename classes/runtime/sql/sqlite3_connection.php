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
 * SQLite database opened with the sqlite3 extension. SQLite asks the guard about every action.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sqlite3_connection extends connection {
    /** @var \SQLite3 */
    private \SQLite3 $db;

    /**
     * Open an empty database.
     */
    public function __construct() {
        $this->db = new \SQLite3(':memory:');
        $this->db->enableExceptions(true);
        $this->db->setAuthorizer(fn(int $action, ?string $first = null, ?string $second = null): int =>
            $this->guard === null || $this->guard->authorize($action, $first, $second) ? \SQLite3::OK : \SQLite3::DENY);
    }

    /**
     * Run one statement.
     *
     * @param string $sql
     * @return array 'columns' and 'rows'.
     * @throws sql_error
     */
    public function query(string $sql): array {
        $this->guard?->take_denied();
        try {
            $statement = $this->db->prepare($sql);
            $result = $statement->execute();
            // Reading the rows starts the statement again, so a statement that writes and returns rows must not be read.
            if ($result->numColumns() === 0 || !$statement->readOnly()) {
                return ['columns' => [], 'rows' => new \EmptyIterator()];
            }
        } catch (\Exception $e) {
            throw $this->error();
        }
        $columns = [];
        for ($i = 0; $i < $result->numColumns(); $i++) {
            $columns[] = $result->columnName($i);
        }
        return ['columns' => $columns, 'rows' => $this->rows($result, $statement)];
    }

    /**
     * The guard is applied by the authorizer.
     *
     * @return bool
     */
    public function has_authorizer(): bool {
        return true;
    }

    /**
     * Read the rows of a result.
     *
     * @param \SQLite3Result $result
     * @param \SQLite3Stmt $statement Keeps the statement open while its rows are read.
     * @return \Generator
     * @throws sql_error
     */
    private function rows(\SQLite3Result $result, \SQLite3Stmt $statement): \Generator {
        while (true) {
            try {
                $row = $result->fetchArray(SQLITE3_NUM);
            } catch (\Exception $e) {
                throw $this->error();
            }
            if ($row === false) {
                break;
            }
            foreach ($row as $i => $value) {
                $row[$i] = self::value($value, is_string($value) && $result->columnType($i) === SQLITE3_BLOB);
            }
            yield $row;
        }
        $statement->close();
    }

    /**
     * The error SQLite or the guard reported last.
     *
     * @return sql_error
     */
    private function error(): sql_error {
        return $this->guard?->take_denied() ?? sql_error::from_sqlite($this->db->lastErrorMsg());
    }
}
