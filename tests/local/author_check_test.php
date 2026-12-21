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

namespace qtype_sandbox\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');

#[\PHPUnit\Framework\Attributes\CoversClass(author_check::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(explorer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox\output\reference_preview::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox\output\result_view::class)]
/**
 * Tests for trying out questions while they are written.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \author_check
 * @covers     \explorer
 * @covers     \qtype_sandbox\output\reference_preview
 * @covers     \qtype_sandbox\output\result_view
 */
final class author_check_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('isolation', 'inprocess', 'qtype_sandbox');
    }

    /**
     * Form data of an example question with changes.
     *
     * @param string $which
     * @param array $changes
     * @return \stdClass
     */
    private static function form(string $which, array $changes = []): \stdClass {
        $form = \test_question_maker::get_question_form_data('sandbox', $which);
        foreach ($changes as $name => $value) {
            $form->$name = $value;
        }
        return $form;
    }

    /**
     * Problems of a question made from form data.
     *
     * @param \stdClass $form
     * @return string[]
     */
    private static function problems(\stdClass $form): array {
        $mistakes = author_check::find_mistakes((array)$form);
        return $mistakes ?: author_check::find_problems(\question_bank::get_qtype('sandbox')->question_from_form($form));
    }

    /**
     * The example questions work.
     */
    public function test_examples_work(): void {
        foreach (['query', 'change', 'read', 'repair'] as $which) {
            $this->assertSame([], self::problems(self::form($which)), $which);
        }
    }

    /**
     * Mistakes that show without running anything are named with their field.
     */
    public function test_mistakes(): void {
        $form = self::form('repair', [
            'variables' => 'n 3',
            'datasetassertions' => ['mode /x 999'],
            'datasetweight' => [101],
            'rulepattern' => ['(', 'SCAN t'],
            'ruletype' => ['require', 'planrequire'],
            'ruleisregex' => [1, 0],
        ]);
        $this->assertSame(
            ['variables', 'datasetassertions[0]', 'datasetweight[0]', 'rulepattern[0]', 'rulepattern[1]'],
            array_keys(author_check::find_mistakes((array)$form))
        );
    }

    /**
     * Each kind of problem is reported at the field that has to change.
     *
     * @param string $which Example question.
     * @param array $changes Changed form fields.
     * @param string $field Field with the problem.
     * @param string $text Part of the message.
     * @dataProvider problem_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('problem_provider')]
    public function test_problems(string $which, array $changes, string $field, string $text): void {
        $problems = self::problems(self::form($which, $changes));
        $this->assertArrayHasKey($field, $problems, json_encode($problems));
        $this->assertStringContainsString($text, $problems[$field]);
    }

    /**
     * Broken questions.
     *
     * @return array
     */
    public static function problem_provider(): array {
        $files = fn(string $content): string => json_encode(['files' => [['path' => '/home/student/app.log',
            'content' => $content]]]);
        return [
            'seed' => ['query', ['datasetseed' => ['CREATE TABLE t (a)', 'INSERT INTO x VALUES (1)']], 'datasetseed[1]',
                'no such table'],
            'solution' => ['query', ['referencesolution' => 'SELECT b FROM t'], 'referencesolution', 'no such column'],
            'missing solution' => ['change', ['referencesolution' => ''], 'referencesolution', 'reference solution'],
            'recursion' => ['query', ['referencesolution' => 'WITH RECURSIVE c(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM c '
                . 'WHERE x < 2) SELECT x FROM c'], 'referencesolution', 'Recursive'],
            'rule' => ['query', ['rulepattern' => ['IS NOT NULL'], 'ruletype' => ['forbid']], 'rulepattern[0]', 'breaks'],
            'expected' => ['read', ['datasetexpected' => ['', '7']], 'datasetexpected[1]', 'full marks'],
            'expected form' => ['change', ['datasetexpected' => ['{}']], 'datasetexpected[0]', 'not valid'],
            'filesystem' => ['read', ['datasetseed' => ['{"files": [{"name": "x"}]}', $files('ok')]], 'datasetseed[0]',
                'Entry 1'],
            'json' => ['read', ['datasetseed' => ['{', $files('ok')]], 'datasetseed[0]', 'JSON'],
            'check' => ['change', ['datasetassertions' => ['SELECT missing FROM t;']], 'datasetassertions[0]', 'no such column'],
            'value' => ['read', ['cliresponse' => 'value', 'referencesolution' => 'true'], 'referencesolution', 'nothing'],
        ];
    }

    /**
     * Every variant is tried, because a value can break a seed.
     */
    public function test_variants(): void {
        $form = self::form('query', ['variables' => "city = Berlin|O'Hare"]);
        $problems = self::problems($form);
        $this->assertArrayHasKey('datasetseed[0]', $problems);
    }

    /**
     * Without a server-side SQLite, the question cannot be tried, which is no reason to refuse it.
     */
    public function test_server_unavailable(): void {
        global $CFG;
        set_config('isolation', 'process', 'qtype_sandbox');
        $CFG->pathtophp = '';
        $this->assertSame([], self::problems(self::form('query')));
    }

    /**
     * The preview shows the results of the solution and offers them as fixed expected output.
     */
    public function test_preview(): void {
        global $PAGE;
        $question = \question_bank::get_qtype('sandbox')->question_from_form(self::form('change'));
        $preview = new \qtype_sandbox\output\reference_preview($question);
        $expected = $preview->get_expected();
        $this->assertNotNull(\qtype_sandbox\grading\fixed_output::parse('sql_dml', $expected[0], 'trim'));
        $data = $preview->export_for_template($PAGE->get_renderer('core'));
        $this->assertSame('t', $data['datasets'][0]['explorer']['tables'][0]['name']);
        $cells = $data['datasets'][0]['explorer']['tables'][0]['sample']['rows'][0]['cells'];
        $this->assertSame(['1', '5'], array_column($cells, 'text'));

        // With variables the output differs between students.
        $question = \question_bank::get_qtype('sandbox')->question_from_form(self::form('query'));
        $preview = new \qtype_sandbox\output\reference_preview($question);
        $this->assertSame(['', ''], $preview->get_expected());
        $data = $preview->export_for_template($PAGE->get_renderer('core'));
        $cells = array_merge(...array_column($data['datasets'][0]['table']['rows'], 'cells'));
        $this->assertSame(['Ann', 'Bob'], array_column($cells, 'text'));

        // Without a solution the seeds are shown.
        $question = \question_bank::get_qtype('sandbox')->question_from_form(self::form('repair', ['referencesolution' => '']));
        $data = (new \qtype_sandbox\output\reference_preview($question))->export_for_template($PAGE->get_renderer('core'));
        $files = array_column($data['datasets'][0]['explorer']['files'], 'permissions', 'path');
        $this->assertSame('-rw-r--r--', $files['/home/student/key']);
    }

    /**
     * Values are shown the way SQLite prints them.
     */
    public function test_cells(): void {
        $table = \qtype_sandbox\output\result_view::table(
            ['a'],
            [[null], [1.0], [0.1 + 0.2], [['blob' => '00ff']], [['infinity' => '-']], ['x']],
            8,
            [5]
        );
        $cells = array_merge(...array_column($table['rows'], 'cells'));
        $this->assertSame(['NULL', '1.0', '0.3', "x'00ff'", '-Inf', 'x'], array_column($cells, 'text'));
        $this->assertTrue($table['rows'][5]['marked']);
        $this->assertSame('2 more rows not shown', $table['more']);
    }
}
