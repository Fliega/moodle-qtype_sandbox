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

namespace qtype_sandbox;

use qtype_sandbox\runtime\sql\connection;
use qtype_sandbox\runtime\sql\pdo_connection;
use qtype_sandbox\runtime\sql\sql_error;
use qtype_sandbox\runtime\sql\sql_guard;
use qtype_sandbox\runtime\sql\sqlite3_connection;
use qtype_sandbox\runtime\sql\sqlite_runner;

#[\PHPUnit\Framework\Attributes\CoversClass(connection::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(pdo_connection::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sql_error::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sql_guard::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sqlite3_connection::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sqlite_runner::class)]
/**
 * Tests for running and restricting SQL with both PHP extensions.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\sql\connection
 * @covers     \qtype_sandbox\runtime\sql\pdo_connection
 * @covers     \qtype_sandbox\runtime\sql\sql_error
 * @covers     \qtype_sandbox\runtime\sql\sql_guard
 * @covers     \qtype_sandbox\runtime\sql\sqlite3_connection
 * @covers     \qtype_sandbox\runtime\sql\sqlite_runner
 */
final class sql_runner_test extends \basic_testcase {
    /** @var string Seed used by most tests. */
    private const SEED = "CREATE TABLE city (id INTEGER PRIMARY KEY, name TEXT NOT NULL, size REAL, flag BLOB);
        INSERT INTO city VALUES (1, 'Bern', 1.5, x'00ff'), (2, 'Basel', NULL, NULL), (3, 'Zürich', 4.0, 'text');";

    /**
     * The PHP extensions that can run SQL.
     *
     * @return array
     */
    public static function driver_provider(): array {
        return ['sqlite3' => ['sqlite3'], 'pdo_sqlite' => ['pdo_sqlite']];
    }

    /**
     * Run a job.
     *
     * @param string $driver
     * @param string $sql
     * @param array $job Other job keys.
     * @param float $timelimit
     * @param int $maxrows
     * @return array
     */
    private function run_job(string $driver, string $sql, array $job = [], float $timelimit = 20, int $maxrows = 100): array {
        if (!extension_loaded($driver)) {
            $this->markTestSkipped("The PHP extension $driver is not available.");
        }
        $runner = new sqlite_runner($driver, hrtime(true) / 1e9 + $timelimit, $maxrows);
        return $runner->run($job + ['seeds' => [self::SEED], 'sql' => $sql, 'readonly' => true]);
    }

    /**
     * Assert status and reason of a result.
     *
     * @param string $status
     * @param string $reason
     * @param array $result
     */
    private function assert_outcome(string $status, string $reason, array $result): void {
        $this->assertSame([$status, $reason], [$result['status'], $result['reason']], $result['detail']);
    }

    /**
     * Values keep their SQLite type.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_query_returns_typed_values(string $driver): void {
        $result = $this->run_job($driver, 'SELECT id, name AS "City name", size, flag FROM city ORDER BY id;');
        $this->assert_outcome('ok', '', $result);
        $this->assertSame(['id', 'City name', 'size', 'flag'], $result['columns']);
        $this->assertSame([
            [1, 'Bern', 1.5, ['blob' => '00ff']],
            [2, 'Basel', null, null],
            [3, 'Zürich', 4.0, 'text'],
        ], $result['rows']);
        $this->assertFalse($result['truncated']);
    }

    /**
     * An empty result still has its columns, and equal column names do not overwrite each other.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_empty_result_and_equal_column_names(string $driver): void {
        $result = $this->run_job($driver, 'SELECT id, name FROM city WHERE id > 9');
        $this->assertSame([['id', 'name'], []], [$result['columns'], $result['rows']]);
        $result = $this->run_job($driver, 'SELECT 1 AS a, 2 AS a');
        $this->assertSame([['a', 'a'], [[1, 2]]], [$result['columns'], $result['rows']]);
    }

    /**
     * The last statement that returns a table counts, and later seeds are applied on top of earlier ones.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_several_statements_and_seeds(string $driver): void {
        $result = $this->run_job(
            $driver,
            'SELECT 1; SELECT count(*) AS n FROM city;',
            ['seeds' => [self::SEED, "BEGIN; INSERT INTO city (name) VALUES ('Chur');"]]
        );
        $this->assertSame([['n'], [[4]]], [$result['columns'], $result['rows']]);
    }

    /**
     * Statements that are refused in query mode, with the expected status and reason.
     *
     * @return array
     */
    public static function refused_provider(): array {
        $cases = [
            'delete' => ['DELETE FROM city', 'blocked', 'readonly'],
            'write behind with' => ['WITH a AS (SELECT 1) DELETE FROM city', 'blocked', 'readonly'],
            'transaction' => ['BEGIN', 'blocked', 'readonly'],
            'attach' => ["ATTACH '/tmp/x.db' AS x", 'blocked', 'statement'],
            'explained attach' => ["EXPLAIN ATTACH '/tmp/x.db' AS x", 'blocked', 'statement'],
            'vacuum into a file' => ["SELECT 1; VACUUM INTO '/tmp/x.db'", 'blocked', 'statement'],
            'pragma' => ['PRAGMA query_only = OFF', 'blocked', 'statement'],
            'explained pragma' => ['EXPLAIN PRAGMA table_info(city)', 'blocked', 'statement'],
            'pragma function' => ["SELECT * FROM pragma_table_info('city')", 'blocked', 'statement'],
            'extension' => ["SELECT load_extension('/tmp/x.so')", 'blocked', 'function'],
            'large blob' => ['SELECT length(zeroblob(1000000000))', 'blocked', 'function'],
            'quoted function' => ['SELECT "randomblob"(10)', 'blocked', 'function'],
            'recursion' => [
                'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n) SELECT * FROM n',
                'blocked', 'recursive',
            ],
            'recursion without the keyword' => [
                'WITH n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 5) SELECT * FROM n',
                'blocked', 'recursive',
            ],
            'unknown statement' => ['SELEC 1', 'error', 'sqlite'],
            'unknown column' => ['SELECT nope FROM city', 'error', 'sqlite'],
            'error while reading rows' => ["SELECT json(name) FROM city", 'error', 'sqlite'],
            'nothing' => ['-- just a comment', 'error', 'empty'],
        ];
        $data = [];
        foreach ($cases as $name => $case) {
            foreach (self::driver_provider() as $driver => $unused) {
                $data["$name, $driver"] = [$driver, ...$case];
            }
        }
        return $data;
    }

    /**
     * Query mode only runs harmless queries.
     *
     * @dataProvider refused_provider
     * @param string $driver
     * @param string $sql
     * @param string $status
     * @param string $reason
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused_provider')]
    public function test_refused_statements(string $driver, string $sql, string $status, string $reason): void {
        $result = $this->run_job($driver, $sql);
        $this->assert_outcome($status, $reason, $result);
        $this->assertSame('answer', $result['stage']);
        $this->assertSame([], $result['rows']);
    }

    /**
     * Script mode allows changes, but none of the statements that leave the database.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_script_mode_restrictions(string $driver): void {
        $job = ['readonly' => false];
        $this->assert_outcome('blocked', 'statement', $this->run_job($driver, "ATTACH ':memory:' AS x", $job));
        $this->assert_outcome('blocked', 'statement', $this->run_job($driver, 'PRAGMA writable_schema = ON', $job));
        $this->assert_outcome('blocked', 'statement', $this->run_job($driver, 'CREATE VIRTUAL TABLE v USING fts5(a)', $job));
        $this->assert_outcome('ok', '', $this->run_job($driver, 'BEGIN; DELETE FROM city; ROLLBACK;', $job));
    }

    /**
     * Window functions, JSON tables and permitted recursion work.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_modern_sql(string $driver): void {
        $result = $this->run_job($driver, "SELECT j.value, row_number() OVER (ORDER BY j.value DESC) FROM json_each('[1,2]') j");
        $this->assertSame([[2, 1], [1, 2]], $result['rows'], $result['detail']);
        $sql = 'WITH n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 3) SELECT sum(i) FROM n';
        $this->assertSame([[6]], $this->run_job($driver, $sql, ['recursive' => true])['rows']);
    }

    /**
     * The final state lists structure and rows of all tables.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_state_after_a_script(string $driver): void {
        $result = $this->run_job($driver, "
            CREATE TABLE \"my \"\"road\" (a INT DEFAULT 5, city INTEGER REFERENCES city(id) ON DELETE CASCADE, UNIQUE (a));
            CREATE INDEX road_city ON \"my \"\"road\" (city);
            INSERT INTO \"my \"\"road\" (city) VALUES (1) RETURNING a;
            CREATE VIEW big AS SELECT * FROM city WHERE size > 2;
            CREATE TRIGGER grow AFTER UPDATE ON city BEGIN DELETE FROM city WHERE id = 3; SELECT 1; END;
            UPDATE city SET size = size + 1 WHERE id = 1;", ['readonly' => false, 'state' => true]);
        $this->assert_outcome('ok', '', $result);
        $state = $result['state'];
        $this->assertSame(['city', 'my "road'], array_keys($state['tables']));
        $this->assertSame(['trigger grow', 'view big'], array_keys($state['objects']));
        $this->assertSame([[1, 'Bern', 2.5, ['blob' => '00ff']], [2, 'Basel', null, null]], $state['tables']['city']['rows']);
        $road = $state['tables']['my "road'];
        // The INSERT returns rows and must still run only once.
        $this->assertSame([[5, 1]], $road['rows']);
        $this->assertSame(
            ['name' => 'a', 'type' => 'INT', 'notnull' => false, 'default' => '5', 'pk' => 0],
            $road['definition'][0]
        );
        $this->assertSame(
            [['from' => 'city', 'table' => 'city', 'to' => 'id', 'update' => 'NO ACTION', 'delete' => 'CASCADE']],
            $road['foreignkeys']
        );
        $indexes = array_column($road['indexes'], null, 'name');
        $this->assertSame(['city'], $indexes['road_city']['columns']);
        $this->assertFalse($indexes['road_city']['unique']);
        $this->assertCount(2, $indexes);
    }

    /**
     * Verification queries see the final state; one that fails does not stop the others.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_verification_queries(string $driver): void {
        $result = $this->run_job($driver, 'ALTER TABLE city RENAME TO town', ['readonly' => false, 'checks' => [
            'SELECT count(*) FROM town', 'SELECT * FROM city', 'PRAGMA table_info(town)', 'DELETE FROM town',
            "SELECT name FROM pragma_table_info('town')"]]);
        $this->assert_outcome('ok', '', $result);
        [$count, $missing, $pragma, $write, $function] = $result['checks'];
        $this->assertSame([[3]], $count['rows']);
        $this->assertNull($count['error']);
        $this->assertSame('no such table: city', $missing['error']);
        $this->assertCount(4, $pragma['rows']);
        $this->assertNotNull($write['error']);
        $this->assertSame([['id'], ['name'], ['size'], ['flag']], $function['rows']);
    }

    /**
     * Query plans come from the answer or from a probe query after it.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_query_plans(string $driver): void {
        $sql = "SELECT * FROM city WHERE name = 'Bern'";
        $this->assertSame([], $this->run_job($driver, $sql)['plan']);
        $plan = $this->run_job($driver, $sql, ['plan' => true])['plan'];
        $this->assertMatchesRegularExpression('/^SCAN .*city/', implode("\n", $plan));
        $job = ['readonly' => false, 'planprobe' => $sql];
        $plan = $this->run_job($driver, 'CREATE INDEX city_name ON city (name)', $job)['plan'];
        $this->assertStringContainsString('USING INDEX city_name', implode("\n", $plan));
        $this->assertSame([], $this->run_job($driver, 'DROP TABLE city', $job)['plan']);
    }

    /**
     * Errors name the stage and the statement.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_error_position(string $driver): void {
        $result = $this->run_job($driver, 'SELECT 1; SELECT x');
        $this->assertSame(['answer', 2, 'no such column: x'], [$result['stage'], $result['statement'], $result['detail']]);
        $result = $this->run_job($driver, 'SELECT 1', ['seeds' => ['CREATE TABLE a (b); INSERT INTO c VALUES (1)']]);
        $this->assertSame(['error', 'seed', 2], [$result['status'], $result['stage'], $result['statement']]);
        $seed = 'PRAGMA foreign_keys = ON; CREATE TABLE a (b PRIMARY KEY);
            CREATE TABLE c (d REFERENCES a (b) DEFERRABLE INITIALLY DEFERRED); BEGIN; INSERT INTO c VALUES (1);';
        $result = $this->run_job($driver, 'SELECT 1', ['seeds' => [$seed]]);
        $this->assertSame(['error', 'seed'], [$result['status'], $result['stage']]);
        $this->assertStringContainsString('FOREIGN KEY', $result['detail']);
    }

    /**
     * Rows, bytes, database size and time are limited.
     *
     * @dataProvider driver_provider
     * @param string $driver
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('driver_provider')]
    public function test_limits(string $driver): void {
        $numbers = 'WITH n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n) ';
        $recursive = ['recursive' => true];
        $result = $this->run_job($driver, $numbers . 'SELECT i FROM n', $recursive, 20, 7);
        $this->assertCount(7, $result['rows']);
        $this->assertTrue($result['truncated']);
        $result = $this->run_job($driver, 'SELECT id FROM city', [], 20, 3);
        $this->assertFalse($result['truncated']);

        $sql = $numbers . "SELECT printf('%1000000d', i) FROM n";
        $this->assert_outcome('limit', 'toolarge', $this->run_job($driver, $sql, $recursive));
        $sql = 'CREATE TABLE big AS ' . $numbers . "SELECT printf('%1000000d', i) FROM n";
        $this->assert_outcome('limit', 'toolarge', $this->run_job($driver, $sql, ['readonly' => false] + $recursive));

        $result = $this->run_job($driver, $numbers . 'SELECT i FROM n', $recursive, 0.2, PHP_INT_MAX);
        $this->assertContains($result['status'], ['timeout', 'limit']);
        $this->assert_outcome('timeout', 'timeout', $this->run_job($driver, 'SELECT 1', [], -1));
    }
}
