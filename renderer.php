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
 * Renderer for the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use qtype_sandbox\local\config;
use qtype_sandbox\output\reference_preview;
use qtype_sandbox\output\test_report;
use qtype_sandbox\output\workbench;

/**
 * Generates the output of sandbox questions.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class qtype_sandbox_renderer extends qtype_with_combined_feedback_renderer {
    #[\Override]
    public function formulation_and_controls(question_attempt $qa, question_display_options $options) {
        $question = $qa->get_question();
        $workbench = new workbench(
            $question,
            $qa->get_qt_field_name('answer'),
            (string)$qa->get_last_qt_var('answer', ''),
            (bool)$options->readonly
        );
        $context = $workbench->export_for_template($this);
        $output = html_writer::div($question->format_questiontext($qa), 'qtext');
        $output .= $this->render_from_template('qtype_sandbox/workbench', $context);
        if (!$options->readonly) {
            $this->page->requires->js_call_amd('qtype_sandbox/student_sandbox', 'init', [$context['id']]);
        }
        if ($qa->get_state() == question_state::$invalid) {
            $error = $question->get_validation_error($qa->get_last_qt_data());
            $output .= html_writer::nonempty_tag('div', $error, ['class' => 'validationerror']);
        }
        return $output;
    }

    #[\Override]
    public function feedback(question_attempt $qa, question_display_options $options) {
        return $this->student_report($qa, $options) . parent::feedback($qa, $options);
    }

    /**
     * What a student learns about the tests. A teacher who is grading sees the complete report instead.
     *
     * @param question_attempt $qa
     * @param question_display_options $options
     * @return string
     */
    private function student_report(question_attempt $qa, question_display_options $options): string {
        $question = $qa->get_question();
        $response = $qa->get_last_qt_data();
        if (
            !$options->feedback || $options->manualcomment == question_display_options::EDITABLE
            || !$question->is_gradable_response($response)
        ) {
            return '';
        }
        if ($qa->get_state() == question_state::$needsgrading) {
            return $this->pending_notice($question);
        }
        $result = $question->get_grading_result($response);
        if (!$result->is_graded()) {
            // The teacher gave a mark although the server could not run the answer.
            return $qa->get_state()->is_finished() ? '' : $this->pending_notice($question);
        }
        $isteacher = !empty($options->manualcommentlink);
        $report = new test_report($question, $result, $isteacher || $options->rightanswer, $isteacher);
        return $this->render_from_template('qtype_sandbox/test_report', $report->export_for_template($this));
    }

    /**
     * Tell the student that an answer could not be graded automatically. Nothing is said when that was planned.
     *
     * @param qtype_sandbox_question $question
     * @return string
     */
    private function pending_notice(qtype_sandbox_question $question): string {
        return $question->gradingmethod === config::GRADING_RUBRIC_HYBRID ? ''
            : html_writer::div(get_string('reportpending', 'qtype_sandbox'), 'alert alert-info');
    }

    #[\Override]
    protected function specific_feedback(question_attempt $qa) {
        $state = $qa->get_state();
        if ($state->is_finished()) {
            return $state->get_feedback_class() === '' ? '' : $this->combined_feedback($qa);
        }
        $question = $qa->get_question();
        $response = $qa->get_last_qt_data();
        $graded = $question->is_gradable_response($response) && $question->get_grading_result($response)->is_graded();
        return $graded ? $this->combined_feedback($qa) : '';
    }

    #[\Override]
    protected function correct_response(question_attempt $qa) {
        $question = $qa->get_question();
        $output = '';
        if ($question->expects_value()) {
            $output .= $this->right_code('rightvalue', (string)($question->get_correct_response()['answer'] ?? ''));
        }
        return $output . $this->right_code('rightsolution', $question->get_reference_solution());
    }

    /**
     * Results of the reference solution for its author.
     *
     * @param reference_preview $preview
     * @return string
     */
    protected function render_reference_preview(reference_preview $preview): string {
        return $this->render_from_template('qtype_sandbox/reference_preview', $preview->export_for_template($this));
    }

    /**
     * Show a part of the right answer.
     *
     * @param string $label
     * @param string $code
     * @return string
     */
    private function right_code(string $label, string $code): string {
        return trim($code) === '' ? '' : html_writer::div(get_string($label, 'qtype_sandbox'))
            . html_writer::tag('pre', s(trim($code, "\n")), ['class' => 'qsb-output']);
    }

    #[\Override]
    public function manual_comment(question_attempt $qa, question_display_options $options) {
        $question = $qa->get_question();
        $response = $qa->get_last_qt_data();
        if ($options->manualcomment != question_display_options::EDITABLE || !$question->is_gradable_response($response)) {
            return '';
        }
        $result = $question->get_grading_result($response);
        if (!$result->is_graded()) {
            return html_writer::div(s($result->describe_problem()), 'alert alert-warning');
        }
        $suggestion = '';
        if ($question->gradingmethod === config::GRADING_RUBRIC_HYBRID && $qa->get_max_mark() > 0) {
            $suggestion = get_string('suggestedmark', 'qtype_sandbox', (object)[
                'mark' => $qa->format_fraction_as_mark($result->fraction, $options->markdp),
                'max' => $qa->format_max_mark($options->markdp),
            ]);
        }
        $report = new test_report($question, $result, true, true, $suggestion);
        return $this->render_from_template('qtype_sandbox/test_report', $report->export_for_template($this));
    }
}
