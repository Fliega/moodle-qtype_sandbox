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
 * Question type class for the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');

use qtype_sandbox\local\assertions;
use qtype_sandbox\local\config;

/**
 * Storage, import and export of sandbox questions: options, datasets and rules.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class qtype_sandbox extends question_type {
    /** @var string[] Plain option fields copied between form data, storage and question instances. */
    private const OPTION_TEXT_FIELDS = ['referencesolution', 'variables', 'requirements'];

    /**
     * Response analysis is not meaningful for free-form code answers.
     *
     * @return bool
     */
    public function can_analyse_responses() {
        return false;
    }

    /**
     * Whether a teacher gives the mark. The quiz shows such questions in its manual grading report.
     *
     * @param stdClass $question
     * @param string $otherquestionsinuse
     * @return bool
     */
    public function is_question_manual_graded($question, $otherquestionsinuse) {
        $method = $question->options->gradingmethod ?? '';
        return $method === config::GRADING_RUBRIC_HYBRID;
    }

    /**
     * Create a hint that can also show the number of passed datasets.
     *
     * @param stdClass $hint
     * @return question_hint_with_parts
     */
    protected function make_hint($hint) {
        return question_hint_with_parts::load_from_record($hint);
    }

    /**
     * Remember the mode and grading strategy for the next question this user creates.
     *
     * @param stdClass $fromform
     * @return void
     */
    public function save_defaults_for_new_questions(stdClass $fromform): void {
        parent::save_defaults_for_new_questions($fromform);
        $this->set_default_value('sandboxmode', $fromform->sandboxmode);
        $this->set_default_value('gradingmethod', $fromform->gradingmethod);
    }

    /**
     * Load the options, datasets and rules of a question.
     *
     * @param stdClass $question
     * @return bool
     */
    public function get_question_options($question) {
        global $DB;

        parent::get_question_options($question);
        $options = $DB->get_record('qtype_sandbox_options', ['questionid' => $question->id]);
        if (!$options) {
            // An earlier build may have left this question without options. Keep it editable with safe defaults.
            \core\notification::warning(get_string('legacyoptionsmissing', 'qtype_sandbox', format_string($question->name)));
            $options = self::default_options((int)$question->id);
        }
        $question->options = $options;
        $question->options->datasets = $DB->get_records(
            'qtype_sandbox_datasets',
            ['questionid' => $question->id],
            'sortorder ASC, id ASC'
        );
        $question->options->rules = $DB->get_records(
            'qtype_sandbox_rules',
            ['questionid' => $question->id],
            'sortorder ASC, id ASC'
        );
        return true;
    }

    /**
     * Options used when a stored question has none.
     *
     * @param int $questionid
     * @return stdClass
     */
    private static function default_options(int $questionid): stdClass {
        return (object)[
            'questionid' => $questionid,
            'sandboxmode' => config::MODE_SQL_QUERY,
            'gradingmethod' => config::GRADING_WEIGHTED,
            'referencesolution' => '',
            'variables' => null,
            'requirements' => null,
            'comparisonconfig' => config::encode(config::comparison_defaults()),
            'uiconfig' => config::encode(config::ui_defaults()),
            'correctfeedback' => '',
            'correctfeedbackformat' => FORMAT_HTML,
            'partiallycorrectfeedback' => '',
            'partiallycorrectfeedbackformat' => FORMAT_HTML,
            'incorrectfeedback' => '',
            'incorrectfeedbackformat' => FORMAT_HTML,
            'shownumcorrect' => 0,
        ];
    }

    /**
     * Save the options, datasets and rules from form or import data.
     *
     * @param stdClass $question Form or import data; $question->id is the saved question.
     * @return bool
     */
    public function save_question_options($question) {
        global $DB;

        $context = $question->context;
        $transaction = $DB->start_delegated_transaction();

        $options = $DB->get_record('qtype_sandbox_options', ['questionid' => $question->id]);
        if (!$options) {
            $options = self::default_options((int)$question->id);
            $options->id = $DB->insert_record('qtype_sandbox_options', $options);
        }
        $this->fill_options($options, $question);
        $options = $this->save_combined_feedback_helper($options, $question, $context, true);
        $DB->update_record('qtype_sandbox_options', $options);

        $DB->delete_records('qtype_sandbox_datasets', ['questionid' => $question->id]);
        $DB->insert_records('qtype_sandbox_datasets', array_values($this->datasets_from_form($question, $options->sandboxmode)));

        $DB->delete_records('qtype_sandbox_rules', ['questionid' => $question->id]);
        $DB->insert_records('qtype_sandbox_rules', array_values($this->rules_from_form($question)));

        $this->save_hints($question, true);

        $transaction->allow_commit();
        return true;
    }

    /**
     * Copy the settings from form or import data into an options record.
     *
     * @param stdClass $options
     * @param stdClass $question
     * @return void
     */
    private function fill_options(stdClass $options, stdClass $question): void {
        $options->sandboxmode = in_array($question->sandboxmode ?? '', config::MODES, true)
            ? $question->sandboxmode : config::MODE_SQL_QUERY;
        $options->gradingmethod = in_array($question->gradingmethod ?? '', config::GRADING_METHODS, true)
            ? $question->gradingmethod : config::GRADING_WEIGHTED;
        foreach (self::OPTION_TEXT_FIELDS as $field) {
            $value = isset($question->$field) ? self::normalise_newlines((string)$question->$field) : '';
            $options->$field = ($field === 'referencesolution' || trim($value) !== '') ? $value : null;
        }
        $options->comparisonconfig = config::encode(config::comparison_from_object($question));
        $options->uiconfig = config::encode(config::ui_from_object($question));
    }

    /**
     * Build a question from form data without saving it, to try it out while it is being written.
     *
     * The datasets and rules keep the numbers they have in the form.
     *
     * @param stdClass $form
     * @return qtype_sandbox_question
     */
    public function question_from_form(stdClass $form): qtype_sandbox_question {
        question_bank::load_question_definition_classes($this->name());
        $options = self::default_options(0);
        $this->fill_options($options, $form);
        $form = clone($form);
        $form->id = 0;
        $options->datasets = $this->datasets_from_form($form, $options->sandboxmode);
        $options->rules = $this->rules_from_form($form);
        $question = new qtype_sandbox_question();
        $question->qtype = $this;
        $this->fill_question($question, $options);
        return $question;
    }

    /**
     * Build dataset records from the repeated form fields.
     *
     * The first dataset is always stored and always visible; hidden datasets are stored when they have content.
     *
     * @param stdClass $question
     * @param string $mode
     * @return stdClass[] Records by number of the dataset in the form.
     */
    private function datasets_from_form(stdClass $question, string $mode): array {
        $records = [];
        $names = $question->datasetname ?? [];
        $count = min(count((array)$names), config::MAX_HIDDEN_DATASETS + 1);
        $sortorder = 0;
        for ($i = 0; $i < max(1, $count); $i++) {
            $seed = self::normalise_newlines((string)($question->datasetseed[$i] ?? ''));
            $expected = self::normalise_newlines((string)($question->datasetexpected[$i] ?? ''));
            $assertiontext = (string)($question->datasetassertions[$i] ?? '');
            $name = trim((string)($names[$i] ?? ''));
            if ($i > 0 && trim($seed) === '' && trim($expected) === '' && trim($assertiontext) === '') {
                continue;
            }
            [$parsed] = assertions::parse($mode, $assertiontext);
            $weight = $question->datasetweight[$i] ?? 1;
            $records[$i] = (object)[
                'questionid' => $question->id,
                'sortorder' => $sortorder,
                'name' => core_text::substr($name !== '' ? $name : get_string($i === 0 ? 'datasetvisibledefault'
                    : 'datasethiddendefault', 'qtype_sandbox', $sortorder), 0, 255),
                'ishidden' => $i === 0 ? 0 : 1,
                'extendsprimary' => $i === 0 ? 0 : (empty($question->datasetextends[$i]) ? 0 : 1),
                'seedpayload' => $seed,
                'expectedoutput' => trim($expected) === '' ? null : $expected,
                'assertionsjson' => assertions::encode($parsed),
                'weight' => is_numeric($weight) ? max(0.0, min(100.0, (float)$weight)) : 1.0,
                'hint' => trim((string)($question->datasethint[$i] ?? '')) === '' ? null : trim($question->datasethint[$i]),
            ];
            $sortorder++;
        }
        return $records;
    }

    /**
     * Build rule records from the repeated form fields.
     *
     * @param stdClass $question
     * @return stdClass[] Records by number of the rule in the form.
     */
    private function rules_from_form(stdClass $question): array {
        $records = [];
        $patterns = (array)($question->rulepattern ?? []);
        $sortorder = 0;
        foreach ($patterns as $i => $pattern) {
            $pattern = trim((string)$pattern);
            $type = $question->ruletype[$i] ?? 'require';
            if ($pattern === '' || !in_array($type, config::RULE_TYPES, true) || $sortorder >= config::MAX_RULES) {
                continue;
            }
            $penalty = $question->rulepenalty[$i] ?? 0;
            $records[$i] = (object)[
                'questionid' => $question->id,
                'sortorder' => $sortorder++,
                'ruletype' => $type,
                'pattern' => $pattern,
                'isregex' => empty($question->ruleisregex[$i]) ? 0 : 1,
                'penalty' => is_numeric($penalty) ? max(0.0, min(1.0, (float)$penalty)) : 0.0,
                'feedback' => trim((string)($question->rulefeedback[$i] ?? '')) === '' ? null : trim($question->rulefeedback[$i]),
            ];
        }
        return $records;
    }

    /**
     * Use Unix line endings so seeds and solutions hash and replay the same everywhere.
     *
     * @param string $text
     * @return string
     */
    private static function normalise_newlines(string $text): string {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Copy the stored data into a question instance.
     *
     * @param question_definition $question
     * @param stdClass $questiondata
     * @return void
     */
    protected function initialise_question_instance(question_definition $question, $questiondata) {
        parent::initialise_question_instance($question, $questiondata);
        $options = clone($questiondata->options);
        $options->datasets = array_values($options->datasets);
        $options->rules = array_values($options->rules);
        $this->fill_question($question, $options);
        $this->initialise_combined_feedback($question, $questiondata, true);
    }

    /**
     * Copy options, datasets and rules into a question instance.
     *
     * @param question_definition $question
     * @param stdClass $options
     * @return void
     */
    private function fill_question(question_definition $question, stdClass $options): void {
        $question->sandboxmode = $options->sandboxmode;
        $question->gradingmethod = $options->gradingmethod;
        $question->referencesolution = (string)$options->referencesolution;
        $question->variabledefinitions = (string)($options->variables ?? '');
        $question->requirements = (string)($options->requirements ?? '');
        $question->comparison = config::comparison($options->comparisonconfig);
        $question->ui = config::ui($options->uiconfig);
        $question->datasets = [];
        foreach ($options->datasets as $key => $dataset) {
            $question->datasets[$key] = (object)[
                'id' => (int)($dataset->id ?? 0),
                'name' => $dataset->name,
                'ishidden' => (bool)$dataset->ishidden,
                'extendsprimary' => (bool)$dataset->extendsprimary,
                'seedpayload' => (string)$dataset->seedpayload,
                'expectedoutput' => $dataset->expectedoutput === null ? null : (string)$dataset->expectedoutput,
                'assertions' => assertions::decode($dataset->assertionsjson),
                'weight' => (float)$dataset->weight,
                'hint' => (string)($dataset->hint ?? ''),
            ];
        }
        $question->rules = [];
        foreach ($options->rules as $key => $rule) {
            $question->rules[$key] = (object)[
                'ruletype' => $rule->ruletype,
                'pattern' => (string)$rule->pattern,
                'isregex' => (bool)$rule->isregex,
                'penalty' => (float)$rule->penalty,
                'feedback' => (string)($rule->feedback ?? ''),
            ];
        }
    }

    /**
     * Delete the plugin data of a question.
     *
     * @param int $questionid
     * @param int $contextid
     * @return void
     */
    public function delete_question($questionid, $contextid) {
        global $DB;

        $DB->delete_records('qtype_sandbox_rules', ['questionid' => $questionid]);
        $DB->delete_records('qtype_sandbox_datasets', ['questionid' => $questionid]);
        $DB->delete_records('qtype_sandbox_options', ['questionid' => $questionid]);
        parent::delete_question($questionid, $contextid);
    }

    /**
     * Delete all files of a question, including combined feedback and hints.
     *
     * @param int $questionid
     * @param int $contextid
     * @return void
     */
    protected function delete_files($questionid, $contextid) {
        parent::delete_files($questionid, $contextid);
        $this->delete_files_in_combined_feedback($questionid, $contextid);
        $this->delete_files_in_hints($questionid, $contextid);
    }

    /**
     * Move all files of a question to another context.
     *
     * @param int $questionid
     * @param int $oldcontextid
     * @param int $newcontextid
     * @return void
     */
    public function move_files($questionid, $oldcontextid, $newcontextid) {
        parent::move_files($questionid, $oldcontextid, $newcontextid);
        $this->move_files_in_combined_feedback($questionid, $oldcontextid, $newcontextid);
        $this->move_files_in_hints($questionid, $oldcontextid, $newcontextid);
    }

    /**
     * A guess never produces working code.
     *
     * @param stdClass $questiondata
     * @return int
     */
    public function get_random_guess_score($questiondata) {
        return 0;
    }

    /**
     * Free-form answers have no fixed set of possible responses.
     *
     * @param stdClass $questiondata
     * @return array
     */
    public function get_possible_responses($questiondata) {
        return [];
    }

    /**
     * Import a question from Moodle XML.
     *
     * @param array $data Parsed XML of the question.
     * @param stdClass|null $question Partially imported question (unused).
     * @param qformat_xml $format
     * @param mixed $extra
     * @return stdClass|false
     */
    public function import_from_xml($data, $question, qformat_xml $format, $extra = null) {
        if (!isset($data['@']['type']) || $data['@']['type'] !== 'sandbox') {
            return false;
        }
        $qo = $format->import_headers($data);
        $qo->qtype = 'sandbox';
        $qo->sandboxmode = $format->getpath($data, ['#', 'sandboxmode', 0, '#'], config::MODE_SQL_QUERY);
        $qo->gradingmethod = $format->getpath($data, ['#', 'gradingmethod', 0, '#'], config::GRADING_WEIGHTED);
        foreach (self::OPTION_TEXT_FIELDS as $field) {
            $qo->$field = $format->getpath($data, ['#', $field, 0, '#', 'text', 0, '#'], '', true);
        }
        $comparison = config::comparison($format->getpath($data, ['#', 'comparisonconfig', 0, '#', 'text', 0, '#'], '', true));
        foreach ($comparison as $key => $value) {
            $qo->$key = $value;
        }
        $ui = config::ui($format->getpath($data, ['#', 'uiconfig', 0, '#', 'text', 0, '#'], '', true));
        foreach ($ui as $key => $value) {
            $qo->$key = $value;
        }

        $datasets = $format->getpath($data, ['#', 'dataset'], []);
        foreach (array_values($datasets) as $i => $dataset) {
            if ($i > config::MAX_HIDDEN_DATASETS) {
                break;
            }
            $qo->datasetname[$i] = $format->getpath($dataset, ['#', 'name', 0, '#', 'text', 0, '#'], '', true);
            $qo->datasetseed[$i] = $format->getpath($dataset, ['#', 'seed', 0, '#', 'text', 0, '#'], '', true);
            // Not as a text, which would be trimmed: with the comparison "exact" the line break at the end counts.
            $expected = $format->getpath($dataset, ['#', 'expected', 0, '#', 'text', 0, '#'], '');
            $qo->datasetexpected[$i] = is_string($expected) ? $expected : '';
            $qo->datasetassertions[$i] = assertions::format(
                $format->getpath($dataset, ['#', 'assertions', 0, '#', 'text', 0, '#'], '', true)
            );
            $qo->datasethint[$i] = $format->getpath($dataset, ['#', 'hint', 0, '#', 'text', 0, '#'], '', true);
            $qo->datasetweight[$i] = (float)$format->getpath($dataset, ['@', 'weight'], 1);
            $qo->datasetextends[$i] = (int)$format->getpath($dataset, ['@', 'extendsprimary'], 1);
        }
        if (empty($qo->datasetname)) {
            $qo->datasetname = [''];
            $qo->datasetseed = [''];
        }

        $rules = $format->getpath($data, ['#', 'rule'], []);
        foreach (array_values($rules) as $i => $rule) {
            $qo->ruletype[$i] = $format->getpath($rule, ['@', 'type'], 'require');
            $qo->ruleisregex[$i] = (int)$format->getpath($rule, ['@', 'isregex'], 0);
            $qo->rulepenalty[$i] = (float)$format->getpath($rule, ['@', 'penalty'], 0);
            $qo->rulepattern[$i] = $format->getpath($rule, ['#', 'pattern', 0, '#', 'text', 0, '#'], '', true);
            $qo->rulefeedback[$i] = $format->getpath($rule, ['#', 'feedback', 0, '#', 'text', 0, '#'], '', true);
        }

        $format->import_combined_feedback($qo, $data, true);
        $format->import_hints($qo, $data, true, false, $format->get_format($qo->questiontextformat));
        return $qo;
    }

    /**
     * Export a question to Moodle XML.
     *
     * @param stdClass $question
     * @param qformat_xml $format
     * @param mixed $extra
     * @return string
     */
    public function export_to_xml($question, qformat_xml $format, $extra = null) {
        $options = $question->options;
        $out = '    <sandboxmode>' . s($options->sandboxmode) . "</sandboxmode>\n";
        $out .= '    <gradingmethod>' . s($options->gradingmethod) . "</gradingmethod>\n";
        foreach (self::OPTION_TEXT_FIELDS as $field) {
            $out .= "    <{$field}>\n      " . self::write_text($format, (string)($options->$field ?? '')) . "    </{$field}>\n";
        }
        $out .= "    <comparisonconfig>\n      "
            . self::write_text($format, config::encode(config::comparison($options->comparisonconfig)))
            . "    </comparisonconfig>\n";
        $out .= "    <uiconfig>\n      " . self::write_text($format, config::encode(config::ui($options->uiconfig)))
            . "    </uiconfig>\n";
        foreach ($options->datasets as $dataset) {
            $out .= '    <dataset hidden="' . (int)$dataset->ishidden . '" extendsprimary="' . (int)$dataset->extendsprimary
                . '" weight="' . (float)$dataset->weight . "\">\n";
            $out .= "      <name>" . self::write_text($format, $dataset->name, 0) . "</name>\n";
            $out .= "      <seed>\n        " . self::write_text($format, (string)$dataset->seedpayload) . "      </seed>\n";
            $out .= "      <expected>\n        " . self::write_text($format, (string)($dataset->expectedoutput ?? ''))
                . "      </expected>\n";
            $out .= "      <assertions>\n        " . self::write_text($format, (string)($dataset->assertionsjson ?? ''))
                . "      </assertions>\n";
            $out .= "      <hint>\n        " . self::write_text($format, (string)($dataset->hint ?? '')) . "      </hint>\n";
            $out .= "    </dataset>\n";
        }
        foreach ($options->rules as $rule) {
            $out .= '    <rule type="' . s($rule->ruletype) . '" isregex="' . (int)$rule->isregex . '" penalty="'
                . (float)$rule->penalty . "\">\n";
            $out .= "      <pattern>\n        " . self::write_text($format, (string)$rule->pattern)
                . "      </pattern>\n";
            $out .= "      <feedback>\n        " . self::write_text($format, (string)($rule->feedback ?? ''))
                . "      </feedback>\n";
            $out .= "    </rule>\n";
        }
        $out .= $format->write_combined_feedback($options, $question->id, $question->contextid);
        return $out;
    }

    /**
     * Write a text without the characters that XML cannot hold, such as the bell or colours of a terminal. A file that
     * contains one of them could not be imported at all.
     *
     * @param qformat_xml $format
     * @param string $text
     * @param int $indent
     * @return string
     */
    private static function write_text(qformat_xml $format, string $text, int $indent = 0): string {
        return $format->writetext(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text), $indent);
    }
}
