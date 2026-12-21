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

namespace qtype_sandbox\runtime\sql;

/**
 * Runs SQL jobs in a separate PHP process that is killed when the time is over.
 *
 * Input and output go through files in the request directory, which works the same on every platform and cannot block.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class worker_process {
    /** @var float Longest time the process may need to start, in seconds. */
    private const START_LIMIT = 10.0;

    /** @var string PHP memory limit of the process. */
    private const MEMORY_LIMIT = '256M';

    /** @var string First line the worker writes. */
    public const READY = 'ready';

    /**
     * Run jobs one after the other.
     *
     * @param string $php Path to the PHP command line binary.
     * @param array $jobs See sqlite_runner, with the same keys as the returned results.
     * @param float $timelimit Seconds for all jobs together.
     * @param int $maxrows
     * @return array|null Results by job key, or null when the worker did not start.
     */
    public static function run(string $php, array $jobs, float $timelimit, int $maxrows): ?array {
        $dir = make_request_directory();
        file_put_contents($dir . '/in', self::encode(['jobs' => $jobs, 'timelimit' => $timelimit, 'maxrows' => $maxrows]));
        $command = [$php, '-d', 'memory_limit=' . self::MEMORY_LIMIT, '-d', 'display_errors=stderr', '-d', 'html_errors=0',
            // Ends the worker if the web server process dies before it can kill it.
            '-d', 'max_execution_time=' . (int)ceil($timelimit + self::START_LIMIT), dirname(__DIR__, 3) . '/cli/worker.php'];
        $files = [['file', $dir . '/in', 'r'], ['file', $dir . '/out', 'w'], ['file', $dir . '/err', 'w']];
        $process = @proc_open($command, $files, $pipes, $dir, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return null;
        }
        $timedout = self::wait($process, $dir . '/out', $timelimit);
        $lines = explode("\n", (string)file_get_contents($dir . '/out'));
        $errors = trim((string)file_get_contents($dir . '/err'));
        // The last element is empty, or a line that was cut off.
        array_pop($lines);
        if (array_shift($lines) !== self::READY) {
            debugging('The SQL worker did not start: ' . shorten_text($errors, 500), DEBUG_DEVELOPER);
            return null;
        }
        return self::results(array_keys($jobs), $lines, $timedout);
    }

    /**
     * Wait for the end of the process and kill it when the time is over. The time starts when the worker is ready.
     *
     * @param resource $process
     * @param string $outfile
     * @param float $timelimit
     * @return bool Whether the process was killed.
     */
    private static function wait($process, string $outfile, float $timelimit): bool {
        $deadline = hrtime(true) / 1e9 + self::START_LIMIT;
        $ready = false;
        $pause = 1000;
        while (proc_get_status($process)['running']) {
            clearstatcache(true, $outfile);
            if (!$ready && (int)@filesize($outfile) > 0) {
                $ready = true;
                $deadline = hrtime(true) / 1e9 + $timelimit;
            }
            if (hrtime(true) / 1e9 > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                return true;
            }
            usleep($pause);
            $pause = min(20000, $pause * 2);
        }
        proc_close($process);
        return false;
    }

    /**
     * Assign the finished results to the jobs.
     *
     * @param array $keys Job keys in the order in which they ran.
     * @param string[] $lines JSON results.
     * @param bool $timedout
     * @return array
     */
    private static function results(array $keys, array $lines, bool $timedout): array {
        $results = [];
        foreach ($keys as $i => $key) {
            $result = isset($lines[$i]) ? json_decode($lines[$i], true) : null;
            if (!is_array($result)) {
                // A worker that ends early without being killed ran out of memory.
                $result = $timedout ? sqlite_runner::result(sqlite_runner::STATUS_TIMEOUT, 'timeout')
                    : sqlite_runner::result(sqlite_runner::STATUS_LIMIT, 'toolarge');
            }
            $results[$key] = $result;
        }
        return $results;
    }

    /**
     * Encode data on a single line without losing the types of numbers.
     *
     * @param array $data
     * @return string
     */
    private static function encode(array $data): string {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Read the jobs, run them and write the results. Called by cli/worker.php.
     *
     * @param resource $input
     * @param resource $output
     * @param string|null $driver sqlite3, pdo_sqlite or null when this PHP has neither.
     * @return int Exit status.
     */
    public static function serve($input, $output, ?string $driver): int {
        $request = json_decode((string)stream_get_contents($input), true);
        if (!is_array($request) || $driver === null) {
            return 1;
        }
        // This limit holds for the whole process and cannot be raised again, so only the worker sets it.
        connection::open($driver)->fetch_all('PRAGMA hard_heap_limit = 268435456');
        fwrite($output, self::READY . "\n");
        fflush($output);
        $runner = new sqlite_runner($driver, hrtime(true) / 1e9 + $request['timelimit'], $request['maxrows']);
        foreach ($request['jobs'] as $job) {
            fwrite($output, self::encode($runner->run($job)) . "\n");
            fflush($output);
        }
        return 0;
    }
}
