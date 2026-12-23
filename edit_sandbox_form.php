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
 * Editing form for the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use qtype_sandbox\local\assertions;
use qtype_sandbox\local\author_check;
use qtype_sandbox\local\config;
use qtype_sandbox\output\reference_preview;

/**
 * Form in which an author writes a sandbox question.
 *
 * The first section has what every question needs; everything else has working defaults. The question is tried out before it is
 * saved, so students never meet a seed or solution that does not run.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class qtype_sandbox_edit_form extends question_edit_form {
    /** @var string[] Modes without a database, for fields that only concern SQL. */
    private const CLI_MODES = [config::MODE_CLI_READ, config::MODE_CLI_MUTATE];

    /** @var string[] Modes without a terminal. */
    private const SQL_MODES = [config::MODE_SQL_QUERY, config::MODE_SQL_DML];

    #[\Override]
    public function qtype() {
        return 'sandbox';
    }

    #[\Override]
    protected function definition_inner($mform) {
        global $PAGE;

        $this->add_task_fields($mform);
        $this->add_dataset_fields($mform);
        $this->add_grading_fields($mform);
        $this->add_rule_fields($mform);
        $this->add_workbench_fields($mform);
        $this->add_combined_feedback_fields(true);
        $this->add_interactive_settings(false, true);
        $PAGE->requires->js_call_amd('qtype_sandbox/author_sandbox', 'init', [$this->context->id]);
    }

    /**
     * Mode, solution and what students are told.
     *
     * @param MoodleQuickForm $mform
     * @return void
     */
    private function add_task_fields(MoodleQuickForm $mform): void {
        $mform->addElement('header', 'taskheader', get_string('taskheader', 'qtype_sandbox'));
        $mform->setExpanded('taskheader');
        $this->add_select('sandboxmode', config::MODES, 'mode_', 'defaultmode', config::MODE_SQL_QUERY);
        $this->add_select('cliresponse', config::CLI_RESPONSES, 'cliresponse_');
        $mform->hideIf('cliresponse', 'sandboxmode', 'neq', config::MODE_CLI_READ);
        $this->add_code('referencesolution', 8);
        $this->add_code('variables', 3);
        $mform->addElement(
            'textarea',
            'requirements',
            get_string('requirements', 'qtype_sandbox'),
            ['rows' => 3, 'cols' => 80]
        );
        $mform->setType('requirements', PARAM_RAW);
        $mform->addHelpButton('requirements', 'requirements', 'qtype_sandbox');
    }

    /**
     * Visible and hidden datasets, and the button that tries them out.
     *
     * @param MoodleQuickForm $mform
     * @return void
     */
    private function add_dataset_fields(MoodleQuickForm $mform): void {
        $mform->addElement('header', 'datasetsheader', get_string('datasetsheader', 'qtype_sandbox'));
        $mform->setExpanded('datasetsheader');
        $code = fn(string $name, int $rows): HTML_QuickForm_element => $mform->createElement(
            'textarea',
            $name,
            get_string($name, 'qtype_sandbox'),
            self::code_attributes($rows)
        );
        $elements = [
            $mform->createElement('text', 'datasetname', get_string('datasetname', 'qtype_sandbox'), ['size' => 50,
                'maxlength' => 255]),
            $mform->createElement('advcheckbox', 'datasetextends', '', get_string('datasetextends', 'qtype_sandbox')),
            $code('datasetseed', 8),
            $code('datasetassertions', 3),
            $mform->createElement('text', 'datasethint', get_string('datasethint', 'qtype_sandbox'), ['size' => 80]),
            $mform->createElement('float', 'datasetweight', get_string('datasetweight', 'qtype_sandbox'), ['size' => 5]),
            $code('datasetexpected', 3),
        ];
        $options = [
            'datasetname' => ['type' => PARAM_TEXT],
            'datasetextends' => ['default' => 1],
            'datasetseed' => ['type' => PARAM_RAW],
            'datasetassertions' => ['type' => PARAM_RAW],
            'datasethint' => ['type' => PARAM_TEXT],
            'datasetweight' => ['default' => 1],
            'datasetexpected' => ['type' => PARAM_RAW, 'advanced' => true],
        ];
        foreach (['datasetextends', 'datasetseed', 'datasetassertions', 'datasethint', 'datasetexpected'] as $name) {
            $options[$name]['helpbutton'] = [$name, 'qtype_sandbox'];
        }
        $count = $this->repeat_elements(
            $elements,
            max(1, count($this->question->options->datasets ?? [])),
            $options,
            'numdatasets',
            'adddataset',
            1,
            get_string('adddataset', 'qtype_sandbox'),
            true
        );
        // The first dataset is the visible one, which has nothing to extend.
        $mform->removeElement('datasetextends[0]');
        $mform->getElement('datasetname[0]')->setLabel(get_string('datasetnamevisible', 'qtype_sandbox'));
        if ($count > config::MAX_HIDDEN_DATASETS) {
            $mform->removeElement('adddataset');
        }

        $mform->addElement('submit', 'checkreference', get_string('checkreference', 'qtype_sandbox'), [], false);
        $mform->registerNoSubmitButton('checkreference');
        $mform->addElement('static', 'referencepreview', '', get_string('checkreference_desc', 'qtype_sandbox'));
    }

    /**
     * How answers are compared with the reference solution.
     *
     * @param MoodleQuickForm $mform
     * @return void
     */
    private function add_grading_fields(MoodleQuickForm $mform): void {
        $mform->addElement('header', 'gradingheader', get_string('gradingheader', 'qtype_sandbox'));
        $this->add_select('gradingmethod', config::GRADING_METHODS, 'grading_', 'defaultgradingmethod', config::GRADING_WEIGHTED);
        $defaults = config::comparison_defaults();
        $this->add_checkbox('partialcredit', $defaults);
        foreach (['strictcolumnnames', 'strictroworder', 'ignoreextracolumns'] as $name) {
            $this->add_checkbox($name, $defaults);
            $mform->hideIf($name, 'sandboxmode', 'neq', config::MODE_SQL_QUERY);
        }
        $this->add_select('stdoutmode', config::STDOUT_MODES, 'stdoutmode_', '', $defaults['stdoutmode']);
        $mform->hideIf('stdoutmode', 'sandboxmode', 'neq', config::MODE_CLI_READ);
        $mform->addElement('float', 'floattolerance', get_string('floattolerance', 'qtype_sandbox'), ['size' => 8]);
        $mform->setDefault('floattolerance', $defaults['floattolerance']);
        $mform->addHelpButton('floattolerance', 'floattolerance', 'qtype_sandbox');
        $mform->hideIf('floattolerance', 'sandboxmode', 'in', self::CLI_MODES);
        $this->add_checkbox('allowrecursive', $defaults);
        $mform->hideIf('allowrecursive', 'sandboxmode', 'in', self::CLI_MODES);
        $this->add_checkbox('allowsudo', $defaults);
        $mform->hideIf('allowsudo', 'sandboxmode', 'in', self::SQL_MODES);
    }

    /**
     * Rules about the code of an answer and its query plan.
     *
     * @param MoodleQuickForm $mform
     * @return void
     */
    private function add_rule_fields(MoodleQuickForm $mform): void {
        $mform->addElement('header', 'rulesheader', get_string('rulesheader', 'qtype_sandbox'));
        $types = [];
        foreach (config::RULE_TYPES as $type) {
            $types[$type] = get_string('ruletype_' . $type, 'qtype_sandbox');
        }
        $stored = array_values($this->question->options->rules ?? []);
        $elements = [
            $mform->createElement('group', 'rulegroup', get_string('rulepattern', 'qtype_sandbox'), [
                $mform->createElement('select', 'ruletype', get_string('ruletype', 'qtype_sandbox'), $types),
                $mform->createElement('text', 'rulepattern', get_string('rulepatterntext', 'qtype_sandbox'), ['size' => 30]),
                $mform->createElement('advcheckbox', 'ruleisregex', '', get_string('ruleisregex', 'qtype_sandbox')),
                $mform->createElement(
                    'select',
                    'rulepenalty',
                    get_string('rulepenalty', 'qtype_sandbox'),
                    self::penalties(array_column($stored, 'penalty'))
                ),
            ], null, false),
            $mform->createElement('text', 'rulefeedback', get_string('rulefeedback', 'qtype_sandbox'), ['size' => 80]),
        ];
        $options = [
            'rulegroup' => ['helpbutton' => ['rulepattern', 'qtype_sandbox']],
            'rulepattern' => ['type' => PARAM_RAW],
            'rulepenalty' => ['default' => '0.2'],
            'rulefeedback' => ['type' => PARAM_TEXT],
        ];
        $count = $this->repeat_elements(
            $elements,
            max(1, count($stored)),
            $options,
            'numrules',
            'addrule',
            1,
            get_string('addrule', 'qtype_sandbox'),
            true
        );
        if ($count >= config::MAX_RULES) {
            $mform->removeElement('addrule');
        }
        $this->add_code('planprobe', 2);
        $mform->hideIf('planprobe', 'sandboxmode', 'in', self::CLI_MODES);
    }

    /**
     * What students see in the workbench.
     *
     * @param MoodleQuickForm $mform
     * @return void
     */
    private function add_workbench_fields(MoodleQuickForm $mform): void {
        $mform->addElement('header', 'workbenchheader', get_string('workbenchheader', 'qtype_sandbox'));
        $defaults = config::ui_defaults();
        foreach (['showschema', 'allowqueryplan'] as $name) {
            $this->add_checkbox($name, $defaults);
            $mform->hideIf($name, 'sandboxmode', 'in', self::CLI_MODES);
        }
        $this->add_checkbox('showfiletree', $defaults);
        $mform->hideIf('showfiletree', 'sandboxmode', 'in', self::SQL_MODES);
        $this->add_checkbox('revealhidden', $defaults);
        $this->add_select('editortheme', config::THEMES, 'editortheme_', '', $defaults['editortheme']);
        $lines = array_combine(range(4, 40, 4), range(4, 40, 4));
        $current = config::ui($this->question->options->uiconfig ?? null)['editorlines'];
        $lines[$current] = $current;
        ksort($lines);
        $mform->addElement('select', 'editorlines', get_string('editorlines', 'qtype_sandbox'), $lines);
        $mform->setDefault('editorlines', $defaults['editorlines']);
    }

    /**
     * Add a select with translated options.
     *
     * @param string $name
     * @param string[] $values
     * @param string $prefix Prefix of the language strings of the options.
     * @param string $setting Site setting with the default for new questions; the last choice of the author comes first.
     * @param string|null $default
     * @return void
     */
    private function add_select(
        string $name,
        array $values,
        string $prefix,
        string $setting = '',
        ?string $default = null
    ): void {
        $options = [];
        foreach ($values as $value) {
            $options[$value] = get_string($prefix . $value, 'qtype_sandbox');
        }
        $this->_form->addElement('select', $name, get_string($name, 'qtype_sandbox'), $options);
        $this->_form->addHelpButton($name, $name, 'qtype_sandbox');
        if ($setting !== '') {
            $default = $this->get_default_value($name, get_config('qtype_sandbox', $setting) ?: $default);
        }
        $this->_form->setDefault($name, $default ?? $values[0]);
    }

    /**
     * Add a checkbox with its explanation.
     *
     * @param string $name
     * @param array $defaults
     * @return void
     */
    private function add_checkbox(string $name, array $defaults): void {
        $this->_form->addElement('advcheckbox', $name, get_string($name, 'qtype_sandbox'));
        $this->_form->setDefault($name, (int)$defaults[$name]);
        $this->_form->addHelpButton($name, $name, 'qtype_sandbox');
    }

    /**
     * Add a field for code.
     *
     * @param string $name
     * @param int $rows
     * @return void
     */
    private function add_code(string $name, int $rows): void {
        $this->_form->addElement('textarea', $name, get_string($name, 'qtype_sandbox'), self::code_attributes($rows));
        $this->_form->setType($name, PARAM_RAW);
        $this->_form->addHelpButton($name, $name, 'qtype_sandbox');
    }

    /**
     * Attributes of a field for code.
     *
     * @param int $rows
     * @return array
     */
    private static function code_attributes(int $rows): array {
        return ['rows' => $rows, 'cols' => 80, 'class' => 'qsb-code', 'spellcheck' => 'false', 'autocapitalize' => 'off',
            'autocomplete' => 'off', 'wrap' => 'off'];
    }

    /**
     * Penalties to choose from, including those already stored.
     *
     * @param array $stored
     * @return string[] Percentages by fraction.
     */
    private static function penalties(array $stored): array {
        $fractions = array_merge([0.0, 0.05, 0.1, 0.2, 0.25, 0.3, 0.5, 1.0], array_map(floatval(...), $stored));
        sort($fractions);
        $options = [];
        foreach ($fractions as $fraction) {
            $percent = format_float(100 * $fraction, 3, true, true);
            $options[(string)$fraction] = get_string('penaltyoption', 'qtype_sandbox', $percent);
        }
        return $options;
    }

    #[\Override]
    protected function data_preprocessing($question) {
        $question = parent::data_preprocessing($question);
        $question = $this->data_preprocessing_combined_feedback($question, true);
        $question = $this->data_preprocessing_hints($question, false, true);
        if (empty($question->options->sandboxmode)) {
            return $question;
        }
        $options = $question->options;
        foreach (['sandboxmode', 'gradingmethod', 'referencesolution', 'variables', 'requirements'] as $name) {
            $question->$name = $options->$name;
        }
        foreach (config::comparison($options->comparisonconfig) + config::ui($options->uiconfig) as $name => $value) {
            $question->$name = is_bool($value) ? (int)$value : $value;
        }
        foreach (array_values($options->datasets) as $i => $dataset) {
            $this->set_repeated($question, $i, [
                'datasetname' => $dataset->name,
                'datasetextends' => (int)$dataset->extendsprimary,
                'datasetseed' => $dataset->seedpayload,
                'datasetassertions' => assertions::format($dataset->assertionsjson),
                'datasethint' => $dataset->hint,
                'datasetweight' => (float)$dataset->weight,
                'datasetexpected' => $dataset->expectedoutput,
            ]);
        }
        foreach (array_values($options->rules) as $i => $rule) {
            $this->set_repeated($question, $i, [
                'ruletype' => $rule->ruletype,
                'rulepattern' => $rule->pattern,
                'ruleisregex' => (int)$rule->isregex,
                'rulepenalty' => (string)(float)$rule->penalty,
                'rulefeedback' => $rule->feedback,
            ]);
        }
        return $question;
    }

    /**
     * Set the values of one copy of the repeated fields.
     *
     * @param stdClass $question
     * @param int $i
     * @param array $values
     * @return void
     */
    private function set_repeated(stdClass $question, int $i, array $values): void {
        foreach ($values as $name => $value) {
            // The default of a repeated field is stored under this key and would win over the value.
            unset($this->_form->_defaultValues["{$name}[{$i}]"]);
            $question->$name = array_replace($question->$name ?? [], [$i => $value]);
        }
    }

    #[\Override]
    public function definition_after_data() {
        global $PAGE;

        parent::definition_after_data();
        if ($this->optional_param('checkreference', '', PARAM_RAW) === '') {
            return;
        }
        $data = (array)$this->get_submitted_data();
        $errors = author_check::find_mistakes($data);
        $question = question_bank::get_qtype('sandbox')->question_from_form((object)$data);
        $errors = $errors ?: author_check::find_problems($question);
        foreach ($errors as $name => $error) {
            $this->_form->setElementError($this->error_field($name), s($error));
        }
        $html = get_string('checkreference_desc', 'qtype_sandbox');
        if (!$errors) {
            $html = $PAGE->get_renderer('qtype_sandbox')->render(new reference_preview($question));
        }
        $this->_form->getElement('referencepreview')->setValue($html);
    }

    #[\Override]
    public function validation($fromform, $files) {
        $errors = parent::validation($fromform, $files);
        $mistakes = author_check::find_mistakes($fromform);
        if (!$mistakes) {
            $question = question_bank::get_qtype('sandbox')->question_from_form((object)$fromform);
            $mistakes = author_check::find_problems($question);
        }
        foreach ($mistakes as $name => $error) {
            $errors[$this->error_field($name)] = s($error);
        }
        return $errors;
    }

    /**
     * Element that shows the error of a field. Errors of fields in a group are only visible at the group.
     *
     * @param string $name
     * @return string
     */
    private function error_field(string $name): string {
        return str_replace('rulepattern[', 'rulegroup[', $name);
    }
}
