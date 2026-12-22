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
 * The diff utility with normal and unified output.
 *
 * @module     qtype_sandbox/shell/diff
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, ShellError} from 'qtype_sandbox/shell/errors';
import {lines} from 'qtype_sandbox/shell/command';
import {basename} from 'qtype_sandbox/shell/filesystem';
import {lower} from 'qtype_sandbox/shell/regex';
import {rtrim, strcmp} from 'qtype_sandbox/shell/util';

const MAX_EDITS = 2000;

const split = (cmd, text) => {
    const list = lines(text).map((line) => line + '\n');
    if (list.length && !text.endsWith('\n')) {
        list[list.length - 1] = list[list.length - 1].slice(0, -1);
    }
    let keys = list;
    if (cmd.has('w')) {
        keys = keys.map((k) => k.replace(/[ \t\n\v\f\r]+/g, ''));
    } else if (cmd.has('b')) {
        keys = keys.map((k) => k.replace(/[ \t\n\v\f\r]+$/, '').replace(/[ \t\n\v\f\r]+/g, ' '));
    }
    return [list, cmd.has('i') ? keys.map(lower) : keys];
};

const trace = (cmd, a, b, base, aend, bend) => {
    const n = aend - base;
    const m = bend - base;
    const v = new Map([[1, 0]]);
    const history = [];
    search: // eslint-disable-line no-labels
    for (let d = 0; d <= n + m; d++) {
        if (d > MAX_EDITS) {
            throw new LimitError('files differ too much');
        }
        cmd.shell.checkTime();
        const row = new Map();
        for (let k = -d; k <= d; k += 2) {
            const down = k === -d || (k !== d && (v.get(k - 1) ?? -1) < (v.get(k + 1) ?? -1));
            let x = down ? (v.get(k + 1) ?? 0) : v.get(k - 1) + 1;
            let y = x - k;
            while (x < n && y < m && y >= 0 && a[base + x] === b[base + y]) {
                x++;
                y++;
            }
            row.set(k, [x, down]);
            v.set(k, x);
            if (x >= n && y >= m) {
                history.push(row);
                break search; // eslint-disable-line no-labels
            }
        }
        history.push(row);
    }
    const script = [];
    let k = n - m;
    for (let d = history.length - 1; d > 0; d--) {
        const down = history[d].get(k)[1];
        k = down ? k + 1 : k - 1;
        const x = history[d - 1].get(k)[0];
        script.push(down ? ['+', base + x - k] : ['-', base + x]);
    }
    return script;
};

const shift = (changed, list) => {
    const n = list.length;
    for (let i = n - 1; i >= 0; i--) {
        if (!changed.has(i) || changed.has(i + 1)) {
            continue;
        }
        let start = i;
        while (changed.has(start - 1)) {
            start--;
        }
        let end = i;
        while (end + 1 < n && !changed.has(end + 1) && list[start] === list[end + 1]) {
            changed.delete(start);
            changed.add(end + 1);
            start++;
            end++;
        }
        i = Math.min(i, start);
    }
};

const changesOf = (cmd, a, b) => {
    let n = a.length;
    let m = b.length;
    let prefix = 0;
    while (prefix < n && prefix < m && a[prefix] === b[prefix]) {
        prefix++;
    }
    while (n > prefix && m > prefix && a[n - 1] === b[m - 1]) {
        n--;
        m--;
    }
    const removed = new Set();
    const added = new Set();
    for (const [kind, index] of trace(cmd, a, b, prefix, n, m)) {
        (kind === '-' ? removed : added).add(index);
    }
    shift(removed, a);
    shift(added, b);
    const changes = [];
    let i = 0;
    let j = 0;
    while (i < a.length || j < b.length) {
        if (!removed.has(i) && !added.has(j)) {
            i++;
            j++;
            continue;
        }
        const [si, sj] = [i, j];
        while (removed.has(i)) {
            i++;
        }
        while (added.has(j)) {
            j++;
        }
        changes.push([si, i, sj, j]);
    }
    return changes;
};

const printLines = (cmd, marker, list) => {
    for (const line of list) {
        cmd.out(marker + line + (line.endsWith('\n') ? '' : '\n\\ No newline at end of file\n'));
    }
};

const normal = (cmd, a, b, changes) => {
    const range = (from, to) => (to - from > 1 ? (from + 1) + ',' + to : String(to));
    for (const [a1, a2, b1, b2] of changes) {
        let kind = 'c';
        if (a1 === a2) {
            kind = 'a';
        } else if (b1 === b2) {
            kind = 'd';
        }
        cmd.out(range(a1, a2) + kind + range(b1, b2) + '\n');
        printLines(cmd, '< ', a.slice(a1, a2));
        cmd.out(kind === 'c' ? '---\n' : '');
        printLines(cmd, '> ', b.slice(b1, b2));
    }
};

const unified = (cmd, a, b, changes, context) => {
    const hunks = [];
    for (const change of changes) {
        const last = hunks[hunks.length - 1];
        if (last && change[0] - last[last.length - 1][1] <= 2 * context) {
            last.push(change);
        } else {
            hunks.push([change]);
        }
    }
    const range = (start, length) => {
        if (length === 1) {
            return String(start + 1);
        }
        return (length === 0 ? start : start + 1) + ',' + length;
    };
    for (const hunk of hunks) {
        const lead = Math.min(context, hunk[0][0]);
        const final = hunk[hunk.length - 1];
        const trail = Math.min(context, a.length - final[1]);
        const [astart, bstart] = [hunk[0][0] - lead, hunk[0][2] - lead];
        cmd.out('@@ -' + range(astart, final[1] + trail - astart) + ' +' + range(bstart, final[3] + trail - bstart) + ' @@\n');
        let at = astart;
        for (const [a1, a2, b1, b2] of hunk) {
            printLines(cmd, ' ', a.slice(at, a1));
            printLines(cmd, '-', a.slice(a1, a2));
            printLines(cmd, '+', b.slice(b1, b2));
            at = a2;
        }
        printLines(cmd, ' ', a.slice(at, at + trail));
    }
};

const files = (cmd, old, now, header) => {
    const left = cmd.read(old, null, 2);
    const right = cmd.read(now, null, 2);
    if (left === null || right === null) {
        return;
    }
    const [a, akeys] = split(cmd, left);
    const [b, bkeys] = split(cmd, right);
    if (akeys.length === bkeys.length && akeys.every((key, i) => key === bkeys[i])) {
        cmd.out(cmd.has('s') ? 'Files ' + old + ' and ' + now + ' are identical\n' : '');
        return;
    }
    cmd.status = Math.max(1, cmd.status);
    if (cmd.has('q')) {
        cmd.out('Files ' + old + ' and ' + now + ' differ\n');
        return;
    }
    const changes = changesOf(cmd, akeys, bkeys);
    cmd.out(header);
    if (cmd.has('uU')) {
        cmd.out('--- ' + old + '\n+++ ' + now + '\n');
        unified(cmd, a, b, changes, Math.max(0, cmd.number('U', 3, 'context length', 2)));
    } else {
        normal(cmd, a, b, changes);
    }
};

const directories = (cmd, old, now) => {
    cmd.shell.tick();
    const first = cmd.fs.list(cmd.fs.resolve(old));
    const second = cmd.fs.list(cmd.fs.resolve(now));
    const names = [...new Set([...first, ...second])].sort(strcmp);
    for (const name of names) {
        if (!second.includes(name) || !first.includes(name)) {
            cmd.out('Only in ' + (first.includes(name) ? old : now) + ': ' + name + '\n');
            cmd.status = Math.max(1, cmd.status);
            continue;
        }
        const left = old + '/' + name;
        const right = now + '/' + name;
        const isdir = cmd.fs.isDir(cmd.fs.resolve(left));
        if (isdir !== cmd.fs.isDir(cmd.fs.resolve(right))) {
            const kinds = isdir ? ['directory', 'regular file'] : ['regular file', 'directory'];
            cmd.out('File ' + left + ' is a ' + kinds[0] + ' while file ' + right + ' is a ' + kinds[1] + '\n');
            cmd.status = Math.max(1, cmd.status);
        } else if (!isdir) {
            const options = ['r', 'u', 'i', 'w', 'b'].filter((o) => cmd.has(o)).map((o) => '-' + o).join(' ');
            files(cmd, left, right, 'diff ' + (options === '' ? '' : options + ' ') + left + ' ' + right + '\n');
        } else if (cmd.has('r')) {
            directories(cmd, left, right);
        } else {
            cmd.out('Common subdirectories: ' + left + ' and ' + right + '\n');
        }
    }
};

/**
 * Run diff.
 *
 * @param {object} cmd
 */
export const run = (cmd) => {
    cmd.args = cmd.args.map((arg) => arg.replace(/^-(\d+)$/, '-U$1'));
    cmd.parseOptions('uU:qsiwbBrNa', {unified: 'u', brief: 'q', 'report-identical-files': 's',
        'ignore-case': 'i', 'ignore-all-space': 'w', 'ignore-space-change': 'b', recursive: 'r', 'new-file': 'N'}, 2);
    if (cmd.has('B')) {
        throw new ShellError('option -B is not supported', 2);
    }
    cmd.needOperands(2, 2);
    if (cmd.args.length > 2) {
        throw new ShellError("extra operand '" + cmd.args[2] + "'", 2);
    }
    let [old, now] = cmd.args;
    const olddir = old !== '-' && cmd.fs.isDir(cmd.fs.resolve(old));
    const newdir = now !== '-' && cmd.fs.isDir(cmd.fs.resolve(now));
    if (olddir && newdir) {
        directories(cmd, rtrim(old, '/'), rtrim(now, '/'));
        return;
    }
    old = olddir ? rtrim(old, '/') + '/' + basename(cmd.fs.resolve(now)) : old;
    now = newdir ? rtrim(now, '/') + '/' + basename(cmd.fs.resolve(old)) : now;
    files(cmd, old, now, '');
};
