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

namespace qtype_sandbox\backup;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\backup_qtype_sandbox_plugin::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_qtype_sandbox_plugin::class)]
/**
 * Tests for backup and restore of sandbox questions.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_qtype_sandbox_plugin
 * @covers     \restore_qtype_sandbox_plugin
 */
final class restore_test extends \advanced_testcase {
    /**
     * Duplicating a quiz copies its own questions with datasets and rules, and reuses unchanged shared questions.
     */
    public function test_duplicate_quiz(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $questions = $generator->get_plugin_generator('core_question');
        $course = $generator->create_course();
        $quiz = $generator->create_module('quiz', ['course' => $course->id]);
        $own = $questions->create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id]);
        if (\core_component::get_component_directory('mod_qbank')) {
            $bank = $generator->create_module('qbank', ['course' => $course->id]);
            $sharedcontext = \context_module::instance($bank->cmid);
        } else {
            $sharedcontext = \context_course::instance($course->id);
        }
        $shared = $questions->create_question_category(['contextid' => $sharedcontext->id]);
        $changes = ['rulepattern' => ['JOIN'], 'ruletype' => ['forbid'], 'rulepenalty' => [0.5], 'rulefeedback' => ['No joins']];
        $first = $questions->create_question('sandbox', 'query', ['category' => $own->id] + $changes);
        $second = $questions->create_question('sandbox', 'read', ['category' => $shared->id]);
        quiz_add_quiz_question($first->id, $quiz);
        quiz_add_quiz_question($second->id, $quiz);

        $actions = \core_courseformat\formatactions::cm($course);
        if (method_exists($actions, 'duplicate')) {
            $actions->duplicate($quiz->cmid);
        } else {
            duplicate_module($course, get_fast_modinfo($course)->get_cm($quiz->cmid));
        }

        $copies = $DB->get_fieldset_select('question', 'id', 'qtype = ? AND id > ?', ['sandbox', $second->id]);
        $this->assertCount(1, $copies, 'Only the question of the quiz itself is copied.');
        $copy = \question_bank::load_question_data(reset($copies));
        $original = \question_bank::load_question_data($first->id);
        foreach (['sandboxmode', 'referencesolution', 'variables', 'comparisonconfig', 'uiconfig', 'correctfeedback'] as $field) {
            $this->assertSame($original->options->$field, $copy->options->$field, $field);
        }
        $strip = fn(array $records): array => array_map(fn(\stdClass $record): array => array_diff_key(
            (array)$record,
            ['id' => 0, 'questionid' => 0]
        ), array_values($records));
        $this->assertSame($strip($original->options->datasets), $strip($copy->options->datasets));
        $this->assertSame($strip($original->options->rules), $strip($copy->options->rules));
        $this->assertCount(2, $copy->hints);
    }
}
