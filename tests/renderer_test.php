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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox_renderer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox\output\workbench::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox\output\test_report::class)]
/**
 * Tests for the output of questions during and after an attempt.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox_renderer
 * @covers     \qtype_sandbox\output\workbench
 * @covers     \qtype_sandbox\output\test_report
 */
final class renderer_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('isolation', 'inprocess', 'qtype_sandbox');
    }

    /**
     * Save an example question and start an attempt at it.
     *
     * @param string $which
     * @param array $changes
     * @param string $behaviour
     * @return \question_usage_by_activity
     */
    private function start(
        string $which,
        array $changes = [],
        string $behaviour = 'deferredfeedback'
    ): \question_usage_by_activity {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $saved = $generator->create_question('sandbox', $which, ['category' => $category->id] + $changes);
        $quba = \question_engine::make_questions_usage_by_activity('core_question', \context_system::instance());
        $quba->set_preferred_behaviour($behaviour);
        $quba->start_question($quba->add_question(\question_bank::load_question($saved->id), 1), 1);
        return $quba;
    }

    /**
     * Display options of a review.
     *
     * @param bool $rightanswer
     * @return \question_display_options
     */
    private static function review(bool $rightanswer = false): \question_display_options {
        $options = new \question_display_options();
        $options->rightanswer = (int)$rightanswer;
        $options->readonly = true;
        return $options;
    }

    /**
     * Submit an answer and finish.
     *
     * @param \question_usage_by_activity $quba
     * @param string $answer
     * @return void
     */
    private static function answer(\question_usage_by_activity $quba, string $answer): void {
        $quba->process_action(1, ['answer' => $answer]);
        $quba->finish_all_questions();
    }

    /**
     * Students see the visible dataset and nothing about hidden datasets or the solution.
     */
    public function test_workbench(): void {
        $quba = $this->start('query', ['requirements' => 'List names from {{city}}']);
        $html = $quba->render_question(1, new \question_display_options());
        $this->assertMatchesRegularExpression('~<textarea id="[^"]+" name="q[^:"]+:1_answer"~', $html);
        $this->assertStringContainsString('List names from Berlin', $html);
        $this->assertStringContainsString('<summary><strong>t</strong>', $html);
        $this->assertStringContainsString('3 rows', $html);
        preg_match('~<script type="application/json" data-region="qsb-config">(.*?)</script>~s', $html, $match);
        $config = json_decode($match[1], true);
        $this->assertSame('sql_query', $config['mode']);
        $this->assertStringContainsString("('Ann', 'Berlin', 1)", $config['seed']);
        foreach (['Dee', 'IS NOT NULL', 'Think of NULL'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    /**
     * The file list can be turned off, for tasks where finding the files is the point.
     */
    public function test_file_list(): void {
        $html = $this->start('read')->render_question(1, new \question_display_options());
        $this->assertStringContainsString('/home/student/app.log', $html);
        $html = $this->start('read', ['showfiletree' => 0])->render_question(1, new \question_display_options());
        $this->assertStringNotContainsString('/home/student/app.log', $html);
    }

    /**
     * After grading, hidden datasets show their name and hint; details only when the author allows it.
     */
    public function test_review(): void {
        $wrong = "SELECT name FROM t WHERE city = 'Berlin'";
        $quba = $this->start('query');
        self::answer($quba, $wrong);
        $html = $quba->render_question(1, self::review());
        $this->assertStringContainsString('1 of 2 tests passed', $html);
        $this->assertStringContainsString('Think of NULL.', $html);
        $this->assertStringNotContainsString('Your result', $html);
        $this->assertStringNotContainsString('Model solution', $html);

        $html = $quba->render_question(1, self::review(true));
        $this->assertStringContainsString('Model solution', $html);
        $this->assertStringContainsString('IS NOT NULL', $html);

        $quba = $this->start('query', ['revealhidden' => 1]);
        self::answer($quba, $wrong);
        $html = $quba->render_question(1, self::review());
        $this->assertStringContainsString('Expected 2 rows, got 3.', $html);
        $this->assertStringContainsString('Your result', $html);
        $this->assertStringNotContainsString('Expected result', $html);
        $html = $quba->render_question(1, self::review(true));
        $this->assertStringContainsString('Expected result', $html);
        // Dee is the extra row of the answer.
        $this->assertMatchesRegularExpression('~<tr class="qsb-marked">.*?<td class="">Dee</td>~s', $html);
    }

    /**
     * A broken rule is explained with its penalty.
     */
    public function test_rules(): void {
        $quba = $this->start('query', ['rulepattern' => ['IS NOT NULL'], 'ruletype' => ['require'], 'rulepenalty' => [0.25]]);
        self::answer($quba, "SELECT name FROM t WHERE city = 'Berlin' AND paid > 0");
        $html = $quba->render_question(1, self::review());
        $this->assertStringContainsString('The answer must use: IS NOT NULL', $html);
        $this->assertStringContainsString('Penalty 25%', $html);
    }

    /**
     * Teachers who grade manually get the full report and a suggested mark.
     */
    public function test_manual_grading(): void {
        $quba = $this->start('query', ['gradingmethod' => 'rubric_hybrid', 'revealhidden' => 0]);
        self::answer($quba, "SELECT name FROM t WHERE city = 'Berlin'");
        $this->assertEquals(\question_state::$needsgrading, $quba->get_question_state(1));
        $student = $quba->render_question(1, self::review());
        $this->assertStringNotContainsString('tests passed', $student);
        $this->assertStringNotContainsString('could not be graded', $student);

        $options = self::review();
        $options->manualcomment = \question_display_options::EDITABLE;
        $html = $quba->render_question(1, $options);
        $this->assertStringContainsString('Suggested mark: 0.90 out of 1.00', $html);
        $this->assertStringContainsString('Details not shown to students', $html);
        $this->assertStringContainsString('Expected 2 rows, got 3.', $html);
    }

    /**
     * An answer the server could not run waits for the teacher, and the student is told so.
     */
    public function test_ungradable(): void {
        global $CFG;
        set_config('isolation', 'process', 'qtype_sandbox');
        $CFG->pathtophp = '';
        $quba = $this->start('query');
        self::answer($quba, 'SELECT 1');
        $this->assertStringContainsString('could not be graded automatically', $quba->render_question(1, self::review()));
        $options = self::review();
        $options->manualcomment = \question_display_options::EDITABLE;
        $this->assertStringContainsString('The server could not run the answer.', $quba->render_question(1, $options));
    }

    /**
     * With interactive behaviour the report appears after each try, with the combined feedback.
     */
    public function test_interactive(): void {
        $quba = $this->start('repair', [], 'interactive');
        $quba->process_action(1, ['answer' => 'chmod 644 key', '-submit' => 1]);
        $options = new \question_display_options();
        $html = $quba->render_question(1, $options);
        $this->assertStringContainsString('0 of 1 tests passed', $html);
        $this->assertStringContainsString('That is not right at all.', $html);
    }

    /**
     * When students submit a value, the right answer is that value.
     */
    public function test_value(): void {
        $quba = $this->start('read', ['cliresponse' => 'value']);
        self::answer($quba, '2');
        $html = $quba->render_question(1, self::review(true));
        $this->assertMatchesRegularExpression('~Right answer:</div><pre class="qsb-output">2</pre>~', $html);
        $this->assertEquals(1, $quba->get_question_mark(1));
    }
}
