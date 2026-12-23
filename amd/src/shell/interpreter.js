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
 * Executes parsed shell scripts against a virtual filesystem.
 *
 * @module     qtype_sandbox/shell/interpreter
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

//
// Mirrors classes/runtime/shell/interpreter.php line by line: the same step budget, output cap, expansion
// rules and messages, so the browser terminal shows what the server-side replay grades.
import {ExpansionError, LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {Command, Input, Output} from 'qtype_sandbox/shell/command';
import {escapes, sprintf} from 'qtype_sandbox/shell/format';
import {normalize} from 'qtype_sandbox/shell/filesystem';
import {parse, quoted} from 'qtype_sandbox/shell/parser';
import {evaluate} from 'qtype_sandbox/shell/arithmetic';
import {globMatch} from 'qtype_sandbox/shell/glob';
import * as utilities from 'qtype_sandbox/shell/utilities';
import {rtrim, split, strPad, toBigInt, toInt, trim, wordwrap} from 'qtype_sandbox/shell/util';

export const MAX_STEPS = 20000;
export const MAX_DEPTH = 16;
export const MAX_FIELDS = 100000;
export const BUILTINS = ['cd', 'pwd', 'echo', 'printf', 'export', 'unset', 'true', 'false', 'test', '[', 'exit',
    'sh', 'bash', 'source', '.', 'clear', 'history', 'help', 'whoami', 'id', 'hostname', 'sudo', 'env', 'which',
    'type', 'read', ':', 'break', 'continue', 'shift', 'sleep'];

const now = () => (typeof performance === 'undefined' ? Date.now() : performance.now()) / 1000;

const stream = (chunks, fd) => chunks.filter((c) => c[0] === fd).map((c) => c[1]).join('');

const blankPart = (ifs) => ifs.replace(/[^ \t\n]/g, '');

const quoteClass = (text) => text.replace(/[\\\]^-]/g, '\\$&');

const sortStrings = (list) => list.sort((a, b) => (a < b ? -1 : (a > b ? 1 : 0))); // eslint-disable-line no-nested-ternary

const testInteger = (text) => {
    if (!/^[ \t\n\v\f\r]*[+-]?\d+[ \t\n\v\f\r]*$/.test(text)) {
        throw new ShellError(text + ': integer expression expected');
    }
    return toBigInt(text);
};

/**
 * Help text listing the available commands.
 *
 * @returns {string}
 */
export const helpText = () => {
    const commands = sortStrings([...new Set([...BUILTINS, ...utilities.names()])]);
    return 'Available commands:\n' + wordwrap(commands.join(' '), 72) + '\n'
        + 'Pipes (|), redirections (> >> < 2> 2>&1), && || ; and if/for/while are supported.\n';
};

const braceRange = (range) => {
    let m = /^([a-zA-Z])\.\.([a-zA-Z])$/.exec(range);
    if (m) {
        const from = m[1].charCodeAt(0);
        const to = m[2].charCodeAt(0);
        const out = [];
        for (let c = from; from <= to ? c <= to : c >= to; c += from <= to ? 1 : -1) {
            out.push(String.fromCharCode(c));
        }
        return out;
    }
    m = /^(-?\d{1,9})\.\.(-?\d{1,9})(?:\.\.-?(\d{1,9}))?$/.exec(range);
    if (!m) {
        return null;
    }
    const from = parseInt(m[1], 10);
    const to = parseInt(m[2], 10);
    const step = Math.max(1, parseInt(m[3] ?? '1', 10));
    if (Math.abs(to - from) / step > MAX_STEPS) {
        throw new LimitError('brace expansion is too long');
    }
    const padded = /^-?0\d/.test(m[1]) || /^-?0\d/.test(m[2]);
    const width = padded ? Math.max(m[1].length, m[2].length) : 0;
    const values = [];
    for (let i = from; from <= to ? i <= to : i >= to; i += from <= to ? step : -step) {
        values.push(i < 0 ? '-' + strPad(String(-i), width - 1, '0', true) : strPad(String(i), width, '0', true));
    }
    return values;
};

const braceOptions = (text, check) => {
    for (let start = text.indexOf('{'); start !== -1; start = text.indexOf('{', start + 1)) {
        check();
        let depth = 0;
        let options = [''];
        for (let i = start; i < text.length; i++) {
            const c = text[i];
            depth += c === '{' ? 1 : (c === '}' ? -1 : 0); // eslint-disable-line no-nested-ternary
            if (depth === 0) {
                options = options.length > 1 ? options : braceRange(options[0]);
                if (options !== null) {
                    return [start, i + 1, options];
                }
                break;
            }
            if (c === ',' && depth === 1) {
                options.push('');
            } else if (i > start) {
                options[options.length - 1] += c;
            }
        }
    }
    return [0, 0, null];
};

const globEscape = (text) => text.replace(/([*?[\]\\])/g, '\\$1');

/**
 * The interpreter.
 */
export class Interpreter {
    /**
     * Create an interpreter.
     *
     * @param {object} fs Filesystem.
     * @param {number} timelimit Seconds per run.
     */
    constructor(fs, timelimit = 2.0) {
        this.fs = fs;
        this.timelimit = timelimit;
        this.vars = new Map();
        this.exported = new Set();
        this.substituted = false;
        this.pending = '';
        this.positional = [];
        this.status = 0;
        this.steps = 0;
        this.deadline = 0;
        this.depth = 0;
        this.sudo = false;
        this.clear = false;
        this.exiting = false;
        this.jump = 0;
        this.continue = false;
        this.scriptname = 'bash';
    }

    /**
     * Run a script (byte string) and collect its output.
     *
     * @param {string} script
     * @returns {object} stdout, stderr, output, exit, clear, cwd
     */
    run(script) {
        this.deadline = now() + this.timelimit;
        this.steps = 0;
        this.clear = false;
        this.exiting = false;
        this.jump = 0;
        this.depth = 0;
        this.pending = '';
        let chunks = [];
        try {
            chunks = this.execList(parse(script), new Input(''));
        } catch (e) {
            if (e instanceof LimitError) {
                chunks.push([2, 'sandbox: ' + e.message + '\n']);
                this.status = 124;
            } else if (e instanceof ShellError) {
                chunks.push([2, 'bash: ' + e.message + '\n']);
                this.status = 2;
            } else if (e instanceof RangeError) {
                chunks.push([2, 'sandbox: memory limit reached\n']);
                this.status = 124;
            } else {
                throw e;
            }
        }
        chunks.push([2, this.pending]);
        return {stdout: stream(chunks, 1), stderr: stream(chunks, 2), output: chunks.map((c) => c[1]).join(''),
            exit: this.status, clear: this.clear, cwd: this.fs.cwd};
    }

    tick() {
        this.steps++;
        if (this.steps > MAX_STEPS) {
            throw new LimitError('execution limit reached (too many commands)');
        }
        this.checkTime();
    }

    checkTime() {
        if (now() > this.deadline) {
            throw new LimitError('execution time limit reached');
        }
    }

    execList(list, stdin) {
        const output = new Output();
        for (const item of list.items) {
            if (this.exiting || this.jump > 0) {
                break;
            }
            output.add(this.execAndOr(item, stdin));
        }
        return output.chunks;
    }

    execAndOr(node, stdin) {
        const chunks = this.execPipeline(node.first, stdin);
        for (const [op, pipeline] of node.rest) {
            if (this.exiting || this.jump > 0) {
                break;
            }
            if ((op === '&&' && this.status === 0) || (op === '||' && this.status !== 0)) {
                chunks.push(...this.execPipeline(pipeline, stdin));
            }
        }
        return chunks;
    }

    execPipeline(node, stdin) {
        let chunks = [];
        const count = node.commands.length;
        if (count === 1) {
            chunks = this.execCommand(node.commands[0], stdin);
        } else {
            let data = stdin;
            for (let i = 0; i < count; i++) {
                const input = data;
                const result = this.inSubshell(() => this.execCommand(node.commands[i], input));
                if (i === count - 1) {
                    chunks.push(...result);
                    break;
                }
                data = new Input(stream(result, 1));
                chunks.push(...result.filter((chunk) => chunk[0] === 2));
            }
        }
        if (node.negate) {
            this.status = this.status === 0 ? 1 : 0;
        }
        return chunks;
    }

    inSubshell(run) {
        const saved = [new Map(this.vars), new Set(this.exported), this.fs.cwd, this.positional, this.scriptname];
        try {
            return run();
        } finally {
            [this.vars, this.exported, this.fs.cwd, this.positional, this.scriptname] = saved;
            this.exiting = false;
            this.jump = 0;
        }
    }

    inProcess(run) {
        return this.inSubshell(() => {
            this.vars = new Map([...this.vars].filter(([name]) => this.exported.has(name)));
            return run();
        });
    }

    loopStops() {
        if (this.exiting) {
            return true;
        }
        if (this.jump === 0) {
            return false;
        }
        this.jump--;
        return this.jump > 0 || !this.continue;
    }

    execCommand(node, stdin) {
        this.tick();
        try {
            if (node.type === 'simple') {
                return this.execSimple(node, stdin);
            }
            return this.withRedirects(node.redirects, stdin, (input) => this.execCompound(node, input));
        } catch (e) {
            if (e instanceof LimitError || !(e instanceof ShellError)) {
                throw e;
            }
            this.status = 1;
            this.exiting = this.exiting || e instanceof ExpansionError;
            return [[2, 'bash: ' + e.message + '\n']];
        }
    }

    execCompound(node, stdin) {
        const output = new Output();
        switch (node.type) {
            case 'if':
                for (const [cond, body] of node.branches) {
                    output.add(this.execList(cond, stdin));
                    if (this.status === 0) {
                        output.add(this.execList(body, stdin));
                        return output.chunks;
                    }
                }
                if (node.else !== null) {
                    output.add(this.execList(node.else, stdin));
                    return output.chunks;
                }
                this.status = 0;
                return output.chunks;
            case 'for': {
                let items = [];
                if (node.words === null) {
                    items = this.positional;
                } else {
                    for (const word of node.words) {
                        items.push(...this.expandWord(word));
                    }
                }
                this.status = 0;
                for (const item of items) {
                    this.tick();
                    this.vars.set(node.var, item);
                    output.add(this.execList(node.body, stdin));
                    if (this.loopStops()) {
                        break;
                    }
                }
                return output.chunks;
            }
            case 'while': {
                let last = 0;
                for (;;) {
                    this.tick();
                    output.add(this.execList(node.cond, stdin));
                    if (this.exiting) {
                        return output.chunks;
                    }
                    const ok = this.status === 0;
                    if (node.until ? ok : !ok) {
                        break;
                    }
                    output.add(this.execList(node.body, stdin));
                    last = this.status;
                    if (this.loopStops()) {
                        break;
                    }
                }
                this.status = last;
                return output.chunks;
            }
            case 'group':
                return this.execList(node.body, stdin);
            case 'subshell':
                return this.inSubshell(() => this.execList(node.body, stdin));
        }
        return [];
    }

    execSimple(node, stdin) {
        const argv = [];
        for (const word of node.words) {
            argv.push(...this.expandWord(word));
        }
        if (!argv.length) {
            this.substituted = false;
            for (const assign of node.assigns) {
                this.vars.set(assign.name, this.expandString(assign.value));
            }
            this.status = this.substituted ? this.status : 0;
            if (node.redirects.length) {
                return this.withRedirects(node.redirects, stdin, () => []);
            }
            return [];
        }
        const saved = new Map();
        for (const assign of node.assigns) {
            const value = this.expandString(assign.value);
            if (!saved.has(assign.name)) {
                saved.set(assign.name, [this.vars.has(assign.name) ? this.vars.get(assign.name) : null,
                    this.exported.has(assign.name)]);
            }
            this.vars.set(assign.name, value);
            this.exported.add(assign.name);
        }
        try {
            const errors = this.pending;
            this.pending = '';
            const chunks = this.withRedirects(node.redirects, stdin, (input) => this.invoke(argv, input));
            return errors === '' ? chunks : [[2, errors], ...chunks];
        } finally {
            for (const [name, [value, exported]] of saved) {
                if (!exported) {
                    this.exported.delete(name);
                }
                if (value === null) {
                    this.vars.delete(name);
                } else {
                    this.vars.set(name, value);
                }
            }
        }
    }

    withRedirects(redirects, stdin, run) {
        const targets = {'1': 1, '2': 2};
        for (const redirect of redirects) {
            const op = redirect.op;
            if (op === '2>&1') {
                targets[2] = targets[1];
                continue;
            }
            if (op === '>&2') {
                targets[1] = targets[2];
                continue;
            }
            if (op === '<<<') {
                stdin = new Input(this.expandString(redirect.target) + '\n');
                continue;
            }
            const words = this.expandWord(redirect.target);
            if (words.length !== 1) {
                throw new ShellError(this.displayWord(redirect.target) + ': ambiguous redirect');
            }
            const target = words[0];
            const path = this.fs.resolve(target);
            if (op === '<') {
                stdin = new Input(this.fs.read(path, target));
                continue;
            }
            this.fs.write(path, '', op.endsWith('>>'), target);
            if (op[0] !== '2') {
                targets[1] = path;
            }
            if (op[0] !== '>') {
                targets[2] = path;
            }
        }
        const chunks = run(stdin);
        if (targets[1] === 1 && targets[2] === 2) {
            return chunks;
        }
        const kept = [];
        const files = new Map();
        for (const [fd, text] of chunks) {
            const target = targets[fd];
            if (typeof target === 'number') {
                kept.push([target, text]);
            } else {
                files.set(target, (files.get(target) ?? '') + text);
            }
        }
        for (const [path, text] of files) {
            this.fs.append(path, text);
        }
        return kept;
    }

    /**
     * Run a command by name: builtin, utility or script file.
     *
     * @param {string[]} argv
     * @param {Input} stdin
     * @returns {Array} Chunks.
     */
    invoke(argv, stdin) {
        const name = argv[0];
        const args = argv.slice(1);
        let command = null;
        let result;
        try {
            if (BUILTINS.includes(name)) {
                result = this.builtin(name, args, stdin);
            } else if (utilities.has(name)) {
                command = new Command(this, name, args, stdin);
                utilities.run(command);
                result = command.chunks;
                this.status = command.status;
            } else if (name.includes('/')) {
                result = this.inProcess(() => this.runFile(name, args, true, stdin));
            } else {
                result = [[2, name + ': command not found\n']];
                this.status = 127;
            }
        } catch (e) {
            if (e instanceof LimitError || !(e instanceof ShellError)) {
                throw e;
            }
            result = command ? command.chunks.slice() : [];
            result.push([2, name + ': ' + e.message + '\n']);
            this.status = e.status || 1;
        }
        const output = new Output();
        output.add(result);
        return output.chunks;
    }

    call(argv) {
        return this.nested(() => this.invoke(argv, new Input('')));
    }

    evaluate(script, stdin) {
        return this.nested(() => this.execList(parse(script), stdin));
    }

    nested(run) {
        if (this.depth >= MAX_DEPTH) {
            throw new LimitError('maximum nesting depth reached');
        }
        this.tick();
        this.depth++;
        let chunks;
        try {
            chunks = this.inSubshell(run);
        } finally {
            this.depth--;
        }
        return [chunks, this.status];
    }

    builtin(name, args, stdin) {
        if (['sh', 'bash', 'source', '.'].includes(name)) {
            const shell = name === 'sh' || name === 'bash';
            if (!args.length) {
                if (shell) {
                    return this.inProcess(() => this.runScriptText(stdin.readAll(), 'bash', [], stdin));
                }
                this.status = 2;
                return [[2, name + ': filename argument required\n']];
            }
            if (shell && args[0] === '-c') {
                return this.inProcess(() => this.runScriptText(args[1] ?? '', args[2] ?? 'bash', args.slice(3), stdin));
            }
            const run = () => this.runFile(args[0], args.slice(1), false, stdin);
            return shell ? this.inProcess(run) : run();
        }
        if (name === 'sudo') {
            if (!args.length) {
                this.status = 1;
                return [[2, 'usage: sudo command\n']];
            }
            if (!this.sudo) {
                this.status = 1;
                return [[2, this.fs.user + ' is not in the sudoers file.\n']];
            }
            const user = this.fs.user;
            const groups = this.fs.groups;
            this.fs.user = 'root';
            this.fs.groups = ['root'];
            try {
                return this.invoke(args, stdin);
            } finally {
                this.fs.user = user;
                this.fs.groups = groups;
            }
        }
        const [out, err, code] = this.simpleBuiltin(name, args, stdin);
        this.status = code;
        return [[2, err], [1, out]];
    }

    cd(args) {
        let target = args[0] ?? this.fs.home;
        if (target === '-') {
            target = this.vars.get('OLDPWD') ?? this.fs.cwd;
        }
        const path = this.fs.resolve(target);
        const node = this.fs.get(path);
        if (node === null) {
            return ['', 'cd: ' + target + ': No such file or directory\n', 1];
        }
        if (node.type !== 'dir') {
            return ['', 'cd: ' + target + ': Not a directory\n', 1];
        }
        if (!this.fs.can(node, 'x')) {
            return ['', 'cd: ' + target + ': Permission denied\n', 1];
        }
        this.vars.set('OLDPWD', this.fs.cwd);
        this.fs.cwd = path;
        return [(args[0] ?? '') === '-' ? path + '\n' : '', '', 0];
    }

    echo(args) {
        let newline = true;
        let useescapes = false;
        args = args.slice();
        while (args.length && /^-[neE]+$/.test(args[0])) {
            const flag = args.shift();
            newline = newline && !flag.includes('n');
            if (flag.includes('e')) {
                useescapes = true;
            }
            if (flag.includes('E')) {
                useescapes = false;
            }
        }
        let text = args.join(' ');
        if (useescapes) {
            let stopped;
            [text, stopped] = escapes(text, true);
            if (stopped) {
                return [text, '', 0];
            }
        }
        return [text + (newline ? '\n' : ''), '', 0];
    }

    printf(args) {
        args = args.slice();
        if ((args[0] ?? '') === '--') {
            args.shift();
        }
        if (!args.length) {
            return ['', 'printf: usage: printf format [arguments]\n', 2];
        }
        const [fmt] = escapes(args.shift(), false);
        const invalid = [];
        const text = sprintf(fmt, args, true, invalid);
        return [text, invalid.map((arg) => 'printf: ' + arg + ': invalid number\n').join(''), invalid.length ? 1 : 0];
    }

    simpleBuiltin(name, args, stdin) { // eslint-disable-line complexity
        switch (name) {
            case 'cd':
                return this.cd(args);
            case 'pwd':
                return [this.fs.cwd + '\n', '', 0];
            case 'echo':
                return this.echo(args);
            case 'printf':
                return this.printf(args);
            case 'export':
                for (const arg of args) {
                    const m = /^([A-Za-z_][A-Za-z0-9_]*)=([^]*)$/.exec(arg);
                    if (m) {
                        this.vars.set(m[1], m[2]);
                    }
                    this.exported.add(m ? m[1] : arg);
                }
                return ['', '', 0];
            case 'unset':
                for (const arg of args) {
                    this.vars.delete(arg);
                    this.exported.delete(arg);
                }
                return ['', '', 0];
            case 'sleep':
                return args.length ? ['', '', 0] : ['', 'sleep: missing operand\n', 1];
            case 'true':
            case ':':
                return ['', '', 0];
            case 'break':
            case 'continue':
                this.jump = Math.max(1, toInt(args[0] ?? '1'));
                this.continue = name === 'continue';
                return ['', '', 0];
            case 'shift': {
                const count = toInt(args[0] ?? '1');
                if (count < 0 || count > this.positional.length) {
                    return ['', '', 1];
                }
                this.positional = this.positional.slice(count);
                return ['', '', 0];
            }
            case 'false':
                return ['', '', 1];
            case 'test':
            case '[':
                return this.testBuiltin(name, args);
            case 'exit':
                this.exiting = true;
                return ['', '', args.length ? Number(BigInt.asUintN(8, toBigInt(args[0]))) : this.status];
            case 'clear':
                this.clear = true;
                return ['', '', 0];
            case 'history':
                return ['', '', 0];
            case 'help':
                return [helpText(), '', 0];
            case 'whoami':
                return [this.fs.user + '\n', '', 0];
            case 'id':
                return this.identity(args);
            case 'hostname':
                return [this.fs.hostname + '\n', '', 0];
            case 'env': {
                const vars = this.environment();
                return [sortStrings([...vars.keys()]).map((key) => key + '=' + vars.get(key) + '\n').join(''), '', 0];
            }
            case 'which':
            case 'type':
                return this.which(name, args);
            case 'read':
                return ['', '', this.readVariables(args, stdin)];
        }
        return ['', '', 0];
    }

    testBuiltin(name, args) {
        args = args.slice();
        if (name === '[') {
            if (args[args.length - 1] !== ']') {
                return ['', "[: missing ']'\n", 2];
            }
            args.pop();
        }
        try {
            return ['', '', this.test(args) ? 0 : 1];
        } catch (e) {
            if (!(e instanceof ShellError) || e instanceof LimitError) {
                throw e;
            }
            return ['', name + ': ' + e.message + '\n', 2];
        }
    }

    which(name, args) {
        let out = '';
        let code = 0;
        for (const arg of args) {
            if (BUILTINS.includes(arg) && name === 'type') {
                out += arg + ' is a shell builtin\n';
            } else if (utilities.has(arg) || BUILTINS.includes(arg)) {
                out += (name === 'type' ? arg + ' is ' : '') + '/usr/bin/' + arg + '\n';
            } else {
                code = 1;
            }
        }
        return [out, '', code];
    }

    identity(args) {
        const options = trim(args.map((arg) => arg.replace(/^-+/, '')).join(''), ' \t\n\r\0\x0B', 1);
        if (!/^(?:[ugG]?n?|n[ugG])$/.test(options)) {
            return ['', 'id: only the options -u, -g, -G and -n are supported\n', 1];
        }
        const number = (name, i) => (name === 'root' ? 0 : 1000 + i);
        const groups = this.fs.groups.length ? this.fs.groups : [this.fs.user];
        const names = options.includes('n');
        if (options.includes('u')) {
            return [(names ? this.fs.user : number(this.fs.user, 0)) + '\n', '', 0];
        }
        const ids = groups.map((group, i) => number(group, i));
        if (options.includes('g')) {
            return [(names ? groups[0] : ids[0]) + '\n', '', 0];
        }
        if (options.includes('G')) {
            return [(names ? groups : ids).join(' ') + '\n', '', 0];
        }
        const shown = ids.map((id, i) => id + '(' + groups[i] + ')');
        return ['uid=' + number(this.fs.user, 0) + '(' + this.fs.user + ') gid=' + shown[0] + ' groups='
            + shown.join(',') + '\n', '', 0];
    }

    readVariables(args, stdin) {
        args = args.slice();
        let raw = false;
        while (args.length && args[0] !== '' && args[0][0] === '-') {
            const flag = args.shift();
            raw = raw || flag.includes('r');
            if (flag === '-p') {
                args.shift();
            }
        }
        const names = args.length ? args : ['REPLY'];
        let [line, complete] = stdin.readLine();
        if (!raw) {
            line = line.replace(/\\([^])/g, '$1');
        }
        const ifs = this.vars.get('IFS') ?? ' \t\n';
        if (args.length) {
            line = trim(line, blankPart(ifs));
        }
        let fields = [line];
        if (ifs !== '' && names.length > 1) {
            const blank = quoteClass(blankPart(ifs));
            const other = quoteClass(ifs.replace(/[ \t\n]/g, ''));
            const space = blank === '' ? '' : '[' + blank + ']*';
            const separator = other === '' ? '[' + blank + ']+' : space + '[' + other + ']' + space
                + (blank === '' ? '' : '|[' + blank + ']+');
            fields = line === '' ? [''] : split(new RegExp(separator, 'g'), line, names.length);
        }
        names.forEach((varname, i) => this.vars.set(varname, fields[i] ?? ''));
        return complete ? 0 : 1;
    }

    runFile(path, args, needexec, stdin) {
        const resolved = this.fs.resolve(path);
        const node = this.fs.get(resolved);
        if (node === null) {
            this.status = 127;
            return [[2, path + ': No such file or directory\n']];
        }
        if (node.type === 'dir') {
            this.status = 126;
            return [[2, path + ': Is a directory\n']];
        }
        if (needexec && !this.fs.can(node, 'x')) {
            this.status = 126;
            return [[2, path + ': Permission denied\n']];
        }
        return this.runScriptText(this.fs.read(resolved, path), path, args, stdin);
    }

    runScriptText(text, name, args, stdin) {
        if (this.depth >= MAX_DEPTH) {
            throw new LimitError('maximum nesting depth reached');
        }
        this.depth++;
        const saved = [this.positional, this.scriptname];
        this.positional = args;
        this.scriptname = name;
        try {
            return this.execList(parse(text), stdin);
        } finally {
            [this.positional, this.scriptname] = saved;
            this.depth--;
        }
    }

    test(args) {
        return this.testRange(args, 0, args.length);
    }

    /**
     * Evaluate a part of a test expression in a loop, because it can have many thousand operands.
     *
     * @param {string[]} args
     * @param {number} from
     * @param {number} to Position after the last argument.
     * @returns {boolean}
     */
    testRange(args, from, to) {
        // Operators whose right side is still being evaluated, as [operator, value of the left side].
        const open = [];
        const next = {'-o': -1, '-a': -1};
        const find = (logical) => {
            if (from < to && args[from] === logical) {
                // The first argument is a text to compare, not an operator.
                return false;
            }
            if (next[logical] <= from) {
                const pos = args.indexOf(logical, from + 1);
                next[logical] = pos === -1 ? to : Math.min(pos, to);
            }
            return next[logical] < to;
        };
        for (;;) {
            if (from < to && args[from] === '!') {
                open.push(['!', false]);
                from++;
                continue;
            }
            const found = ['-o', '-a'].find(find);
            if (found === undefined) {
                break;
            }
            open.push([found, this.testRange(args, from, next[found])]);
            from = next[found] + 1;
        }
        let result = this.testSimple(args.slice(from, Math.min(from + 4, Math.max(from, to))));
        for (const [logical, left] of open.reverse()) {
            if (logical === '!') {
                result = !result;
            } else {
                result = logical === '-o' ? left || result : left && result;
            }
        }
        return result;
    }

    testSimple(args) { // eslint-disable-line complexity
        const n = args.length;
        if (n === 0) {
            return false;
        }
        if (n === 1) {
            return args[0] !== '';
        }
        if (n === 2) {
            const node = this.fs.get(this.fs.resolve(args[1]));
            switch (args[0]) {
                case '-e': return node !== null;
                case '-f': return node !== null && node.type === 'file';
                case '-d': return node !== null && node.type === 'dir';
                case '-s': return node !== null && node.content !== '';
                case '-r': return node !== null && this.fs.can(node, 'r');
                case '-w': return node !== null && this.fs.can(node, 'w');
                case '-x': return node !== null && this.fs.can(node, 'x');
                case '-z': return args[1] === '';
                case '-n': return args[1] !== '';
            }
            throw new ShellError(args[0] + ': unary operator expected');
        }
        if (n === 3) {
            const [a, op, b] = args;
            switch (op) {
                case '=':
                case '==': return a === b;
                case '!=': return a !== b;
                case '<': return a < b;
                case '>': return a > b;
                case '-eq': return testInteger(a) === testInteger(b);
                case '-ne': return testInteger(a) !== testInteger(b);
                case '-lt': return testInteger(a) < testInteger(b);
                case '-le': return testInteger(a) <= testInteger(b);
                case '-gt': return testInteger(a) > testInteger(b);
                case '-ge': return testInteger(a) >= testInteger(b);
            }
            throw new ShellError(op + ': binary operator expected');
        }
        throw new ShellError('too many arguments');
    }

    /**
     * Variables visible to commands, in PHP array_merge order.
     *
     * @param {boolean} exported Only the exported ones.
     * @returns {Map}
     */
    environment(exported = true) {
        const env = new Map([['HOME', this.fs.home], ['USER', this.fs.user], ['PWD', this.fs.cwd],
            ['SHELL', '/bin/bash'], ['HOSTNAME', this.fs.hostname]]);
        for (const [name, value] of this.vars) {
            if (!exported || this.exported.has(name)) {
                env.set(name, value);
            }
        }
        return env;
    }

    variable(name) {
        switch (name) {
            case '?': return String(this.status);
            case '#': return String(this.positional.length);
            case '@': return this.positional;
            case '$': return '4242';
        }
        if (/^[0-9]+$/.test(name)) {
            const i = parseInt(name, 10);
            return i === 0 ? this.scriptname : (this.positional[i - 1] ?? '');
        }
        return this.environment(false).get(name) ?? '';
    }

    expandWord(segments) {
        const results = [];
        for (const variant of this.braceExpand(segments)) {
            results.push(...this.expandFields(variant));
        }
        return results;
    }

    expandString(segments) {
        let out = '';
        segments.forEach((seg, i) => {
            const value = this.segmentValue(seg, i === 0);
            out += Array.isArray(value) ? value.join(' ') : value;
            if (out.length > MAX_OUTPUT) {
                throw new LimitError('value is too long');
            }
        });
        return out;
    }

    segmentValue(seg, first) {
        switch (seg.k) {
            case 'lit':
                if (first && !seg.q && (seg.v === '~' || seg.v.startsWith('~/'))) {
                    return this.fs.home + seg.v.slice(1);
                }
                return seg.v;
            case 'var':
                return this.variable(seg.v);
            case 'cmd':
                return this.commandSubstitution(seg.v);
            case 'arith':
                return String(this.arithmetic(seg.v));
        }
        return '';
    }

    commandSubstitution(script) {
        if (this.depth >= MAX_DEPTH) {
            throw new LimitError('maximum nesting depth reached');
        }
        this.depth++;
        let chunks;
        try {
            chunks = this.inSubshell(() => this.execList(parse(script), new Input('')));
        } finally {
            this.depth--;
        }
        this.substituted = true;
        this.pending += stream(chunks, 2);
        return rtrim(stream(chunks, 1), '\n');
    }

    arithmetic(expr) {
        const expanded = this.expandString(quoted(expr));
        return evaluate(expanded, (name) => this.environment(false).get(name) ?? '', (name, value) => {
            this.vars.set(name, value);
        });
    }

    braceExpand(segments) {
        for (let i = 0; i < segments.length; i++) {
            const seg = segments[i];
            if (seg.k !== 'lit' || seg.q) {
                continue;
            }
            const [start, end, options] = braceOptions(seg.v, () => this.checkTime());
            if (options === null) {
                continue;
            }
            const before = seg.v.slice(0, start);
            const after = seg.v.slice(end);
            const results = [];
            for (const option of options) {
                const copy = segments.slice();
                copy[i] = {k: 'lit', v: before + option + after, q: false};
                results.push(...this.braceExpand(copy));
                if (results.length > MAX_STEPS) {
                    throw new LimitError('brace expansion is too long');
                }
            }
            return results;
        }
        return [segments];
    }

    expandFields(segments) {
        const fields = [[]];
        let size = 0;
        const current = () => fields[fields.length - 1];
        segments.forEach((seg, i) => {
            const value = this.segmentValue(seg, i === 0);
            size += typeof value === 'string' ? value.length : 0;
            if (size > MAX_OUTPUT) {
                throw new LimitError('value is too long');
            }
            if (seg.k === 'lit') {
                current().push([value, !seg.q]);
                return;
            }
            if (Array.isArray(value)) {
                value.forEach((part, j) => {
                    if (j > 0) {
                        fields.push([]);
                    }
                    current().push([part, false]);
                });
                return;
            }
            if (seg.q) {
                current().push([value, false]);
                return;
            }
            const parts = value.split(/[ \t\n]+/);
            if (parts.length + fields.length > MAX_FIELDS) {
                throw new LimitError('argument list too long');
            }
            const n = parts.length;
            parts.forEach((part, j) => {
                if (j > 0) {
                    fields.push([]);
                }
                if (part !== '' || (j > 0 && j < n - 1)) {
                    current().push([part, true]);
                }
            });
        });
        const out = [];
        for (const pieces of fields) {
            if (!pieces.length) {
                continue;
            }
            let text = '';
            let pattern = '';
            let globbable = false;
            for (const [piece, canglob] of pieces) {
                text += piece;
                if (canglob && /[*?[]/.test(piece)) {
                    globbable = true;
                    pattern += piece;
                } else {
                    pattern += canglob ? piece : globEscape(piece);
                }
            }
            if (globbable) {
                const matches = this.glob(pattern);
                if (matches.length) {
                    out.push(...matches);
                    continue;
                }
            }
            out.push(text);
        }
        return out;
    }

    /**
     * Pathname expansion against the virtual filesystem.
     *
     * @param {string} pattern
     * @returns {string[]}
     */
    glob(pattern) { // eslint-disable-line complexity
        const absolute = pattern.startsWith('/');
        const parts = pattern.split('/').filter((p) => p !== '');
        let bases = [[absolute ? '/' : this.fs.cwd, absolute ? '/' : '']];
        const dirsonly = pattern.endsWith('/');
        for (let index = 0; index < parts.length; index++) {
            const part = parts[index];
            const lastpart = index === parts.length - 1 && !dirsonly;
            const next = [];
            for (const [dir, shown] of bases) {
                if (!/(?<!\\)[*?[]/.test(part)) {
                    const literal = part.replace(/\\([^\n])/g, '$1');
                    const path = normalize(literal, dir);
                    if (this.fs.exists(path) && (lastpart || this.fs.isDir(path))) {
                        next.push([path, shown + literal + (lastpart ? '' : '/')]);
                    }
                    continue;
                }
                if (!this.fs.isDir(dir)) {
                    continue;
                }
                for (const name of this.fs.list(dir)) {
                    if (name[0] === '.' && part[0] !== '.') {
                        continue;
                    }
                    if (globMatch(part, name)) {
                        const path = (dir === '/' ? '' : dir) + '/' + name;
                        if (lastpart || this.fs.isDir(path)) { // eslint-disable-line max-depth
                            next.push([path, shown + name + (lastpart ? '' : '/')]);
                        }
                    }
                }
            }
            bases = next;
            if (!bases.length) {
                return [];
            }
        }
        return sortStrings(bases.map((b) => b[1]));
    }

    displayWord(segments) {
        return segments.map((s) => (s.k === 'var' ? '$' + s.v : String(s.v))).join('');
    }
}
