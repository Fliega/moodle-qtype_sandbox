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

namespace qtype_sandbox\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/editlib.php');
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/type/edit_question_form.php');
require_once($CFG->dirroot . '/question/type/sandbox/edit_sandbox_form.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox_edit_form::class)]
/**
 * Tests for the editing form.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox_edit_form
 */
final class edit_form_test extends \advanced_testcase {
    /** @var \stdClass Question category. */
    private \stdClass $category;

    #[\Override]
    protected function setUp(): void {
        global $PAGE;
        parent::setUp();
        $this->resetAfterTest();
        $PAGE->set_url('/question/bank/editquestion/question.php');
        $this->setAdminUser();
        set_config('isolation', 'inprocess', 'qtype_sandbox');
        $course = $this->getDataGenerator()->create_course();
        if (\core_component::get_component_directory('mod_qbank')) {
            $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
            $context = \context_module::instance($bank->cmid);
        } else {
            $context = \context_course::instance($course->id);
        }
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $this->category = $generator->create_question_category(['contextid' => $context->id]);
    }

    /**
     * Create the form.
     *
     * @param \stdClass|null $question Saved question or null for a new one.
     * @return \qtype_sandbox_edit_form
     */
    private function form(?\stdClass $question = null): \qtype_sandbox_edit_form {
        global $USER;
        $context = \context::instance_by_id($this->category->contextid);
        $question ??= (object)['qtype' => 'sandbox', 'category' => $this->category->id, 'contextid' => $context->id,
            'createdby' => $USER->id];
        $question->formoptions = (object)['canedit' => true, 'canmove' => true, 'cansaveasnew' => true,
            'repeatelements' => true, 'mustbeusable' => false];
        $question->beingcopied = false;
        return new \qtype_sandbox_edit_form(
            new \moodle_url('/'),
            $question,
            $this->category,
            new \core_question\local\bank\question_edit_contexts($context)
        );
    }

    /**
     * Values of the form fields.
     *
     * @param \qtype_sandbox_edit_form $form
     * @return array
     */
    private static function values(\qtype_sandbox_edit_form $form): array {
        $mform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
        return $mform->exportValues();
    }

    /**
     * A saved question shows all its settings.
     */
    public function test_set_data(): void {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $saved = $generator->create_question('sandbox', 'query', ['category' => $this->category->id,
            'datasetassertions' => ['', "-- Two\nSELECT count(*) FROM t;"], 'rulepattern' => ['JOIN'],
            'ruletype' => ['forbid'], 'rulepenalty' => [0.15], 'strictroworder' => 1, 'editortheme' => 'dark']);
        $question = \question_bank::load_question_data($saved->id);
        $form = $this->form($question);
        $form->set_data($question);
        $values = self::values($form);
        $this->assertSame("INSERT INTO t VALUES ('Dee', '{{city}}', NULL)", $values['datasetseed'][1]);
        $this->assertSame("-- Two\nSELECT count(*) FROM t;", $values['datasetassertions'][1]);
        $this->assertEquals(1, $values['datasetextends'][1]);
        $this->assertSame('forbid', $values['ruletype'][0]);
        $this->assertSame('0.15', $values['rulepenalty'][0]);
        $this->assertEquals(1, $values['strictroworder']);
        $this->assertSame('dark', $values['editortheme']);
        $this->assertSame('city = Berlin|Wien', $values['variables']);
    }

    /**
     * Short texts of the author are kept as typed, also with a "less than" sign.
     */
    public function test_less_than_sign_is_kept(): void {
        $data = (array)\test_question_maker::get_question_form_data('sandbox', 'query');
        $data['datasetname'] = ['Rows with n<30', 'p<0.05'];
        $data['datasethint'] = ['', 'What if p<0.05 for some rows?'];
        $data['rulepattern'] = ['JOIN'];
        $data['ruletype'] = ['forbid'];
        $data['rulefeedback'] = ['Keep x<y'];
        $data += ['numdatasets' => 2, 'numrules' => 1];
        \qtype_sandbox_edit_form::mock_submit($data);
        $values = self::values($this->form());
        $this->assertSame($data['datasetname'], array_slice($values['datasetname'], 0, 2));
        $this->assertSame($data['datasethint'][1], $values['datasethint'][1]);
        $this->assertSame('Keep x<y', $values['rulefeedback'][0]);
    }

    /**
     * Validation tries the question out and names the fields that need a change.
     */
    public function test_validation(): void {
        $data = (array)\test_question_maker::get_question_form_data('sandbox', 'change');
        $data['category'] = $this->category->id . ',' . $this->category->contextid;
        $form = $this->form();
        $this->assertSame([], $form->validation($data, []));

        $data['referencesolution'] = 'UPDATE missing SET a = 1';
        $data['rulepattern'] = ['('];
        $data['ruleisregex'] = [1];
        $errors = $form->validation($data, []);
        $this->assertSame(['rulegroup[0]'], array_keys($errors));
        $data['rulepattern'] = [''];
        $errors = $form->validation($data, []);
        $this->assertSame(['referencesolution'], array_keys($errors));
        $this->assertStringContainsString('no such table: missing', $errors['referencesolution']);
    }

    /**
     * Texts of the author are escaped in the messages next to the fields, because the form shows them as HTML.
     */
    public function test_messages_are_escaped(): void {
        $name = '<img src=x onerror=alert(1)>';
        $data = (array)\test_question_maker::get_question_form_data('sandbox', 'change');
        $data['category'] = $this->category->id . ',' . $this->category->contextid;
        $data['datasetname'][0] = $name;
        $data['referencesolution'] = 'UPDATE [<b>gone</b>] SET a = 1';
        $errors = $this->form()->validation($data, []);
        $this->assertStringContainsString(s($name), $errors['referencesolution']);
        $this->assertStringContainsString('no such table: &lt;b&gt;gone&lt;/b&gt;', $errors['referencesolution']);
        $this->assertStringNotContainsString('<', implode('', $errors));
    }
}
