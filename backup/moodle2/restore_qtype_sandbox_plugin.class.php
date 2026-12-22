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
 * Restore of the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Restores the options, datasets and rules of sandbox questions.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_qtype_sandbox_plugin extends restore_qtype_plugin {
    /**
     * Paths of the plugin data of a question.
     *
     * @return restore_path_element[]
     */
    protected function define_question_plugin_structure() {
        return [
            new restore_path_element('sandbox', $this->get_pathfor('/sandbox')),
            new restore_path_element('sandboxdataset', $this->get_pathfor('/sandboxdatasets/sandboxdataset')),
            new restore_path_element('sandboxrule', $this->get_pathfor('/sandboxrules/sandboxrule')),
        ];
    }

    /**
     * Restore the options.
     *
     * @param array $data
     * @return void
     */
    public function process_sandbox($data) {
        $this->restore_record('qtype_sandbox_options', $data);
    }

    /**
     * Restore a dataset.
     *
     * @param array $data
     * @return void
     */
    public function process_sandboxdataset($data) {
        $this->restore_record('qtype_sandbox_datasets', $data);
    }

    /**
     * Restore a rule.
     *
     * @param array $data
     * @return void
     */
    public function process_sandboxrule($data) {
        $this->restore_record('qtype_sandbox_rules', $data);
    }

    /**
     * Insert a record unless the question already existed on this site.
     *
     * @param string $table
     * @param array $data
     * @return void
     */
    private function restore_record(string $table, array $data): void {
        global $DB;

        if (!$this->get_mappingid('question_created', $this->get_old_parentid('question'))) {
            return;
        }
        $oldid = $data['id'];
        unset($data['id']);
        $data['questionid'] = $this->get_new_parentid('question');
        $this->set_mapping($table, $oldid, $DB->insert_record($table, (object)$data));
    }

    /**
     * Texts that can contain links to other parts of the course.
     *
     * @return restore_decode_content[]
     */
    public static function define_decode_contents() {
        $fields = ['correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback'];
        return [new restore_decode_content('qtype_sandbox_options', $fields, 'qtype_sandbox_options')];
    }

    #[\Override]
    public static function convert_backup_to_questiondata(array $backupdata): \stdClass {
        $questiondata = parent::convert_backup_to_questiondata($backupdata);
        $plugindata = $backupdata['plugin_qtype_sandbox_question'] ?? [];
        $objects = fn(array $records): array => array_map(fn(array $record): object => (object)$record, $records);
        $questiondata->options->datasets = $objects($plugindata['sandboxdatasets']['sandboxdataset'] ?? []);
        $questiondata->options->rules = $objects($plugindata['sandboxrules']['sandboxrule'] ?? []);
        return $questiondata;
    }

    #[\Override]
    protected function define_excluded_identity_hash_fields(): array {
        return ['/options/datasets/id', '/options/datasets/questionid', '/options/rules/id', '/options/rules/questionid'];
    }
}
