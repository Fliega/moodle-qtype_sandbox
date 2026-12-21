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

use qtype_sandbox\runtime\executor;

/**
 * Outcome of grading one answer.
 *
 * It holds only arrays and scalars, so that it can be cached, and no translated text, because students and teachers may
 * use different languages.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grading_result {
    /**
     * Create a result.
     *
     * @param float|null $fraction Null when the answer could not be graded.
     * @param array $datasets One entry per dataset: name, hidden, weight, score, passed, hint, run (null or the failed run
     *     for executor::describe()), issues (list of ['key' => string, 'a' => array|string|null], for
     *     checks also 'public' with the same keys and without the expected value), expected and actual.
     * @param array $rules One entry per rule: ruletype, pattern, penalty, violated, feedback.
     * @param string $problem Why the answer could not be graded: server, reference, seed or expected; empty otherwise.
     * @param array|null $problemrun The failed run behind the problem, if there is one.
     */
    public function __construct(
        /** @var float|null Fraction of the mark between 0 and 1. */
        public readonly ?float $fraction,
        /** @var array Outcome of each dataset. */
        public readonly array $datasets = [],
        /** @var array Outcome of each rule. */
        public readonly array $rules = [],
        /** @var string Why the answer could not be graded. */
        public readonly string $problem = '',
        /** @var array|null The failed run behind the problem. */
        public readonly ?array $problemrun = null
    ) {
    }

    /**
     * A result for an answer that could not be graded although it may be right.
     *
     * @param string $problem
     * @param array|null $run
     * @return self
     */
    public static function ungradable(string $problem, ?array $run = null): self {
        return new self(null, [], [], $problem, $run === null ? null : self::failure($run));
    }

    /**
     * The part of a run that explains why it failed.
     *
     * @param array $run
     * @return array
     */
    public static function failure(array $run): array {
        return array_intersect_key($run, array_flip(['status', 'reason', 'detail', 'stage', 'statement']));
    }

    /**
     * Whether the answer was graded.
     *
     * @return bool
     */
    public function is_graded(): bool {
        return $this->fraction !== null;
    }

    /**
     * Number of passed datasets and number of datasets.
     *
     * @return int[]
     */
    public function count_passed(): array {
        return [count(array_filter(array_column($this->datasets, 'passed'))), count($this->datasets)];
    }

    /**
     * Violated rules.
     *
     * @return array
     */
    public function violated_rules(): array {
        return array_values(array_filter($this->rules, fn(array $rule): bool => $rule['violated']));
    }

    /**
     * Explain why the answer could not be graded.
     *
     * @return string Plain text for teachers, empty for a graded answer.
     */
    public function describe_problem(): string {
        if ($this->problem === '') {
            return '';
        }
        $detail = $this->problemrun ? executor::describe($this->problemrun) : '';
        return trim(get_string('problem' . $this->problem, 'qtype_sandbox') . ' ' . $detail);
    }

    /**
     * Explain what is wrong with a dataset.
     *
     * @param array $dataset Element of $datasets.
     * @param bool $full Whether the reader may see the values that checks expect.
     * @return string[] Plain texts.
     */
    public static function describe_dataset(array $dataset, bool $full = true): array {
        $texts = $dataset['run'] ? [executor::describe($dataset['run'])] : [];
        foreach ($dataset['issues'] as $issue) {
            $issue = $full ? $issue : ($issue['public'] ?? $issue);
            $a = is_array($issue['a']) ? (object)$issue['a'] : $issue['a'];
            $texts[] = get_string('issue' . $issue['key'], 'qtype_sandbox', $a);
        }
        return $texts;
    }

    /**
     * Data for the cache.
     *
     * @return array
     */
    public function to_array(): array {
        return get_object_vars($this);
    }

    /**
     * Restore a result from the cache.
     *
     * @param array $data
     * @return self
     */
    public static function from_array(array $data): self {
        return new self($data['fraction'], $data['datasets'], $data['rules'], $data['problem'], $data['problemrun']);
    }
}
