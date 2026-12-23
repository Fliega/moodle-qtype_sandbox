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
 * The awk utility.
 *
 * @module     qtype_sandbox/shell/awk
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {Input} from 'qtype_sandbox/shell/command';
import {escapes, number as formatNumber, sprintf, toInteger, toNumber} from 'qtype_sandbox/shell/format';
import {AWKCLASS, EXTENDED, Regex, lower, upper, validUtf8} from 'qtype_sandbox/shell/regex';
import {parse} from 'qtype_sandbox/shell/awk_parser';
import * as functions from 'qtype_sandbox/shell/awk_functions';
import {strcmp} from 'qtype_sandbox/shell/util';

const {Reader, Strnum, wrap} = functions;

const NONE = 0;
const BREAK = 1;
const CONTINUE = 2;
const NEXT = 3;
const NEXTFILE = 4;
const EXIT = 5;
const RETURN = 6;
const MAX_STATEMENTS = 3000000;
const MAX_PROGRAM = 65536;
const MAX_CALLS = 200;
const MAX_FIELDS = 100000;
const TARGETS = ['var', 'field', 'index'];

const openError = (name, reason) => 'cannot open ' + name + ' (' + reason + ')';

const isVar = (node, name) => Array.isArray(node) && node.length === 2 && node[0] === 'var' && node[1] === name;

/**
 * Leaves an awk function when next, nextfile or exit is used inside it.
 */
class Jump {
    /**
     * Create a jump.
     *
     * @param {number} signal
     */
    constructor(signal) {
        this.signal = signal;
    }
}

/**
 * Apply an arithmetic operator.
 *
 * @param {string} op
 * @param {number} a
 * @param {number} b
 * @returns {number}
 */
const calculate = (op, a, b) => {
    if ((op === '/' || op === '%') && b === 0) {
        throw new ShellError('fatal: division by zero attempted', 2);
    }
    switch (op) {
        case '+': return a + b;
        case '-': return a - b;
        case '*': return a * b;
        case '/': return a / b;
        case '%': return a % b;
    }
    return a ** b;
};

const arrayName = (e) => {
    if (e[0] !== 'var') {
        throw new ShellError('argument is not an array', 2);
    }
    return e[1];
};

/**
 * One run of awk. Values are null, number, string or Strnum; arrays are Maps, so functions receive them by reference.
 */
class Awk {
    /**
     * Create a run.
     *
     * @param {object} cmd
     */
    constructor(cmd) {
        this.cmd = cmd;
        this.program = null;
        this.vars = new Map();
        this.locals = null;
        this.calls = 0;
        this.returned = null;
        this.rec = '';
        this.list = [];
        this.stale = false;
        this.reader = null;
        this.argument = 1;
        this.opened = false;
        this.readers = new Map();
        this.outputs = new Map();
        this.regexes = new Map();
        this.active = new Map();
        this.statements = 0;
        this.random = 1;
        this.seed = 0;
    }

    start(source) {
        const cmd = this.cmd;
        if (source.length > MAX_PROGRAM) {
            throw new LimitError('awk program is too long');
        }
        this.program = parse(source);
        const env = new Map();
        for (const [name, value] of cmd.shell.environment()) {
            env.set(name, wrap(value));
        }
        const argv = new Map();
        ['awk', ...cmd.args].forEach((arg, i) => argv.set(String(i), wrap(arg)));
        this.vars = new Map(Object.entries({FS: ' ', OFS: ' ', RS: '\n', ORS: '\n', NR: 0, FNR: 0, SUBSEP: '\x1c',
            CONVFMT: '%.6g', OFMT: '%.6g', RSTART: 0, RLENGTH: -1, FILENAME: null, ENVIRON: env, ARGV: argv,
            ARGC: cmd.args.length + 1}));
        const fs = cmd.value('F');
        if (fs !== null) {
            this.vars.set('FS', fs === 't' ? '\t' : escapes(fs, false)[0]);
        }
        for (const assignment of cmd.values('v')) {
            if (!this.assignOperand(assignment)) {
                throw new ShellError("invalid variable assignment '" + assignment + "'", 2);
            }
        }
        const signal = this.runActions(this.program.begin);
        if (signal !== EXIT && (this.program.rules.length || this.program.end.length)) {
            this.runRules();
        }
        // An exit in BEGIN or a rule still runs END; an exit in END stops at once.
        this.runActions(this.program.end);
        this.flush();
    }

    assignOperand(text) {
        const m = /^([A-Za-z_]\w*)=([^]*)$/.exec(text);
        if (!m) {
            return false;
        }
        this.setVariable(m[1], wrap(escapes(m[2], false)[0]));
        return true;
    }

    runActions(actions) {
        for (const action of actions) {
            if (this.guarded(action) === EXIT) {
                return EXIT;
            }
        }
        return NONE;
    }

    guarded(statement) {
        try {
            return this.execute(statement);
        } catch (e) {
            if (!(e instanceof Jump)) {
                throw e;
            }
            this.locals = null;
            this.calls = 0;
            return e.signal;
        }
    }

    runRules() {
        let record;
        while ((record = this.nextRecord()) !== null) {
            this.setRecord(record);
            for (const [i, [pattern, until, body]] of this.program.rules.entries()) {
                let signal;
                try {
                    signal = this.selects(i, pattern, until) ? this.guarded(body) : NONE;
                } catch (e) {
                    if (!(e instanceof Jump)) {
                        throw e;
                    }
                    signal = e.signal;
                }
                if (signal === EXIT) {
                    return signal;
                }
                if (signal === NEXTFILE) {
                    this.reader = null;
                }
                if (signal === NEXT || signal === NEXTFILE) {
                    break;
                }
            }
        }
        return NONE;
    }

    selects(rule, pattern, until) {
        if (pattern === null) {
            return true;
        }
        if (until === null) {
            return this.truth(this.evaluate(pattern));
        }
        if (!this.active.get(rule)) {
            if (!this.truth(this.evaluate(pattern))) {
                return false;
            }
        }
        this.active.set(rule, !this.truth(this.evaluate(until)));
        return true;
    }

    nextRecord() {
        for (;;) {
            if (this.reader !== null) {
                const record = this.reader.next(this.toStr(this.vars.get('RS')));
                if (record !== null) {
                    this.vars.set('NR', this.toNum(this.vars.get('NR')) + 1);
                    this.vars.set('FNR', this.toNum(this.vars.get('FNR')) + 1);
                    return record;
                }
                this.reader = null;
            }
            if (!this.openNext()) {
                return null;
            }
        }
    }

    openNext() {
        while (this.argument < this.toNum(this.vars.get('ARGC'))) {
            const argv = this.vars.get('ARGV');
            const name = this.toStr(argv instanceof Map ? argv.get(String(this.argument++)) ?? null : null);
            if (name === '' || this.assignOperand(name)) {
                continue;
            }
            this.opened = true;
            this.flushFiles();
            const text = this.cmd.read(name, openError, 2);
            if (text !== null) {
                this.vars.set('FILENAME', name);
                this.vars.set('FNR', 0);
                this.reader = new Reader(text);
                return true;
            }
        }
        if (this.opened) {
            return false;
        }
        this.opened = true;
        this.reader = new Reader(this.cmd.stdin.readAll());
        return true;
    }

    execute(s) { // eslint-disable-line complexity
        this.countStatement();
        switch (s[0]) {
            case 'block':
                for (const statement of s[1]) {
                    const signal = this.execute(statement);
                    if (signal !== NONE) {
                        return signal;
                    }
                }
                return NONE;
            case 'expr':
                this.evaluate(s[1]);
                return NONE;
            case 'print':
                this.executePrint(s);
                return NONE;
            case 'printf':
                this.write(this.format(s[1].map((e) => this.evaluate(e))), s[2], s[3]);
                return NONE;
            case 'if':
                if (this.truth(this.evaluate(s[1]))) {
                    return this.execute(s[2]);
                }
                return s[3] === null ? NONE : this.execute(s[3]);
            case 'while':
                return this.loop(null, s[1], null, s[2]);
            case 'for':
                return this.loop(s[1], s[2], s[3], s[4]);
            case 'do': {
                const signal = this.execute(s[1]);
                if (signal === NONE || signal === CONTINUE) {
                    return this.loop(null, s[2], null, s[1]);
                }
                return signal === BREAK ? NONE : signal;
            }
            case 'forin':
                return this.loopKeys(s);
            case 'delete': {
                const array = this.array(s[1]);
                if (s[2] === null) {
                    array.clear();
                } else {
                    array.delete(this.subscript(s[2]));
                }
                return NONE;
            }
            case 'break':
                return BREAK;
            case 'continue':
                return CONTINUE;
            case 'next':
                return NEXT;
            case 'nextfile':
                return NEXTFILE;
            case 'exit':
                if (s[1] !== null) {
                    this.cmd.status = toInteger(this.toNum(this.evaluate(s[1]))) & 255; // eslint-disable-line no-bitwise
                }
                return EXIT;
        }
        this.returned = s[1] === null ? null : this.evaluate(s[1]);
        return RETURN;
    }

    countStatement() {
        if (++this.statements > MAX_STATEMENTS) {
            throw new LimitError('execution limit reached (awk program runs too long)');
        }
        this.cmd.pulse();
    }

    loop(first, condition, step, body) {
        if (first !== null) {
            this.execute(first);
        }
        // eslint-disable-next-line no-unmodified-loop-condition
        while (condition === null || this.truth(this.evaluate(condition))) {
            const signal = this.execute(body);
            if (signal === BREAK) {
                break;
            }
            if (signal !== NONE && signal !== CONTINUE) {
                return signal;
            }
            if (step !== null) {
                this.execute(step);
            }
        }
        return NONE;
    }

    loopKeys(s) {
        const array = this.array(s[2]);
        for (const key of [...array.keys()]) {
            if (!array.has(key)) {
                continue;
            }
            this.setVariable(s[1], wrap(key));
            const signal = this.execute(s[3]);
            if (signal === BREAK) {
                break;
            }
            if (signal !== NONE && signal !== CONTINUE) {
                return signal;
            }
        }
        return NONE;
    }

    executePrint(s) {
        let text;
        if (!s[1].length) {
            text = this.record();
        } else {
            text = s[1].map((e) => this.toStr(this.evaluate(e), 'OFMT')).join(this.toStr(this.vars.get('OFS')));
        }
        this.write(text + this.toStr(this.vars.get('ORS')), s[2], s[3]);
    }

    format(args) {
        const fmt = this.toStr(args[0]);
        return sprintf(fmt, args.slice(1).map((arg) => (typeof arg === 'number' || arg instanceof Strnum ? arg : this.toStr(arg))));
    }

    write(text, op, target) {
        const cmd = this.cmd;
        if (op === null) {
            cmd.out(text);
            return;
        }
        const name = this.toStr(this.evaluate(target));
        if (op !== '|' && (name === '/dev/stdout' || name === '/dev/stderr')) {
            cmd.emit(name === '/dev/stdout' ? 1 : 2, text);
            return;
        }
        if (!this.outputs.has(name)) {
            if (op !== '|') {
                cmd.fs.write(cmd.fs.resolve(name), '', op === '>>', name);
            }
            this.outputs.set(name, [op === '|' ? 'pipe' : 'file', '']);
        }
        const entry = this.outputs.get(name);
        entry[1] += text;
        if (entry[1].length > MAX_OUTPUT) {
            throw new LimitError('output limit reached');
        }
    }

    flushFiles() {
        for (const [name, entry] of this.outputs) {
            if (entry[0] === 'file' && entry[1] !== '') {
                this.cmd.fs.append(this.cmd.fs.resolve(name), entry[1]);
                entry[1] = '';
            }
        }
    }

    flush() {
        this.flushFiles();
        for (const name of [...this.outputs.keys()]) {
            this.close(name);
        }
    }

    close(name) {
        let status = this.readers.has(name) ? 0 : -1;
        this.readers.delete(name);
        if (this.outputs.has(name)) {
            this.flushFiles();
            const [kind, text] = this.outputs.get(name);
            this.outputs.delete(name);
            status = kind === 'pipe' ? this.shell(name, text) : 0;
        }
        return status;
    }

    shell(script, stdin) {
        const [chunks, status] = this.cmd.shell.evaluate(script, new Input(stdin));
        for (const [fd, text] of chunks) {
            this.cmd.emit(fd, text);
        }
        return status;
    }

    evaluate(e) { // eslint-disable-line complexity
        switch (e[0]) {
            case 'const':
                return e[1];
            case 'var':
                return this.variable(e[1]);
            case 'field':
                return this.field(this.fieldNumber(e[1]));
            case 'index': {
                const array = this.array(e[1]);
                const key = this.subscript(e[2]);
                if (!array.has(key)) {
                    // Like every awk, looking at an element creates it.
                    array.set(key, null);
                }
                return array.get(key);
            }
            case 'paren':
                return this.evaluate(e[1]);
            case 'group':
                throw new ShellError('syntax error at or near ,', 1);
            case 'assign':
                return this.assign(e);
            case 'cond':
                return this.evaluate(this.truth(this.evaluate(e[1])) ? e[2] : e[3]);
            case 'and':
                return this.truth(this.evaluate(e[1])) && this.truth(this.evaluate(e[2])) ? 1 : 0;
            case 'or':
                return this.truth(this.evaluate(e[1])) || this.truth(this.evaluate(e[2])) ? 1 : 0;
            case 'not':
                return this.truth(this.evaluate(e[1])) ? 0 : 1;
            case 'negate':
                return -this.toNum(this.evaluate(e[1]));
            case 'number':
                return this.toNum(this.evaluate(e[1]));
            case 'binary': {
                const left = this.toNum(this.evaluate(e[2]));
                return calculate(e[1], left, this.toNum(this.evaluate(e[3])));
            }
            case 'compare': {
                const left = this.evaluate(e[2]);
                return this.compare(e[1], left, this.evaluate(e[3])) ? 1 : 0;
            }
            case 'concat': {
                const left = this.toStr(this.evaluate(e[1]));
                const text = left + this.toStr(this.evaluate(e[2]));
                if (text.length > MAX_OUTPUT) {
                    throw new LimitError('output limit reached');
                }
                return text;
            }
        }
        return this.evaluateSpecial(e);
    }

    evaluateSpecial(e) {
        switch (e[0]) {
            case 'regex':
                return e[1].test(this.record()) ? 1 : 0;
            case 'match': {
                const text = this.toStr(this.evaluate(e[2]));
                return this.regex(e[3]).test(text) !== e[1] ? 1 : 0;
            }
            case 'in':
                return this.array(e[2]).has(this.subscript(e[1])) ? 1 : 0;
            case 'pre':
            case 'post': {
                const target = this.fixTarget(e[2]);
                const old = this.toNum(this.evaluate(target));
                this.store(target, old + e[1]);
                return e[0] === 'pre' ? old + e[1] : old;
            }
            case 'call':
                return this.call(e[1], e[2]);
            case 'builtin':
                return this.builtin(e[1], e[2]);
        }
        return this.getline(e);
    }

    fixTarget(target) {
        if (target[0] === 'field') {
            return ['field', ['const', this.fieldNumber(target[1])]];
        }
        if (target[0] === 'index') {
            return ['index', target[1], [['const', this.subscript(target[2])]]];
        }
        return target;
    }

    assign(e) {
        const op = e[1];
        let target = e[2];
        if (op === '=') {
            const value = this.evaluate(e[3]);
            this.store(target, value);
            return value;
        }
        target = this.fixTarget(target);
        const right = this.toNum(this.evaluate(e[3]));
        const value = calculate(op[0], this.toNum(this.evaluate(target)), right);
        this.store(target, value);
        return value;
    }

    store(target, value) {
        if (target[0] === 'var') {
            this.setVariable(target[1], value);
        } else if (target[0] === 'field') {
            this.setField(this.fieldNumber(target[1]), this.toStr(value));
        } else {
            const array = this.array(target[1]);
            array.set(this.subscript(target[2]), value);
            if (array.size > MAX_OUTPUT / 8) {
                throw new LimitError('awk array is too large');
            }
        }
    }

    compare(op, a, b) {
        let order;
        if (typeof a === 'string' || typeof b === 'string') {
            order = strcmp(this.toStr(a), this.toStr(b));
        } else {
            a = this.toNum(a);
            b = this.toNum(b);
            if (Number.isNaN(a) || Number.isNaN(b)) {
                return op === '!=';
            }
            order = a < b ? -1 : (a > b ? 1 : 0); // eslint-disable-line no-nested-ternary
        }
        switch (op) {
            case '<': return order < 0;
            case '<=': return order <= 0;
            case '==': return order === 0;
            case '!=': return order !== 0;
            case '>': return order > 0;
        }
        return order >= 0;
    }

    truth(value) {
        return typeof value === 'string' ? value !== '' : this.toNum(value) !== 0;
    }

    toNum(value) {
        if (typeof value === 'number') {
            return value;
        }
        if (value === null || value === undefined) {
            return 0;
        }
        if (value instanceof Map) {
            throw new ShellError('attempt to use an array in a scalar context', 2);
        }
        return value instanceof Strnum ? value.number : toNumber(value);
    }

    toStr(value, format = 'CONVFMT') {
        if (typeof value === 'string') {
            return value;
        }
        if (value === null || value === undefined) {
            return '';
        }
        if (value instanceof Strnum) {
            return value.text;
        }
        if (value instanceof Map) {
            throw new ShellError('attempt to use an array in a scalar context', 2);
        }
        const pattern = this.vars.get(format);
        if (pattern === '%.6g' || !Number.isFinite(value) || value === Math.floor(value)) {
            return formatNumber(value);
        }
        return sprintf(this.toStr(pattern), [value]);
    }

    variable(name) {
        if (this.locals !== null && this.locals.has(name)) {
            return this.locals.get(name);
        }
        if (name === 'NF') {
            return this.fields().length;
        }
        return this.vars.get(name) ?? null;
    }

    setVariable(name, value) {
        if (value instanceof Map || this.variable(name) instanceof Map) {
            throw new ShellError("attempt to use array '" + name + "' in a scalar context", 2);
        }
        if (this.locals !== null && this.locals.has(name)) {
            this.locals.set(name, value);
            return;
        }
        if (name === 'NF') {
            this.resize(this.toNum(value));
            return;
        }
        if (name === 'FS') {
            // The current record keeps the separator it was read with.
            this.fields();
        }
        this.vars.set(name, value);
    }

    array(name) {
        const value = this.variable(name);
        if (value instanceof Map) {
            return value;
        }
        if (value !== null) {
            throw new ShellError("attempt to use scalar '" + name + "' as an array", 2);
        }
        const array = new Map();
        if (this.locals !== null && this.locals.has(name)) {
            this.locals.set(name, array);
        } else {
            this.vars.set(name, array);
        }
        return array;
    }

    subscript(expressions) {
        return expressions.map((e) => this.toStr(this.evaluate(e))).join(this.toStr(this.vars.get('SUBSEP')));
    }

    setRecord(record) {
        this.rec = record;
        this.list = null;
        this.stale = false;
    }

    record() {
        if (this.stale) {
            this.rec = this.list.join(this.toStr(this.vars.get('OFS')));
            this.stale = false;
        }
        return this.rec;
    }

    fields() {
        if (this.list === null) {
            const paragraph = this.toStr(this.vars.get('RS')) === '';
            this.list = functions.split(this.rec, this.separator(this.vars.get('FS')), paragraph);
        }
        return this.list;
    }

    separator(value) {
        const text = this.toStr(value);
        return text.length < 2 ? text : this.compile(text);
    }

    compile(pattern) {
        if (this.regexes.size > 500) {
            this.regexes.clear();
        }
        if (!this.regexes.has(pattern)) {
            this.regexes.set(pattern, new Regex(pattern, EXTENDED | AWKCLASS)); // eslint-disable-line no-bitwise
        }
        return this.regexes.get(pattern);
    }

    regex(e) {
        while (e[0] === 'paren') {
            e = e[1];
        }
        return e[0] === 'regex' ? e[1] : this.compile(this.toStr(this.evaluate(e)));
    }

    fieldNumber(e) {
        const num = this.toNum(this.evaluate(e));
        if (num < 0) {
            throw new ShellError('attempt to access field ' + formatNumber(num), 2);
        }
        if (!(num <= MAX_FIELDS)) {
            throw new LimitError('awk field number is too large');
        }
        return Math.trunc(num);
    }

    field(num) {
        if (num === 0) {
            return wrap(this.record());
        }
        const list = this.fields();
        return num <= list.length ? wrap(list[num - 1]) : null;
    }

    setField(num, value) {
        if (num === 0) {
            this.setRecord(value);
            return;
        }
        this.resize(Math.max(num, this.fields().length));
        this.list[num - 1] = value;
    }

    resize(count) {
        if (!(count >= 0 && count <= MAX_FIELDS)) {
            throw new ShellError('NF set to an invalid value', 2);
        }
        count = Math.trunc(count);
        const list = this.fields().slice(0, count);
        while (list.length < count) {
            list.push('');
        }
        this.list = list;
        this.stale = true;
    }

    call(name, args) {
        const fn = this.program.functions.get(name);
        if (!fn) {
            throw new ShellError("function '" + name + "' not defined", 2);
        }
        const [params, body] = fn;
        if (args.length > params.length) {
            throw new ShellError("function '" + name + "' called with more arguments than declared", 2);
        }
        const locals = new Map();
        params.forEach((param, i) => {
            if (i >= args.length) {
                locals.set(param, null);
            } else if (args[i][0] === 'var' && this.variable(args[i][1]) === null && this.usesArray(name, i, new Set())) {
                locals.set(param, this.array(args[i][1]));
            } else {
                locals.set(param, this.evaluate(args[i]));
            }
        });
        if (++this.calls > MAX_CALLS) {
            throw new LimitError('awk functions are nested too deeply');
        }
        const saved = this.locals;
        this.locals = locals;
        this.returned = null;
        const signal = this.execute(body);
        this.locals = saved;
        this.calls--;
        if (signal !== NONE && signal !== RETURN) {
            throw new Jump(signal);
        }
        const value = this.returned;
        this.returned = null;
        return value;
    }

    /**
     * Whether a function uses one of its parameters as an array, so an uninitialised argument becomes one.
     *
     * @param {string} name
     * @param {number} position
     * @param {Set} seen
     * @returns {boolean}
     */
    usesArray(name, position, seen) {
        const fn = this.program.functions.get(name);
        const param = fn ? fn[0][position] ?? null : null;
        if (param === null || seen.has(name + position)) {
            return false;
        }
        seen = new Set(seen).add(name + position);
        const isArray = (node) => {
            switch (node[0]) {
                case 'index':
                case 'delete':
                    return node[1] === param;
                case 'in':
                case 'forin':
                    return node[2] === param;
                case 'builtin':
                    return ['split', 'asort', 'asorti', 'match'].includes(node[1])
                        && node[2].slice(node[1] === 'match' ? 2 : 0).some((arg) => isVar(arg, param))
                        && (node[1] !== 'split' || isVar(node[2][1], param));
            }
            return false;
        };
        const search = (node) => {
            if (isArray(node)) {
                return true;
            }
            if (node[0] === 'call' && node[2].some((arg, i) => isVar(arg, param) && this.usesArray(node[1], i, seen))) {
                return true;
            }
            return node.some((child) => Array.isArray(child) && search(child));
        };
        return search(fn[1]);
    }

    builtin(name, args) { // eslint-disable-line complexity
        functions.check(name, args.length);
        this.cmd.pulse();
        switch (name) {
            case 'length': {
                if (args.length && args[0][0] === 'var' && this.variable(args[0][1]) instanceof Map) {
                    return this.array(args[0][1]).size;
                }
                const text = args.length ? this.toStr(this.evaluate(args[0])) : this.record();
                return functions.mbLength(text);
            }
            case 'split':
                return this.split(args);
            case 'sub':
            case 'gsub':
                return this.substitute(args, name === 'gsub');
            case 'match':
                return this.match(args);
            case 'asort':
            case 'asorti':
                return this.sort(args, name === 'asort');
            case 'gensub': {
                const text = args.length > 3 ? this.toStr(this.evaluate(args[3])) : this.record();
                return functions.gensub(this.regex(args[0]), this.toStr(this.evaluate(args[1])),
                    this.toStr(this.evaluate(args[2])), text);
            }
        }
        const values = args.map((e) => this.evaluate(e));
        switch (name) {
            case 'substr':
                return functions.substr(this.toStr(values[0]), this.toNum(values[1]),
                    args.length > 2 ? this.toNum(values[2]) : null);
            case 'index':
                return functions.index(this.toStr(values[0]), this.toStr(values[1]));
            case 'sprintf':
                return this.format(values);
            case 'tolower':
                return lower(this.toStr(values[0]));
            case 'toupper':
                return upper(this.toStr(values[0]));
            case 'rand':
                this.random = (this.random * 16807) % 2147483647;
                return this.random / 2147483647;
            case 'srand': {
                const old = this.seed;
                this.seed = values.length ? this.toNum(values[0]) : 1;
                this.random = (Math.abs(Math.floor(this.seed)) % 2147483646) + 1;
                return old;
            }
            case 'system':
                this.flushFiles();
                return this.shell(this.toStr(values[0]), '');
            case 'close':
                return this.close(this.toStr(values[0]));
            case 'fflush':
                this.flushFiles();
                return 0;
        }
        return functions.math(name, this.toNum(values[0]), this.toNum(values[1] ?? null));
    }

    split(args) {
        const text = this.toStr(this.evaluate(args[0]));
        let separator;
        if (args.length < 3) {
            separator = this.separator(this.vars.get('FS'));
        } else {
            separator = args[2][0] === 'regex' ? args[2][1] : this.separator(this.evaluate(args[2]));
        }
        const parts = functions.split(text, separator).map(wrap);
        const array = this.array(arrayName(args[1]));
        array.clear();
        parts.forEach((part, i) => array.set(String(i + 1), part));
        return parts.length;
    }

    substitute(args, all) {
        const regex = this.regex(args[0]);
        const replacement = this.toStr(this.evaluate(args[1]));
        let target = args[2] ?? ['field', ['const', 0]];
        const assignable = TARGETS.includes(target[0]);
        target = assignable ? this.fixTarget(target) : target;
        const [text, count] = regex.replace(this.toStr(this.evaluate(target)), replacement, 1, all, false);
        if (count > 0 && assignable) {
            this.store(target, text);
        }
        return count;
    }

    match(args) {
        const text = validUtf8(this.toStr(this.evaluate(args[0])));
        const m = this.regex(args[1]).exec(text);
        this.vars.set('RSTART', m === null ? 0 : functions.mbLength(text.slice(0, m[0])) + 1);
        this.vars.set('RLENGTH', m === null ? -1 : functions.mbLength(m[2][0]));
        if (args.length > 2) {
            const array = this.array(arrayName(args[2]));
            array.clear();
            (m ? m[2] : []).forEach((group, i) => {
                if (group !== null) {
                    array.set(String(i), wrap(group));
                }
            });
        }
        return this.vars.get('RSTART');
    }

    sort(args, byvalue) {
        const source = this.array(arrayName(args[0]));
        const items = byvalue ? [...source.values()] : [...source.keys()];
        items.sort((a, b) => {
            this.cmd.pulse();
            // Numbers sort before strings.
            if ((typeof a === 'string') !== (typeof b === 'string')) {
                return typeof a === 'string' ? 1 : -1;
            }
            if (this.compare('<', a, b)) {
                return -1;
            }
            return this.compare('==', a, b) ? 0 : 1;
        });
        const target = this.array(arrayName(args[1] ?? args[0]));
        target.clear();
        items.forEach((item, i) => target.set(String(i + 1), item));
        return items.length;
    }

    getline(e) {
        const [, kind, target, source] = e;
        this.countStatement();
        let record;
        if (kind === 'input') {
            record = this.nextRecord();
        } else {
            const name = this.toStr(this.evaluate(source));
            if (!this.readers.has(name)) {
                this.flushFiles();
                const text = kind === 'command' ? this.capture(name) : this.readFile(name);
                if (text === null) {
                    return -1;
                }
                this.readers.set(name, new Reader(text));
            }
            record = this.readers.get(name).next(this.toStr(this.vars.get('RS')));
            if (record !== null && kind === 'command') {
                this.vars.set('NR', this.toNum(this.vars.get('NR')) + 1);
            }
        }
        if (record === null) {
            return 0;
        }
        if (target === null) {
            this.setRecord(record);
        } else {
            this.store(target, wrap(record));
        }
        return 1;
    }

    readFile(name) {
        if (name === '-') {
            return this.cmd.stdin.readAll();
        }
        try {
            return this.cmd.fs.read(this.cmd.fs.resolve(name), name);
        } catch (e) {
            if (e instanceof ShellError) {
                return null;
            }
            throw e;
        }
    }

    capture(script) {
        const [chunks] = this.cmd.shell.evaluate(script, new Input(''));
        let text = '';
        for (const [fd, part] of chunks) {
            if (fd === 1) {
                text += part;
            } else {
                this.cmd.emit(fd, part);
            }
        }
        return text;
    }
}

/**
 * Run the utility.
 *
 * @param {object} cmd
 */
export const run = (cmd) => {
    cmd.parseOptions('F:v:f:', {'field-separator': 'F', assign: 'v', file: 'f'}, 2, false);
    const sources = [];
    for (const file of cmd.values('f')) {
        const text = cmd.read(file, openError, 2);
        if (text === null) {
            return;
        }
        sources.push(text);
    }
    if (!sources.length) {
        if (!cmd.args.length) {
            throw new ShellError('usage: awk [-F fs][-v var=value][prog | -f progfile][file ...]', 1);
        }
        sources.push(cmd.args.shift());
    }
    const awk = new Awk(cmd);
    try {
        awk.start(sources.join('\n'));
    } catch (e) {
        if (e instanceof LimitError || !(e instanceof ShellError)) {
            throw e;
        }
        awk.flush();
        throw new ShellError(e.message, e.status || 2);
    }
};
