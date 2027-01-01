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
 * Question definition class for the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/type/questionbase.php');

use qtype_sandbox\event\grading_failed;
use qtype_sandbox\grading\grading_result;
use qtype_sandbox\grading\sandbox_grader;
use qtype_sandbox\local\config;
use qtype_sandbox\local\variables;

/**
 * A sandbox question as one student sees it: the values of its variables, and grading of answers.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class qtype_sandbox_question extends question_graded_automatically {
    /** @var string Step variable that holds the values of the variables as JSON. */
    private const VALUES = '_values';

    /** @var string Sandbox mode, see config::MODES. */
    public $sandboxmode;

    /** @var string Grading strategy, see config::GRADING_METHODS. */
    public $gradingmethod;

    /** @var string Reference solution with placeholders. */
    public $referencesolution;

    /** @var string Definitions of the variables. */
    public $variabledefinitions;

    /** @var string Task checklist with placeholders, one item per line. */
    public $requirements;

    /** @var array Normalised comparison settings. */
    public $comparison;

    /** @var array Normalised workbench settings. */
    public $ui;

    /** @var stdClass[] Datasets with placeholders. */
    public $datasets = [];

    /** @var stdClass[] Rules with placeholders. */
    public $rules = [];

    /** @var string Feedback for right answers. */
    public $correctfeedback;

    /** @var int Format of the feedback for right answers. */
    public $correctfeedbackformat;

    /** @var string Feedback for partially right answers. */
    public $partiallycorrectfeedback;

    /** @var int Format of the feedback for partially right answers. */
    public $partiallycorrectfeedbackformat;

    /** @var string Feedback for wrong answers. */
    public $incorrectfeedback;

    /** @var int Format of the feedback for wrong answers. */
    public $incorrectfeedbackformat;

    /** @var array<string, string> Values of the variables in this attempt. */
    private array $values = [];

    /**
     * With the strategy where the teacher decides, every behaviour becomes manual grading.
     *
     * @param question_attempt $qa
     * @param string $preferredbehaviour
     * @return question_behaviour
     */
    public function make_behaviour(question_attempt $qa, $preferredbehaviour) {
        if ($this->gradingmethod === config::GRADING_RUBRIC_HYBRID) {
            return question_engine::make_behaviour('manualgraded', $qa, $preferredbehaviour);
        }
        return parent::make_behaviour($qa, $preferredbehaviour);
    }

    /**
     * Number of variants with different values.
     *
     * @return int
     */
    public function get_num_variants() {
        return variables::count_variants(variables::parse((string)$this->variabledefinitions)[0]);
    }

    /**
     * Choose the values of the variables and keep them with the attempt.
     *
     * @param question_attempt_step $step
     * @param int $variant
     * @return void
     */
    public function start_attempt(question_attempt_step $step, $variant) {
        $this->values = variables::choose(variables::parse((string)$this->variabledefinitions)[0], (int)$variant);
        if ($this->values) {
            $step->set_qt_var(self::VALUES, json_encode($this->values, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    /**
     * Restore the values of the variables of an attempt.
     *
     * @param question_attempt_step $step
     * @return void
     */
    public function apply_attempt_state(question_attempt_step $step) {
        $values = json_decode((string)$step->get_qt_var(self::VALUES), true);
        $this->values = is_array($values) ? array_map(strval(...), $values) : [];
    }

    /**
     * Check whether attempts at another version can be graded with this one. The student keeps the values they saw.
     *
     * @param question_definition $otherversion
     * @return string|null Null when it is possible, otherwise the reason why not.
     */
    public function validate_can_regrade_with_other_version(question_definition $otherversion): ?string {
        $message = parent::validate_can_regrade_with_other_version($otherversion);
        if ($message !== null) {
            return $message;
        }
        $names = function (question_definition $question): array {
            $names = array_keys(variables::parse((string)$question->variabledefinitions)[0]);
            sort($names);
            return $names;
        };
        if ($names($this) !== $names($otherversion)) {
            return get_string('regradevariables', 'qtype_sandbox');
        }
        // An SQL query is no terminal command, and a command is not the value it prints: every answer would become wrong.
        $kind = fn(question_definition $question): array => [config::is_sql($question->sandboxmode), $question->expects_value()];
        return $kind($this) === $kind($otherversion) ? null : get_string('regradeanswertype', 'qtype_sandbox');
    }

    /**
     * The answer is the only thing a student submits.
     *
     * @return array
     */
    public function get_expected_data() {
        return ['answer' => PARAM_RAW];
    }

    /**
     * The reference solution, or its output when students submit a value.
     *
     * @return array|null
     */
    public function get_correct_response() {
        $answer = $this->expects_value() ? $this->make_grader()->reference_output() : $this->get_reference_solution();
        return trim((string)$answer) === '' ? null : ['answer' => trim($answer)];
    }

    /**
     * Whether students submit the value they found instead of a command.
     *
     * @return bool
     */
    public function expects_value(): bool {
        return $this->sandboxmode === config::MODE_CLI_READ && $this->comparison['cliresponse'] === 'value';
    }

    /**
     * Whether there is an answer.
     *
     * @param array $response
     * @return bool
     */
    public function is_complete_response(array $response) {
        return trim((string)($response['answer'] ?? '')) !== '';
    }

    /**
     * Explain what is missing.
     *
     * @param array $response
     * @return string
     */
    public function get_validation_error(array $response) {
        return $this->is_gradable_response($response) ? '' : get_string('pleaseenteranswer', 'qtype_sandbox');
    }

    /**
     * Whether two answers are the same. Line endings depend on the browser.
     *
     * @param array $prevresponse
     * @param array $newresponse
     * @return bool
     */
    public function is_same_response(array $prevresponse, array $newresponse) {
        $text = fn(array $response): string => str_replace(["\r\n", "\r"], "\n", (string)($response['answer'] ?? ''));
        return $text($prevresponse) === $text($newresponse);
    }

    /**
     * Text of an answer for reports.
     *
     * @param array $response
     * @return string|null An empty text after the answer was deleted: the history shows its placeholder for null.
     */
    public function summarise_response(array $response) {
        if (!$this->is_complete_response($response)) {
            return isset($response['answer']) ? '' : null;
        }
        return (string)$response['answer'];
    }

    /**
     * Response for a summary, used by test tools.
     *
     * @param string $summary
     * @return array
     */
    public function un_summarise_response(string $summary) {
        return $summary === '' ? [] : ['answer' => $summary];
    }

    /**
     * Grade an answer.
     *
     * When the server or the question is at fault, the answer is left for manual grading instead of being marked wrong.
     *
     * @param array $response
     * @return array [fraction, state]
     */
    public function grade_response(array $response) {
        $result = $this->get_grading_result($response);
        if (!$result->is_graded()) {
            grading_failed::create_from_result((int)$this->id, (int)$this->contextid, $result)->trigger();
            return [null, question_state::$needsgrading];
        }
        return [$result->fraction, question_state::graded_state_for_fraction($result->fraction)];
    }

    /**
     * Grading of an answer in detail, also the suggestion for a teacher who grades manually.
     *
     * @param array $response
     * @return grading_result
     */
    public function get_grading_result(array $response): grading_result {
        return $this->make_grader()->grade((string)($response['answer'] ?? ''));
    }

    /**
     * Number of passed datasets and number of datasets.
     *
     * @param array $response
     * @return array Both are null when the answer was not graded.
     */
    public function get_num_parts_right(array $response) {
        if (!$this->is_gradable_response($response)) {
            return [null, null];
        }
        $result = $this->get_grading_result($response);
        return $result->is_graded() ? $result->count_passed() : [null, null];
    }

    /**
     * Create the grader for the values of this attempt.
     *
     * @return sandbox_grader
     */
    private function make_grader(): sandbox_grader {
        return new sandbox_grader(
            $this->sandboxmode,
            $this->gradingmethod,
            $this->get_reference_solution(),
            $this->get_datasets(),
            array_replace($this->comparison, ['planprobe' => $this->replace($this->comparison['planprobe'])]),
            $this->get_rules()
        );
    }

    /**
     * Reference solution with the values of this attempt.
     *
     * @return string
     */
    public function get_reference_solution(): string {
        return $this->replace($this->referencesolution);
    }

    /**
     * Task checklist with the values of this attempt.
     *
     * @return string[] Plain texts.
     */
    public function get_requirements(): array {
        $lines = array_map('trim', explode("\n", $this->replace($this->requirements)));
        return array_values(array_filter($lines, fn(string $line): bool => $line !== ''));
    }

    /**
     * Datasets with the values of this attempt.
     *
     * @return stdClass[]
     */
    public function get_datasets(): array {
        $issql = config::is_sql($this->sandboxmode);
        // Seeds of terminal questions and fixed results of all but one mode are JSON.
        $seedescape = $issql ? null : variables::escape_json(...);
        $outputescape = $this->sandboxmode === config::MODE_CLI_READ ? null : variables::escape_json(...);
        return array_map(function (stdClass $dataset) use ($seedescape, $outputescape): stdClass {
            $dataset = clone($dataset);
            $dataset->seedpayload = variables::substitute($dataset->seedpayload, $this->values, $seedescape);
            if ($dataset->expectedoutput !== null) {
                $escape = $this->comparison['stdoutmode'] === 'regex' && !$outputescape ? $this->escape_regex(...) : $outputescape;
                $dataset->expectedoutput = variables::substitute($dataset->expectedoutput, $this->values, $escape);
            }
            $dataset->hint = $this->replace($dataset->hint);
            $dataset->assertions = array_map(function (array $assertion): array {
                $escape = $assertion['type'] === 'matches' ? $this->escape_regex(...) : null;
                return array_map(fn(string $text): string => $this->replace($text, $escape), $assertion);
            }, $dataset->assertions);
            return $dataset;
        }, array_values($this->datasets));
    }

    /**
     * Rules with the values of this attempt.
     *
     * @return stdClass[]
     */
    public function get_rules(): array {
        return array_map(function (stdClass $rule): stdClass {
            $rule = clone($rule);
            $rule->pattern = $this->replace($rule->pattern, $rule->isregex ? $this->escape_regex(...) : null);
            $rule->feedback = $this->replace($rule->feedback);
            return $rule;
        }, array_values($this->rules));
    }

    /**
     * Replace the placeholders in a text.
     *
     * @param string $text
     * @param callable|null $escape
     * @return string
     */
    private function replace(string $text, ?callable $escape = null): string {
        return variables::substitute($text, $this->values, $escape);
    }

    /**
     * Escape a value for a regular expression.
     *
     * @param string $value
     * @return string
     */
    private function escape_regex(string $value): string {
        return preg_quote($value, '/');
    }

    /**
     * Format a text of the question with the values of this attempt.
     *
     * @param string $text
     * @param int $format
     * @param question_attempt $qa
     * @param string $component
     * @param string $filearea
     * @param int $itemid
     * @param bool $clean
     * @return string
     */
    public function format_text($text, $format, $qa, $component, $filearea, $itemid, $clean = false) {
        $text = $this->replace_formatted((string)$text, $format);
        return parent::format_text($text, $format, $qa, $component, $filearea, $itemid, $clean);
    }

    /**
     * Text of the question for reports.
     *
     * @return string
     */
    public function get_question_summary() {
        $text = $this->replace_formatted($this->questiontext, $this->questiontextformat);
        return $this->html_to_text($text, $this->questiontextformat);
    }

    /**
     * Replace the placeholders in a text that will be formatted.
     *
     * @param string $text
     * @param int|string $format
     * @return string
     */
    private function replace_formatted(string $text, $format): string {
        return $this->replace($text, (int)$format === (int)FORMAT_PLAIN ? null : s(...));
    }

    /**
     * Whether the user may see a file of the question.
     *
     * @param question_attempt $qa
     * @param question_display_options $options
     * @param string $component
     * @param string $filearea
     * @param array $args
     * @param bool $forcedownload
     * @return bool
     */
    public function check_file_access($qa, $options, $component, $filearea, $args, $forcedownload) {
        if ($component === 'question') {
            if (in_array($filearea, ['correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback'], true)) {
                return $this->check_combined_feedback_file_access($qa, $options, $filearea, $args);
            }
            if ($filearea === 'hint') {
                return $this->check_hint_file_access($qa, $options, $args);
            }
        }
        return parent::check_file_access($qa, $options, $component, $filearea, $args, $forcedownload);
    }
}
