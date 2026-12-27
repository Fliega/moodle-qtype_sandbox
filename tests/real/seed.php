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

/**
 * Fills a development site with a course, quizzes and attempts for the test plan.
 *
 * Example: php question/type/sandbox/tests/real/seed.php --students=300 --password=choose-one
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unknown] = cli_get_params(
    ['students' => 300, 'password' => '', 'course' => '', 'help' => false],
    ['s' => 'students', 'p' => 'password', 'c' => 'course', 'h' => 'help']
);
if ($unknown) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n", $unknown)));
}
if ($options['help'] || ($options['password'] === '' && $options['course'] === '')) {
    cli_writeln("Creates a course with six separate groups, two quizzes and one attempt per student.\n\n"
        . "  -p, --password  Password of the new people. Needed when a new course is made.\n"
        . "  -s, --students  Number of students in a new course (300).\n"
        . "  -c, --course    Short name of an existing course to use with its students instead.\n");
    exit(0);
}
if (empty($CFG->debugdeveloper)) {
    cli_error('This script is for test sites only. Set debugging to DEVELOPER first.');
}

// The sample questions and the generators of Moodle need the developer packages (composer install).
$autoload = file_exists($CFG->dirroot . '/vendor/autoload.php') ? $CFG->dirroot : dirname($CFG->dirroot);
if (!file_exists($autoload . '/vendor/autoload.php')) {
    cli_error('Run "composer install" in the folder of Moodle first.');
}
require_once($autoload . '/vendor/autoload.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once(__DIR__ . '/sample_data.php');

$CFG->noemailever = true;
\core\session\manager::set_user(get_admin());
$generator = new testing_data_generator();
$samples = new qtype_sandbox_sample_data();
$prefix = 'sb' . time();

if ($options['course'] !== '') {
    $course = $DB->get_record('course', ['shortname' => $options['course']], '*', MUST_EXIST);
} else {
    $course = $generator->create_course([
        'shortname' => $prefix,
        'fullname' => 'Trial A & B (sandbox)',
        'groupmode' => SEPARATEGROUPS,
        'enablecompletion' => 0,
    ]);
    // No welcome messages to the new people.
    $DB->set_field('enrol', 'customint1', 0, ['courseid' => $course->id, 'enrol' => 'manual']);
    $groups = [];
    foreach (['Lab 1', 'Lab "B" & <i>co</i>', 'Lab 3', 'Lab 4', 'Lab 5', 'Lab 6'] as $name) {
        $groups[] = groups_create_group((object)['courseid' => $course->id, 'name' => $name]);
    }
    $firstnames = ['<b>Ann</b>', 'Zoë', "D'Arcy", 'José', 'Øyvind', '李', 'Мария', 'Ann" title="x', 'Li', 'Noor'];
    for ($number = 1; $number <= max(1, (int)$options['students']); $number++) {
        $user = $generator->create_user([
            'username' => $prefix . 's' . $number,
            'password' => $options['password'],
            'lastname' => 'Student ' . $number,
        ]);
        // Moodle would clean awkward names here, but people have them from other sources.
        $DB->set_field('user', 'firstname', $firstnames[$number % 10], ['id' => $user->id]);
        $generator->enrol_user($user->id, $course->id, 'student');
        // Every fiftieth student is in no group.
        if ($number % 50) {
            groups_add_member($groups[$number % 6], $user->id);
        }
    }
    foreach (['teacher' => 'editingteacher', 'tutor' => 'teacher', 'nogroup' => 'teacher'] as $name => $role) {
        $user = $generator->create_user([
            'username' => $prefix . $name,
            'password' => $options['password'],
            'firstname' => ucfirst($name),
            'lastname' => 'Trial',
        ]);
        $generator->enrol_user($user->id, $course->id, $role);
        if ($name === 'tutor') {
            groups_add_member($groups[1], $user->id);
        }
    }
}

$review = [];
foreach (['attempt', 'correctness', 'maxmarks', 'marks', 'specificfeedback', 'generalfeedback', 'rightanswer'] as $field) {
    $review['review' . $field] = 0x11110;
}
$quizzes = [];
foreach (['deferredfeedback' => 'Sandbox: all kinds', 'interactive' => 'Sandbox: several tries'] as $behaviour => $name) {
    $quiz = $generator->create_module('quiz', $review + [
        'course' => $course->id,
        'name' => $name,
        'preferredbehaviour' => $behaviour,
        'groupmode' => SEPARATEGROUPS,
        'grade' => 100,
        'sumgrades' => 0,
        'attempts' => 0,
        'questionsperpage' => 4,
    ]);
    $context = context_module::instance($quiz->cmid);
    $category = $generator->get_plugin_generator('core_question')->create_question_category([
        'contextid' => $context->id,
        'name' => $name,
    ]);
    foreach ($samples->forms() as $form) {
        $form->category = $category->id . ',' . $context->id;
        $question = (object)[
            'qtype' => 'sandbox',
            'category' => $category->id,
            'createdby' => $USER->id,
            'idnumber' => null,
            'status' => \core_question\local\bank\question_version_status::QUESTION_STATUS_READY,
        ];
        $question = question_bank::get_qtype('sandbox')->save_question($question, $form);
        quiz_add_quiz_question($question->id, $quiz, 0, 1);
    }
    \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
    $quizzes[$quiz->cmid] = $quiz;
}

$students = get_enrolled_users(context_course::instance($course->id), 'mod/quiz:attempt', 0, 'u.*', 'u.id', 0, 0, true);
$students = array_values(array_filter($students, fn(stdClass $user): bool => !is_siteadmin($user)));
$kinds = ['right', 'right', 'partly', 'wrong', 'right', 'partly', 'right', 'wrong', 'partly', 'empty'];
$quizgenerator = $generator->get_plugin_generator('mod_quiz');
foreach ($quizzes as $cmid => $quiz) {
    $begin = microtime(true);
    foreach ($students as $index => $student) {
        \core\session\manager::set_user($student);
        $attempt = $quizgenerator->create_attempt($quiz->id, $student->id);
        $usage = question_engine::load_questions_usage_by_activity($attempt->uniqueid);
        $responses = [];
        foreach ($usage->get_slots() as $slot) {
            $kind = $kinds[($index * 7 + $slot * 3) % 10];
            $responses[$slot] = ['answer' => $samples->answer($usage->get_question_attempt($slot), $kind)];
        }
        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions(time(), false, $responses);
        if (method_exists($attemptobj, 'process_submit')) {
            $attemptobj->process_submit(time(), false);
            $attemptobj->process_grade_submission(time());
        } else {
            $attemptobj->process_finish(time(), false);
        }
    }
    \core\session\manager::set_user(get_admin());
    cli_writeln(sprintf(
        '%s: %d questions, %d attempts, %.1f s, %s',
        $quiz->name,
        $DB->count_records('quiz_slots', ['quizid' => $quiz->id]),
        count($students),
        microtime(true) - $begin,
        new moodle_url('/mod/quiz/view.php', ['id' => $cmid])
    ));
}
if ($options['course'] === '') {
    cli_writeln("People: {$prefix}s1 to {$prefix}s{$options['students']}, {$prefix}teacher, {$prefix}tutor (second group), "
        . "{$prefix}nogroup");
}
