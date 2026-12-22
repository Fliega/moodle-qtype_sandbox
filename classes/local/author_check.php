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

namespace qtype_sandbox\local;

use qtype_sandbox\grading\fixed_output;
use qtype_sandbox\grading\grading_result;
use qtype_sandbox\runtime\executor;
use qtype_sandbox\runtime\sql\sqlite_runner;

/**
 * Tries out a question while its author is writing it.
 *
 * A question is sound when every seed can be prepared and the reference solution, graded like an answer of a student, gets
 * full marks. Problems are reported with the name of the form field that has to change.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class author_check {
    /** @var int Number of variants that are tried out when a question has variables. */
    private const VARIANTS = 3;

    /**
     * Find mistakes that show without running anything.
     *
     * @param array $data Form data.
     * @return string[] Messages by name of the form field.
     */
    public static function find_mistakes(array $data): array {
        $mode = (string)($data['sandboxmode'] ?? '');
        $errors = ['variables' => implode(' ', variables::parse((string)($data['variables'] ?? ''))[1])];
        foreach ((array)($data['datasetassertions'] ?? []) as $i => $text) {
            $errors["datasetassertions[$i]"] = implode(' ', assertions::parse($mode, (string)$text)[1]);
        }
        $weights = (array)($data['datasetweight'] ?? []);
        foreach ($weights as $i => $weight) {
            if (is_numeric($weight) && ($weight < 0 || $weight > 100)) {
                $errors["datasetweight[$i]"] = get_string('errorweight', 'qtype_sandbox');
            }
        }
        foreach ((array)($data['rulepattern'] ?? []) as $i => $pattern) {
            $errors["rulepattern[$i]"] = self::find_rule_mistake(
                $mode,
                trim((string)$pattern),
                (string)($data['ruletype'][$i] ?? ''),
                !empty($data['ruleisregex'][$i])
            );
        }
        return array_filter($errors, fn(string $error): bool => $error !== '');
    }

    /**
     * Find a mistake in a rule.
     *
     * @param string $mode Sandbox mode.
     * @param string $pattern
     * @param string $type Element of config::RULE_TYPES.
     * @param bool $isregex
     * @return string Empty when the rule is fine.
     */
    private static function find_rule_mistake(string $mode, string $pattern, string $type, bool $isregex): string {
        if ($pattern === '') {
            return '';
        }
        if (str_starts_with($type, 'plan') && !config::is_sql($mode)) {
            return get_string('errorruleplan', 'qtype_sandbox');
        }
        return $isregex && !pattern::is_valid($pattern) ? get_string('errorruleregex', 'qtype_sandbox') : '';
    }

    /**
     * Try out a question with the first variants of its variables.
     *
     * @param \qtype_sandbox_question $question Question made from form data.
     * @return string[] Messages by name of the form field, empty when the question works or the server cannot run it.
     */
    public static function find_problems(\qtype_sandbox_question $question): array {
        for ($variant = 1; $variant <= min(self::VARIANTS, $question->get_num_variants()); $variant++) {
            $question->start_attempt(new \question_attempt_step(), $variant);
            $errors = self::find_seed_problems($question);
            $errors = $errors ?: self::find_run_problems($question);
            $errors = $errors ?: self::find_grading_problems($question);
            if ($errors) {
                return $errors;
            }
        }
        return [];
    }

    /**
     * Run the reference solution on the datasets, or only prepare them when there is no solution yet.
     *
     * @param \qtype_sandbox_question $question Question whose variant was chosen.
     * @return array Runs by number of the dataset in the form.
     */
    public static function run_solution(\qtype_sandbox_question $question): array {
        $datasets = self::datasets($question);
        $solution = $question->get_reference_solution();
        $runs = trim($solution) === '' ? explorer::run_seeds($question->sandboxmode, array_values($datasets))
            : executor::run_reference($question->sandboxmode, $solution, array_values($datasets), $question->comparison);
        return array_combine(array_keys($datasets), $runs);
    }

    /**
     * Datasets that are used for grading.
     *
     * @param \qtype_sandbox_question $question
     * @return object[] By number of the dataset in the form.
     */
    public static function datasets(\qtype_sandbox_question $question): array {
        $datasets = array_combine(array_keys($question->datasets), $question->get_datasets());
        // A value can only be found in the visible dataset.
        return $question->expects_value() ? array_slice($datasets, 0, 1, true) : $datasets;
    }

    /**
     * Fixed expected output that gives the result of a run.
     *
     * @param string $mode Sandbox mode.
     * @param array $run
     * @return string Empty when the run cannot be used.
     */
    public static function format_expected(string $mode, array $run): string {
        if ($run['status'] !== sqlite_runner::STATUS_OK || ($run['truncated'] ?? false)) {
            return '';
        }
        if ($mode === config::MODE_CLI_READ) {
            return $run['stdout'];
        }
        $data = $mode === config::MODE_SQL_QUERY ? ['columns' => $run['columns'], 'rows' => $run['rows']] : $run['state'];
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Check the form of virtual filesystems and of fixed expected output.
     *
     * @param \qtype_sandbox_question $question
     * @return string[]
     */
    private static function find_seed_problems(\qtype_sandbox_question $question): array {
        $errors = [];
        foreach (self::datasets($question) as $i => $dataset) {
            $error = config::is_sql($question->sandboxmode) ? '' : self::find_filesystem_problem($dataset->seedpayload);
            if ($error !== '') {
                $errors["datasetseed[$i]"] = $error;
            }
            $fixed = $dataset->expectedoutput;
            $how = $question->comparison['stdoutmode'];
            if ($fixed !== null && fixed_output::parse($question->sandboxmode, $fixed, $how) === null) {
                $errors["datasetexpected[$i]"] = get_string('errorexpected', 'qtype_sandbox');
            }
        }
        return $errors;
    }

    /**
     * Check a virtual filesystem. The runtime ignores entries it does not understand, which would hide typing errors.
     *
     * @param string $seed
     * @return string Empty when it is fine.
     */
    private static function find_filesystem_problem(string $seed): string {
        if (trim($seed) === '') {
            return '';
        }
        $data = json_decode($seed, true);
        if (!is_array($data)) {
            return get_string('errorseedjson', 'qtype_sandbox', json_last_error_msg());
        }
        $files = $data['files'] ?? [];
        if (!is_array($files) || !array_is_list($files) || ($data && array_is_list($data))) {
            return get_string('errorseedfiles', 'qtype_sandbox');
        }
        foreach ($files as $i => $file) {
            $valid = is_array($file) && is_string($file['path'] ?? null) && str_starts_with($file['path'], '/')
                && in_array($file['type'] ?? 'file', ['file', 'dir'], true) && is_string($file['content'] ?? '')
                && is_string($file['mode'] ?? '0644') && preg_match('/^[0-7]{3,4}$/', $file['mode'] ?? '0644');
            if (!$valid) {
                return get_string('errorseedfile', 'qtype_sandbox', $i + 1);
            }
        }
        return '';
    }

    /**
     * Run the reference solution and report what stopped it.
     *
     * @param \qtype_sandbox_question $question
     * @return string[]
     */
    private static function find_run_problems(\qtype_sandbox_question $question): array {
        $errors = [];
        $datasets = self::datasets($question);
        foreach (self::run_solution($question) as $i => $run) {
            if ($run['status'] === sqlite_runner::STATUS_UNAVAILABLE) {
                return [];
            }
            if ($run['status'] !== sqlite_runner::STATUS_OK) {
                $field = $run['stage'] === 'seed' ? "datasetseed[$i]" : 'referencesolution';
                $a = (object)['name' => $datasets[$i]->name, 'problem' => executor::describe($run)];
                $errors[$field] ??= $run['stage'] === 'seed' ? $a->problem : get_string('errordataset', 'qtype_sandbox', $a);
                continue;
            }
            if ($run['truncated'] ?? false) {
                $errors['referencesolution'] ??= get_string('issuetoomanyrows', 'qtype_sandbox', count($run['rows']));
            }
            foreach (array_filter(array_column($run['checks'] ?? [], 'error')) as $error) {
                $errors["datasetassertions[$i]"] ??= get_string('runsqlite', 'qtype_sandbox', (object)['detail' => $error]);
            }
        }
        if (!$errors && self::needs_solution($question)) {
            $errors['referencesolution'] = get_string('errorsolutionmissing', 'qtype_sandbox');
        }
        return $errors;
    }

    /**
     * Whether the question has no solution although a dataset needs one.
     *
     * @param \qtype_sandbox_question $question
     * @return bool
     */
    private static function needs_solution(\qtype_sandbox_question $question): bool {
        return trim($question->get_reference_solution()) === '' && array_filter(
            self::datasets($question),
            fn(object $dataset): bool => $dataset->expectedoutput === null || $dataset->assertions
        );
    }

    /**
     * Grade the reference solution like an answer.
     *
     * @param \qtype_sandbox_question $question
     * @return string[]
     */
    private static function find_grading_problems(\qtype_sandbox_question $question): array {
        if (trim($question->get_reference_solution()) === '') {
            return [];
        }
        $answer = $question->get_correct_response();
        if ($answer === null) {
            return ['referencesolution' => get_string('errornovalue', 'qtype_sandbox')];
        }
        $result = $question->get_grading_result($answer);
        if (!$result->is_graded()) {
            return $result->problem === 'server' ? [] : ['referencesolution' => $result->describe_problem()];
        }
        $errors = [];
        foreach (array_keys(self::datasets($question)) as $number => $i) {
            $outcome = $result->datasets[$number];
            if (!$outcome['passed']) {
                $field = $question->datasets[$i]->expectedoutput === null ? 'referencesolution' : "datasetexpected[$i]";
                $a = (object)['name' => $outcome['name'],
                    'problem' => implode(' ', grading_result::describe_dataset($outcome))];
                $errors[$field] ??= get_string('errornotpassed', 'qtype_sandbox', $a);
            }
        }
        $rules = array_keys($question->rules);
        foreach ($result->rules as $number => $rule) {
            if ($rule['violated']) {
                $errors["rulepattern[{$rules[$number]}]"] = get_string('errorruleviolated', 'qtype_sandbox');
            }
        }
        return $errors;
    }
}
