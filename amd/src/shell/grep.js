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
 * The grep utility, also available as egrep and fgrep.
 *
 * @module     qtype_sandbox/shell/grep
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* eslint-disable no-bitwise */
import {ShellError} from 'qtype_sandbox/shell/errors';
import {lines} from 'qtype_sandbox/shell/command';
import {basename, dirname} from 'qtype_sandbox/shell/filesystem';
import {globMatch} from 'qtype_sandbox/shell/glob';
import {EXTENDED, FIXED, ICASE, LINE, PERL, Regex, WORD, validUtf8} from 'qtype_sandbox/shell/regex';
import {ltrim, rtrim} from 'qtype_sandbox/shell/util';

/**
 * One run of grep.
 */
class Grep {
    /**
     * Create a run.
     *
     * @param {object} cmd
     */
    constructor(cmd) {
        this.cmd = cmd;
        this.patterns = [];
        this.count = 0;
    }

    execute() { // eslint-disable-line complexity
        const cmd = this.cmd;
        for (let i = 0; i < cmd.args.length; i++) {
            const arg = cmd.args[i];
            if (arg === '--') {
                break;
            }
            if (/^-\d+$/.test(arg) && !/^-[a-zA-Z]*[efmABC]$/.test(cmd.args[i - 1] ?? '')) {
                cmd.args[i] = '-C' + arg.slice(1);
            }
        }
        cmd.parseOptions('EFGPivclLnoqswxrRhHUZe:f:m:A:B:C:aIy1:2:3:', {'extended-regexp': 'E', 'fixed-strings': 'F',
            'basic-regexp': 'G', 'perl-regexp': 'P', 'ignore-case': 'i', 'invert-match': 'v', count: 'c',
            'files-with-matches': 'l', 'files-without-match': 'L', 'line-number': 'n', 'only-matching': 'o',
            quiet: 'q', silent: 'q', 'no-messages': 's', 'word-regexp': 'w', 'line-regexp': 'x',
            recursive: 'r', 'no-filename': 'h', 'with-filename': 'H', regexp: 'e', file: 'f',
            'max-count': 'm', 'after-context': 'A', 'before-context': 'B', context: 'C', text: 'a',
            color: 'y', colour: 'y', include: '1', exclude: '2', 'exclude-dir': '3'}, 2);
        this.compilePatterns();
        const recursive = cmd.has('rR');
        const operands = cmd.args.length ? cmd.args : [recursive ? '.' : '-'];
        const files = [];
        for (const name of operands) {
            const path = cmd.fs.resolve(name);
            if (name !== '-' && recursive && cmd.fs.isDir(path)) {
                files.push(...this.tree(path, cmd.args.length ? rtrim(name, '/') + '/' : ''));
            } else {
                files.push(name);
            }
        }
        const named = cmd.has('H') || (!cmd.has('h') && (operands.length > 1 || recursive));
        let selected = false;
        for (const file of files) {
            const text = this.read(file);
            if (text === null) {
                continue;
            }
            this.search(text, file === '-' ? '(standard input)' : file, named);
            selected = selected || (this.count > 0) !== cmd.has('L');
            if (selected && cmd.has('q')) {
                cmd.status = 0;
                return;
            }
        }
        cmd.status = cmd.status || (selected ? 0 : 1);
    }

    compilePatterns() {
        const cmd = this.cmd;
        const sources = cmd.values('e').slice();
        for (const file of cmd.values('f')) {
            const text = cmd.read(file, null, 2);
            if (text === null) {
                throw new ShellError('no pattern file', 2);
            }
            sources.push(...lines(text));
        }
        if (!cmd.has('ef')) {
            if (!cmd.args.length) {
                throw new ShellError('usage: grep [OPTION]... PATTERNS [FILE]...', 2);
            }
            sources.push(cmd.args.shift());
        }
        let flags = cmd.has('E') || cmd.name === 'egrep' ? EXTENDED : 0;
        flags = cmd.has('P') ? PERL : flags;
        flags = cmd.has('F') || cmd.name === 'fgrep' ? FIXED : flags;
        flags |= cmd.has('i') ? ICASE : 0;
        flags |= cmd.has('w') ? WORD : 0;
        flags |= cmd.has('x') ? LINE : 0;
        for (const source of sources) {
            for (const pattern of source.split('\n')) {
                try {
                    this.patterns.push(new Regex(pattern, flags));
                } catch (e) {
                    if (!(e instanceof ShellError)) {
                        throw e;
                    }
                    throw new ShellError(e.message, 2);
                }
            }
        }
    }

    tree(dir, prefix) {
        const matches = (letter, name) => this.cmd.values(letter).some((glob) => globMatch(glob, name));
        const files = [];
        const skipped = new Set();
        for (const path of this.cmd.fs.walk(dir)) {
            const name = basename(path);
            if (skipped.has(dirname(path))) {
                skipped.add(path);
                continue;
            }
            if (this.cmd.fs.isDir(path)) {
                if (matches('3', name)) {
                    skipped.add(path);
                }
                continue;
            }
            if (!matches('2', name) && (!this.cmd.has('1') || matches('1', name))) {
                files.push(prefix + ltrim(path.slice(dir.length), '/'));
            }
        }
        return files;
    }

    read(file) {
        if (!this.cmd.has('s')) {
            return this.cmd.read(file, null, 2);
        }
        try {
            return file === '-' ? this.cmd.stdin.readAll() : this.cmd.fs.read(this.cmd.fs.resolve(file), file);
        } catch (e) {
            if (!(e instanceof ShellError)) {
                throw e;
            }
            this.cmd.status = 2;
            return null;
        }
    }

    search(text, name, named) {
        const cmd = this.cmd;
        this.count = 0;
        const limit = cmd.number('m', Infinity, 'max count', 2);
        const context = cmd.number('C', 0, 'context length argument', 2);
        const before = cmd.number('B', context, 'context length argument', 2);
        const after = cmd.number('A', context, 'context length argument', 2);
        const quiet = cmd.has('qclL');
        const list = lines(text);
        let printed = -1;
        let until = -1;
        for (let i = 0; i < list.length; i++) {
            const line = list[i];
            cmd.pulse();
            if (this.count >= limit && i > until) {
                break;
            }
            const hit = this.count < limit && this.matches(line) !== cmd.has('v');
            if (!hit) {
                if (i <= until && !quiet) {
                    this.printLine(line, i, name, named, '-');
                    printed = i;
                }
                continue;
            }
            this.count++;
            if (quiet) {
                if (!cmd.has('c')) {
                    break;
                }
                continue;
            }
            const start = Math.max(printed + 1, i - before);
            if ((before || after) && printed >= 0 && start > printed + 1) {
                cmd.out('--\n');
            }
            for (let j = start; j < i; j++) {
                this.printLine(list[j], j, name, named, '-');
            }
            this.printLine(line, i, name, named, ':');
            printed = i;
            until = i + after;
        }
        if (cmd.has('q')) {
            return;
        }
        if (cmd.has('lL')) {
            cmd.out((this.count > 0) === cmd.has('l') ? name + '\n' : '');
        } else if (cmd.has('c')) {
            cmd.out((named ? name + ':' : '') + this.count + '\n');
        }
    }

    matches(line) {
        return this.patterns.some((pattern) => pattern.test(line));
    }

    printLine(line, index, name, named, mark) {
        const prefix = (named ? name + mark : '') + (this.cmd.has('n') ? (index + 1) + mark : '');
        if (!this.cmd.has('o')) {
            this.cmd.out(prefix + line + '\n');
            return;
        }
        if (mark === '-' || this.cmd.has('v')) {
            return;
        }
        line = validUtf8(line);
        let offset = 0;
        for (;;) {
            let best = null;
            for (const pattern of this.patterns) {
                for (const m of pattern.matchesFrom(line, offset)) {
                    if (m[1] === 0) {
                        continue;
                    }
                    if (best === null || m[0] < best[0] || (m[0] === best[0] && m[1] > best[1])) {
                        best = m;
                    }
                    break;
                }
            }
            if (best === null) {
                return;
            }
            this.cmd.out(prefix + line.substr(best[0], best[1]) + '\n');
            offset = best[0] + best[1];
        }
    }
}

/**
 * Run grep.
 *
 * @param {object} cmd
 */
export const run = (cmd) => new Grep(cmd).execute();
