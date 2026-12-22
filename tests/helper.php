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
 * Example questions for tests.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Creates sandbox questions of each mode.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class qtype_sandbox_test_helper extends question_test_helper {
    /**
     * Names of the example questions.
     *
     * @return string[]
     */
    public function get_test_questions() {
        return ['query', 'change', 'read', 'repair'];
    }

    /**
     * Form data shared by all examples.
     *
     * @param string $mode
     * @param string $solution
     * @param string[] $seeds Seed of the visible dataset, then of the hidden ones.
     * @return stdClass
     */
    private static function form_data(string $mode, string $solution, array $seeds): stdClass {
        $form = (object)[
            'name' => 'Sandbox question',
            'questiontext' => ['text' => 'Solve the task.', 'format' => FORMAT_HTML],
            'generalfeedback' => ['text' => '', 'format' => FORMAT_HTML],
            'defaultmark' => 1,
            'penalty' => 0.25,
            'sandboxmode' => $mode,
            'gradingmethod' => 'weighted_partial',
            'referencesolution' => $solution,
            'datasetname' => [],
            'hint' => [
                ['text' => 'First hint', 'format' => FORMAT_HTML],
                ['text' => 'Second hint', 'format' => FORMAT_HTML],
            ],
            'hintshownumcorrect' => [1, 1],
        ];
        foreach ($seeds as $i => $seed) {
            $form->datasetname[$i] = 'Dataset ' . $i;
            $form->datasetseed[$i] = $seed;
            $form->datasetextends[$i] = 1;
        }
        test_question_maker::set_standard_combined_feedback_form_data($form);
        return $form;
    }

    /**
     * A query with a variable and a hidden dataset with NULL.
     *
     * @return stdClass
     */
    public function get_sandbox_question_form_data_query() {
        $form = self::form_data(
            'sql_query',
            "SELECT name FROM t WHERE city = '{{city}}' AND paid IS NOT NULL",
            [
                "CREATE TABLE t (name TEXT, city TEXT, paid INT);
                INSERT INTO t VALUES ('Ann', '{{city}}', 1), ('Bob', '{{city}}', 2), ('Cem', 'Rome', 3)",
                "INSERT INTO t VALUES ('Dee', '{{city}}', NULL)",
            ]
        );
        $form->questiontext['text'] = '<p>Who paid in {{city}}?</p>';
        $form->variables = 'city = Berlin|Wien';
        $form->datasethint = ['', 'Think of NULL.'];
        return $form;
    }

    /**
     * An update of one row.
     *
     * @return stdClass
     */
    public function get_sandbox_question_form_data_change() {
        return self::form_data('sql_dml', 'UPDATE t SET a = 5 WHERE id = 1', [
            'CREATE TABLE t (id INTEGER PRIMARY KEY, a INT); INSERT INTO t VALUES (1, 1), (2, 2)',
        ]);
    }

    /**
     * Counting lines in a file.
     *
     * @return stdClass
     */
    public function get_sandbox_question_form_data_read() {
        return self::form_data('cli_read', 'grep -c error app.log', [
            json_encode(['files' => [['path' => '/home/student/app.log', 'content' => "error 1\nok\nerror 2\n"]]]),
            json_encode(['files' => [['path' => '/home/student/app.log', 'content' => "ok\n"]]]),
        ]);
    }

    /**
     * Repairing the permissions of a file.
     *
     * @return stdClass
     */
    public function get_sandbox_question_form_data_repair() {
        return self::form_data('cli_mutate', 'chmod 600 key', [
            json_encode(['files' => [['path' => '/home/student/key', 'content' => "secret\n"]]]),
        ]);
    }
}
