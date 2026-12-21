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

namespace qtype_sandbox\external;

use core\context;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use qtype_sandbox\local\author_check;
use qtype_sandbox\local\config;
use qtype_sandbox\output\reference_preview;

/**
 * Tries out the seeds and the reference solution of a question that is being written.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class run_reference extends external_api {
    /** @var string[] Capabilities of question authors, any of which is enough. */
    private const CAPABILITIES = ['moodle/question:add', 'moodle/question:editmine', 'moodle/question:editall'];

    /**
     * Parameters. The names are those of the form fields.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        $text = fn(string $description): external_value => new external_value(PARAM_RAW, $description, VALUE_DEFAULT, '');
        return new external_function_parameters([
            'contextid' => new external_value(PARAM_INT, 'Context of the question category'),
            'sandboxmode' => new external_value(PARAM_ALPHAEXT, 'Sandbox mode'),
            'referencesolution' => $text('Reference solution'),
            'variables' => $text('Definitions of variables'),
            'comparison' => $text('Comparison settings as a JSON object'),
            'datasets' => new external_multiple_structure(new external_single_structure([
                'name' => new external_value(PARAM_TEXT, 'Name', VALUE_DEFAULT, ''),
                'seed' => $text('Seed'),
                'extends' => new external_value(PARAM_BOOL, 'Whether the seed extends the visible one', VALUE_DEFAULT, true),
                'expected' => $text('Fixed expected output'),
                'assertions' => $text('Checks'),
            ]), 'Datasets, the visible one first'),
            'rules' => new external_multiple_structure(new external_single_structure([
                'type' => new external_value(PARAM_ALPHA, 'Rule type'),
                'pattern' => new external_value(PARAM_RAW, 'Pattern'),
                'isregex' => new external_value(PARAM_BOOL, 'Whether the pattern is a regular expression', VALUE_DEFAULT, false),
            ]), 'Rules', VALUE_DEFAULT, []),
        ]);
    }

    /**
     * Run the reference solution.
     *
     * @param int $contextid
     * @param string $sandboxmode
     * @param string $referencesolution
     * @param string $variables
     * @param string $comparison
     * @param array $datasets
     * @param array $rules
     * @return array
     */
    public static function execute(
        int $contextid,
        string $sandboxmode,
        string $referencesolution,
        string $variables,
        string $comparison,
        array $datasets,
        array $rules = []
    ): array {
        global $CFG, $PAGE;

        require_once($CFG->libdir . '/questionlib.php');
        $params = self::validate_parameters(self::execute_parameters(), [
            'contextid' => $contextid,
            'sandboxmode' => $sandboxmode,
            'referencesolution' => $referencesolution,
            'variables' => $variables,
            'comparison' => $comparison,
            'datasets' => $datasets,
            'rules' => $rules,
        ]);
        $context = context::instance_by_id($params['contextid']);
        self::validate_context($context);
        if (!has_any_capability(self::CAPABILITIES, $context)) {
            throw new \required_capability_exception($context, self::CAPABILITIES[0], 'nopermissions', '');
        }
        if (!in_array($params['sandboxmode'], config::MODES, true)) {
            throw new \invalid_parameter_exception('Unknown sandbox mode');
        }

        $data = self::form_data($params);
        $errors = author_check::find_mistakes($data);
        $expected = [];
        $html = '';
        if (!$errors) {
            $question = \question_bank::get_qtype('sandbox')->question_from_form((object)$data);
            $errors = author_check::find_problems($question);
            $preview = new reference_preview($question);
            $expected = $preview->get_expected();
            $html = $PAGE->get_renderer('qtype_sandbox')->render($preview);
        }
        return [
            'problems' => array_map(
                fn(string $field): array => ['field' => $field, 'message' => $errors[$field]],
                array_keys($errors)
            ),
            'html' => $html,
            'expected' => array_map(
                fn(int $index): array => ['dataset' => $index, 'text' => $expected[$index]],
                array_keys($expected)
            ),
        ];
    }

    /**
     * Put the parameters in the form in which the question form submits them.
     *
     * @param array $params
     * @return array
     */
    private static function form_data(array $params): array {
        $data = config::comparison($params['comparison']);
        foreach (['sandboxmode', 'referencesolution', 'variables'] as $name) {
            $data[$name] = $params[$name];
        }
        foreach (['name', 'seed', 'extends', 'expected', 'assertions'] as $name) {
            $data['dataset' . $name] = array_column($params['datasets'], $name);
        }
        foreach (['type', 'pattern', 'isregex'] as $name) {
            $data['rule' . $name] = array_column($params['rules'], $name);
        }
        return $data;
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'problems' => new external_multiple_structure(new external_single_structure([
                'field' => new external_value(PARAM_RAW, 'Name of the form field'),
                'message' => new external_value(PARAM_RAW, 'Plain text'),
            ]), 'What has to change before the question works'),
            'html' => new external_value(PARAM_RAW, 'Results of the reference solution, empty when it was not run'),
            'expected' => new external_multiple_structure(new external_single_structure([
                'dataset' => new external_value(PARAM_INT, 'Number of the dataset, starting at 0'),
                'text' => new external_value(PARAM_RAW, 'Fixed expected output with this result, empty when there is none'),
            ]), 'Expected output for each dataset'),
        ]);
    }
}
