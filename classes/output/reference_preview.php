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
use qtype_sandbox\local\author_check;
use qtype_sandbox\local\config;
use qtype_sandbox\local\explorer;
use qtype_sandbox\runtime\executor;
use qtype_sandbox\runtime\sql\sqlite_runner;

/**
 * What the reference solution produces on each dataset, for the author of a question.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reference_preview implements renderable, templatable {
    /** @var int Largest number of rows of a table. */
    private const ROWS = 20;

    /** @var int Largest number of bytes of an output. */
    private const BYTES = 8192;

    /** @var int Largest number of bytes of an expected output that is offered for copying. */
    private const EXPECTED_BYTES = 65536;

    /** @var string Mode in which the runs are shown; without a solution this is the state after the seed. */
    private readonly string $mode;

    /** @var array Runs by number of the dataset in the form. */
    private readonly array $runs;

    /**
     * Run the reference solution on the first variant of a question.
     *
     * @param \qtype_sandbox_question $question Question made from form data.
     */
    public function __construct(
        /** @var \qtype_sandbox_question Question made from form data. */
        private readonly \qtype_sandbox_question $question
    ) {
        $question->start_attempt(new \question_attempt_step(), 1);
        $onlyseeds = trim($question->get_reference_solution()) === '';
        $statemode = config::is_sql($question->sandboxmode) ? config::MODE_SQL_DML : config::MODE_CLI_MUTATE;
        $this->mode = $onlyseeds ? $statemode : $question->sandboxmode;
        $this->runs = author_check::run_solution($question);
    }

    /**
     * Texts for the field with the fixed expected output.
     *
     * With variables the output is different for each student, so there is nothing to offer.
     *
     * @return string[] By number of the dataset in the form.
     */
    public function get_expected(): array {
        if ($this->question->get_num_variants() > 1 || $this->mode !== $this->question->sandboxmode) {
            return array_fill_keys(array_keys($this->runs), '');
        }
        return array_map(fn(array $run): string => author_check::format_expected($this->mode, $run), $this->runs);
    }

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $expected = $this->get_expected();
        $datasets = [];
        foreach (author_check::datasets($this->question) as $i => $dataset) {
            $run = $this->runs[$i];
            $ok = $run['status'] === sqlite_runner::STATUS_OK;
            $offer = strlen($expected[$i]) <= self::EXPECTED_BYTES ? $expected[$i] : '';
            $datasets[] = [
                'name' => $dataset->name,
                'hidden' => $dataset->ishidden,
                'ok' => $ok,
                'problem' => executor::describe($run),
                'expected' => $offer,
                'id' => 'qsb-reference-' . $i,
            ] + ($ok ? $this->export_run($run, 'qsb-reference-' . $i) : []);
        }
        return [
            'datasets' => $datasets,
            'variant' => $this->question->get_num_variants() > 1 ? get_string('previewvariant', 'qtype_sandbox') : '',
        ];
    }

    /**
     * Data of a run that ended without an error.
     *
     * @param array $run
     * @param string $id
     * @return array
     */
    private function export_run(array $run, string $id): array {
        if ($this->mode === config::MODE_SQL_QUERY) {
            $rows = array_slice($run['rows'], 0, self::ROWS);
            return ['table' => result_view::table($run['columns'], $rows, count($run['rows']))];
        }
        if ($this->mode === config::MODE_CLI_READ) {
            $text = \core_text::str_max_bytes(fix_utf8($run['stdout']), self::BYTES);
            return ['text' => result_view::text($text, strlen($run['stdout']) > self::BYTES), 'stderr' => trim($run['stderr'])];
        }
        return ['explorer' => result_view::explorer(explorer::describe_state($run['state']), $id),
            'stderr' => trim($run['stderr'] ?? '')];
    }
}
