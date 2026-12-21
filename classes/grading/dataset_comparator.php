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

use qtype_sandbox\local\assertions;
use qtype_sandbox\local\config;
use qtype_sandbox\local\pattern;
use qtype_sandbox\runtime\shell\filesystem;

/**
 * Compares the run of an answer on one dataset with the expected outcome.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dataset_comparator {
    /** @var int Rows kept for the review page. */
    private const PREVIEW_ROWS = 50;

    /** @var int Bytes of a text or cell kept for the review page. */
    private const PREVIEW_BYTES = 8192;

    /** @var float Highest score of output that is not right but contains every expected line. */
    private const MAX_PARTIAL = 0.9;

    /** @var table_matcher Compares tables. */
    private readonly table_matcher $matcher;

    /**
     * Create a comparator.
     *
     * @param string $mode Sandbox mode.
     * @param array $settings Normalised comparison settings.
     */
    public function __construct(
        /** @var string Sandbox mode. */
        private readonly string $mode,
        /** @var array Normalised comparison settings. */
        private readonly array $settings
    ) {
        $this->matcher = new table_matcher($settings['floattolerance']);
    }

    /**
     * Compare the runs on one dataset. Both must have ended without an error.
     *
     * The output or final state and each assertion count the same. In the modes that change something, assertions replace the
     * comparison of the whole state.
     *
     * @param object $dataset
     * @param array $expected Run of the reference solution, or fixed expected output in the same form.
     * @param array $actual Run of the answer.
     * @param array|null $initial Run that changes nothing; needed to compare states.
     * @return array score, passed, issues, expected and actual (previews for the review page).
     */
    public function compare(object $dataset, array $expected, array $actual, ?array $initial): array {
        $scores = [];
        $issues = [];
        if (!config::is_state_mode($this->mode) || !$dataset->assertions) {
            [$scores[], $issues] = $this->compare_outcome($expected, $actual, $initial, $dataset->expectedoutput);
        }
        foreach ($dataset->assertions as $i => $assertion) {
            $passed = $assertion['type'] === 'query'
                ? $this->check_query($expected['checks'][$i] ?? null, $actual['checks'][$i] ?? null)
                : $this->check_file($assertion, $expected['state'] ?? [], $actual['state'] ?? []);
            $scores[] = $passed ? 1.0 : 0.0;
            if (!$passed) {
                $issues[] = ['key' => 'check', 'a' => self::describe_assertion($assertion),
                    'public' => self::outline_assertion($assertion, $i + 1)];
            }
        }
        $passed = !$issues && min($scores) >= 1.0;
        $score = $passed ? 1.0 : array_sum($scores) / count($scores);
        return [
            'score' => $passed || $this->settings['partialcredit'] ? $score : 0.0,
            'passed' => $passed,
            'issues' => $issues,
            'expected' => $this->preview($expected),
            'actual' => $this->preview($actual),
        ];
    }

    /**
     * Compare the result table, output or final state.
     *
     * @param array $expected
     * @param array $actual
     * @param array|null $initial
     * @param string|null $fixed Fixed expected output of the dataset.
     * @return array [score, issues]
     */
    private function compare_outcome(array $expected, array $actual, ?array $initial, ?string $fixed): array {
        switch ($this->mode) {
            case config::MODE_SQL_QUERY:
                if ($actual['truncated']) {
                    return [0.0, [['key' => 'toomanyrows', 'a' => (string)count($actual['rows'])]]];
                }
                return $this->matcher->compare($expected, $actual, $this->settings);
            case config::MODE_CLI_READ:
                $how = $this->settings['stdoutmode'];
                // Only an author writes regular expressions. The output of the reference solution is plain text.
                $how = $how === 'regex' && $fixed === null ? 'trim' : $how;
                return $this->compare_output($expected['stdout'], $actual['stdout'], $actual['stderr'] ?? '', $how);
            case config::MODE_SQL_DML:
                return (new state_comparator($this->matcher))->compare_databases(
                    $expected['state'],
                    $actual['state'],
                    $initial['state'] ?? []
                );
            default:
                return (new state_comparator($this->matcher))->compare_filesystems(
                    $expected['state'],
                    $actual['state'],
                    $initial['state'] ?? []
                );
        }
    }

    /**
     * Compare standard output.
     *
     * @param string $expected
     * @param string $actual
     * @param string $errors Standard error, shown when the output is not right.
     * @param string $how Element of config::STDOUT_MODES.
     * @return array [score, issues]
     */
    private function compare_output(string $expected, string $actual, string $errors, string $how): array {
        $issues = [['key' => 'output', 'a' => null]];
        if (trim($errors) !== '') {
            $issues[] = ['key' => 'stderr', 'a' => self::shorten(trim($errors), 500)[0]];
        }
        if ($how === 'regex') {
            return pattern::matches(trim($expected), trim($actual), 'm') ? [1.0, []] : [0.0, $issues];
        }
        [$wanted, $given] = [self::lines($expected, $how), self::lines($actual, $how)];
        if ($how === 'exact' ? $expected === $actual : $wanted === $given) {
            return [1.0, []];
        }
        $rows = fn(array $lines): array => array_map(fn(string $line): array => [$line], $lines);
        $score = $wanted && $given ? $this->matcher->compare_rows($rows($wanted), $rows($given), true)[0] : 0.0;
        return [min(self::MAX_PARTIAL, $score), $issues];
    }

    /**
     * Lines of a text in the form in which they are compared.
     *
     * @param string $text
     * @param string $how Element of config::STDOUT_MODES.
     * @return string[]
     */
    private static function lines(string $text, string $how): array {
        if ($how === 'exact') {
            return explode("\n", $text);
        }
        $lines = explode("\n", trim($text) === '' ? '' : trim(str_replace("\r\n", "\n", $text)));
        $lines = array_map($how === 'set' ? 'trim' : 'rtrim', $lines);
        if ($how === 'ignorecase') {
            return array_map(\core_text::strtolower(...), $lines);
        }
        if ($how === 'set') {
            $lines = array_unique(array_filter($lines, fn(string $line): bool => $line !== ''));
            sort($lines, SORT_STRING);
        }
        return $lines === [''] ? [] : $lines;
    }

    /**
     * Compare the results of a verification query.
     *
     * @param array|null $expected
     * @param array|null $actual
     * @return bool
     */
    private function check_query(?array $expected, ?array $actual): bool {
        if ($expected === null || $actual === null || $actual['error'] !== null) {
            return false;
        }
        $settings = ['strictcolumnnames' => false, 'strictroworder' => true, 'ignoreextracolumns' => false];
        return $expected['truncated'] === $actual['truncated']
            && $this->matcher->compare($expected, $actual, $settings)[0] >= 1.0;
    }

    /**
     * Check one filesystem assertion.
     *
     * @param array $assertion
     * @param array $expected Snapshot after the reference solution.
     * @param array $actual Snapshot after the answer.
     * @return bool
     */
    private function check_file(array $assertion, array $expected, array $actual): bool {
        $path = filesystem::normalize($assertion['path'], '/');
        // The root directory always exists and is not part of a snapshot.
        $root = ['/' => ['type' => 'dir', 'mode' => '0755', 'owner' => 'root', 'group' => 'root']];
        $file = (array_column($actual['files'] ?? [], null, 'path') + $root)[$path] ?? null;
        if ($assertion['type'] === 'missing' || $file === null) {
            return $assertion['type'] === 'missing' && $file === null;
        }
        $content = rtrim($file['content'] ?? '', "\n");
        $value = $assertion['value'] ?? '';
        switch ($assertion['type']) {
            case 'exists':
                return true;
            case 'file':
            case 'dir':
                return $file['type'] === $assertion['type'];
            case 'mode':
                return $file['mode'] === str_pad($value, 4, '0', STR_PAD_LEFT);
            case 'owner':
                return $value === $file['owner'] . (str_contains($value, ':') ? ':' . $file['group'] : '');
        }
        if ($file['type'] !== 'file') {
            return false;
        }
        return match ($assertion['type']) {
            'equals' => $content === rtrim($value, "\n"),
            'contains' => str_contains($content, $value),
            'matches' => pattern::matches($value, $content, 'm') === true,
            'content' => $content === rtrim(
                array_column($expected['files'] ?? [], 'content', 'path')[$path] ?? "\0",
                "\n"
            ),
            default => false,
        };
    }

    /**
     * Name of an assertion for the review page.
     *
     * @param array $assertion
     * @return string
     */
    private static function describe_assertion(array $assertion): string {
        return ($assertion['label'] ?? '') !== '' ? $assertion['label'] : rtrim(assertions::format(json_encode([$assertion])), ';');
    }

    /**
     * Issue for a failed assertion that does not give away what it expects.
     *
     * @param array $assertion
     * @param int $number Number of the assertion in its dataset.
     * @return array key and a
     */
    private static function outline_assertion(array $assertion, int $number): array {
        if (($assertion['label'] ?? '') !== '') {
            return ['key' => 'check', 'a' => $assertion['label']];
        }
        return $assertion['type'] === 'query' ? ['key' => 'checkquery', 'a' => (string)$number]
            : ['key' => 'check', 'a' => $assertion['type'] . ' ' . $assertion['path']];
    }

    /**
     * The part of a run the review page shows. Differences between states are explained by the issues.
     *
     * @param array $run
     * @return array|null type table with columns, rows and total, or type text with text and truncated.
     */
    private function preview(array $run): ?array {
        if ($this->mode === config::MODE_SQL_QUERY) {
            $shorten = fn(mixed $cell): mixed => is_string($cell) ? self::shorten($cell, 500)[0] : (is_array($cell)
                ? array_map(fn(string $value): string => self::shorten($value, 100)[0], $cell) : $cell);
            return [
                'type' => 'table',
                'columns' => $run['columns'],
                'rows' => array_map(
                    fn(array $row): array => array_map($shorten, $row),
                    array_slice($run['rows'], 0, self::PREVIEW_ROWS)
                ),
                'total' => count($run['rows']),
            ];
        }
        if ($this->mode === config::MODE_CLI_READ) {
            [$text, $truncated] = self::shorten($run['stdout'], self::PREVIEW_BYTES);
            return ['type' => 'text', 'text' => $text, 'truncated' => $truncated];
        }
        return null;
    }

    /**
     * Cut a text without breaking a character.
     *
     * @param string $text
     * @param int $bytes
     * @return array [text as valid UTF-8, whether it was cut]
     */
    private static function shorten(string $text, int $bytes): array {
        $short = \core_text::str_max_bytes(fix_utf8($text), $bytes);
        return [$short, strlen($text) > $bytes];
    }
}
