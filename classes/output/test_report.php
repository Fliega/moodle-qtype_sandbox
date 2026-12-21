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

namespace qtype_sandbox\output;

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use qtype_sandbox\grading\grading_result;
use qtype_sandbox\grading\table_matcher;
use qtype_sandbox\local\config;

/**
 * Outcome of an answer on every dataset, with the differences from the expected result.
 *
 * Students see hidden datasets only by name, unless the author chose to reveal them, and expected results only when the right
 * answer may be shown.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class test_report implements renderable, templatable {
    /**
     * Create a report.
     *
     * @param \qtype_sandbox_question $question
     * @param grading_result $result Result of an answer that was graded.
     * @param bool $showexpected Whether the reader may see the right answer.
     * @param bool $isteacher Whether the reader may see everything about hidden datasets.
     * @param string $suggestion Suggested mark for a teacher who grades manually.
     */
    public function __construct(
        /** @var \qtype_sandbox_question Question the answer belongs to. */
        private readonly \qtype_sandbox_question $question,
        /** @var grading_result Result of the answer. */
        private readonly grading_result $result,
        /** @var bool Whether the reader may see the right answer. */
        private readonly bool $showexpected,
        /** @var bool Whether the reader may see everything about hidden datasets. */
        private readonly bool $isteacher = false,
        /** @var string Suggested mark. */
        private readonly string $suggestion = ''
    ) {
    }

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        [$passed, $total] = $this->result->count_passed();
        return [
            'heading' => get_string($this->isteacher ? 'reportheadingteacher' : 'reportheading', 'qtype_sandbox'),
            'summary' => get_string('reportsummary', 'qtype_sandbox', (object)['passed' => $passed, 'total' => $total]),
            'allpassed' => $passed === $total,
            'suggestion' => $this->suggestion,
            'tests' => array_map($this->export_test(...), $this->result->datasets, array_keys($this->result->datasets)),
            'rules' => array_map($this->export_rule(...), $this->result->violated_rules()),
            'hasrules' => (bool)$this->result->violated_rules(),
        ];
    }

    /**
     * Data of one dataset.
     *
     * @param array $dataset
     * @param int $index
     * @return array
     */
    private function export_test(array $dataset, int $index): array {
        $concealed = $dataset['hidden'] && !$this->question->ui['revealhidden'];
        $details = !$concealed || $this->isteacher;
        $test = [
            'number' => $index + 1,
            'name' => $dataset['name'],
            'passed' => $dataset['passed'],
            'hidden' => $dataset['hidden'],
            'concealed' => $concealed && $this->isteacher,
            'hint' => $dataset['passed'] ? '' : $dataset['hint'],
            'issues' => $details ? grading_result::describe_dataset($dataset, $this->showexpected) : [],
            'results' => [],
        ];
        if ($details && !$dataset['passed']) {
            $test['results'] = $this->export_results($dataset);
        }
        $test['hasresults'] = (bool)$test['results'];
        return $test;
    }

    /**
     * The result of the answer and, if allowed, the expected one.
     *
     * @param array $dataset
     * @return array
     */
    private function export_results(array $dataset): array {
        [$expected, $actual] = [$dataset['expected'], $dataset['actual']];
        if ($actual === null) {
            return [];
        }
        // Marks in the student's own result would show which guesses are right, so they come with the expected result.
        [$missing, $wrong] = $this->showexpected && $expected ? $this->find_differences($dataset) : [[], []];
        $results = [self::export_result('actualresult', $actual, $wrong)];
        if ($this->showexpected && $expected) {
            $results[] = self::export_result($this->is_pattern() ? 'expectedpattern' : 'expectedresult', $expected, $missing);
        }
        return $results;
    }

    /**
     * Data of a result table or output.
     *
     * @param string $label
     * @param array $preview See dataset_comparator.
     * @param int[] $marked
     * @return array
     */
    private static function export_result(string $label, array $preview, array $marked): array {
        $istable = $preview['type'] === 'table';
        return [
            'label' => get_string($label, 'qtype_sandbox'),
            'table' => $istable ? result_view::table($preview['columns'], $preview['rows'], $preview['total'], $marked) : false,
            'text' => $istable ? false : result_view::text($preview['text'], $preview['truncated'], $marked),
        ];
    }

    /**
     * Whether the expected output is a regular expression.
     *
     * @return bool
     */
    private function is_pattern(): bool {
        return $this->question->sandboxmode === config::MODE_CLI_READ && $this->question->comparison['stdoutmode'] === 'regex';
    }

    /**
     * Find the rows or lines that have no partner in the other result.
     *
     * Nothing is marked when only a part of a result is known or the columns do not correspond.
     *
     * @param array $dataset
     * @return array [numbers of expected rows, numbers of actual rows]
     */
    private function find_differences(array $dataset): array {
        [$expected, $actual] = [$dataset['expected'], $dataset['actual']];
        if ($actual['type'] === 'table') {
            $complete = count($expected['rows']) === $expected['total'] && count($actual['rows']) === $actual['total'];
            $aligned = count($expected['columns']) === count($actual['columns'])
                && !in_array('columnorder', array_column($dataset['issues'], 'key'), true);
            [$wanted, $given] = [$expected['rows'], $actual['rows']];
        } else {
            $complete = !$expected['truncated'] && !$actual['truncated'];
            $aligned = !$this->is_pattern();
            $rows = fn(string $text): array => array_map(
                fn(string $line): array => [$this->normalise_line($line)],
                result_view::lines($text)
            );
            [$wanted, $given] = [$rows($expected['text']), $rows($actual['text'])];
        }
        if (!$complete || !$aligned) {
            return [[], []];
        }
        $pairs = (new table_matcher($this->question->comparison['floattolerance']))->pair($wanted, $given);
        return [
            array_values(array_diff(array_keys($wanted), array_keys($pairs))),
            array_values(array_diff(array_keys($given), $pairs)),
        ];
    }

    /**
     * A line of output without the differences that do not count.
     *
     * @param string $line
     * @return string
     */
    private function normalise_line(string $line): string {
        return match ($this->question->comparison['stdoutmode']) {
            'exact' => $line,
            'ignorecase' => \core_text::strtolower(rtrim($line)),
            'set' => trim($line),
            default => rtrim($line),
        };
    }

    /**
     * Data of a violated rule.
     *
     * @param array $rule
     * @return array
     */
    private function export_rule(array $rule): array {
        $text = $rule['feedback'];
        if ($text === '') {
            $text = get_string('ruleviolated_' . $rule['ruletype'], 'qtype_sandbox', $rule['pattern']);
        }
        $penalty = $this->question->gradingmethod === config::GRADING_ALL_OR_NOTHING ? 0 : $rule['penalty'];
        return [
            'text' => $text,
            'penalty' => $penalty > 0 ? get_string('penaltyoption', 'qtype_sandbox', format_float(100 * $penalty, 3, true, true))
                : '',
        ];
    }
}
