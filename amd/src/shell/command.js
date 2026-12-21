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
 * One running utility: its arguments, input, output chunks and exit status.
 *
 * @module     qtype_sandbox/shell/command
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {substrCount, utf8Chars} from 'qtype_sandbox/shell/util';
import {validUtf8} from 'qtype_sandbox/shell/regex';

export const MAX_LINES = 400000;

/**
 * Standard input of a command, consumed as it is read.
 */
export class Input {
    /**
     * Create an input.
     *
     * @param {string} data
     */
    constructor(data) {
        this.data = data;
        this.pos = 0;
    }

    readAll() {
        const rest = this.data.slice(this.pos);
        this.pos = this.data.length;
        return rest;
    }

    readLine() {
        const end = this.data.indexOf('\n', this.pos);
        if (end === -1) {
            return [this.readAll(), false];
        }
        const line = this.data.slice(this.pos, end);
        this.pos = end + 1;
        return [line, true];
    }
}

/**
 * Append chunks to a list, merging neighbours of the same descriptor.
 *
 * @param {Array} list
 * @param {number} fd
 * @param {string} text
 */
const push = (list, fd, text) => {
    const last = list.length - 1;
    if (last >= 0 && list[last][0] === fd) {
        list[last][1] += text;
    } else {
        list.push([fd, text]);
    }
};

/**
 * Collects the output of several commands in order and enforces the output limit.
 */
export class Output {
    /**
     * Create an empty output.
     */
    constructor() {
        this.chunks = [];
        this.size = 0;
    }

    add(chunks) {
        for (const [fd, text] of chunks) {
            if (text === '') {
                continue;
            }
            this.size += text.length;
            if (this.size > MAX_OUTPUT) {
                throw new LimitError('output limit reached');
            }
            push(this.chunks, fd, text);
        }
    }
}

/**
 * Split text into lines without their newlines.
 *
 * @param {string} text
 * @param {string} separator
 * @returns {string[]}
 */
export const lines = (text, separator = '\n') => {
    if (text === '') {
        return [];
    }
    if (substrCount(text, separator) > MAX_LINES) {
        throw new LimitError('too many lines');
    }
    const list = text.split(separator);
    if (list[list.length - 1] === '') {
        list.pop();
    }
    return list;
};

/**
 * Split a byte string into characters; invalid UTF-8 is replaced first.
 *
 * @param {string} text
 * @returns {string[]}
 */
export const chars = (text) => (text === '' ? [] : utf8Chars(validUtf8(text)));

/**
 * A running utility.
 */
export class Command {
    /**
     * Create a command.
     *
     * @param {object} shell The interpreter.
     * @param {string} name
     * @param {string[]} args
     * @param {Input} stdin
     */
    constructor(shell, name, args, stdin) {
        this.shell = shell;
        this.name = name;
        this.args = args;
        this.stdin = stdin;
        this.fs = shell.fs;
        this.status = 0;
        this.chunks = [];
        this.size = 0;
        this.pulses = 0;
        this.options = new Map();
    }

    out(text) {
        this.emit(1, text);
    }

    error(message, status = 1) {
        this.emit(2, this.name + ': ' + message + '\n');
        this.status = Math.max(this.status, status);
    }

    emit(fd, text) {
        if (text === '') {
            return;
        }
        this.size += text.length;
        if (this.size > MAX_OUTPUT) {
            throw new LimitError('output limit reached');
        }
        push(this.chunks, fd, text);
    }

    pulse() {
        if ((++this.pulses % 256) === 0) {
            this.shell.checkTime();
        }
    }

    option(letter, value) {
        if (!this.options.has(letter)) {
            this.options.set(letter, []);
        }
        this.options.get(letter).push(value);
    }

    /**
     * Parse GNU-style options and leave the operands in args.
     *
     * @param {string} short Accepted letters; a colon after a letter means it takes a value.
     * @param {object} long Long names mapped to a letter.
     * @param {number} status Exit status of a usage error.
     * @param {boolean} permute Whether options may follow operands.
     * @param {boolean} numbers Whether only a letter after the dash makes an option.
     */
    parseOptions(short, long = {}, status = 1, permute = true, numbers = false) { // eslint-disable-line complexity
        const operands = [];
        const args = this.args.slice();
        while (args.length) {
            const arg = args.shift();
            if (arg === '--') {
                operands.push(...args);
                break;
            }
            if (arg === '-' || arg === '' || arg[0] !== '-' || (numbers && !/^-[a-zA-Z-]/.test(arg))) {
                operands.push(arg);
                if (!permute) {
                    operands.push(...args);
                    break;
                }
                continue;
            }
            if (arg.startsWith('--')) {
                const eq = arg.indexOf('=', 2);
                const name = eq === -1 ? arg.slice(2) : arg.slice(2, eq);
                let value = eq === -1 ? null : arg.slice(eq + 1);
                let letter = Object.prototype.hasOwnProperty.call(long, name) ? long[name] : null;
                if (letter === null) {
                    throw new ShellError("unrecognized option '--" + name + "'", status);
                }
                const takesvalue = short.includes(letter + ':') || letter.endsWith(':');
                letter = letter.replace(/:+$/, '');
                if (takesvalue && value === null) {
                    if (!args.length) {
                        throw new ShellError("option '--" + name + "' requires an argument", status);
                    }
                    value = args.shift();
                }
                this.option(letter, value ?? '');
                continue;
            }
            for (let i = 1; i < arg.length; i++) {
                const letter = arg[i];
                const pos = letter === ':' ? -1 : short.indexOf(letter);
                if (pos === -1) {
                    throw new ShellError("invalid option -- '" + letter + "'", status);
                }
                if ((short[pos + 1] ?? '') !== ':') {
                    this.option(letter, '');
                    continue;
                }
                let value = arg.slice(i + 1);
                if (value === '') {
                    if (!args.length) {
                        throw new ShellError("option requires an argument -- '" + letter + "'", status);
                    }
                    value = args.shift();
                }
                this.option(letter, value);
                break;
            }
        }
        this.args = operands;
    }

    has(letters) {
        for (const letter of letters) {
            if (this.options.has(letter)) {
                return true;
            }
        }
        return false;
    }

    value(letter, fallback = null) {
        const values = this.options.get(letter);
        return values ? values[values.length - 1] : fallback;
    }

    values(letter) {
        return this.options.get(letter) ?? [];
    }

    number(letter, fallback, what, status = 1) {
        const value = this.value(letter);
        if (value === null) {
            return fallback;
        }
        if (!/^[+-]?\d{1,9}$/.test(value)) {
            throw new ShellError('invalid ' + what + ": '" + value + "'", status);
        }
        return parseInt(value, 10);
    }

    /**
     * Read a file operand; "-" is standard input.
     *
     * @param {string} file
     * @param {Function} format Error text from name and reason.
     * @param {number} status
     * @returns {string|null} Null after reporting an error.
     */
    read(file, format = null, status = 1) {
        this.shell.checkTime();
        if (file === '-') {
            return this.stdin.readAll();
        }
        try {
            return this.fs.read(this.fs.resolve(file), file);
        } catch (e) {
            if (!(e instanceof ShellError)) {
                throw e;
            }
            const reason = e.message.slice(file.length + 2);
            this.error(format ? format(file, reason) : file + ': ' + reason, status);
            return null;
        }
    }

    readOperands(format = null, status = 1) {
        const contents = [];
        for (const file of this.args.length ? this.args : ['-']) {
            const content = this.read(file, format, status);
            if (content !== null) {
                contents.push([file, content]);
            }
        }
        return contents;
    }

    operandLines() {
        const out = [];
        for (const [, content] of this.readOperands()) {
            for (const line of lines(content)) {
                out.push(line);
            }
        }
        return out;
    }

    needOperands(count, status = 1) {
        const given = this.args.length;
        if (given >= count) {
            return;
        }
        throw new ShellError(given === 0 ? 'missing operand' : "missing operand after '" + this.args[given - 1] + "'", status);
    }
}
