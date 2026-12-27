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

use qtype_sandbox\grading\fixed_output;
use qtype_sandbox\grading\grading_result;
use qtype_sandbox\grading\sandbox_grader;
use qtype_sandbox\local\config;

#[\PHPUnit\Framework\Attributes\CoversClass(sandbox_grader::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(grading_result::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(fixed_output::class)]
/**
 * Tests for grading answers on all datasets.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\grading\sandbox_grader
 * @covers     \qtype_sandbox\grading\grading_result
 * @covers     \qtype_sandbox\grading\fixed_output
 */
final class sandbox_grader_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('isolation', 'inprocess', 'qtype_sandbox');
    }

    /**
     * Create a dataset.
     *
     * @param string $seed
     * @param array $changes
     * @return object
     */
    private static function dataset(string $seed, array $changes = []): object {
        return (object)($changes + ['name' => 'D', 'ishidden' => false, 'extendsprimary' => true, 'seedpayload' => $seed,
            'expectedoutput' => null, 'assertions' => [], 'weight' => 1.0, 'hint' => '']);
    }

    /**
     * Create a rule.
     *
     * @param string $type
     * @param string $pattern
     * @param float $penalty
     * @return object
     */
    private static function rule(string $type, string $pattern, float $penalty): object {
        return (object)['ruletype' => $type, 'pattern' => $pattern, 'isregex' => false, 'penalty' => $penalty, 'feedback' => 'F'];
    }

    /**
     * A question about the sum of a column. The hidden dataset weighs three times as much and adds NULL.
     *
     * @param string $method
     * @param array $rules
     * @return sandbox_grader
     */
    private static function sum_question(string $method = config::GRADING_WEIGHTED, array $rules = []): sandbox_grader {
        return new sandbox_grader(config::MODE_SQL_QUERY, $method, 'SELECT count(*) FROM t', [
            self::dataset('CREATE TABLE t (a INT); INSERT INTO t VALUES (1), (2)'),
            self::dataset('INSERT INTO t VALUES (NULL)', ['weight' => 3.0, 'ishidden' => true]),
        ], config::comparison_defaults(), $rules);
    }

    /**
     * Datasets count by weight, violated rules cost marks.
     */
    public function test_weights_and_penalties(): void {
        $result = self::sum_question()->grade('SELECT count(*) FROM t');
        $this->assertSame([1.0, [2, 2]], [$result->fraction, $result->count_passed()]);
        $result = self::sum_question()->grade('SELECT count(a) FROM t');
        $this->assertSame([0.25, [1, 2]], [$result->fraction, $result->count_passed()]);
        $this->assertSame([true, false], array_column($result->datasets, 'passed'));
        $this->assertSame(['0 of 1 rows match.'], grading_result::describe_dataset($result->datasets[1]));

        $rules = [self::rule('forbid', 'count', 0.2), self::rule('require', 'WHERE', 0.1), self::rule('require', 'SELECT', 0.5)];
        $result = self::sum_question(config::GRADING_WEIGHTED, $rules)->grade('SELECT count(*) FROM t');
        $this->assertEqualsWithDelta(0.7, $result->fraction, 0.0001);
        $this->assertSame(['count', 'WHERE'], array_column($result->violated_rules(), 'pattern'));
        $rules[0]->penalty = 1.0;
        $this->assertSame(0.0, self::sum_question(config::GRADING_WEIGHTED, $rules)->grade('SELECT count(*) FROM t')->fraction);
    }

    /**
     * An answer above the size limit gets no marks and is not read for the rules, which would take much memory.
     */
    public function test_too_long_answer(): void {
        $rules = [self::rule('require', 'awk', 0.5)];
        $datasets = [self::dataset('')];
        $settings = config::comparison_defaults();
        $grader = new sandbox_grader(config::MODE_CLI_READ, config::GRADING_WEIGHTED, 'echo 1', $datasets, $settings, $rules);
        $before = memory_get_peak_usage();
        $result = $grader->grade(str_repeat("echo 1\n", 150000));
        $this->assertSame([0.0, []], [$result->fraction, $result->rules]);
        $this->assertSame('answertoolong', $result->datasets[0]['run']['reason']);
        $this->assertLessThan(50000000, memory_get_peak_usage() - $before);
    }

    /**
     * All or nothing needs every dataset and every rule.
     */
    public function test_all_or_nothing(): void {
        $method = config::GRADING_ALL_OR_NOTHING;
        $this->assertSame(1.0, self::sum_question($method)->grade('SELECT count(*) FROM t')->fraction);
        $this->assertSame(0.0, self::sum_question($method)->grade('SELECT count(a) FROM t')->fraction);
        $rules = [self::rule('forbid', 'count', 0.0)];
        $this->assertSame(0.0, self::sum_question($method, $rules)->grade('SELECT count(*) FROM t')->fraction);
    }

    /**
     * An answer with an error is wrong, and the reason is kept.
     */
    public function test_failed_answer(): void {
        $result = self::sum_question()->grade('SELECT b FROM t');
        $this->assertSame(0.0, $result->fraction);
        $this->assertSame(['SQL error: no such column: b'], grading_result::describe_dataset($result->datasets[0]));
        $this->assertSame('', $result->describe_problem());
        $result = self::sum_question()->grade('DELETE FROM t');
        $this->assertSame('readonly', $result->datasets[0]['run']['reason']);
    }

    /**
     * Rules for the query plan look at the plan of the answer on the visible dataset.
     */
    public function test_plan_rule(): void {
        $grader = new sandbox_grader(
            config::MODE_SQL_QUERY,
            config::GRADING_WEIGHTED,
            'SELECT b FROM t WHERE a = 1',
            [self::dataset('CREATE TABLE t (a INT, b INT); CREATE INDEX i ON t (a); INSERT INTO t VALUES (1, 1)')],
            config::comparison_defaults(),
            [self::rule('planrequire', 'USING INDEX', 0.5)]
        );
        $this->assertSame(1.0, $grader->grade('SELECT b FROM t WHERE a = 1')->fraction);
        $this->assertSame(0.5, $grader->grade('SELECT b FROM t WHERE a + 0 = 1')->fraction);
    }

    /**
     * Problems of the server or the question never make an answer wrong.
     */
    public function test_ungradable(): void {
        $grade = fn(string $mode, string $solution, object $dataset): grading_result =>
            (new sandbox_grader($mode, config::GRADING_WEIGHTED, $solution, [$dataset], config::comparison_defaults(), []))
                ->grade('SELECT 1');
        $sql = config::MODE_SQL_QUERY;
        $results = [
            'reference' => $grade($sql, 'SELECT missing', self::dataset('')),
            'seed' => $grade($sql, 'SELECT 1', self::dataset('CREATE nonsense')),
            'expected' => $grade($sql, '', self::dataset('', ['expectedoutput' => '{"columns": ["a"], "rows": [[1, 2]]}'])),
        ];
        $results += ['blank' => $grade($sql, ' ', self::dataset(''))];
        $dataset = self::dataset('CREATE nonsense', ['expectedoutput' => '{"columns": [], "rows": []}']);
        $results += ['fixed' => $grade($sql, '', $dataset)];
        $results += ['shell' => $grade(config::MODE_CLI_MUTATE, ':', self::dataset('{broken'))];
        $problems = array_map(fn(grading_result $result): string => $result->problem, $results);
        $this->assertSame(['reference' => 'reference', 'seed' => 'seed', 'expected' => 'expected', 'blank' => 'reference',
            'fixed' => 'seed', 'shell' => 'seed'], $problems);
        foreach ($results as $result) {
            $this->assertFalse($result->is_graded());
            $this->assertStringNotContainsString('[[', $result->describe_problem());
        }
        $this->assertStringContainsString('no such column', $results['reference']->describe_problem());

        set_config('isolation', 'process', 'qtype_sandbox');
        set_config('pathtophp', '/nonexistent/php');
        $this->assertSame('server', $grade($sql, 'SELECT 2', self::dataset(''))->problem);
    }

    /**
     * Fixed expected output replaces the reference solution in every mode.
     */
    public function test_fixed_output(): void {
        $grade = function (string $mode, string $seed, string $fixed, string $answer): ?float {
            $datasets = [self::dataset($seed, ['expectedoutput' => $fixed])];
            $grader = new sandbox_grader($mode, config::GRADING_WEIGHTED, '', $datasets, config::comparison_defaults(), []);
            return $grader->grade($answer)->fraction;
        };
        $table = ['columns' => ['a'], 'rows' => [[1], [null]]];
        $this->assertSame(1.0, $grade(config::MODE_SQL_QUERY, '', json_encode($table), 'SELECT 1 UNION ALL SELECT NULL'));
        $this->assertSame(1.0, $grade(config::MODE_CLI_READ, '', "7\n", 'echo 7'));
        $files = '{"files": [{"path": "/home/student/a", "content": "x"}]}';
        $this->assertSame(1.0, $grade(config::MODE_CLI_MUTATE, '', $files, 'echo x > a'));
        $this->assertSame(0.0, $grade(config::MODE_CLI_MUTATE, '', $files, 'touch b'));
        $this->assertNull($grade(config::MODE_CLI_MUTATE, '', '{"files": 1', 'touch b'));
        $state = ['tables' => ['t' => ['columns' => ['a'], 'rows' => [[2]], 'definition' => [
            ['name' => 'a', 'type' => 'INT', 'notnull' => false, 'default' => null, 'pk' => 0],
        ]]]];
        $seed = 'CREATE TABLE t (a INT); INSERT INTO t VALUES (1)';
        $this->assertSame(1.0, $grade(config::MODE_SQL_DML, $seed, json_encode($state), 'UPDATE t SET a = 2'));
        $this->assertNull($grade(config::MODE_SQL_DML, $seed, '{"tables": {"t": []}}', 'UPDATE t SET a = 2'));
    }

    /**
     * When students submit a value, it is compared with the output on the visible dataset.
     */
    public function test_value_answers(): void {
        $seed = fn(string $text): string => json_encode(['files' => [['path' => '/home/student/a', 'content' => $text]]]);
        $settings = ['cliresponse' => 'value'] + config::comparison_defaults();
        $datasets = [self::dataset($seed("x\ny\n")), self::dataset($seed(''))];
        $grader = new sandbox_grader(
            config::MODE_CLI_READ,
            config::GRADING_WEIGHTED,
            'wc -l < a',
            $datasets,
            $settings,
            [self::rule('require', 'wc', 1.0)]
        );
        $this->assertSame("2\n", $grader->reference_output());
        $this->assertSame(1.0, $grader->grade(" 2\r\n")->fraction);
        $this->assertSame(0.0, $grader->grade('wc -l < a')->fraction);
        $this->assertCount(1, $grader->grade('2')->datasets);
    }

    /**
     * Hidden datasets that extend the visible one use its checks when they have none.
     */
    public function test_inherited_checks(): void {
        $check = ['type' => 'query', 'label' => 'Sum', 'sql' => 'SELECT sum(a) FROM t'];
        $grader = new sandbox_grader(config::MODE_SQL_DML, config::GRADING_WEIGHTED, 'UPDATE t SET a = 2', [
            self::dataset('CREATE TABLE t (a INT); INSERT INTO t VALUES (1)', ['assertions' => [$check]]),
            self::dataset('INSERT INTO t VALUES (3)'),
        ], config::comparison_defaults(), []);
        $result = $grader->grade('UPDATE t SET a = 2 WHERE a = 1');
        $this->assertSame(0.5, $result->fraction);
        $this->assertSame(
            [['key' => 'check', 'a' => 'Sum', 'public' => ['key' => 'check', 'a' => 'Sum']]],
            $result->datasets[1]['issues']
        );
    }

    /**
     * Results are cached with everything that influences them. Problems and results that depend on chance are not.
     */
    public function test_cache(): void {
        $answer = 'SELECT count(a) FROM t';
        $first = self::sum_question()->grade($answer);
        set_config('isolation', 'process', 'qtype_sandbox');
        set_config('pathtophp', '/nonexistent/php');
        $this->assertEquals($first, self::sum_question()->grade($answer));
        $this->assertFalse(self::sum_question()->grade($answer . ' LIMIT 1')->is_graded());
        set_config('isolation', 'inprocess', 'qtype_sandbox');
        $this->assertTrue(self::sum_question()->grade($answer . ' LIMIT 1')->is_graded());
        self::sum_question()->grade('SELECT random()');
        set_config('isolation', 'process', 'qtype_sandbox');
        $this->assertFalse(self::sum_question()->grade('SELECT random()')->is_graded());
    }

    /**
     * Every issue has a text.
     */
    public function test_issue_texts(): void {
        $keys = ['check', 'columnnames', 'columnorder', 'columns', 'filecontent', 'filemissing', 'filemode', 'filenotremoved',
            'fileowner', 'object', 'output', 'roworder', 'rowcount', 'rowvalues', 'stderr', 'tabledefinition',
            'tableforeignkeys', 'tableindexes', 'tablemissing', 'tablenotdropped', 'tablerows', 'toomanyrows'];
        foreach ($keys as $key) {
            $this->assertTrue(get_string_manager()->string_exists('issue' . $key, 'qtype_sandbox'), $key);
        }
    }
}
