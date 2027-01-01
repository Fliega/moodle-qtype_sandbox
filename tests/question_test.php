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

use qtype_sandbox\event\grading_failed;
use qtype_sandbox\local\config;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/type/sandbox/question.php');
require_once($CFG->dirroot . '/question/type/sandbox/questiontype.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox_question::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(grading_failed::class)]
/**
 * Tests for questions during an attempt.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox_question
 * @covers     \qtype_sandbox
 * @covers     \qtype_sandbox\event\grading_failed
 */
final class question_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('isolation', 'inprocess', 'qtype_sandbox');
    }

    /**
     * Save an example question and load it like an attempt does.
     *
     * @param string $which
     * @param array $changes
     * @return \qtype_sandbox_question
     */
    private function create_question(string $which, array $changes = []): \qtype_sandbox_question {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $question = $generator->create_question('sandbox', $which, ['category' => $category->id] + $changes);
        return \question_bank::load_question($question->id);
    }

    /**
     * Start an attempt.
     *
     * @param \qtype_sandbox_question $question
     * @param string $behaviour
     * @param int $variant
     * @return \question_usage_by_activity
     */
    private static function start(
        \qtype_sandbox_question $question,
        string $behaviour,
        int $variant = 1
    ): \question_usage_by_activity {
        $quba = \question_engine::make_questions_usage_by_activity('core_question', \context_system::instance());
        $quba->set_preferred_behaviour($behaviour);
        $quba->start_question($quba->add_question($question, 1), $variant);
        return $quba;
    }

    /**
     * The model answers of all example questions are right, and other answers are not.
     */
    public function test_modes(): void {
        $answers = ['query' => "SELECT name FROM t WHERE city = 'Berlin'", 'change' => 'UPDATE t SET a = 5',
            'read' => 'echo 2', 'repair' => 'chmod 644 key'];
        foreach ($answers as $which => $answer) {
            $question = $this->create_question($which);
            $question->start_attempt(new \question_attempt_step(), 1);
            $this->assertSame([1.0, \question_state::$gradedright], $question->grade_response($question->get_correct_response()));
            $this->assertLessThan(1, $question->grade_response(['answer' => $answer])[0], $which);
        }
    }

    /**
     * The values of the variables are the same in text, seed and solution, and survive saving.
     */
    public function test_variables(): void {
        $question = $this->create_question('query');
        $this->assertSame(2, $question->get_num_variants());
        $quba = self::start($question, 'deferredfeedback', 2);
        \question_engine::save_questions_usage_by_activity($quba);
        $quba = \question_engine::load_questions_usage_by_activity($quba->get_id());
        $qa = $quba->get_question_attempt(1);
        $this->assertSame("Who paid in Wien?", trim($qa->get_question_summary()));
        $this->assertStringContainsString("city = 'Wien'", $qa->get_right_answer_summary());
        $loaded = $qa->get_question();
        $this->assertStringContainsString('Who paid in Wien?', $loaded->format_questiontext($qa));
        $this->assertStringContainsString("('Ann', 'Wien', 1)", $loaded->get_datasets()[0]->seedpayload);
        $quba->process_action(1, ['answer' => "SELECT 'Ann' UNION SELECT 'Bob'"]);
        $quba->finish_all_questions();
        $this->assertEquals(1, $quba->get_question_mark(1));
    }

    /**
     * Values are escaped for the place where they are used.
     */
    public function test_escaped_values(): void {
        $seed = json_encode(['files' => [['path' => '/home/student/a', 'content' => '{{v}}']]]);
        $question = $this->create_question('read', [
            'variables' => 'v = <a "b".*>',
            'questiontext' => ['text' => 'Find {{v}}', 'format' => FORMAT_HTML],
            'referencesolution' => 'cat a',
            'datasetseed' => [$seed],
            'datasetname' => [''],
            'rulepattern' => ['{{v}}', 'cat'],
            'ruleisregex' => [1, 0],
            'requirements' => "One {{v}}\n\nTwo",
        ]);
        $qa = self::start($question, 'deferredfeedback')->get_question_attempt(1);
        $this->assertStringContainsString('Find &lt;a "b".*&gt;', str_replace('&quot;', '"', $question->format_questiontext($qa)));
        $this->assertSame([1.0, \question_state::$gradedright], $question->grade_response(['answer' => 'cat a']));
        $this->assertSame(['One <a "b".*>', 'Two'], $question->get_requirements());
        $this->assertSame(preg_quote('<a "b".*>', '/'), $question->get_rules()[0]->pattern);
    }

    /**
     * Attempts can be regraded with a version that uses the same variables.
     */
    public function test_regrade_with_other_version(): void {
        $question = $this->create_question('query');
        $same = $this->create_question('query', ['variables' => 'city = Rome|Oslo']);
        $other = $this->create_question('query', ['variables' => "city = Rome\nn = 1"]);
        $this->assertNull($same->validate_can_regrade_with_other_version($question));
        $this->assertSame(
            get_string('regradevariables', 'qtype_sandbox'),
            $other->validate_can_regrade_with_other_version($question)
        );
        $reason = get_string('regradeanswertype', 'qtype_sandbox');
        $command = $this->create_question('read');
        $value = $this->create_question('read', ['cliresponse' => 'value']);
        $this->assertSame($reason, $command->validate_can_regrade_with_other_version($this->create_question('change')));
        $this->assertSame($reason, $command->validate_can_regrade_with_other_version($value));
        $this->assertSame($reason, $value->validate_can_regrade_with_other_version($command));
        $renamed = $this->create_question('read', ['name' => 'New name', 'referencesolution' => 'cat a b']);
        $this->assertNull($command->validate_can_regrade_with_other_version($renamed));
        $step = new \question_attempt_step();
        $question->start_attempt($step, 2);
        $same->apply_attempt_state(new \question_attempt_step($same->update_attempt_state_data_for_new_version($step, $question)));
        $this->assertStringContainsString("'Wien'", $same->get_reference_solution());
    }

    /**
     * Responses.
     */
    public function test_responses(): void {
        $question = $this->create_question('read');
        $this->assertSame(['answer' => PARAM_RAW], $question->get_expected_data());
        $this->assertFalse($question->is_complete_response([]));
        $this->assertFalse($question->is_gradable_response(['answer' => " \n"]));
        $this->assertTrue($question->is_complete_response(['answer' => '0']));
        $this->assertNotSame('', $question->get_validation_error([]));
        $this->assertSame('', $question->get_validation_error(['answer' => 'ls']));
        $this->assertTrue($question->is_same_response(['answer' => "a\r\nb"], ['answer' => "a\nb"]));
        $this->assertTrue($question->is_same_response([], ['answer' => '']));
        $this->assertFalse($question->is_same_response(['answer' => 'a'], ['answer' => 'A']));
        $this->assertNull($question->summarise_response([]));
        $response = $question->un_summarise_response('ls');
        $this->assertSame('ls', $question->summarise_response($response));
        $this->assertSame([1, 2], $question->get_num_parts_right(['answer' => 'echo 2']));
        $this->assertSame([null, null], $question->get_num_parts_right([]));
        $value = $this->create_question('read', ['cliresponse' => 'value']);
        $this->assertSame(['answer' => '2'], $value->get_correct_response());
    }

    /**
     * The history names a deleted answer without the placeholder of its text.
     */
    public function test_history_of_a_deleted_answer(): void {
        $quba = self::start($this->create_question('read'), 'deferredfeedback');
        foreach (['ls', ''] as $answer) {
            $quba->process_action(1, ['answer' => $answer]);
        }
        $qa = $quba->get_question_attempt(1);
        $history = array_map(fn(int $i): string => $qa->summarise_action($qa->get_step($i)), range(1, $qa->get_num_steps() - 1));
        $this->assertSame([get_string('saved', 'question', 'ls'), get_string('saved', 'question', '')], $history);
        $quba->finish_all_questions();
        $this->assertSame(\question_state::$gaveup, $quba->get_question_state(1));
    }

    /**
     * Each wrong try costs the penalty, and hints can show the number of passed datasets.
     */
    public function test_interactive(): void {
        $question = $this->create_question('query');
        $this->assertInstanceOf(\question_hint_with_parts::class, $question->hints[0]);
        $quba = self::start($question, 'interactive');
        $quba->process_action(1, ['answer' => "SELECT name FROM t WHERE city = 'Berlin'", '-submit' => 1]);
        $this->assertSame(\question_state::$todo, $quba->get_question_state(1));
        $this->assertSame('First hint', $quba->get_question_attempt(1)->get_applicable_hint()->hint);
        $quba->process_action(1, ['-tryagain' => 1]);
        $quba->process_action(1, $question->get_correct_response() + ['-submit' => 1]);
        $this->assertSame(\question_state::$gradedright, $quba->get_question_state(1));
        $this->assertEquals(0.75, $quba->get_question_mark(1));
    }

    /**
     * With the strategy where the teacher decides, there is only a suggestion.
     */
    public function test_teacher_decides(): void {
        $question = $this->create_question('read', ['gradingmethod' => config::GRADING_RUBRIC_HYBRID]);
        $quba = self::start($question, 'interactive');
        $this->assertSame('manualgraded', $quba->get_question_attempt(1)->get_behaviour_name());
        $quba->process_action(1, ['answer' => 'echo 2']);
        $quba->finish_all_questions();
        $this->assertSame(\question_state::$needsgrading, $quba->get_question_state(1));
        $this->assertSame(0.5, $question->get_grading_result(['answer' => 'echo 2'])->fraction);
        $data = \question_bank::load_question_data($question->id);
        $this->assertTrue(\question_bank::get_qtype('sandbox')->is_question_manual_graded($data, ''));
        $data = \question_bank::load_question_data($this->create_question('read')->id);
        $this->assertFalse(\question_bank::get_qtype('sandbox')->is_question_manual_graded($data, ''));
    }

    /**
     * Shell programs that once stopped the submission with a PHP error.
     *
     * @return array
     */
    public static function failing_program_provider(): array {
        return [
            'jq limit without a number' => ["jq -n 'limit([1]; 1, 2)'"],
            'jq recursion before an operator' => ["jq -n 'def f: 1 + f; f'"],
            'jq recursion in an array' => ["jq -n 'def f: [f]; f'"],
            'jq deeply nested value' => ["jq -n 'reduce range(100000) as \$i (null; [.]) | length'"],
            'jq flags that are no text' => ["jq -n '\"a\" | match(\"a\"; {})'"],
            'awk decrement of a number' => ["echo a | awk '{ \$--1 }'"],
            'long test expression' => ['test ' . str_repeat('! ', 20001) . 'a'],
        ];
    }

    /**
     * Such an answer is graded as wrong and the attempt can be finished.
     *
     * @dataProvider failing_program_provider
     * @param string $program
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failing_program_provider')]
    public function test_failing_programs(string $program): void {
        $question = $this->create_question('read');
        $quba = self::start($question, 'deferredfeedback');
        $quba->process_action(1, ['answer' => $program]);
        $quba->finish_all_questions();
        $this->assertSame(\question_state::$gradedwrong, $quba->get_question_state(1));
        $this->assertEquals(0, $quba->get_question_mark(1));
        $this->assertSame([0.0, \question_state::$gradedwrong], $question->grade_response(['answer' => $program]));
    }

    /**
     * Question behaviours that grade automatically.
     *
     * @return array
     */
    public static function behaviour_provider(): array {
        return ['deferredfeedback' => ['deferredfeedback'], 'deferredcbm' => ['deferredcbm'],
            'immediatefeedback' => ['immediatefeedback'], 'interactive' => ['interactive'], 'adaptive' => ['adaptive']];
    }

    /**
     * Without the separate process SQL answers wait for a teacher in every behaviour and the attempt gets no mark yet.
     *
     * @dataProvider behaviour_provider
     * @param string $behaviour
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('behaviour_provider')]
    public function test_no_process_in_behaviours(string $behaviour): void {
        $question = $this->create_question('change');
        $quba = self::start($question, $behaviour);
        set_config('isolation', 'auto', 'qtype_sandbox');
        set_config('pathtophp', '');
        $quba->process_action(1, $question->get_correct_response());
        $quba->finish_all_questions();
        $this->assertSame(\question_state::$needsgrading, $quba->get_question_state(1));
        $this->assertNull($quba->get_total_mark());
    }

    /**
     * When the server cannot run SQL, the attempt can be finished, waits for a teacher and is right after a regrade.
     */
    public function test_server_problem(): void {
        $question = $this->create_question('change');
        $quba = self::start($question, 'deferredfeedback');
        $quba->process_action(1, $question->get_correct_response());
        set_config('isolation', 'process', 'qtype_sandbox');
        set_config('pathtophp', '/nonexistent/php');
        $sink = $this->redirectEvents();
        $quba->finish_all_questions();
        $events = array_values(array_filter($sink->get_events(), fn($event): bool => $event instanceof grading_failed));
        $sink->close();
        $this->assertSame(\question_state::$needsgrading, $quba->get_question_state(1));
        $this->assertNull($quba->get_question_mark(1));
        $this->assertCount(1, $events);
        $this->assertEquals($question->id, $events[0]->objectid);
        $this->assertSame(['server', 'noprocess'], [$events[0]->other['problem'], $events[0]->other['reason']]);
        $this->assertStringContainsString('could not be graded', $events[0]->get_description());
        $this->assertStringContainsString('preview.php', $events[0]->get_url()->out());
        $this->assertNotSame('', grading_failed::get_name());

        set_config('isolation', 'inprocess', 'qtype_sandbox');
        $quba->regrade_all_questions(true);
        $this->assertEquals(1, $quba->get_question_mark(1));
    }
}
