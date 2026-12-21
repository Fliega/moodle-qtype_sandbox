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
 * Runs SQL jobs for the grader in a separate process.
 *
 * The plugin starts this script itself; it is not meant to be called by hand. It does not load Moodle: it needs neither the
 * configuration nor the database, and a full bootstrap for every graded answer would slow down large exams.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalNotNeeded, moodle.Files.MoodleInternal.MoodleInternalGlobalState

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

spl_autoload_register(function (string $class): void {
    $prefix = 'qtype_sandbox\\';
    if (str_starts_with($class, $prefix)) {
        require(dirname(__DIR__) . '/classes/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php');
    }
});

exit(\qtype_sandbox\runtime\sql\worker_process::serve(STDIN, STDOUT, \qtype_sandbox\local\environment::sqlite_driver()));
