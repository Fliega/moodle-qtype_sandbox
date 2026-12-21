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
 * The sed utility.
 *
 * @module     qtype_sandbox/shell/sed
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {lines} from 'qtype_sandbox/shell/command';
import {basename, dirname, normalize} from 'qtype_sandbox/shell/filesystem';
import {parse} from 'qtype_sandbox/shell/sed_parser';
import {octal, quote, rtrim} from 'qtype_sandbox/shell/util';

const strtr = (text, map) => {
    if (!map.size) {
        return text;
    }
    const keys = [...map.keys()].sort((a, b) => b.length - a.length).map(quote);
    return text.replace(new RegExp(keys.join('|'), 'g'), (m) => map.get(m));
};

const L_ESCAPES = {'\\': '\\\\', '\t': '\\t', '\n': '\\n', '\r': '\\r', '\x07': '\\a', '\x08': '\\b', '\f': '\\f', '\x0b': '\\v'};

/**
 * One run of sed.
 */
class Sed {
    /**
     * Create a run.
     *
     * @param {object} cmd
     */
    constructor(cmd) {
        this.cmd = cmd;
        this.program = [];
        this.lines = [];
        this.line = 0;
        this.pattern = '';
        this.hold = '';
        this.newline = '\n';
        this.queue = '';
        this.out = '';
        this.ranges = new Map();
        this.replaced = false;
        this.quit = false;
        this.lastregex = null;
        this.files = new Map();
        this.silent = false;
    }

    execute() { // eslint-disable-line complexity
        const cmd = this.cmd;
        let suffix = null;
        for (let i = 0; i < cmd.args.length; i++) {
            const arg = cmd.args[i];
            if (arg === '--') {
                break;
            }
            const m = /^(-[nErsz]*)i([^]*)$/.exec(arg) || /^(-)-in-place(?:=([^]*))?$/.exec(arg);
            if (m) {
                suffix = m[2] ?? '';
                cmd.args[i] = m[1] === '-' ? '-s' : m[1];
            }
        }
        cmd.parseOptions('nEre:f:su', {quiet: 'n', silent: 'n', 'regexp-extended': 'E', expression: 'e',
            file: 'f', separate: 's'});
        const scripts = cmd.values('e').slice();
        for (const file of cmd.values('f')) {
            const text = cmd.read(file, (name, reason) => "couldn't open file " + name + ': ' + reason);
            if (text === null) {
                return;
            }
            scripts.push(rtrim(text, '\n'));
        }
        if (!cmd.has('ef')) {
            if (!cmd.args.length) {
                throw new ShellError('no script specified');
            }
            scripts.push(cmd.args.shift());
        }
        const script = scripts.join('\n');
        this.silent = cmd.has('n') || script.startsWith('#n\n');
        this.program = parse(script, cmd.has('Er'));
        const inputs = [];
        for (const file of cmd.args.length ? cmd.args : ['-']) {
            const isdir = cmd.fs.isDir(cmd.fs.resolve(file));
            const text = isdir && file !== '-' ? null
                : cmd.read(file, (name, reason) => "can't read " + name + ': ' + reason, 2);
            if (text !== null) {
                inputs.push([file, text]);
            } else if (isdir) {
                cmd.error("couldn't edit " + file + ': not a regular file', suffix === null ? 2 : 4);
            }
        }
        if (suffix === null && !cmd.has('s')) {
            this.process(inputs.map((input) => input[1]));
            cmd.out(this.out);
        } else {
            this.edit(inputs, suffix);
        }
        for (const [path, text] of this.files) {
            cmd.fs.write(path, text, false, path);
        }
    }

    edit(inputs, suffix) {
        for (const [file, text] of inputs) {
            this.out = '';
            this.line = 0;
            this.process([text]);
            if (suffix === null || file === '-') {
                this.cmd.out(this.out);
            } else {
                const path = this.cmd.fs.resolve(file);
                if (suffix !== '') {
                    const backup = suffix.includes('*') ? suffix.split('*').join(basename(path)) : basename(path) + suffix;
                    this.cmd.fs.write(normalize(backup, dirname(path)), text, false, backup);
                }
                this.cmd.fs.write(path, this.out, false, file);
            }
            if (this.quit) {
                return;
            }
        }
    }

    process(texts) {
        this.lines = [];
        for (const text of texts) {
            if (this.lines.length) {
                this.lines[this.lines.length - 1][1] = '\n';
            }
            const list = lines(text);
            list.forEach((line, i) => {
                this.lines.push([line, i < list.length - 1 || text.endsWith('\n') ? '\n' : '']);
            });
        }
        this.lines.reverse();
        while (!this.quit && this.nextLine()) {
            let restart = true;
            let print = true;
            while (restart) {
                [print, restart] = this.runCycle();
                if (restart) {
                    this.flushQueue();
                }
            }
            if (print && !this.silent) {
                this.printLine(this.pattern);
            }
            this.flushQueue();
        }
    }

    nextLine(append = false) {
        const next = this.lines.pop();
        if (next === undefined) {
            return false;
        }
        this.pattern = append ? this.pattern + '\n' + next[0] : next[0];
        this.newline = next[1];
        this.line++;
        return true;
    }

    printLine(text) {
        if (this.out !== '' && !this.out.endsWith('\n')) {
            this.out += '\n';
        }
        this.out += text + this.newline;
        if (this.out.length > MAX_OUTPUT) {
            throw new LimitError('output limit reached');
        }
    }

    flushQueue() {
        if (this.queue !== '') {
            this.out += (this.out !== '' && !this.out.endsWith('\n') ? '\n' : '') + this.queue;
            this.queue = '';
        }
    }

    runCycle() { // eslint-disable-line complexity
        const count = this.program.length;
        this.replaced = false;
        let i = 0;
        while (i < count) {
            this.cmd.pulse();
            const command = this.program[i];
            if (this.selects(i, command) === command.negate) {
                i = command.name === '{' ? command.end : i + 1;
                continue;
            }
            i++;
            switch (command.name) {
                case 'b':
                    i = command.target;
                    break;
                case 't':
                case 'T':
                    i = this.replaced === (command.name === 't') ? command.target : i;
                    this.replaced = false;
                    break;
                case 'd':
                    return [false, false];
                case 'D': {
                    const end = this.pattern.indexOf('\n');
                    if (end === -1) {
                        return [false, false];
                    }
                    this.pattern = this.pattern.slice(end + 1);
                    return [false, true];
                }
                case 'c':
                    if (command.to === null || command.negate || !this.ranges.has(i - 1)) {
                        this.printText(command.text);
                    }
                    return [false, false];
                case 'n':
                    if (!this.lines.length) {
                        return [true, false];
                    }
                    if (!this.silent) {
                        this.printLine(this.pattern);
                    }
                    this.flushQueue();
                    this.nextLine();
                    break;
                case 'N':
                    if (!this.lines.length) {
                        return [true, false];
                    }
                    this.flushQueue();
                    this.nextLine(true);
                    break;
                case 'q':
                case 'Q':
                    this.quit = true;
                    this.cmd.status = Math.max(this.cmd.status, command.code % 256);
                    return [command.name === 'q', false];
                default:
                    this.perform(command);
            }
        }
        return [true, false];
    }

    printText(text) {
        this.out += (this.out !== '' && !this.out.endsWith('\n') ? '\n' : '') + text;
    }

    perform(command) {
        switch (command.name) {
            case 's':
                this.substitute(command);
                break;
            case 'y':
                this.pattern = strtr(this.pattern, command.map);
                break;
            case 'p':
                this.printLine(this.pattern);
                break;
            case 'P':
                this.printText(this.pattern.split('\n')[0] + '\n');
                break;
            case 'a':
                this.queue += command.text;
                break;
            case 'i':
                this.printText(command.text);
                break;
            case 'r':
                try {
                    this.queue += this.cmd.fs.read(this.cmd.fs.resolve(command.file), command.file);
                } catch (e) {
                    if (!(e instanceof ShellError)) {
                        throw e;
                    }
                }
                break;
            case 'w':
                this.writeFile(command.file);
                break;
            case 'g':
                this.pattern = this.hold;
                break;
            case 'G':
                this.pattern += '\n' + this.hold;
                break;
            case 'h':
                this.hold = this.pattern;
                break;
            case 'H':
                this.hold += '\n' + this.pattern;
                break;
            case 'x':
                [this.pattern, this.hold] = [this.hold, this.pattern];
                break;
            case 'z':
                this.pattern = '';
                break;
            case '=':
                this.printText(this.line + '\n');
                break;
            case 'l': {
                // eslint-disable-next-line no-control-regex
                const escaped = this.pattern.replace(/[\\\t\n\r\x07\x08\f\x0b]/g, (c) => L_ESCAPES[c]);
                this.printText(escaped.replace(/[^ -~]/g, (c) => '\\' + octal(c.charCodeAt(0), 3)) + '$\n');
                break;
            }
        }
        if (this.pattern.length + this.hold.length + this.out.length > 2 * MAX_OUTPUT) {
            throw new LimitError('output limit reached');
        }
    }

    writeFile(file) {
        if (file === '/dev/stdout') {
            this.printLine(this.pattern);
            return;
        }
        const path = this.cmd.fs.resolve(file);
        this.files.set(path, (this.files.get(path) ?? '') + this.pattern + '\n');
        if (this.files.get(path).length > MAX_OUTPUT) {
            throw new LimitError('output limit reached');
        }
    }

    substitute(command) {
        const regex = this.regex(command.regex);
        let count;
        [this.pattern, count] = regex.replace(this.pattern, command.replacement, command.which, command.global, true);
        if (count === 0) {
            return;
        }
        this.replaced = true;
        if (command.print) {
            this.printLine(this.pattern);
        }
        if (command.file !== null) {
            this.writeFile(command.file);
        }
    }

    regex(regex) {
        this.lastregex = regex ?? this.lastregex;
        if (this.lastregex === null) {
            throw new ShellError('no previous regular expression');
        }
        return this.lastregex;
    }

    selects(index, command) {
        const {from, to} = command;
        if (from === null) {
            return true;
        }
        if (to === null) {
            return this.matches(from);
        }
        if (this.ranges.has(index)) {
            return this.continueRange(index, to);
        }
        const zero = from[0] === 'line' && from[1] === 0;
        if (zero && this.line === 1) {
            return this.continueRange(index, to);
        }
        if (zero || !this.matches(from)) {
            return false;
        }
        let end = -1;
        if (to[0] === 'line') {
            end = to[1];
        } else if (to[0] === 'plus') {
            end = this.line + to[1];
        } else if (to[0] === 'multiple') {
            end = to[1] > 0 ? Math.ceil(this.line / to[1]) * to[1] : this.line;
        }
        if ((end === -1 && !(to[0] === 'last' && !this.lines.length)) || end > this.line) {
            this.ranges.set(index, end);
        }
        return true;
    }

    continueRange(index, to) {
        const end = this.ranges.get(index) ?? -1;
        if (end !== -1 && this.line > end) {
            this.ranges.delete(index);
            return this.selects(index, this.program[index]);
        }
        this.ranges.set(index, end);
        if (end === -1 ? this.matches(to) : this.line >= end) {
            this.ranges.delete(index);
        }
        return true;
    }

    matches(address) {
        switch (address[0]) {
            case 'line':
                return this.line === address[1];
            case 'last':
                return !this.lines.length;
            case 'step':
                return address[2] === 0 ? this.line === address[1]
                    : this.line >= address[1] && (this.line - address[1]) % address[2] === 0;
        }
        return this.regex(address[1]).test(this.pattern);
    }
}

/**
 * Run sed.
 *
 * @param {object} cmd
 */
export const run = (cmd) => new Sed(cmd).execute();
