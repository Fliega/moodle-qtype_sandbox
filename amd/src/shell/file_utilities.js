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
 * Utilities that list, create, change and remove files.
 *
 * @module     qtype_sandbox/shell/file_utilities
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* eslint-disable no-bitwise */
import {LimitError, ShellError} from 'qtype_sandbox/shell/errors';
import {NULL_DEVICE, basename as baseOf, dirname as dirOf, modeString, normalize} from 'qtype_sandbox/shell/filesystem';
import {convF} from 'qtype_sandbox/shell/format';
import {falsy, ltrim, octal, rtrim, strPad, substrCount, trim} from 'qtype_sandbox/shell/util';

const DATE = 'Jan  1 00:00';
const DIR_SIZE = 4096;

const byName = (a, b) => (a[0] < b[0] ? -1 : (a[0] > b[0] ? 1 : 0)); // eslint-disable-line no-nested-ternary

/**
 * Size of a node in bytes.
 *
 * @param {object} node
 * @returns {number}
 */
export const size = (node) => (node.type === 'dir' ? DIR_SIZE : node.content.length);

const links = (fs, path) => {
    if (!fs.isDir(path)) {
        return 1;
    }
    let count = 2;
    for (const name of fs.list(path)) {
        count += fs.isDir(normalize(name, path)) ? 1 : 0;
    }
    return count;
};

const human = (bytes) => {
    if (bytes < 1024) {
        return String(bytes);
    }
    let value = bytes;
    let unit = -1;
    while (value >= 1024) {
        value /= 1024;
        unit++;
    }
    const text = value < 10 ? convF(Math.ceil(value * 10) / 10, 1) : String(Math.ceil(value));
    return text + 'KMGT'[unit];
};

const lsSort = (cmd, entries) => {
    entries = entries.slice().sort(byName);
    if (cmd.has('S')) {
        entries.sort((a, b) => size(cmd.fs.get(b[1])) - size(cmd.fs.get(a[1])));
    }
    return cmd.has('r') ? entries.reverse() : entries;
};

const lsEntries = (cmd, entries) => {
    const rows = [];
    const widths = [0, 0, 0, 0];
    for (const [name, path] of entries) {
        const node = cmd.fs.get(path);
        const isdir = node.type === 'dir';
        let suffix = isdir && cmd.has('Fp') ? '/' : '';
        if (!isdir && cmd.has('F') && (node.mode & 0o111)) {
            suffix = '*';
        }
        const bytes = size(node);
        const row = [String(links(cmd.fs, path)), cmd.has('g') ? '' : node.owner, cmd.has('o') ? '' : node.group,
            cmd.has('h') ? human(bytes) : String(bytes)];
        row.forEach((text, i) => {
            widths[i] = Math.max(widths[i], text.length);
        });
        rows.push([modeString(node), row, name + suffix]);
    }
    let out = '';
    for (const [mode, row, name] of rows) {
        if (cmd.has('lgon')) {
            out += mode + ' ' + strPad(row[0], widths[0], ' ', true) + ' '
                + (widths[1] ? strPad(row[1], widths[1]) + ' ' : '')
                + (widths[2] ? strPad(row[2], widths[2]) + ' ' : '')
                + strPad(row[3], widths[3], ' ', true) + ' ' + DATE + ' ';
        }
        out += name + '\n';
    }
    return out;
};

const unique = (entries) => {
    const map = new Map();
    for (const [name, path] of entries) {
        map.set(name, path);
    }
    return [...map];
};

const lsDirectory = (cmd, name, path, header, first) => {
    cmd.shell.tick();
    if (!cmd.fs.can(cmd.fs.get(path), 'r')) {
        cmd.error("cannot open directory '" + name + "': Permission denied", 2);
        return;
    }
    let entries = cmd.has('a') ? [['.', path], ['..', dirOf(path)]] : [];
    for (const child of cmd.fs.list(path)) {
        if (child[0] !== '.' || cmd.has('aA')) {
            entries.push([child, normalize(child, path)]);
        }
    }
    entries = lsSort(cmd, unique(entries));
    cmd.out(header ? (first ? '' : '\n') + name + ':\n' : '');
    if (cmd.has('lgon')) {
        let blocks = 0;
        for (const [, entry] of entries) {
            blocks += Math.ceil(size(cmd.fs.get(entry)) / 4096) * 4;
        }
        cmd.out('total ' + (cmd.has('h') ? human(blocks * 1024) : blocks) + '\n');
    }
    cmd.out(lsEntries(cmd, entries));
    if (!cmd.has('R')) {
        return;
    }
    for (const [child, entry] of entries) {
        if (child !== '.' && child !== '..' && cmd.fs.isDir(entry)) {
            lsDirectory(cmd, rtrim(name, '/') + '/' + child, entry, true, false);
        }
    }
};

/**
 * The ls utility.
 *
 * @param {object} cmd
 */
export const ls = (cmd) => {
    cmd.parseOptions('alA1RdhSrFptgoin', {all: 'a', 'almost-all': 'A', recursive: 'R', directory: 'd',
        'human-readable': 'h', reverse: 'r', classify: 'F'}, 2);
    const files = [];
    let dirs = [];
    for (const name of cmd.args.length ? cmd.args : ['.']) {
        const path = cmd.fs.resolve(name);
        const node = cmd.fs.get(path);
        if (cmd.fs.isBlocked(path)) {
            cmd.error("cannot access '" + name + "': Permission denied", 2);
        } else if (node === null) {
            cmd.error("cannot access '" + name + "': No such file or directory", 2);
        } else if (node.type === 'dir' && !cmd.has('d')) {
            dirs.push([name, path]);
        } else {
            files.push([name, path]);
        }
    }
    cmd.out(lsEntries(cmd, lsSort(cmd, unique(files))));
    dirs = unique(dirs).sort(byName);
    if (cmd.has('r')) {
        dirs.reverse();
    }
    const header = cmd.args.length > 1 || cmd.has('R');
    let first = !unique(files).length;
    for (const [name, path] of dirs) {
        lsDirectory(cmd, name, path, header, first);
        first = false;
    }
};

/**
 * The stat utility.
 *
 * @param {object} cmd
 */
export const stat = (cmd) => {
    cmd.parseOptions('c:L', {format: 'c', printf: 'c'});
    cmd.needOperands(1);
    const format = cmd.value('c');
    for (const name of cmd.args) {
        const path = cmd.fs.resolve(name);
        const node = cmd.fs.get(path);
        if (node === null || cmd.fs.isBlocked(path)) {
            cmd.error("cannot statx '" + name + "': " + (node === null ? 'No such file or directory' : 'Permission denied'));
            continue;
        }
        let type = 'directory';
        if (node.type !== 'dir') {
            type = node.content === '' ? 'regular empty file' : 'regular file';
        }
        const values = {'%a': node.mode.toString(8), '%A': modeString(node), '%U': node.owner,
            '%G': node.group, '%s': String(size(node)), '%n': name, '%F': type,
            '%h': String(links(cmd.fs, path)), '%N': "'" + name + "'", '%%': '%'};
        if (format !== null) {
            cmd.out(format.replace(/%[aAUGsnFhN%]/g, (m) => values[m]) + '\n');
            continue;
        }
        cmd.out('  File: ' + name + '\n  Size: ' + values['%s'] + '\t' + type + '\nAccess: ('
            + octal(node.mode, 4) + '/' + values['%A'] + ')  Uid: ' + node.owner + '  Gid: ' + node.group + '\n');
    }
};

const targets = (cmd, names) => {
    const list = [];
    for (const name of names) {
        const path = cmd.fs.resolve(name);
        if (!cmd.fs.exists(path) || cmd.fs.isBlocked(path)) {
            cmd.error("cannot access '" + name + "': " + (cmd.fs.exists(path) ? 'Permission denied' : 'No such file or directory'));
            continue;
        }
        list.push([path, name]);
        if (cmd.has('R') && cmd.fs.isDir(path)) {
            for (const child of cmd.fs.walk(path)) {
                list.push([child, rtrim(name, '/') + '/' + ltrim(child.slice(path.length), '/')]);
            }
        }
    }
    return list;
};

const SPECIAL = {u: 0o4000, g: 0o2000, o: 0};

const modeBits = (perms, cls, shift, mode, isdir) => {
    const copy = {u: 6, g: 3, o: 0};
    if (Object.prototype.hasOwnProperty.call(copy, perms)) {
        return ((mode >> copy[perms]) & 7) << shift;
    }
    let bits = 0;
    for (const [letter, bit] of [['r', 4], ['w', 2], ['x', 1]]) {
        bits |= perms.includes(letter) ? bit << shift : 0;
    }
    if (perms.includes('X') && (isdir || (mode & 0o111))) {
        bits |= 1 << shift;
    }
    if (perms.includes('s')) {
        bits |= SPECIAL[cls];
    }
    return bits | (perms.includes('t') && cls === 'o' ? 0o1000 : 0);
};

/**
 * New mode of a node for a chmod specification.
 *
 * @param {string} spec
 * @param {object} node
 * @returns {number}
 */
export const applyMode = (spec, node) => {
    if (/^[0-7]+$/.test(spec)) {
        const keep = node.type === 'dir' && spec.length < 5 ? node.mode & 0o6000 : 0;
        return parseInt(spec, 8) | keep;
    }
    let mode = node.mode;
    for (const clause of spec.split(',')) {
        const m = /^([ugoa]*)([^\n]*)$/.exec(clause) || ['', '', ''];
        const limit = m[1] === '' ? 0o7755 : 0o7777;
        const who = m[1] === '' || m[1].includes('a') ? 'ugo' : m[1];
        for (const [, op, perms] of m[2].matchAll(/([-+=])([rwxXstugo]*)/g)) {
            let bits = 0;
            let cleared = 0;
            for (const [cls, shift] of [['u', 6], ['g', 3], ['o', 0]]) {
                if (who.includes(cls)) {
                    bits |= modeBits(perms, cls, shift, mode, node.type === 'dir');
                    cleared |= 7 << shift;
                    cleared |= node.type === 'dir' ? 0 : SPECIAL[cls];
                }
            }
            bits &= limit;
            if (op === '+') {
                mode |= bits;
            } else if (op === '-') {
                mode &= ~bits;
            } else {
                mode = (mode & ~cleared) | bits;
            }
        }
    }
    return mode;
};

/**
 * The chmod utility.
 *
 * @param {object} cmd
 */
export const chmod = (cmd) => {
    if (cmd.args.length && /^-[rwxXst]+$/.test(cmd.args[0])) {
        cmd.args.unshift('--');
    }
    cmd.parseOptions('Rvcf', {recursive: 'R'});
    cmd.needOperands(2);
    const spec = cmd.args.shift();
    if (!/^([0-7]{1,4}|[ugoa]*([-+=]([rwxXst]*|[ugo]))+(,[ugoa]*([-+=]([rwxXst]*|[ugo]))+)*)$/.test(spec)) {
        throw new ShellError("invalid mode: '" + spec + "'");
    }
    for (const [path, name] of targets(cmd, cmd.args)) {
        const node = cmd.fs.get(path);
        if (cmd.fs.user !== 'root' && node.owner !== cmd.fs.user) {
            cmd.error("changing permissions of '" + name + "': Operation not permitted");
            continue;
        }
        cmd.fs.updateMeta(path, {mode: applyMode(spec, node)});
    }
};

const changeOwner = (cmd, changes) => {
    const what = 'owner' in changes ? 'ownership' : 'group';
    for (const [path, name] of targets(cmd, cmd.args)) {
        const node = cmd.fs.get(path);
        const allowed = cmd.fs.user === 'root' || (node.owner === cmd.fs.user
            && (changes.owner ?? node.owner) === node.owner
            && [...cmd.fs.groups, node.group].includes(changes.group ?? node.group));
        if (!allowed) {
            cmd.error('changing ' + what + " of '" + name + "': Operation not permitted");
            continue;
        }
        cmd.fs.updateMeta(path, changes);
    }
};

/**
 * The chown utility.
 *
 * @param {object} cmd
 */
export const chown = (cmd) => {
    cmd.parseOptions('Rvcfh', {recursive: 'R'});
    cmd.needOperands(2);
    const spec = cmd.args.shift();
    const m = /^([A-Za-z_][\w-]*\$?)?(?:[:.]([A-Za-z_][\w-]*)?)?$/.exec(spec);
    if (!m) {
        throw new ShellError("invalid user: '" + spec + "'");
    }
    const changes = {};
    if ((m[1] ?? '') !== '') {
        changes.owner = m[1];
        if (spec.endsWith(':')) {
            changes.group = m[1];
        }
    }
    if ((m[2] ?? '') !== '') {
        changes.group = m[2];
    }
    changeOwner(cmd, changes);
};

/**
 * The chgrp utility.
 *
 * @param {object} cmd
 */
export const chgrp = (cmd) => {
    cmd.parseOptions('Rvcfh', {recursive: 'R'});
    cmd.needOperands(2);
    changeOwner(cmd, {group: cmd.args.shift()});
};

const attempt = (cmd, operation) => {
    try {
        operation();
        return true;
    } catch (e) {
        if (e instanceof LimitError || !(e instanceof ShellError)) {
            throw e;
        }
        cmd.error(e.message);
        return false;
    }
};

/**
 * The mkdir utility.
 *
 * @param {object} cmd
 */
export const mkdir = (cmd) => {
    cmd.parseOptions('pm:v', {parents: 'p', mode: 'm'});
    cmd.needOperands(1);
    const mode = cmd.value('m');
    if (mode !== null && !/^([0-7]{3,4}|[ugoa]*[-+=][rwxXst]*(,[ugoa]*[-+=][rwxXst]*)*)$/.test(mode)) {
        throw new ShellError("invalid mode '" + mode + "'");
    }
    for (const name of cmd.args) {
        const path = cmd.fs.resolve(name);
        const isnew = !cmd.fs.exists(path);
        const created = [];
        for (let parent = path; !cmd.fs.exists(parent); parent = dirOf(parent)) {
            created.push(parent === path ? name : dirOf(created.length ? created[created.length - 1] : name));
        }
        if (attempt(cmd, () => cmd.fs.mkdir(path, cmd.has('p'), name)) && cmd.has('v')) {
            for (const shown of created.reverse()) {
                cmd.out("mkdir: created directory '" + shown + "'\n");
            }
        }
        if (mode !== null && isnew && cmd.fs.exists(path)) {
            const node = {...cmd.fs.get(path), mode: 0o777};
            cmd.fs.updateMeta(path, {mode: applyMode(mode, node)});
        }
    }
};

/**
 * The rmdir utility.
 *
 * @param {object} cmd
 */
export const rmdir = (cmd) => {
    cmd.parseOptions('pv', {parents: 'p'});
    cmd.needOperands(1);
    for (const name of cmd.args) {
        let path = cmd.fs.resolve(name);
        let shown = rtrim(name, '/');
        let depth = cmd.has('p') ? substrCount(trim(name, '/'), '/') + 1 : 1;
        while (depth-- > 0) {
            const target = path;
            const label = shown;
            if (!attempt(cmd, () => cmd.fs.rmdir(target, label))) {
                break;
            }
            path = dirOf(path);
            shown = shown.slice(0, Math.max(0, shown.lastIndexOf('/')));
        }
    }
};

/**
 * The rm utility.
 *
 * @param {object} cmd
 */
export const rm = (cmd) => {
    cmd.parseOptions('rRfdiv', {recursive: 'r', force: 'f', dir: 'd'});
    if (!cmd.args.length && cmd.has('f')) {
        return;
    }
    cmd.needOperands(1);
    for (const name of cmd.args) {
        const path = cmd.fs.resolve(name);
        if (!cmd.fs.exists(path) && cmd.has('f')) {
            continue;
        }
        if (['.', '..'].includes(baseOf(rtrim(name, '/')))) {
            cmd.error("refusing to remove '.' or '..' directory: skipping '" + name + "'");
            continue;
        }
        if (cmd.has('d') && cmd.fs.isDir(path) && !cmd.fs.list(path).length) {
            attempt(cmd, () => cmd.fs.rmdir(path, name));
            continue;
        }
        attempt(cmd, () => cmd.fs.remove(path, cmd.has('rR'), name));
        if (cmd.has('v') && !cmd.fs.exists(path)) {
            cmd.out("removed '" + name + "'\n");
        }
    }
};

const transfers = (cmd) => {
    let target = cmd.value('t');
    if (target === null) {
        if (cmd.args.length < 2) {
            throw new ShellError(cmd.args.length ? "missing destination file operand after '" + cmd.args[0] + "'"
                : 'missing file operand');
        }
        target = cmd.args.pop();
    }
    const isdir = cmd.fs.isDir(cmd.fs.resolve(target)) && !cmd.has('T');
    if (!isdir && (cmd.args.length > 1 || cmd.value('t') !== null)) {
        throw new ShellError("target '" + target + "' is not a directory");
    }
    return cmd.args.map((source) => {
        const name = baseOf(cmd.fs.resolve(source));
        return [source, isdir ? rtrim(target, '/') + '/' + ltrim(name, '/') : target];
    });
};

const copyTree = (cmd, from, to, source, target) => {
    const paths = [from, ...(cmd.fs.isDir(from) ? cmd.fs.walk(from) : [])];
    for (const path of paths) {
        const tail = path.slice(from.length);
        const copy = to + tail;
        const node = cmd.fs.get(path);
        const exists = cmd.fs.exists(copy);
        if (exists && cmd.has('n')) {
            continue;
        }
        const isdir = (node?.type ?? 'file') === 'dir';
        if (exists && isdir !== cmd.fs.isDir(copy)) {
            cmd.error(isdir ? "cannot overwrite non-directory '" + target + tail + "' with directory '" + source
                + tail + "'" : "cannot overwrite directory '" + target + tail + "' with non-directory");
            continue;
        }
        const done = attempt(cmd, () => {
            if (!isdir) {
                cmd.fs.copyFile(path, copy, source + tail, target + tail);
            } else if (!exists) {
                cmd.fs.mkdir(copy, false, target + tail);
            }
        });
        if (!done || node === null) {
            continue;
        }
        if (cmd.has('pa')) {
            const changes = {mode: node.mode};
            if (cmd.fs.user === 'root') {
                changes.owner = node.owner;
                changes.group = node.group;
            }
            cmd.fs.updateMeta(copy, changes);
        } else if (isdir && !exists) {
            cmd.fs.updateMeta(copy, {mode: node.mode & 0o755});
        }
        if (cmd.has('v')) {
            cmd.out("'" + source + tail + "' -> '" + target + tail + "'\n");
        }
    }
};

/**
 * The cp utility.
 *
 * @param {object} cmd
 */
export const cp = (cmd) => {
    cmd.parseOptions('rRapfivnt:T', {recursive: 'r', archive: 'a', preserve: 'p',
        'target-directory': 't', 'no-clobber': 'n', verbose: 'v'});
    for (const [source, target] of transfers(cmd)) {
        const from = cmd.fs.resolve(source);
        const to = cmd.fs.resolve(target);
        if (from !== NULL_DEVICE && !cmd.fs.exists(from)) {
            cmd.error("cannot stat '" + source + "': No such file or directory");
        } else if (cmd.fs.isDir(from) && !cmd.has('rRa')) {
            cmd.error("-r not specified; omitting directory '" + source + "'");
        } else if (target.endsWith('/') && !cmd.fs.isDir(from) && !cmd.fs.isDir(to)) {
            cmd.error("cannot create regular file '" + target + "': Not a directory");
        } else if (from === to) {
            cmd.error("'" + source + "' and '" + target + "' are the same file");
        } else if (cmd.fs.isDir(from) && (to + '/').startsWith(rtrim(from, '/') + '/')) {
            cmd.error("cannot copy a directory, '" + source + "', into itself, '" + target + "'");
        } else {
            copyTree(cmd, from, to, source, target);
        }
    }
};

/**
 * The mv utility.
 *
 * @param {object} cmd
 */
export const mv = (cmd) => {
    cmd.parseOptions('fivnt:T', {force: 'f', 'target-directory': 't', 'no-clobber': 'n', verbose: 'v'});
    for (const [source, target] of transfers(cmd)) {
        const from = cmd.fs.resolve(source);
        const to = cmd.fs.resolve(target);
        if (!cmd.fs.exists(from)) {
            cmd.error("cannot stat '" + source + "': No such file or directory");
        } else if (target.endsWith('/') && !cmd.fs.isDir(from) && !cmd.fs.isDir(to)) {
            cmd.error("cannot move '" + source + "' to '" + target + "': Not a directory");
        } else if (from === to) {
            cmd.error("'" + source + "' and '" + target + "' are the same file");
        } else if (from === '/' || to.startsWith(from + '/')) {
            cmd.error("cannot move '" + source + "' to a subdirectory of itself, '" + target + "'");
        } else if (cmd.fs.exists(to) && cmd.has('n')) {
            continue;
        } else if (cmd.fs.exists(to) && cmd.fs.isDir(from) !== cmd.fs.isDir(to)) {
            cmd.error(cmd.fs.isDir(from)
                ? "cannot overwrite non-directory '" + target + "' with directory '" + source + "'"
                : "cannot overwrite directory '" + target + "' with non-directory");
        } else if (cmd.fs.isDir(to) && cmd.fs.list(to).length) {
            cmd.error("cannot move '" + source + "' to '" + target + "': Directory not empty");
        } else if (attempt(cmd, () => cmd.fs.rename(from, to, source, target)) && cmd.has('v')) {
            cmd.out("renamed '" + source + "' -> '" + target + "'\n");
        }
    }
};

/**
 * The touch utility.
 *
 * @param {object} cmd
 */
export const touch = (cmd) => {
    cmd.parseOptions('camd:t:r:', {'no-create': 'c', date: 'd', reference: 'r'});
    cmd.needOperands(1);
    for (const name of cmd.args) {
        const path = cmd.fs.resolve(name);
        if (cmd.fs.isDir(path) || (cmd.has('c') && !cmd.fs.exists(path))) {
            continue;
        }
        try {
            cmd.fs.write(path, '', true, name);
        } catch (e) {
            if (e instanceof LimitError || !(e instanceof ShellError)) {
                throw e;
            }
            cmd.error("cannot touch '" + name + "': " + e.message.slice(name.length + 2));
        }
    }
};

/**
 * The tee utility.
 *
 * @param {object} cmd
 */
export const tee = (cmd) => {
    cmd.parseOptions('ai', {append: 'a'});
    const data = cmd.stdin.readAll();
    for (const name of cmd.args) {
        attempt(cmd, () => cmd.fs.write(cmd.fs.resolve(name), data, cmd.has('a'), name));
    }
    cmd.out(data);
};

/**
 * The basename utility.
 *
 * @param {object} cmd
 */
export const basename = (cmd) => {
    cmd.parseOptions('as:z', {multiple: 'a', suffix: 's'}, 1, false);
    cmd.needOperands(1);
    let suffix = cmd.value('s', '');
    let names = cmd.args;
    if (!cmd.has('as')) {
        if (names.length > 2) {
            throw new ShellError("extra operand '" + names[2] + "'");
        }
        suffix = names[1] ?? '';
        names = [names[0]];
    }
    for (const name of names) {
        let base = rtrim(name, '/');
        base = base === '' && name !== '' ? '/' : base.slice(('/' + base).lastIndexOf('/'));
        if (suffix !== '' && base !== suffix && base.endsWith(suffix)) {
            base = base.slice(0, -suffix.length);
        }
        cmd.out(base + '\n');
    }
};

/**
 * The dirname utility.
 *
 * @param {object} cmd
 */
export const dirname = (cmd) => {
    cmd.parseOptions('z');
    cmd.needOperands(1);
    for (const name of cmd.args) {
        const trimmed = rtrim(name, '/');
        const pos = trimmed.lastIndexOf('/');
        let dir;
        if (trimmed === '' && name !== '') {
            dir = '/';
        } else if (pos === -1) {
            dir = '.';
        } else {
            dir = rtrim(trimmed.slice(0, pos), '/');
            dir = falsy(dir) ? '/' : dir;
        }
        cmd.out(dir + '\n');
    }
};
