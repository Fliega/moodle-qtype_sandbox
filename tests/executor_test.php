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

use qtype_sandbox\local\config;
use qtype_sandbox\runtime\executor;
use qtype_sandbox\runtime\sql\sqlite_runner;
use qtype_sandbox\runtime\sql\worker_process;

#[\PHPUnit\Framework\Attributes\CoversClass(executor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(worker_process::class)]
/**
 * Tests for running answers on datasets, in this process and in the worker.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\executor
 * @covers     \qtype_sandbox\runtime\sql\worker_process
 */
final class executor_test extends \advanced_testcase {
    /**
     * Create a dataset like the one of a question instance.
     *
     * @param string $seed
     * @param bool $extends
     * @param array $assertions
     * @return object
     */
    private static function dataset(string $seed, bool $extends = false, array $assertions = []): object {
        return (object)['seedpayload' => $seed, 'extendsprimary' => $extends, 'assertions' => $assertions];
    }

    /**
     * Select how SQL runs.
     *
     * @param string $isolation
     * @param string $php
     */
    private function use_isolation(string $isolation, string $php = PHP_BINARY): void {
        global $CFG;

        $this->resetAfterTest();
        $CFG->pathtophp = $php;
        set_config('isolation', $isolation, 'qtype_sandbox');
    }

    /**
     * The two ways to run SQL.
     *
     * @return array
     */
    public static function isolation_provider(): array {
        return ['process' => ['process'], 'inprocess' => ['inprocess']];
    }

    /**
     * Hidden datasets extend or replace the visible one, and results keep types and order.
     *
     * @dataProvider isolation_provider
     * @param string $isolation
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('isolation_provider')]
    public function test_sql_datasets(string $isolation): void {
        $this->use_isolation($isolation);
        $results = executor::run_answer(config::MODE_SQL_QUERY, 'SELECT count(*), max(a), 9e999 FROM t', [
            self::dataset("CREATE TABLE t (a); INSERT INTO t VALUES (1), (2.5)"),
            self::dataset("INSERT INTO t VALUES ('é')", true),
            self::dataset('CREATE TABLE t (a)'),
            self::dataset('CREATE TABLE other (a)'),
        ], config::comparison_defaults(), true);
        $this->assertSame([0, 1, 2, 3], array_keys($results));
        $this->assertSame([[2, 2.5, ['infinity' => '+']]], $results[0]['rows'], $results[0]['detail']);
        $this->assertSame([[3, 'é', ['infinity' => '+']]], $results[1]['rows']);
        $this->assertSame([[0, null, ['infinity' => '+']]], $results[2]['rows']);
        $this->assertSame('no such table: t', $results[3]['detail']);
        $this->assertNotEmpty($results[0]['plan']);
        $this->assertSame([], $results[1]['plan']);
    }

    /**
     * Changes are graded on the final state and the verification queries.
     *
     * @dataProvider isolation_provider
     * @param string $isolation
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('isolation_provider')]
    public function test_sql_changes(string $isolation): void {
        $this->use_isolation($isolation);
        $check = ['type' => 'query', 'label' => '', 'sql' => 'SELECT sum(a) FROM t'];
        [$result] = executor::run_answer(
            config::MODE_SQL_DML,
            'UPDATE t SET a = a * 2',
            [self::dataset('CREATE TABLE t (a); INSERT INTO t VALUES (1), (2)', false, [$check])],
            config::comparison_defaults()
        );
        $this->assertSame([[6]], $result['checks'][0]['rows']);
        $this->assertSame([[2], [4]], $result['state']['tables']['t']['rows']);
    }

    /**
     * A query that never returns a row is killed; finished datasets keep their result.
     */
    public function test_endless_query_is_killed(): void {
        $this->use_isolation('process');
        set_config('timelimit', 1, 'qtype_sandbox');
        $start = hrtime(true);
        $results = executor::run_answer(
            config::MODE_SQL_QUERY,
            'WITH n(i) AS (SELECT a FROM t UNION ALL SELECT i + 1 FROM n) SELECT count(*) FROM n',
            [self::dataset('CREATE TABLE t (a)'), self::dataset('INSERT INTO t VALUES (1)', true), self::dataset('', true)],
            ['allowrecursive' => true] + config::comparison_defaults()
        );
        $this->assertSame(['ok', 'timeout', 'timeout'], array_column($results, 'status'));
        $this->assertSame([[0]], $results[0]['rows']);
        $this->assertLessThan(8, (hrtime(true) - $start) / 1e9);
        $this->assertSame(get_string('runtimeout', 'qtype_sandbox'), executor::describe($results[1]));
    }

    /**
     * A query that needs too much memory ends the worker or the query, never the request.
     */
    public function test_memory_limit_of_the_worker(): void {
        $this->use_isolation('process');
        [$result] = executor::run_answer(
            config::MODE_SQL_QUERY,
            "SELECT printf('%900000000d', 1)",
            [self::dataset('')],
            config::comparison_defaults()
        );
        $this->assertSame(['limit', 'toolarge'], [$result['status'], $result['reason']]);
    }

    /**
     * Without a usable PHP binary SQL is not run at all, unless the administrator chose to run it in the request.
     */
    public function test_missing_php_binary(): void {
        $datasets = [self::dataset('')];
        $settings = config::comparison_defaults();
        foreach (['auto', 'process'] as $isolation) {
            foreach (['', '/nonexistent/php'] as $php) {
                $this->use_isolation($isolation, $php);
                [$result] = executor::run_answer(config::MODE_SQL_QUERY, 'SELECT 1', $datasets, $settings);
                $this->assertSame([sqlite_runner::STATUS_UNAVAILABLE, 'noprocess'], [$result['status'], $result['reason']]);
                $this->assertEmpty($result['rows'] ?? []);
            }
        }
        $this->use_isolation('inprocess', '');
        [$result] = executor::run_answer(config::MODE_SQL_QUERY, 'SELECT 1', $datasets, $settings);
        $this->assertSame([[1]], $result['rows']);
    }

    /**
     * A program that is not PHP is recognised, and the answer is not run in this process instead.
     */
    public function test_worker_that_does_not_start(): void {
        if (!is_executable('/bin/echo')) {
            $this->markTestSkipped('Needs /bin/echo.');
        }
        $this->use_isolation('auto', '/bin/echo');
        $results = executor::run_answer(
            config::MODE_SQL_QUERY,
            'SELECT 1',
            [self::dataset('')],
            config::comparison_defaults()
        );
        $this->assertDebuggingCalled();
        $this->assertSame([sqlite_runner::STATUS_UNAVAILABLE, 'noprocess'], [$results[0]['status'], $results[0]['reason']]);
    }

    /**
     * Answers and seeds above the site limits are not run.
     */
    public function test_size_limits(): void {
        $this->use_isolation('inprocess');
        set_config('maxanswerbytes', 10, 'qtype_sandbox');
        set_config('maxseedbytes', 20, 'qtype_sandbox');
        $datasets = [self::dataset(''), self::dataset('CREATE TABLE long_name (a)')];
        $settings = config::comparison_defaults();
        $results = executor::run_answer(config::MODE_SQL_QUERY, 'SELECT 12345', $datasets, $settings);
        $this->assertSame(['answertoolong', 'answertoolong'], array_column($results, 'reason'));
        $results = executor::run_answer(config::MODE_SQL_QUERY, 'SELECT 1', $datasets, $settings);
        $this->assertSame(['', 'seedtoolarge'], array_column($results, 'reason'));
        $this->assertSame('seed', $results[1]['stage']);
    }

    /**
     * The author may use recursion that students may not use, and results are cached unless they depend on time or chance.
     */
    public function test_reference_results_are_cached(): void {
        $this->use_isolation('inprocess');
        $datasets = [self::dataset('CREATE TABLE t (a)')];
        $settings = config::comparison_defaults();
        $sql = 'WITH n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 3) SELECT max(i) FROM n';
        $this->assertSame('recursive', executor::run_answer(config::MODE_SQL_QUERY, $sql, $datasets, $settings)[0]['reason']);
        $first = executor::run_reference(config::MODE_SQL_QUERY, $sql, $datasets, $settings);
        $this->assertSame([[3]], $first[0]['rows']);

        // A cached result is returned even when the server can no longer run SQL in a process.
        $this->use_isolation('process', '/nonexistent/php');
        $this->assertSame($first, executor::run_reference(config::MODE_SQL_QUERY, $sql, $datasets, $settings));
        $changed = [self::dataset('CREATE TABLE t (b)')];
        $results = executor::run_reference(config::MODE_SQL_QUERY, $sql, $changed, $settings);
        $this->assertSame('unavailable', $results[0]['status']);

        $this->use_isolation('inprocess');
        $mode = config::MODE_SQL_QUERY;
        $random = fn(): array => executor::run_reference($mode, 'SELECT random()', $datasets, $settings)[0]['rows'];
        $this->assertNotSame($random(), $random());
    }

    /**
     * Shell answers run on the virtual filesystem of each dataset.
     */
    public function test_shell_datasets(): void {
        $this->resetAfterTest();
        $seed = json_encode(['files' => [['path' => '/home/student/a.txt', 'content' => "one\ntwo\n"]]]);
        $delete = json_encode(['files' => [['path' => '/home/student/a.txt', 'delete' => true]]]);
        $results = executor::run_answer(config::MODE_CLI_MUTATE, 'wc -l < a.txt; chmod 600 a.txt', [
            self::dataset($seed), self::dataset($delete, true), self::dataset('{broken'),
        ], config::comparison_defaults());
        $this->assertSame(['ok', 'ok', 'error'], array_column($results, 'status'));
        $this->assertSame("2\n", $results[0]['stdout']);
        $modes = array_column($results[0]['state']['files'], 'mode', 'path');
        $this->assertSame('0600', $modes['/home/student/a.txt']);
        $this->assertSame(1, $results[1]['exit']);
        $this->assertStringContainsString('invalid JSON', executor::describe($results[2]));
    }

    /**
     * Endless shell loops stop at the limits of the shell; only the author may use sudo without permission.
     */
    public function test_shell_limits_and_sudo(): void {
        $this->resetAfterTest();
        $datasets = [self::dataset('')];
        $settings = config::comparison_defaults();
        [$result] = executor::run_answer(config::MODE_CLI_READ, 'while true; do :; done', $datasets, $settings);
        $this->assertSame(['limit', 'shelllimit'], [$result['status'], $result['reason']]);
        [$result] = executor::run_answer(config::MODE_CLI_READ, 'exit 124', $datasets, $settings);
        $this->assertSame(['ok', 124], [$result['status'], $result['exit']]);
        [$result] = executor::run_answer(config::MODE_CLI_READ, 'sudo whoami', $datasets, $settings);
        $this->assertNotSame("root\n", $result['stdout']);
        [$result] = executor::run_reference(config::MODE_CLI_READ, 'sudo whoami', $datasets, $settings);
        $this->assertSame("root\n", $result['stdout']);
    }

    /**
     * An unexpected error of the shell concerns one dataset only and is a problem of the server, not of the answer.
     */
    public function test_unexpected_shell_error(): void {
        $this->resetAfterTest();
        $results = (new \ReflectionMethod(executor::class, 'run_shell'))->invoke(null, [
            ['sql' => 'echo 1', 'seeds' => [null], 'sudo' => false],
            ['sql' => 'echo 1', 'seeds' => [''], 'sudo' => false],
        ]);
        $this->assertDebuggingCalled();
        $this->assertSame([sqlite_runner::STATUS_UNAVAILABLE, 'internal'], [$results[0]['status'], $results[0]['reason']]);
        $this->assertSame("1\n", $results[1]['stdout']);
    }

    /**
     * Every reason has a text, and errors say where they happened.
     */
    public function test_describe(): void {
        $this->assertSame('', executor::describe(sqlite_runner::result(sqlite_runner::STATUS_OK)));
        $reasons = ['answertoolong', 'empty', 'filesystem', 'function', 'internal', 'nodriver', 'noprocess', 'noresult', 'readonly',
            'recursive', 'seedtoolarge', 'shelllimit', 'sqlite', 'statement', 'timeout', 'toolarge'];
        foreach ($reasons as $reason) {
            $text = executor::describe(sqlite_runner::result(sqlite_runner::STATUS_ERROR, $reason, 'DETAIL'));
            $this->assertStringNotContainsString('[[', $text);
        }
        $result = ['statement' => 2, 'stage' => 'seed'] + sqlite_runner::result(sqlite_runner::STATUS_ERROR, 'sqlite', 'DETAIL');
        $this->assertSame(
            'The dataset could not be prepared. SQL error in statement 2: DETAIL',
            executor::describe($result)
        );
    }
}
