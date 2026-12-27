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

declare(strict_types=1);

namespace qtype_sandbox\grading;

use qtype_sandbox\local\config;
use qtype_sandbox\runtime\executor;
use qtype_sandbox\runtime\sql\sqlite_runner;

/**
 * Runs an answer on every dataset, compares the results and applies the rules.
 *
 * Results are cached, because the question engine asks for the same grade several times during an attempt and its review.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sandbox_grader implements grader_interface {
    /** @var int Seconds for which a run that hit the time limit is cached. The server may only have been busy. */
    private const TIMEOUT_TTL = 600;

    /** @var object[] Datasets the answer is graded on. */
    private array $datasets;

    /**
     * Create a grader for one variant of a question.
     *
     * @param string $mode Sandbox mode.
     * @param string $method Grading strategy.
     * @param string $solution Reference solution.
     * @param object[] $datasets Datasets of the question instance with variables replaced.
     * @param array $comparison Normalised comparison settings.
     * @param object[] $rules Rules of the question instance.
     */
    public function __construct(
        /** @var string Sandbox mode. */
        private readonly string $mode,
        /** @var string Grading strategy. */
        private readonly string $method,
        /** @var string Reference solution. */
        private readonly string $solution,
        array $datasets,
        /** @var array Normalised comparison settings. */
        private readonly array $comparison,
        /** @var object[] Rules of the question instance. */
        private readonly array $rules
    ) {
        $datasets = array_values($datasets);
        if ($this->expects_value()) {
            // Only the visible dataset can be explored, so a value can only be right for that one.
            $datasets = array_slice($datasets, 0, 1);
        }
        $this->datasets = array_map(function (object $dataset) use ($datasets): object {
            $dataset = clone($dataset);
            if ($this->expects_value()) {
                $dataset->assertions = [];
            } else if (!$dataset->assertions && $dataset->extendsprimary) {
                $dataset->assertions = $datasets[0]->assertions;
            }
            return $dataset;
        }, $datasets);
    }

    /**
     * Whether students submit the value they found instead of a command.
     *
     * @return bool
     */
    private function expects_value(): bool {
        return $this->mode === config::MODE_CLI_READ && $this->comparison['cliresponse'] === 'value';
    }

    /**
     * Grade an answer.
     *
     * @param string $answer
     * @return grading_result
     */
    public function grade(string $answer): grading_result {
        $answer = str_replace(["\r\n", "\r"], "\n", $answer);
        $input = serialize([$this->mode, $this->method, $this->solution, $answer, $this->datasets, $this->comparison,
            $this->rules, executor::cache_salt()]);
        $cache = \cache::make('qtype_sandbox', 'gradingresults');
        $key = sha1($input);
        $cached = $cache->get($key);
        if (is_array($cached) && ($cached['expires'] === 0 || $cached['expires'] > time())) {
            return grading_result::from_array($cached['result']);
        }
        $result = $this->compute($answer);
        if ($result->is_graded() && !executor::is_volatile($this->mode, $input)) {
            $statuses = array_column(array_filter(array_column($result->datasets, 'run')), 'status');
            $timeout = in_array(sqlite_runner::STATUS_TIMEOUT, $statuses, true);
            $cache->set($key, ['expires' => $timeout ? time() + self::TIMEOUT_TTL : 0, 'result' => $result->to_array()]);
        }
        return $result;
    }

    /**
     * Output of the reference solution on the visible dataset, which is the right answer when students submit a value.
     *
     * @return string|null Null when it is not known.
     */
    public function reference_output(): ?string {
        $expected = $this->expected_runs();
        return $expected instanceof grading_result ? null : ($expected[0]['stdout'] ?? null);
    }

    /**
     * Grade an answer that is not in the cache.
     *
     * @param string $answer
     * @return grading_result
     */
    private function compute(string $answer): grading_result {
        $expected = $this->expected_runs();
        if ($expected instanceof grading_result) {
            return $expected;
        }
        $initial = $this->initial_runs();
        foreach ($initial as $run) {
            if ($run['status'] !== sqlite_runner::STATUS_OK) {
                return grading_result::ungradable(self::find_problem($run) ?? 'reference', $run);
            }
        }
        $runs = $this->answer_runs($answer);
        foreach ($runs as $run) {
            $problem = self::find_problem($run);
            if ($problem !== null) {
                return grading_result::ungradable($problem, $run);
            }
        }
        $comparator = new dataset_comparator($this->mode, $this->comparison);
        $outcomes = [];
        foreach ($this->datasets as $i => $dataset) {
            $outcome = ['score' => 0.0, 'passed' => false, 'issues' => [], 'expected' => null, 'actual' => null];
            $ok = $runs[$i]['status'] === sqlite_runner::STATUS_OK;
            if ($ok) {
                $outcome = $comparator->compare($dataset, $expected[$i], $runs[$i], $initial[$i] ?? null);
            }
            $outcomes[] = ['name' => $dataset->name, 'hidden' => $dataset->ishidden, 'weight' => $dataset->weight,
                'hint' => $dataset->hint, 'run' => $ok ? null : grading_result::failure($runs[$i])] + $outcome;
        }
        // An answer above the size limit was not run. Reading it for the rules would take as much memory as running it.
        $toolong = ($runs[0]['reason'] ?? '') === 'answertoolong';
        $rules = $this->expects_value() || $toolong ? []
            : (new rule_checker($this->mode, $answer, $runs[0]['plan'] ?? []))->check($this->rules);
        return new grading_result($this->fraction($outcomes, $rules), $outcomes, $rules);
    }

    /**
     * What the answer should produce on each dataset.
     *
     * @return array|grading_result Runs in the order of the datasets, or the problem that prevents grading.
     */
    private function expected_runs(): array|grading_result {
        $fixed = array_map(fn(object $dataset): ?array => $dataset->expectedoutput === null ? []
            : fixed_output::parse($this->mode, $dataset->expectedoutput, $this->comparison['stdoutmode']), $this->datasets);
        if (in_array(null, $fixed, true)) {
            return grading_result::ungradable('expected');
        }
        // Checks compare with the reference solution even when the output is fixed.
        $needed = array_filter($this->datasets, fn(object $dataset): bool => $dataset->expectedoutput === null
            || $dataset->assertions);
        if (!$this->datasets || ($needed && trim($this->solution) === '')) {
            return grading_result::ungradable('reference');
        }
        $runs = $needed ? executor::run_reference($this->mode, $this->solution, $this->datasets, $this->comparison) : [];
        foreach (array_intersect_key($runs, $needed) as $run) {
            if (!$this->is_usable_reference($run)) {
                return grading_result::ungradable(self::find_problem($run) ?? 'reference', $run);
            }
        }
        return array_map(fn(int $i): array => $fixed[$i] + ($runs[$i] ?? []), array_keys($this->datasets));
    }

    /**
     * Whether answers can be compared with a run of the reference solution.
     *
     * @param array $run
     * @return bool
     */
    private function is_usable_reference(array $run): bool {
        $incomplete = $this->mode === config::MODE_SQL_QUERY && $run['truncated'];
        return $run['status'] === sqlite_runner::STATUS_OK && !$incomplete
            && !array_filter(array_column($run['checks'] ?? [], 'error'));
    }

    /**
     * State of each dataset before the answer, for the datasets whose whole state is compared.
     *
     * @return array Runs by dataset number.
     */
    private function initial_runs(): array {
        $datasets = $this->datasets;
        $compared = array_filter($datasets, fn(object $dataset): bool => !$dataset->assertions);
        if (!$compared || !config::is_state_mode($this->mode)) {
            return [];
        }
        $nothing = config::is_sql($this->mode) ? 'SELECT 1' : ':';
        return array_intersect_key(
            executor::run_reference($this->mode, $nothing, $datasets, $this->comparison),
            $compared
        );
    }

    /**
     * Run the answer on each dataset.
     *
     * @param string $answer
     * @return array
     */
    private function answer_runs(string $answer): array {
        if ($this->expects_value()) {
            return [['status' => sqlite_runner::STATUS_OK, 'stage' => 'answer', 'stdout' => $answer, 'stderr' => '']];
        }
        $plan = (bool)array_filter($this->rules, fn(object $rule): bool => str_starts_with($rule->ruletype, 'plan'));
        return executor::run_answer($this->mode, $answer, $this->datasets, $this->comparison, $plan);
    }

    /**
     * Whether a run failed for a reason that has nothing to do with the code that ran.
     *
     * @param array $run
     * @return string|null server, seed or null.
     */
    private static function find_problem(array $run): ?string {
        if ($run['status'] === sqlite_runner::STATUS_UNAVAILABLE) {
            return 'server';
        }
        // When an earlier dataset used up the time, the next one stops while it is being prepared.
        $failed = !in_array($run['status'], [sqlite_runner::STATUS_OK, sqlite_runner::STATUS_TIMEOUT], true);
        return $failed && $run['stage'] === 'seed' ? 'seed' : null;
    }

    /**
     * Fraction of the mark.
     *
     * @param array $outcomes
     * @param array $rules
     * @return float
     */
    private function fraction(array $outcomes, array $rules): float {
        $weights = array_column($outcomes, 'weight');
        if (array_sum($weights) <= 0) {
            $weights = array_fill(0, count($outcomes), 1.0);
        }
        $violated = array_filter($rules, fn(array $rule): bool => $rule['violated']);
        if ($this->method === config::GRADING_ALL_OR_NOTHING) {
            $failed = array_filter(
                $outcomes,
                fn(array $outcome, int $i): bool => $weights[$i] > 0 && !$outcome['passed'],
                ARRAY_FILTER_USE_BOTH
            );
            return $failed || $violated ? 0.0 : 1.0;
        }
        $score = 0.0;
        foreach ($outcomes as $i => $outcome) {
            $score += $outcome['score'] * $weights[$i];
        }
        return max(0.0, min(1.0, $score / array_sum($weights) - array_sum(array_column($violated, 'penalty'))));
    }
}
