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
 * The find utility: tests, operators and the actions print, printf, delete, exec and prune.
 *
 * @module     qtype_sandbox/shell/find
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* eslint-disable no-bitwise */
import {LimitError, ShellError} from 'qtype_sandbox/shell/errors';
import {basename, modeString, normalize} from 'qtype_sandbox/shell/filesystem';
import {applyMode, size} from 'qtype_sandbox/shell/file_utilities';
import {escapes} from 'qtype_sandbox/shell/format';
import {globMatch} from 'qtype_sandbox/shell/glob';
import {LINE, Regex} from 'qtype_sandbox/shell/regex';
import {falsy, replaceAll, rtrim} from 'qtype_sandbox/shell/util';

const KNOWN = ['-name', '-iname', '-path', '-wholename', '-ipath', '-regex', '-type', '-user', '-group', '-size', '-perm',
    '-maxdepth', '-mindepth', '-printf'];
const MAX_TOKENS = 10000;
const UNITS = {'': 512, b: 512, c: 1, w: 2, k: 1024, M: 1048576, G: 1073741824};

/**
 * One run of find.
 */
class Find {
    /**
     * Create a run.
     *
     * @param {object} cmd
     */
    constructor(cmd) {
        this.cmd = cmd;
        this.tokens = [];
        this.pos = 0;
        this.hasaction = false;
        this.pruned = false;
        this.maxdepth = Infinity;
        this.mindepth = 0;
        this.depthfirst = false;
        this.batches = new Map();
        this.stopped = false;
    }

    execute() {
        const args = this.cmd.args.slice();
        const roots = [];
        while (args.length && !/^(-[^\n]|[()!]$)/.test(args[0])) {
            roots.push(args.shift());
        }
        if (args.length > MAX_TOKENS) {
            throw new LimitError('find expression is too long');
        }
        this.tokens = args;
        const expression = this.tokens.length ? this.parseOr() : ['true'];
        if (this.pos < this.tokens.length) {
            throw new ShellError("paths must precede expression: '" + this.tokens[this.pos] + "'");
        }
        for (const root of roots.length ? roots : ['.']) {
            const path = this.cmd.fs.resolve(root);
            if (!this.cmd.fs.exists(path) || this.cmd.fs.isBlocked(path)) {
                const reason = this.cmd.fs.isBlocked(path) ? 'Permission denied' : 'No such file or directory';
                this.cmd.error("'" + root + "': " + reason);
                continue;
            }
            this.visit(path, root, 0, expression);
        }
        for (const [argv, paths] of this.batches.values()) {
            this.executeCommand([...argv, ...paths]);
        }
    }

    visit(path, shown, depth, expression) {
        if (this.stopped) {
            return;
        }
        this.cmd.pulse();
        const node = this.cmd.fs.get(path);
        const isdir = node.type === 'dir';
        this.pruned = false;
        const test = () => {
            if (depth >= this.mindepth && this.evaluate(expression, path, shown, depth) && !this.hasaction) {
                this.cmd.out(shown + '\n');
            }
        };
        if (!this.depthfirst) {
            test();
        }
        if (isdir && !this.pruned && !this.stopped && depth < this.maxdepth && this.cmd.fs.exists(path)) {
            if (!this.cmd.fs.can(node, 'r')) {
                this.cmd.error("'" + shown + "': Permission denied");
            } else {
                for (const name of this.cmd.fs.list(path)) {
                    this.visit(normalize(name, path), rtrim(shown, '/') + '/' + name, depth + 1, expression);
                }
            }
        }
        if (this.depthfirst) {
            test();
        }
    }

    parseOr() {
        let left = this.parseAnd();
        while (['-o', '-or'].includes(this.tokens[this.pos] ?? '')) {
            this.pos++;
            left = ['or', left, this.parseAnd()];
        }
        return left;
    }

    parseAnd() {
        let left = this.parsePrimary();
        while (this.pos < this.tokens.length && !['-o', '-or', ')'].includes(this.tokens[this.pos])) {
            if (['-a', '-and'].includes(this.tokens[this.pos])) {
                this.pos++;
            }
            left = ['and', left, this.parsePrimary()];
        }
        return left;
    }

    parsePrimary() { // eslint-disable-line complexity
        if (this.pos >= this.tokens.length) {
            this.pos++;
            throw new ShellError('expected an expression');
        }
        const token = this.tokens[this.pos++];
        switch (token) {
            case '!':
            case '-not':
                return ['not', this.parsePrimary()];
            case '(': {
                const inner = this.parseOr();
                if ((this.tokens[this.pos++] ?? '') !== ')') {
                    throw new ShellError("invalid expression; expected to find a ')'");
                }
                return inner;
            }
            case '-depth':
                this.depthfirst = true;
                return ['true'];
            case '-true':
            case '-false':
            case '-empty':
            case '-readable':
            case '-writable':
            case '-executable':
            case '-prune':
                return [token.slice(1)];
            case '-print':
            case '-print0':
            case '-ls':
            case '-delete':
            case '-quit':
                this.hasaction = true;
                this.depthfirst = this.depthfirst || token === '-delete';
                return [token.slice(1)];
            case '-exec':
            case '-execdir':
                return this.parseExec();
        }
        const argument = this.tokens[this.pos] ?? null;
        if (!KNOWN.includes(token)) {
            throw new ShellError(token[0] === '-' ? "unknown predicate '" + token + "'"
                : "paths must precede expression: '" + token + "'");
        }
        if (argument === null) {
            throw new ShellError("missing argument to '" + token + "'");
        }
        this.pos++;
        return this.withArgument(token, argument);
    }

    withArgument(token, argument) {
        switch (token) {
            case '-maxdepth':
            case '-mindepth':
                if (!/^[0-9]+$/.test(argument)) {
                    throw new ShellError('Expected a positive decimal integer argument to ' + token + ", but got '"
                        + argument + "'");
                }
                this[token.slice(1)] = parseInt(argument, 10);
                return ['true'];
            case '-type':
                if (!/^[fdlbcps](,[fdlbcps])*$/.test(argument)) {
                    throw new ShellError('Unknown argument to -type: ' + argument);
                }
                return ['type', argument.split(',')];
            case '-size': {
                const m = /^([-+]?)(\d{1,12})([bcwkMG]?)$/.exec(argument);
                if (!m) {
                    throw new ShellError("Invalid argument '" + argument + "' to -size");
                }
                return ['size', m[1], parseInt(m[2], 10), UNITS[m[3]]];
            }
            case '-perm': {
                const m = /^([-/]?)([0-7]{1,4}|[ugoa]*[-+=][rwxst]+(,[ugoa]*[-+=][rwxst]+)*)$/.exec(argument);
                if (!m) {
                    throw new ShellError("invalid mode '" + argument + "'");
                }
                return ['perm', m[1], applyMode(m[2], {type: 'file', mode: 0})];
            }
            case '-regex':
                return ['regex', new Regex(argument, LINE)];
            case '-printf':
                this.hasaction = true;
                return ['printf', argument];
            case '-user':
            case '-group':
                return ['meta', token === '-user' ? 'owner' : 'group', argument];
        }
        const icase = token.startsWith('-i');
        return [token.endsWith('name') && token !== '-wholename' ? 'name' : 'path', argument, icase];
    }

    parseExec() {
        this.hasaction = true;
        const start = this.pos;
        const argv = [];
        while (this.pos < this.tokens.length) {
            const token = this.tokens[this.pos++];
            if (token === ';' && argv.length) {
                return ['exec', argv];
            }
            if (token === '+' && argv.length > 1 && argv[argv.length - 1] === '{}') {
                argv.pop();
                return ['batch', argv, start];
            }
            argv.push(token);
        }
        throw new ShellError("missing argument to '-exec'");
    }

    evaluate(e, path, shown, depth) { // eslint-disable-line complexity
        switch (e[0]) {
            case 'or':
                return this.evaluate(e[1], path, shown, depth) || this.evaluate(e[2], path, shown, depth);
            case 'and':
                return this.evaluate(e[1], path, shown, depth) && this.evaluate(e[2], path, shown, depth);
            case 'not':
                return !this.evaluate(e[1], path, shown, depth);
        }
        const fs = this.cmd.fs;
        const node = fs.get(path);
        if (node === null) {
            return false;
        }
        switch (e[0]) {
            case 'true':
                return true;
            case 'name': {
                const root = basename(fs.resolve(shown === '.' ? '/.' : shown)) === '/';
                return globMatch(e[1], root ? shown : basename(path), e[2]);
            }
            case 'path':
                return globMatch(e[1], shown, e[2]);
            case 'regex':
                return e[1].test(shown);
            case 'type':
                return e[1].includes(node.type[0]);
            case 'meta':
                return node[e[1]] === e[2];
            case 'empty':
                return node.type === 'dir' ? !fs.list(path).length : node.content === '';
            case 'readable':
            case 'writable':
            case 'executable':
                return fs.can(node, {readable: 'r', writable: 'w', executable: 'x'}[e[0]]);
            case 'size': {
                const blocks = Math.ceil(size(node) / e[3]);
                if (e[1] === '+') {
                    return blocks > e[2];
                }
                return e[1] === '-' ? blocks < e[2] : blocks === e[2];
            }
            case 'perm': {
                const bits = node.mode & e[2];
                if (e[1] === '-') {
                    return bits === e[2];
                }
                return e[1] === '/' ? bits !== 0 || e[2] === 0 : node.mode === e[2];
            }
        }
        return this.act(e, node, path, shown, depth);
    }

    act(e, node, path, shown, depth) {
        switch (e[0]) {
            case 'prune':
                this.pruned = true;
                return true;
            case 'quit':
                this.stopped = true;
                return true;
            case 'print':
            case 'print0':
                this.cmd.out(shown + (e[0] === 'print' ? '\n' : '\0'));
                return true;
            case 'ls':
                return this.executeCommand(['ls', '-ld', shown]) === 0;
            case 'printf':
                this.cmd.out(this.printf(e[1], node, shown, depth));
                return true;
            case 'delete':
                return this.remove(node, path, shown);
            case 'exec':
                return this.executeCommand(e[1].map((arg) => replaceAll('{}', shown, arg))) === 0;
            case 'batch':
                if (!this.batches.has(e[2])) {
                    this.batches.set(e[2], [e[1], []]);
                }
                this.batches.get(e[2])[1].push(shown);
                return true;
        }
        return false;
    }

    printf(format, node, shown, depth) {
        const slash = shown.lastIndexOf('/');
        let file = shown;
        if (slash !== -1) {
            file = shown.slice(slash + 1);
            file = falsy(file) ? '/' : file;
        }
        const values = {'%p': shown, '%f': file, '%h': slash === -1 ? '.' : shown.slice(0, slash),
            '%s': String(size(node)), '%m': node.mode.toString(8), '%M': modeString(node), '%u': node.owner,
            '%g': node.group, '%d': String(depth), '%y': node.type[0], '%%': '%'};
        return escapes(format, false)[0].replace(/%[pfhsmMugdy%]/g, (m) => values[m]);
    }

    remove(node, path, shown) {
        if (path === this.cmd.fs.cwd) {
            return true;
        }
        try {
            if (node.type === 'dir') {
                this.cmd.fs.rmdir(path, shown);
            } else {
                this.cmd.fs.remove(path, false, shown);
            }
            return true;
        } catch (err) {
            if (err instanceof LimitError || !(err instanceof ShellError)) {
                throw err;
            }
            this.cmd.error("cannot delete '" + shown + "': " + err.message.replace(/^[^]*: /, ''));
            return false;
        }
    }

    executeCommand(argv) {
        this.cmd.shell.tick();
        const [chunks, status] = this.cmd.shell.call(argv);
        for (const [fd, text] of chunks) {
            this.cmd.emit(fd, text);
        }
        return status;
    }
}

/**
 * Run find.
 *
 * @param {object} cmd
 */
export const run = (cmd) => new Find(cmd).execute();
