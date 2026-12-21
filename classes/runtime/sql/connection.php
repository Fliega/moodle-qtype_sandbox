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
 * An in-memory SQLite database, independent of the PHP extension that provides it.
 *
 * Values are returned as null, int, float or string. Values that JSON cannot hold become arrays: blobs and text that is
 * not valid UTF-8 ['blob' => hex], infinite numbers ['infinity' => sign].
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class connection {
    /** @var int Largest size of a database in pages of 4 KB (64 MB). */
    private const MAX_PAGES = 16384;

    /** @var sql_guard|null Policy for the following statements, null for internal queries. */
    protected ?sql_guard $guard = null;

    /**
     * Open a new empty database.
     *
     * @param string $driver sqlite3 or pdo_sqlite.
     * @return self
     */
    public static function open(string $driver): self {
        $connection = $driver === 'sqlite3' ? new sqlite3_connection() : new pdo_connection();
        foreach (
            ['page_size = 4096', 'main.max_page_count = ' . self::MAX_PAGES, 'temp.max_page_count = ' . self::MAX_PAGES,
                'temp_store = MEMORY', 'trusted_schema = OFF'] as $pragma
        ) {
            $connection->fetch_all('PRAGMA ' . $pragma);
        }
        return $connection;
    }

    /**
     * Set the policy for the following statements.
     *
     * @param sql_guard|null $guard
     * @return void
     */
    public function set_guard(?sql_guard $guard): void {
        $this->guard = null;
        $this->fetch_all('PRAGMA query_only = ' . ($guard !== null && $guard->readonly ? 'ON' : 'OFF'));
        $this->guard = $guard;
    }

    /**
     * Run a query of the runner itself and return all rows.
     *
     * @param string $sql
     * @return array
     * @throws sql_error
     */
    public function fetch_all(string $sql): array {
        $guard = $this->guard;
        $this->guard = null;
        try {
            return iterator_to_array($this->query($sql)['rows'], false);
        } finally {
            $this->guard = $guard;
        }
    }

    /**
     * Run one statement.
     *
     * @param string $sql
     * @return array 'columns' => names (empty when the statement returns no table), 'rows' => iterator of value lists.
     * @throws sql_error When the statement fails, also while the rows are read.
     */
    abstract public function query(string $sql): array;

    /**
     * Whether the guard is applied by SQLite itself.
     *
     * @return bool
     */
    abstract public function has_authorizer(): bool;

    /**
     * Normalise a value of a result row.
     *
     * @param mixed $value
     * @param bool $isblob
     * @return mixed
     */
    protected static function value(mixed $value, bool $isblob): mixed {
        if (is_string($value) && ($isblob || preg_match('//u', $value) !== 1)) {
            return ['blob' => bin2hex($value)];
        }
        if (is_float($value) && is_infinite($value)) {
            return ['infinity' => $value > 0 ? '+' : '-'];
        }
        return $value;
    }
}
