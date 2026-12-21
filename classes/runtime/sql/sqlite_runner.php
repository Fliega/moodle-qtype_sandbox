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
 * Runs one SQL job: seed an empty in-memory database, run the answer and collect what the grader compares.
 *
 * This class and its helpers do not use Moodle, so cli/worker.php can load them without the overhead of a bootstrap.
 *
 * Job keys: seeds (list of scripts), sql, readonly, trusted, recursive, checks (list of verification queries),
 * state (whether to return all tables), plan (whether to return query plans), planprobe (query to explain after the answer).
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sqlite_runner {
    /** @var string The answer ran to its end. */
    public const STATUS_OK = 'ok';

    /** @var string SQLite reported an error. */
    public const STATUS_ERROR = 'error';

    /** @var string The guard refused a statement. */
    public const STATUS_BLOCKED = 'blocked';

    /** @var string The time limit was reached. */
    public const STATUS_TIMEOUT = 'timeout';

    /** @var string A size limit was reached. */
    public const STATUS_LIMIT = 'limit';

    /** @var string The server could not run the job; says nothing about the answer. */
    public const STATUS_UNAVAILABLE = 'unavailable';

    /** @var int Largest amount of data returned for one job in bytes. */
    public const MAX_BYTES = 8388608;

    /** @var int Bytes of results collected so far. */
    private int $bytes = 0;

    /**
     * Create a runner.
     *
     * @param string $driver sqlite3 or pdo_sqlite.
     * @param float $deadline Time at which jobs stop, in seconds of hrtime().
     * @param int $maxrows Largest number of rows returned per table.
     */
    public function __construct(
        /** @var string PHP extension. */
        private readonly string $driver,
        /** @var float Time at which jobs stop. */
        private readonly float $deadline,
        /** @var int Largest number of rows returned per table. */
        private readonly int $maxrows
    ) {
    }

    /**
     * An empty result.
     *
     * @param string $status
     * @param string $reason
     * @param string $detail
     * @return array
     */
    public static function result(string $status, string $reason = '', string $detail = ''): array {
        return ['status' => $status, 'reason' => $reason, 'detail' => $detail, 'stage' => 'answer', 'statement' => 0,
            'columns' => [], 'rows' => [], 'truncated' => false, 'checks' => [], 'state' => null, 'plan' => []];
    }

    /**
     * Run a job. Errors in the SQL never raise an exception; they are part of the result.
     *
     * @param array $job
     * @return array Result with status, reason, detail, stage (seed, answer or check), statement (number of the failed
     *     statement), columns, rows, truncated, checks, state and plan.
     */
    public function run(array $job): array {
        $result = self::result(self::STATUS_OK);
        $this->bytes = 0;
        try {
            $this->check_time();
            $connection = connection::open($this->driver);
            $result['stage'] = 'seed';
            $this->seed($connection, $job['seeds'] ?? [], $result);
            $result['stage'] = 'answer';
            $this->answer($connection, $job, $result);
            $result['stage'] = 'check';
            $this->inspect($connection, $job, $result);
        } catch (sql_error $e) {
            $result['status'] = $e->status;
            $result['reason'] = $e->reason;
            $result['detail'] = $e->detail;
        }
        return $result;
    }

    /**
     * Fill the database.
     *
     * @param connection $connection
     * @param string[] $seeds
     * @param array $result Receives the number of the running statement.
     * @return void
     * @throws sql_error
     */
    private function seed(connection $connection, array $seeds, array &$result): void {
        $guard = sql_guard::for_seed();
        $connection->set_guard($guard);
        foreach ($seeds as $seed) {
            $result['statement'] = 0;
            foreach (statement_splitter::split($seed) as $statement) {
                $result['statement']++;
                $this->check_time();
                $guard->check($statement);
                $connection->query($statement['sql']);
            }
        }
        try {
            // A seed that leaves its transaction open must not break a BEGIN in the answer.
            $connection->fetch_all('COMMIT');
        } catch (sql_error $e) {
            // Usually there is no open transaction. A failed deferred constraint has to be undone.
            $this->rollback($connection, $e);
        }
        $result['statement'] = 0;
    }

    /**
     * Handle the failed commit after the seed.
     *
     * @param connection $connection
     * @param sql_error $error
     * @return void
     * @throws sql_error When the seed breaks a deferred constraint.
     */
    private function rollback(connection $connection, sql_error $error): void {
        if (!str_contains($error->detail, 'no transaction is active')) {
            $connection->fetch_all('ROLLBACK');
            throw $error;
        }
    }

    /**
     * Run the answer. The result keeps the last table the statements returned.
     *
     * @param connection $connection
     * @param array $job
     * @param array $result
     * @return void
     * @throws sql_error
     */
    private function answer(connection $connection, array $job, array &$result): void {
        $guard = new sql_guard(!empty($job['readonly']), !empty($job['trusted']), !empty($job['recursive']));
        $connection->set_guard($guard);
        $table = null;
        foreach (statement_splitter::split($job['sql']) as $statement) {
            $result['statement']++;
            $this->check_time();
            $guard->check($statement);
            if (sql_guard::is_explainable($statement) && (!empty($job['plan']) || !$connection->has_authorizer())) {
                $result['plan'] = array_merge($result['plan'], $this->explain($connection, $statement['sql'], $guard));
            }
            $returned = $this->table($connection->query($statement['sql']));
            $table = $returned['columns'] ? $returned : $table;
        }
        if ($result['statement'] === 0) {
            throw new sql_error(self::STATUS_ERROR, 'empty');
        }
        if ($table === null && $guard->readonly) {
            throw new sql_error(self::STATUS_ERROR, 'noresult');
        }
        $result['plan'] = empty($job['plan']) ? [] : $result['plan'];
        $result['statement'] = 0;
        $result = array_merge($result, $table ?? []);
    }

    /**
     * Collect verification results, query plan and final state after the answer.
     *
     * @param connection $connection
     * @param array $job
     * @param array $result
     * @return void
     * @throws sql_error When a limit is reached.
     */
    private function inspect(connection $connection, array $job, array &$result): void {
        $guard = sql_guard::for_check();
        $connection->set_guard($guard);
        foreach ($job['checks'] ?? [] as $sql) {
            $result['checks'][] = $this->verify($connection, $guard, $sql);
        }
        if (trim($job['planprobe'] ?? '') !== '') {
            $result['plan'] = $this->probe($connection, $guard, $job['planprobe']);
        }
        $connection->set_guard(null);
        if (!empty($job['state'])) {
            $result['state'] = $this->state($connection);
        }
    }

    /**
     * Run one verification query. It may fail because the answer removed a table, which is a result as well.
     *
     * @param connection $connection
     * @param sql_guard $guard
     * @param string $sql
     * @return array columns, rows, truncated and error (null when the query ran).
     * @throws sql_error When a limit is reached.
     */
    private function verify(connection $connection, sql_guard $guard, string $sql): array {
        $table = ['columns' => [], 'rows' => [], 'truncated' => false];
        try {
            foreach (statement_splitter::split($sql) as $statement) {
                $this->check_time();
                $guard->check($statement);
                $table = $this->table($connection->query($statement['sql']));
            }
        } catch (sql_error $e) {
            if ($e->status === self::STATUS_TIMEOUT || $e->status === self::STATUS_LIMIT) {
                throw $e;
            }
            return ['columns' => [], 'rows' => [], 'truncated' => false, 'error' => $e->detail ?: $e->reason];
        }
        return $table + ['error' => null];
    }

    /**
     * Query plan of the probe query, empty when it cannot be explained in the final state.
     *
     * @param connection $connection
     * @param sql_guard $guard
     * @param string $sql
     * @return string[]
     */
    private function probe(connection $connection, sql_guard $guard, string $sql): array {
        $plan = [];
        try {
            foreach (statement_splitter::split($sql) as $statement) {
                $guard->check($statement);
                $plan = array_merge($plan, $this->explain($connection, $statement['sql'], $guard));
            }
        } catch (sql_error $e) {
            return [];
        }
        return $plan;
    }

    /**
     * Query plan of a statement.
     *
     * @param connection $connection
     * @param string $sql
     * @param sql_guard $guard
     * @return string[] Detail texts such as "SCAN customers".
     * @throws sql_error When the statement is not valid, or recursive without permission.
     */
    private function explain(connection $connection, string $sql, sql_guard $guard): array {
        $rows = $this->table($connection->query('EXPLAIN QUERY PLAN ' . $sql))['rows'];
        $plan = array_map(fn(array $row): string => (string)$row[3], $rows);
        if (!$guard->recursive && in_array('RECURSIVE STEP', $plan, true)) {
            throw new sql_error(self::STATUS_BLOCKED, 'recursive');
        }
        return $plan;
    }

    /**
     * Read a query result within the limits.
     *
     * @param array $query Result of connection::query().
     * @return array columns, rows and truncated.
     * @throws sql_error When the time or size limit is reached.
     */
    private function table(array $query): array {
        $rows = [];
        $truncated = false;
        foreach ($query['rows'] as $row) {
            $this->check_time();
            if (count($rows) >= $this->maxrows) {
                $truncated = true;
                break;
            }
            foreach ($row as $value) {
                $this->bytes += is_string($value) ? strlen($value) : (is_array($value) ? strlen((string)reset($value)) : 8);
            }
            if ($this->bytes > self::MAX_BYTES) {
                throw new sql_error(self::STATUS_LIMIT, 'toolarge');
            }
            $rows[] = $row;
        }
        return ['columns' => $query['columns'], 'rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * Structure and content of the whole database.
     *
     * @param connection $connection
     * @return array 'tables' by name, each with columns, foreignkeys, indexes, rows and truncated, and 'objects' (the SQL of
     *     views and triggers by type and name).
     * @throws sql_error
     */
    private function state(connection $connection): array {
        $state = ['tables' => [], 'objects' => []];
        $objects = $connection->fetch_all("SELECT type, name, sql FROM sqlite_master
            WHERE type <> 'index' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY type, name");
        foreach ($objects as [$type, $name, $sql]) {
            if ($type !== 'table') {
                $state['objects'][$type . ' ' . $name] = $sql;
                continue;
            }
            $state['tables'][$name] = $this->structure($connection, $name)
                + $this->table($connection->query('SELECT * FROM ' . self::quote($name)));
        }
        return $state;
    }

    /**
     * Structure of a table.
     *
     * @param connection $connection
     * @param string $name
     * @return array definition (name, type, not null, default, primary key position), foreignkeys and indexes.
     * @throws sql_error
     */
    private function structure(connection $connection, string $name): array {
        $quoted = self::quote($name);
        $definition = [];
        foreach ($connection->fetch_all("PRAGMA table_xinfo($quoted)") as $row) {
            $definition[] = ['name' => $row[1], 'type' => strtoupper((string)$row[2]), 'notnull' => (bool)$row[3],
                'default' => $row[4], 'pk' => $row[5]];
        }
        $foreignkeys = [];
        foreach ($connection->fetch_all("PRAGMA foreign_key_list($quoted)") as $row) {
            $foreignkeys[] = ['from' => $row[3], 'table' => $row[2], 'to' => $row[4], 'update' => $row[5], 'delete' => $row[6]];
        }
        $indexes = [];
        foreach ($connection->fetch_all("PRAGMA index_list($quoted)") as $row) {
            $columns = array_column($connection->fetch_all('PRAGMA index_info(' . self::quote($row[1]) . ')'), 2);
            $indexes[] = ['name' => $row[1], 'unique' => (bool)$row[2], 'origin' => $row[3], 'partial' => (bool)$row[4],
                'columns' => $columns];
        }
        return ['definition' => $definition, 'foreignkeys' => $foreignkeys, 'indexes' => $indexes];
    }

    /**
     * Quote an identifier.
     *
     * @param string $name
     * @return string
     */
    private static function quote(string $name): string {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /**
     * Stop when the time is over. SQLite itself cannot be interrupted from PHP while it computes a single row.
     *
     * @return void
     * @throws sql_error
     */
    private function check_time(): void {
        if (hrtime(true) / 1e9 > $this->deadline) {
            throw new sql_error(self::STATUS_TIMEOUT, 'timeout');
        }
    }
}
