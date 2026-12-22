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

use qtype_sandbox\grading\dataset_comparator;
use qtype_sandbox\grading\state_comparator;
use qtype_sandbox\grading\table_matcher;
use qtype_sandbox\local\assertions;
use qtype_sandbox\local\config;
use qtype_sandbox\runtime\executor;

#[\PHPUnit\Framework\Attributes\CoversClass(dataset_comparator::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(state_comparator::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(table_matcher::class)]
/**
 * Tests for the comparison of results, output and final states.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\grading\dataset_comparator
 * @covers     \qtype_sandbox\grading\state_comparator
 * @covers     \qtype_sandbox\grading\table_matcher
 */
final class dataset_comparator_test extends \advanced_testcase {
    /**
     * Compare the runs of two pieces of code.
     *
     * @param string $mode
     * @param string $seed
     * @param string $solution
     * @param string $answer
     * @param array $settings
     * @param string $assertions
     * @param string|null $fixed
     * @return array
     */
    private function compare(
        string $mode,
        string $seed,
        string $solution,
        string $answer,
        array $settings = [],
        string $assertions = '',
        ?string $fixed = null
    ): array {
        $this->resetAfterTest();
        set_config('isolation', 'inprocess', 'qtype_sandbox');
        [$parsed, $errors] = assertions::parse($mode, $assertions);
        $this->assertSame([], $errors);
        $dataset = (object)['seedpayload' => $seed, 'extendsprimary' => false, 'assertions' => $parsed,
            'expectedoutput' => $fixed];
        $settings += config::comparison_defaults();
        $run = function (string $code) use ($mode, $dataset, $settings): array {
            [$run] = executor::run_reference($mode, $code, [$dataset], $settings);
            $this->assertSame('ok', $run['status'], $run['detail']);
            return $run;
        };
        $initial = config::is_state_mode($mode) ? $run(config::is_sql($mode) ? 'SELECT 1' : ':') : null;
        $expected = $run($solution);
        $expected = $fixed === null ? $expected : ['stdout' => $fixed] + $expected;
        $result = (new dataset_comparator($mode, $settings))->compare($dataset, $expected, $run($answer), $initial);
        $this->assertSame($result['passed'], $result['score'] >= 1.0);
        return $result;
    }

    /**
     * Result tables.
     *
     * @return array Expected query, query of the answer, settings, score, keys of the issues.
     */
    public static function table_provider(): array {
        $rows = 'SELECT 1 AS a, \'x\' AS b UNION ALL SELECT 2, \'y\'';
        return [
            'same' => [$rows, $rows, [], 1.0, []],
            'other names' => [$rows, 'SELECT 1 AS b, \'x\' AS a UNION ALL SELECT 2, \'y\'', [], 1.0, []],
            'strict names' => [$rows, 'SELECT 1 AS a, \'x\' AS c UNION ALL SELECT 2, \'y\'', ['strictcolumnnames' => true],
                0.5, ['columnnames']],
            'strict names are case-sensitive' => ['SELECT 1 AS a', 'SELECT 1 AS A', ['strictcolumnnames' => true], 0.0,
                ['columnnames']],
            'row order ignored' => [$rows, 'SELECT 2, \'y\' UNION ALL SELECT 1, \'x\'', [], 1.0, []],
            'row order strict' => [$rows, 'SELECT 2, \'y\' UNION ALL SELECT 1, \'x\'', ['strictroworder' => true], 0.5,
                ['roworder']],
            'swapped columns' => [$rows, 'SELECT \'x\' AS b, 1 AS a UNION ALL SELECT \'y\', 2', [], 0.5, ['columnorder']],
            'missing row' => [$rows, 'SELECT 1, \'x\'', [], 2 / 3, ['rowcount']],
            'wrong value' => [$rows, 'SELECT 1, \'x\' UNION ALL SELECT 2, \'z\'', [], 0.5, ['rowvalues']],
            'duplicate instead of row' => [$rows, 'SELECT 1, \'x\' UNION ALL SELECT 1, \'x\'', [], 0.5, ['rowvalues']],
            'extra column' => ['SELECT 1 AS a', 'SELECT 1 AS a, 2 AS b', [], 0.5, ['columns']],
            'extra column allowed' => ['SELECT 1 AS a', 'SELECT 2 AS b, 1 AS a', ['ignoreextracolumns' => true], 1.0, []],
            'extra column without its name' => ['SELECT 1 AS a', 'SELECT 2, 1', ['ignoreextracolumns' => true], 1.0, []],
            'missing column' => ['SELECT 1 AS a, 2 AS b', 'SELECT 1 AS a', ['ignoreextracolumns' => true], 0.5, ['columns']],
            'rounding' => ['SELECT 0.3', 'SELECT 0.1 + 0.2', ['floattolerance' => 0], 1.0, []],
            'whole number' => ['SELECT 5', 'SELECT 5.0', ['floattolerance' => 0], 1.0, []],
            'number as text' => ['SELECT 5', 'SELECT \'5\'', [], 1.0, []],
            'text with other digits' => ['SELECT 5', 'SELECT \'5.00\'', [], 0.0, ['rowvalues']],
            'tolerance' => ['SELECT 10.0', 'SELECT 10.01', ['floattolerance' => 0.01], 1.0, []],
            'outside tolerance' => ['SELECT 10.0', 'SELECT 10.02', ['floattolerance' => 0.01], 0.0, ['rowvalues']],
            'tolerance without order' => ['SELECT 1, 2.5 UNION ALL SELECT 1, 7.5', 'SELECT 1, 7.501 UNION ALL SELECT 1, 2.499',
                ['floattolerance' => 0.01], 1.0, []],
            'null is not zero' => ['SELECT NULL', 'SELECT 0', [], 0.0, ['rowvalues']],
            'null is not empty' => ['SELECT NULL', 'SELECT \'\'', [], 0.0, ['rowvalues']],
            'blob is not text' => ['SELECT x\'41\'', 'SELECT \'A\'', [], 0.0, ['rowvalues']],
            'infinity' => ['SELECT 9e999', 'SELECT 9e999', [], 1.0, []],
            'both empty' => ['SELECT 1 WHERE 0', 'SELECT 2 WHERE 0', [], 1.0, []],
            'one empty' => ['SELECT 1 WHERE 0', 'SELECT 2', [], 0.0, ['rowcount']],
            'no partial credit' => [$rows, 'SELECT 1, \'x\'', ['partialcredit' => false], 0.0, ['rowcount']],
        ];
    }

    /**
     * Result tables are compared with the settings of the question.
     *
     * @dataProvider table_provider
     * @param string $solution
     * @param string $answer
     * @param array $settings
     * @param float $score
     * @param string[] $issues
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('table_provider')]
    public function test_tables(string $solution, string $answer, array $settings, float $score, array $issues): void {
        $result = $this->compare(config::MODE_SQL_QUERY, '', $solution, $answer, $settings);
        $this->assertEqualsWithDelta($score, $result['score'], 0.0001);
        $this->assertSame($issues, array_column($result['issues'], 'key'));
    }

    /**
     * Large results in another order and with other rounding are still compared quickly.
     */
    public function test_large_tables(): void {
        $expected = array_map(fn(int $i): array => [1, "name $i", $i / 7], range(1, 5000));
        $actual = array_map(fn(array $row): array => [$row[0], $row[1], round($row[2], 5)], array_reverse($expected));
        $start = hrtime(true);
        $matcher = new table_matcher(0.0001);
        $this->assertSame([1.0, null], $matcher->compare_rows($expected, $actual, false));
        [$score, $issue] = $matcher->compare_rows($expected, $actual, true);
        $this->assertLessThan(0.001, $score);
        $this->assertSame('roworder', $issue['key']);
        $this->assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    /**
     * Terminal output.
     *
     * @return array Expected output, output, stdoutmode, score.
     */
    public static function output_provider(): array {
        return [
            'exact' => ["a\n", "a\n", 'exact', 1.0],
            'exact without newline' => ["a\n", 'a', 'exact', 0.6667],
            'trim' => ["a\nb\n", "\na  \nb", 'trim', 1.0],
            'trim keeps indentation' => ["a\n b\n", "a\nb\n", 'trim', 0.5],
            'trim is case-sensitive' => ['a', 'A', 'trim', 0.0],
            'order counts' => ["a\nb", "b\na", 'trim', 0.5],
            'ignore case' => ['Ähm', 'äHM ', 'ignorecase', 1.0],
            'set' => ["b\na\na\n", " a\nb\n\n", 'set', 1.0],
            'set with more lines' => ["a\nb", "a\nb\nc", 'set', 0.8],
            'regex' => ['^\d{3}$', "123\n", 'regex', 1.0],
            'regex without match' => ['^\d{3}$', "1234\n", 'regex', 0.0],
            'nothing expected' => ['', "\n", 'trim', 1.0],
            'nothing given' => ['a', '', 'trim', 0.0],
        ];
    }

    /**
     * Terminal output is compared in the chosen way.
     *
     * @dataProvider output_provider
     * @param string $expected
     * @param string $output
     * @param string $how
     * @param float $score
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('output_provider')]
    public function test_output(string $expected, string $output, string $how, float $score): void {
        $answer = 'printf %s ' . escapeshellarg($output);
        $result = $this->compare(config::MODE_CLI_READ, '', ':', $answer, ['stdoutmode' => $how], '', $expected);
        $this->assertEqualsWithDelta($score, $result['score'], 0.0001);
    }

    /**
     * The output of a reference solution is not a regular expression, and errors are shown when the output is wrong.
     */
    public function test_output_of_reference(): void {
        $result = $this->compare(config::MODE_CLI_READ, '', 'echo "a.c"', 'echo abc; ls /none', ['stdoutmode' => 'regex']);
        $this->assertSame(['output', 'stderr'], array_column($result['issues'], 'key'));
        $this->assertSame(['type' => 'text', 'text' => "a.c\n", 'truncated' => false], $result['expected']);
        $this->assertTrue($this->compare(config::MODE_CLI_READ, '', 'echo "a("', 'echo "a("', ['stdoutmode' => 'regex'])['passed']);
    }

    /**
     * Changes of a database.
     *
     * @return array Solution, answer, score, keys of the issues.
     */
    public static function database_provider(): array {
        $update = 'UPDATE t SET a = 5 WHERE id = 1';
        return [
            'same' => [$update, 'REPLACE INTO t VALUES (1, 5)', 1.0, []],
            'nothing done' => [$update, 'SELECT 1', 0.0, ['tablerows']],
            'too much changed' => [$update, 'UPDATE t SET a = 5', 0.6667, ['tablerows']],
            'other table damaged' => [$update, $update . '; DELETE FROM u', 0.5, ['tablerows']],
            'other table dropped' => [$update, $update . '; DROP TABLE u', 0.5, ['tablemissing']],
            'leftover table' => [$update, 'CREATE TABLE tmp (x); ' . $update, 1.0, []],
            'table created' => ['CREATE TABLE n (x INT, y TEXT DEFAULT \'A\')', 'create table N (y text default \'A\', X int)', 1.0,
                []],
            'default is case-sensitive' => ['CREATE TABLE n (y DEFAULT \'A\')', 'CREATE TABLE n (y DEFAULT \'a\')', 0.0,
                ['tabledefinition']],
            'table not created' => ['CREATE TABLE n (x INT)', 'SELECT 1', 0.0, ['tablemissing']],
            'table dropped' => ['DROP TABLE u', 'DROP TABLE u', 1.0, []],
            'table not dropped' => ['DROP TABLE u', 'DELETE FROM u', 0.0, ['tablenotdropped']],
            'column added' => ['ALTER TABLE t ADD c INT', 'SELECT 1', 0.0, ['tabledefinition']],
            'index' => ['CREATE INDEX i ON t (a)', 'CREATE INDEX other ON t (a)', 1.0, []],
            'wrong index' => ['CREATE INDEX i ON t (a)', 'CREATE UNIQUE INDEX i ON t (a)', 0.0, ['tableindexes']],
            'foreign key' => ['CREATE TABLE f (t INT REFERENCES t (id))', 'CREATE TABLE f (t INT)', 0.5, ['tableforeignkeys']],
            'view' => ['CREATE VIEW v AS SELECT a FROM t', "CREATE VIEW v AS\nselect a from t -- mine", 1.0, []],
            'missing view' => ['CREATE VIEW v AS SELECT a FROM t', 'SELECT 1', 0.0, ['object']],
        ];
    }

    /**
     * Only the changes of the reference solution and damage count.
     *
     * @dataProvider database_provider
     * @param string $solution
     * @param string $answer
     * @param float $score
     * @param string[] $issues
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('database_provider')]
    public function test_databases(string $solution, string $answer, float $score, array $issues): void {
        $seed = 'CREATE TABLE t (id INTEGER PRIMARY KEY, a INT); INSERT INTO t VALUES (1, 1), (2, 2);
            CREATE TABLE u (b); INSERT INTO u VALUES (1)';
        $result = $this->compare(config::MODE_SQL_DML, $seed, $solution, $answer);
        $this->assertEqualsWithDelta($score, $result['score'], 0.0001, json_encode($result['issues']));
        $this->assertSame($issues, array_column($result['issues'], 'key'));
    }

    /**
     * Verification queries replace the comparison of the whole database.
     */
    public function test_verification_queries(): void {
        $seed = 'CREATE TABLE t (a INT); INSERT INTO t VALUES (1), (2)';
        $checks = "-- Sum is right\nSELECT sum(a) FROM t;\nSELECT count(*) FROM t;";
        $solution = 'UPDATE t SET a = a * 2';
        $result = $this->compare(config::MODE_SQL_DML, $seed, $solution, 'UPDATE t SET a = 3', [], $checks);
        $this->assertTrue($result['passed']);
        $result = $this->compare(config::MODE_SQL_DML, $seed, $solution, 'SELECT 1', [], $checks);
        $this->assertSame(0.5, $result['score']);
        $check = ['key' => 'check', 'a' => 'Sum is right'];
        $this->assertSame([$check + ['public' => $check]], $result['issues']);
        $result = $this->compare(config::MODE_SQL_DML, $seed, $solution, 'DROP TABLE t', [], $checks);
        $this->assertSame(0.0, $result['score']);
        $this->assertSame('SELECT count(*) FROM t', $result['issues'][1]['a']);
    }

    /**
     * Changes of a filesystem.
     *
     * @return array Solution, answer, score, keys of the issues.
     */
    public static function filesystem_provider(): array {
        return [
            'mode' => ['chmod 600 a', 'chmod u=rw,go= a', 1.0, []],
            'nothing done' => ['chmod 600 a', 'ls', 0.0, ['filemode']],
            'other file damaged' => ['chmod 600 a', 'chmod 600 a b', 0.5, ['filemode']],
            'other file removed' => ['chmod 600 a', 'chmod 600 a; rm b', 0.5, ['filemissing']],
            'leftover file' => ['chmod 600 a', 'chmod 600 a; ls > list', 1.0, []],
            'moved' => ['mv a c', 'cp a c; rm a', 1.0, []],
            'copied instead' => ['mv a c', 'cp a c', 0.5, ['filenotremoved']],
            'new file with other content' => ['echo x > c', 'echo y > c', 0.0, ['filecontent']],
            'new file with other mode' => ['echo x > c', 'echo x > c; chmod 600 c', 0.6667, ['filemode']],
            'new file without newline' => ['echo x > c', 'printf x > c', 1.0, []],
            'directory' => ['mkdir d', 'touch d', 0.0, ['filecontent']],
            'content' => ['echo x > a', 'echo x >> a', 0.0, ['filecontent']],
            'owner' => ['sudo chown root:root a', 'sudo chown root a', 0.0, ['fileowner']],
        ];
    }

    /**
     * Files are compared by content, permissions and owner.
     *
     * @dataProvider filesystem_provider
     * @param string $solution
     * @param string $answer
     * @param float $score
     * @param string[] $issues
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('filesystem_provider')]
    public function test_filesystems(string $solution, string $answer, float $score, array $issues): void {
        $seed = json_encode(['files' => [['path' => '/home/student/a', 'content' => "1\n"],
            ['path' => '/home/student/b', 'content' => "2\n"]]]);
        $result = $this->compare(config::MODE_CLI_MUTATE, $seed, $solution, $answer);
        $this->assertEqualsWithDelta($score, $result['score'], 0.0001, json_encode($result['issues']));
        $this->assertSame($issues, array_column($result['issues'], 'key'));
    }

    /**
     * Filesystem checks, each right and wrong.
     */
    public function test_filesystem_checks(): void {
        $right = ['exists ~', 'exists /', 'missing ~/x', 'file ~/a', 'dir ~/d', 'mode ~/a 0640', 'mode ~/a 640',
            'owner ~/a student', 'owner ~/a student:student', 'equals ~/a K=1', 'contains ~/a =1', 'matches ~/a ^K=\d$',
            'content ~/a', 'exists ~/d/../a'];
        $wrong = ['exists ~/x', 'missing ~/a', 'file ~/d', 'dir ~/a', 'mode ~/a 0600', 'owner ~/a root', 'owner ~/a student:root',
            'equals ~/a K', 'contains ~/a k', 'contains ~/d K', 'matches ~/a ^1', 'content ~/d', 'mode ~/x 0600'];
        $check = fn(array $checks): array => $this->compare(
            config::MODE_CLI_MUTATE,
            '',
            'echo K=1 > a; chmod 640 a; mkdir d',
            'echo K=1 > a; chmod 640 a; mkdir d',
            [],
            str_replace('~', '/home/student', implode("\n", $checks))
        );
        $this->assertSame([], $check($right)['issues']);
        $result = $check($wrong);
        $this->assertSame(0.0, $result['score']);
        $this->assertCount(count($wrong), $result['issues']);
        $this->assertSame('exists /home/student/x', $result['issues'][0]['a']);
    }

    /**
     * Previews are limited, so that results stay small in the cache.
     */
    public function test_preview(): void {
        $sql = 'WITH n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 60) SELECT i, printf(\'%0600d\', i) FROM n';
        $preview = $this->compare(config::MODE_SQL_QUERY, '', $sql, $sql)['actual'];
        $this->assertSame([50, 60], [count($preview['rows']), $preview['total']]);
        $this->assertSame(500, strlen($preview['rows'][0][1]));
        $this->assertNull($this->compare(config::MODE_CLI_MUTATE, '', ':', ':')['actual']);
    }
}
