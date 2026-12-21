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
 * Backup of the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds the options, datasets and rules of sandbox questions to a backup.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_qtype_sandbox_plugin extends backup_qtype_plugin {
    /**
     * Structure of the plugin data of a question.
     *
     * @return backup_plugin_element
     */
    protected function define_question_plugin_structure() {
        $plugin = $this->get_plugin_element(null, '../../qtype', 'sandbox');
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);

        $options = new backup_nested_element('sandbox', ['id'], ['sandboxmode', 'gradingmethod', 'referencesolution', 'variables',
            'requirements', 'comparisonconfig', 'uiconfig', 'correctfeedback', 'correctfeedbackformat',
            'partiallycorrectfeedback', 'partiallycorrectfeedbackformat', 'incorrectfeedback', 'incorrectfeedbackformat',
            'shownumcorrect']);
        $datasets = new backup_nested_element('sandboxdatasets');
        $dataset = new backup_nested_element('sandboxdataset', ['id'], ['sortorder', 'name', 'ishidden', 'extendsprimary',
            'seedpayload', 'expectedoutput', 'assertionsjson', 'weight', 'hint']);
        $rules = new backup_nested_element('sandboxrules');
        $rule = new backup_nested_element('sandboxrule', ['id'], ['sortorder', 'ruletype', 'pattern', 'isregex', 'penalty',
            'feedback']);

        $wrapper->add_child($options);
        $wrapper->add_child($datasets);
        $datasets->add_child($dataset);
        $wrapper->add_child($rules);
        $rules->add_child($rule);

        $question = ['questionid' => backup::VAR_PARENTID];
        $options->set_source_table('qtype_sandbox_options', $question);
        $dataset->set_source_table('qtype_sandbox_datasets', $question, 'sortorder ASC, id ASC');
        $rule->set_source_table('qtype_sandbox_rules', $question, 'sortorder ASC, id ASC');
        return $plugin;
    }
}
