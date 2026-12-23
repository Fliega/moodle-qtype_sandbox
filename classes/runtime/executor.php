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

namespace qtype_sandbox\runtime;

use qtype_sandbox\local\config;
use qtype_sandbox\local\environment;
use qtype_sandbox\runtime\shell\filesystem;
use qtype_sandbox\runtime\shell\interpreter;
use qtype_sandbox\runtime\shell\shell_error;
use qtype_sandbox\runtime\sql\sqlite_runner;
use qtype_sandbox\runtime\sql\worker_process;

/**
 * Runs an answer or a reference solution on every dataset of a question.
 *
 * Datasets are the objects of the question instance (seedpayload, extendsprimary, assertions) with variables replaced.
 * The time limit applies to all datasets of one run together.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class executor {
    /** @var string SQL whose result depends on the time or on chance, so that it must not be cached. */
    private const VOLATILE = '/\b(?:random|now|current_(?:date|time|timestamp))\b'
        . '|\b(?:date|time|datetime|julianday|unixepoch)\s*\(\s*\)/i';

    /**
     * Run a student's answer.
     *
     * @param string $mode Sandbox mode.
     * @param string $answer
     * @param object[] $datasets
     * @param array $comparison Normalised comparison settings.
     * @param bool $plan Whether to return the query plan on the visible dataset.
     * @return array Results in the order of the datasets, see sqlite_runner::run() and self::run_shell().
     */
    public static function run_answer(string $mode, string $answer, array $datasets, array $comparison, bool $plan = false): array {
        if (strlen($answer) > config::site_int('maxanswerbytes', 65536, 1, PHP_INT_MAX)) {
            $result = sqlite_runner::result(sqlite_runner::STATUS_LIMIT, 'answertoolong');
            return array_fill_keys(array_keys($datasets), $result);
        }
        return self::run($mode, $answer, $datasets, $comparison, $plan, false);
    }

    /**
     * Run the reference solution. The results are cached, because they are the same for all students.
     *
     * @param string $mode Sandbox mode.
     * @param string $solution
     * @param object[] $datasets
     * @param array $comparison Normalised comparison settings.
     * @return array Results in the order of the datasets.
     */
    public static function run_reference(string $mode, string $solution, array $datasets, array $comparison): array {
        $seeds = array_map(fn(object $dataset): array => [$dataset->seedpayload, $dataset->extendsprimary,
            $dataset->assertions], $datasets);
        $input = serialize([$mode, $solution, $seeds, $comparison, self::cache_salt()]);
        if (self::is_volatile($mode, $input)) {
            return self::run($mode, $solution, $datasets, $comparison, false, true);
        }
        $cache = \cache::make('qtype_sandbox', 'referenceresults');
        $key = sha1($input);
        $results = $cache->get($key);
        if (!is_array($results)) {
            $results = self::run($mode, $solution, $datasets, $comparison, false, true);
            if (array_unique(array_column($results, 'status')) === [sqlite_runner::STATUS_OK]) {
                $cache->set($key, $results);
            }
        }
        return $results;
    }

    /**
     * Whether code can give a different result each time it runs. The shell has no clock and no random numbers.
     *
     * @param string $mode Sandbox mode.
     * @param string $code
     * @return bool
     */
    public static function is_volatile(string $mode, string $code): bool {
        return config::is_sql($mode) && preg_match(self::VOLATILE, $code);
    }

    /**
     * Site settings and versions that influence the result of a run, as part of cache keys.
     *
     * @return array
     */
    public static function cache_salt(): array {
        return [self::limits(), environment::sqlite_version(), get_config('qtype_sandbox', 'version')];
    }

    /**
     * Explain why a run did not succeed.
     *
     * @param array $result
     * @return string Plain text, empty for a successful run.
     */
    public static function describe(array $result): string {
        if ($result['status'] === sqlite_runner::STATUS_OK) {
            return '';
        }
        $a = (object)['detail' => $result['detail'], 'statement' => $result['statement']];
        $key = 'run' . $result['reason'];
        if ($result['reason'] === 'sqlite' && $result['statement'] > 1) {
            $key = 'runsqlitestatement';
        }
        $text = get_string($key, 'qtype_sandbox', $a);
        return $result['stage'] === 'seed' ? get_string('runseed', 'qtype_sandbox', $text) : $text;
    }

    /**
     * Run code on every dataset.
     *
     * @param string $mode
     * @param string $code
     * @param object[] $datasets
     * @param array $comparison
     * @param bool $plan
     * @param bool $trusted Whether the code was written by the author of the question.
     * @return array
     */
    private static function run(
        string $mode,
        string $code,
        array $datasets,
        array $comparison,
        bool $plan,
        bool $trusted
    ): array {
        $results = [];
        $jobs = [];
        $primary = reset($datasets) ?: null;
        $maxbytes = config::site_int('maxseedbytes', 2097152, 1, PHP_INT_MAX);
        $common = ['sql' => $code, 'trusted' => $trusted] + self::job_settings($mode, $comparison, $trusted);
        foreach ($datasets as $key => $dataset) {
            $isprimary = $dataset === $primary;
            $seeds = !$isprimary && $dataset->extendsprimary ? [$primary->seedpayload] : [];
            $seeds[] = $dataset->seedpayload;
            $results[$key] = ['stage' => 'seed'] + sqlite_runner::result(sqlite_runner::STATUS_LIMIT, 'seedtoolarge');
            if (max(array_map('strlen', $seeds)) <= $maxbytes) {
                $jobs[$key] = $common + ['seeds' => $seeds, 'checks' => array_column($dataset->assertions, 'sql'),
                    'plan' => $plan && $isprimary, 'planprobe' => $plan && $isprimary ? $comparison['planprobe'] : ''];
            }
        }
        $done = config::is_sql($mode) ? self::run_sql($jobs) : self::run_shell($jobs);
        return array_replace($results, $done);
    }

    /**
     * Job settings that are the same for all datasets.
     *
     * @param string $mode
     * @param array $comparison
     * @param bool $trusted
     * @return array
     */
    private static function job_settings(string $mode, array $comparison, bool $trusted): array {
        return [
            'readonly' => $mode === config::MODE_SQL_QUERY,
            'state' => $mode === config::MODE_SQL_DML,
            'recursive' => $trusted || $comparison['allowrecursive'],
            'sudo' => $trusted || $comparison['allowsudo'],
        ];
    }

    /**
     * Site limits of a run.
     *
     * @return array [seconds, rows]
     */
    private static function limits(): array {
        return [config::site_int('timelimit', 5, 1, 60), config::site_int('maxresultrows', 5000, 1, 1000000)];
    }

    /**
     * Run SQL jobs in a separate process.
     *
     * Only that process can be stopped while a query runs. When it is not available, the answers are left for manual
     * grading. SQL runs in the web or cron process only when an administrator has chosen that explicitly.
     *
     * @param array $jobs See sqlite_runner.
     * @return array Results by job key.
     */
    private static function run_sql(array $jobs): array {
        global $CFG;

        if (!$jobs) {
            return [];
        }
        [$timelimit, $maxrows] = self::limits();
        $isolation = get_config('qtype_sandbox', 'isolation') ?: 'auto';
        $inprocess = $isolation === 'inprocess';
        if (!$inprocess && environment::can_isolate()) {
            $results = worker_process::run($CFG->pathtophp, $jobs, $timelimit, $maxrows);
            if ($results !== null) {
                return $results;
            }
        }
        $driver = environment::sqlite_driver();
        if (!$inprocess || $driver === null) {
            $reason = $driver === null ? 'nodriver' : 'noprocess';
            return array_map(fn(): array => sqlite_runner::result(sqlite_runner::STATUS_UNAVAILABLE, $reason), $jobs);
        }
        $runner = new sqlite_runner($driver, hrtime(true) / 1e9 + $timelimit, $maxrows);
        return array_map(fn(array $job): array => $runner->run($job), $jobs);
    }

    /**
     * Run shell jobs on virtual filesystems.
     *
     * @param array $jobs
     * @return array Results by job key: status, reason, detail, stage and statement as for SQL, plus stdout, stderr, exit
     *     and state (filesystem snapshot).
     */
    private static function run_shell(array $jobs): array {
        if ($jobs) {
            // The shell stops at its own memory limit, which has to be reached before that of PHP.
            raise_memory_limit(MEMORY_EXTRA);
        }
        $deadline = hrtime(true) / 1e9 + self::limits()[0];
        $results = [];
        foreach ($jobs as $key => $job) {
            $result = ['status' => sqlite_runner::STATUS_OK, 'reason' => '', 'detail' => '', 'stage' => 'answer',
                'statement' => 0, 'stdout' => '', 'stderr' => '', 'exit' => 0, 'state' => null];
            $timeleft = $deadline - hrtime(true) / 1e9;
            if ($timeleft <= 0) {
                $results[$key] = ['status' => sqlite_runner::STATUS_TIMEOUT, 'reason' => 'timeout'] + $result;
                continue;
            }
            try {
                $results[$key] = self::run_shell_job($job, $timeleft, $result);
            } catch (\Throwable $e) {
                // A defect of the emulator must not stop the submission, or the task that closes the attempts of a whole site.
                debugging('The sandbox shell failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
                $results[$key] = ['status' => sqlite_runner::STATUS_UNAVAILABLE, 'reason' => 'internal'] + $result;
            }
        }
        return $results;
    }

    /**
     * Run one shell job.
     *
     * @param array $job
     * @param float $timelimit Seconds.
     * @param array $result Result of a run without output.
     * @return array
     */
    private static function run_shell_job(array $job, float $timelimit, array $result): array {
        try {
            $fs = self::filesystem($job['seeds']);
        } catch (shell_error $e) {
            return ['status' => sqlite_runner::STATUS_ERROR, 'reason' => 'filesystem', 'detail' => $e->getMessage(),
                'stage' => 'seed'] + $result;
        }
        $shell = new interpreter($fs, $timelimit);
        $shell->sudo = $job['sudo'];
        $run = $shell->run($job['sql']);
        // The shell reports its own limits as the last line on standard error.
        if ($run['exit'] === 124 && preg_match('/^sandbox: (.*)\n\z/m', $run['stderr'], $match)) {
            $result['status'] = sqlite_runner::STATUS_LIMIT;
            $result['reason'] = 'shelllimit';
            $result['detail'] = $match[1];
        }
        return ['stdout' => $run['stdout'], 'stderr' => $run['stderr'], 'exit' => $run['exit'],
            'state' => $fs->snapshot()] + $result;
    }

    /**
     * Build a filesystem from the seeds of a dataset.
     *
     * @param string[] $seeds JSON seeds, applied one after the other.
     * @return filesystem
     * @throws shell_error When a seed is not valid.
     */
    private static function filesystem(array $seeds): filesystem {
        $fs = new filesystem();
        foreach ($seeds as $seed) {
            $data = trim($seed) === '' ? [] : json_decode($seed, true);
            if (!is_array($data)) {
                throw new shell_error('invalid JSON');
            }
            $fs->apply_seed($data);
        }
        return $fs;
    }
}
