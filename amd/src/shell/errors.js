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
 * Errors of the emulated shell.
 *
 * @module     qtype_sandbox/shell/errors
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Error raised by the emulated shell; the message is printed to stderr like a real shell error.
 */
export class ShellError extends Error {
    /**
     * Create an error.
     *
     * @param {string} message
     * @param {number} status Exit status, 0 for the default.
     */
    constructor(message, status = 0) {
        super(message);
        this.status = status;
    }
}

/**
 * Raised when a run exceeds the step, time, size or nesting limits; it always stops the whole run.
 */
export class LimitError extends ShellError {
}

/**
 * Invalid arithmetic in a command line. Unlike other errors it also cancels the commands that follow.
 */
export class ExpansionError extends ShellError {
}

/** @var {number} Largest output of one run in bytes. */
export const MAX_OUTPUT = 2097152;
