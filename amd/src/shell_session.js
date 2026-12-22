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
 * A terminal session of the browser shell: the virtual filesystem of the seed and the interpreter.
 *
 * @module     qtype_sandbox/shell_session
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {Filesystem} from 'qtype_sandbox/shell/filesystem';
import {BUILTINS, Interpreter} from 'qtype_sandbox/shell/interpreter';
import {names} from 'qtype_sandbox/shell/utilities';
import {fromBytes, toBytes} from 'qtype_sandbox/shell/util';

const bytes = (value) => {
    if (typeof value === 'string') {
        return toBytes(value);
    }
    if (Array.isArray(value)) {
        return value.map(bytes);
    }
    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value).map(([key, item]) => [toBytes(key), bytes(item)]));
    }
    return value;
};

/**
 * Parse a seed: a JSON object, or nothing for an empty home directory.
 *
 * @param {string} text
 * @returns {object}
 */
export const parseSeed = (text) => {
    if (!text || !text.trim()) {
        return {};
    }
    return bytes(JSON.parse(text));
};

/**
 * One shell session.
 */
export default class ShellSession {
    /**
     * Create a session.
     *
     * @param {object} config The workbench configuration: seed, sudo, timelimit.
     */
    constructor(config) {
        this.config = config;
        this.reset();
    }

    reset() {
        this.fs = Filesystem.fromSeed(parseSeed(this.config.seed));
        this.shell = new Interpreter(this.fs, Math.min(5, this.config.timelimit || 2));
        this.shell.sudo = Boolean(this.config.sudo);
    }

    /**
     * Run a command line.
     *
     * @param {string} command
     * @returns {object} {output, exit, clear, cwd} as text.
     */
    run(command) {
        const result = this.shell.run(toBytes(command));
        return {output: fromBytes(result.output), stdout: fromBytes(result.stdout), exit: result.exit, clear: result.clear,
            cwd: fromBytes(result.cwd)};
    }

    /**
     * Standard output of a command run for the interface, which leaves $? as it was.
     *
     * @param {string} command
     * @returns {string|null} Null when the command failed.
     */
    quiet(command) {
        const status = this.shell.status;
        const result = this.shell.run(toBytes(command));
        this.shell.status = status;
        return result.exit === 0 ? fromBytes(result.stdout) : null;
    }

    /**
     * Prompt text.
     *
     * @returns {string}
     */
    prompt() {
        const home = this.fs.home;
        let cwd = this.fs.cwd;
        if (cwd === home || cwd.startsWith(home + '/')) {
            cwd = '~' + cwd.slice(home.length);
        }
        return fromBytes(this.fs.user + '@' + this.fs.hostname + ':' + cwd + '$ ');
    }

    /**
     * Completions of the last word of a line.
     *
     * @param {string} line
     * @returns {string[]}
     */
    complete(line) {
        const words = line.split(/\s+/);
        const word = words[words.length - 1];
        if (words.length === 1) {
            return [...new Set([...BUILTINS, ...names()])].filter((name) => name.startsWith(word)).sort();
        }
        const slash = word.lastIndexOf('/');
        const dir = slash === -1 ? '.' : (word.slice(0, slash) || '/');
        const prefix = word.slice(slash + 1);
        const listing = this.quiet('ls -ap ' + "'" + dir.replace(/'/g, "'\\''") + "'");
        if (listing === null) {
            return [];
        }
        const head = slash === -1 ? '' : word.slice(0, slash + 1);
        return listing.split('\n')
            .filter((name) => name && name !== './' && name !== '../' && name.startsWith(prefix))
            .map((name) => head + name);
    }

    /**
     * Files for the explorer, as ls -la shows them.
     *
     * @returns {string}
     */
    listing() {
        return this.quiet('ls -laR /') ?? '';
    }
}
