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
 * In-memory virtual filesystem with POSIX-like permissions.
 *
 * @module     qtype_sandbox/shell/filesystem
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

//
// The structure, the permission rules and the error messages match classes/runtime/shell/filesystem.php
// exactly, because the server replays student commands to grade what the student saw in the browser.
/* eslint-disable no-bitwise */
import {ShellError} from 'qtype_sandbox/shell/errors';
import {octal, substrCount} from 'qtype_sandbox/shell/util';

export const MAX_NODES = 5000;
export const MAX_BYTES = 8388608;
export const MAX_PATH = 4096;
export const MAX_LEVELS = 100;
export const NULL_DEVICE = '/dev/null';

const sortStrings = (list) => list.sort((a, b) => (a < b ? -1 : (a > b ? 1 : 0))); // eslint-disable-line no-nested-ternary
const str = (value) => typeof value === 'string' && value !== '';

/**
 * Normalise a path against a working directory, resolving . and .. segments.
 *
 * @param {string} path
 * @param {string} cwd
 * @returns {string}
 */
export const normalize = (path, cwd) => {
    if (path === '' || path[0] !== '/') {
        path = cwd.replace(/\/+$/, '') + '/' + path;
    }
    const parts = [];
    for (const part of path.split('/')) {
        if (part === '' || part === '.') {
            continue;
        }
        if (part === '..') {
            parts.pop();
            continue;
        }
        parts.push(part);
    }
    return '/' + parts.join('/');
};

/**
 * Parent directory of a normalised path.
 *
 * @param {string} path
 * @returns {string}
 */
export const dirname = (path) => {
    if (path === '/') {
        return '/';
    }
    const pos = path.lastIndexOf('/');
    return pos <= 0 ? '/' : path.slice(0, pos);
};

/**
 * Last segment of a normalised path.
 *
 * @param {string} path
 * @returns {string}
 */
export const basename = (path) => (path === '/' ? '/' : path.slice(path.lastIndexOf('/') + 1));

/**
 * Parse an octal mode given as string or number.
 *
 * @param {*} mode
 * @param {number} fallback
 * @returns {number}
 */
export const parseMode = (mode, fallback) => {
    if (Number.isInteger(mode)) {
        return mode & 0o7777;
    }
    if (typeof mode === 'string' && /^[0-7]{3,4}$/.test(mode)) {
        return parseInt(mode, 8) & 0o7777;
    }
    return fallback;
};

/**
 * Format a mode as ls shows it, for example -rw-r--r--.
 *
 * @param {object} node
 * @returns {string}
 */
export const modeString = (node) => {
    const m = node.mode;
    const s = [node.type === 'dir' ? 'd' : '-'];
    for (const shift of [6, 3, 0]) {
        const bits = (m >> shift) & 7;
        s.push(bits & 4 ? 'r' : '-', bits & 2 ? 'w' : '-', bits & 1 ? 'x' : '-');
    }
    if (m & 0o4000) {
        s[3] = (m & 0o100) ? 's' : 'S';
    }
    if (m & 0o2000) {
        s[6] = (m & 0o10) ? 's' : 'S';
    }
    if (m & 0o1000) {
        s[9] = (m & 0o1) ? 't' : 'T';
    }
    return s.join('');
};

/**
 * The filesystem. Nodes are kept in a flat map keyed by absolute path.
 */
export class Filesystem {
    /**
     * Create an empty filesystem that only contains the root directory.
     */
    constructor() {
        this.nodes = new Map([['/', {type: 'dir', mode: 0o755, owner: 'root', group: 'root', content: ''}]]);
        this.bytes = 0;
        this.user = 'student';
        this.groups = ['student'];
        this.home = '/home/student';
        this.hostname = 'sandbox';
        this.cwd = '/home/student';
    }

    /**
     * Build a filesystem from a seed definition (byte strings).
     *
     * @param {object} seed
     * @returns {Filesystem}
     */
    static fromSeed(seed) {
        const fs = new Filesystem();
        fs.applySeed(seed);
        return fs;
    }

    /**
     * Apply a seed (or a seed overlay) to this filesystem.
     *
     * @param {object} seed
     */
    applySeed(seed) { // eslint-disable-line complexity
        if (str(seed.user)) {
            this.user = seed.user;
            this.groups = [seed.user];
            this.home = seed.user === 'root' ? '/root' : '/home/' + seed.user;
            this.cwd = this.home;
        }
        if (seed.groups && typeof seed.groups === 'object') {
            this.groups = [...new Set([this.user, ...Object.values(seed.groups).map(String)])];
        }
        if (str(seed.home)) {
            this.home = normalize(seed.home, '/');
            this.cwd = this.home;
        }
        if (str(seed.hostname)) {
            this.hostname = seed.hostname.replace(/[^A-Za-z0-9.-]/g, '') || 'sandbox';
        }
        this.ensureHome();
        let files = seed.files ?? [];
        if (!files || typeof files !== 'object') {
            files = [];
        }
        for (const entry of Object.values(files)) {
            if (!entry || typeof entry !== 'object' || typeof entry.path !== 'string') {
                continue;
            }
            const path = normalize(entry.path, '/');
            if (entry.delete) {
                this.forceRemove(path);
                continue;
            }
            const type = (entry.type ?? 'file') === 'dir' ? 'dir' : 'file';
            const mode = parseMode(entry.mode ?? null, type === 'dir' ? 0o755 : 0o644);
            // An owner written as user:group, as chown takes it, sets both.
            const [user, usergroup = ''] = (str(entry.owner) ? entry.owner : '').split(/:(.*)/s);
            const owner = user !== '' ? user : this.defaultOwner(path);
            let group = usergroup !== '' ? usergroup : owner;
            if (str(entry.group)) {
                group = entry.group;
            }
            this.forceParents(path);
            const content = type === 'file' ? String(entry.content ?? '') : '';
            this.setNode(path, {type, mode, owner, group, content});
        }
        this.ensureHome();
        if (str(seed.cwd)) {
            const cwd = normalize(seed.cwd, this.home);
            if (this.nodes.get(cwd)?.type === 'dir') {
                this.cwd = cwd;
            }
        }
        if (this.nodes.get(this.cwd)?.type !== 'dir') {
            this.cwd = this.home;
        }
    }

    ensureHome() {
        if (!this.nodes.has(this.home)) {
            this.forceParents(this.home);
            this.setNode(this.home, {type: 'dir', mode: 0o755, owner: this.user, group: this.user, content: ''});
        }
    }

    defaultOwner(path) {
        return path === this.home || path.startsWith(this.home.replace(/\/+$/, '') + '/') ? this.user : 'root';
    }

    /**
     * Resolve a user-supplied path, expanding ~ to the home directory.
     *
     * @param {string} path
     * @returns {string}
     */
    resolve(path) {
        if (path.length > MAX_PATH) {
            throw new ShellError(path.slice(0, 40) + '...: File name too long');
        }
        if (path === '~' || path.startsWith('~/')) {
            path = this.home + path.slice(1);
        }
        return normalize(path, this.cwd);
    }

    get(path) {
        return this.nodes.get(path) ?? null;
    }

    exists(path) {
        return this.nodes.has(path);
    }

    isDir(path) {
        return this.nodes.get(path)?.type === 'dir';
    }

    isFile(path) {
        return this.nodes.get(path)?.type === 'file';
    }

    can(node, perm) {
        const bit = {r: 4, w: 2, x: 1}[perm];
        if (this.user === 'root') {
            return perm !== 'x' || node.type === 'dir' || (node.mode & 0o111) !== 0;
        }
        if (node.owner === this.user) {
            return ((node.mode >> 6) & bit) !== 0;
        }
        if (this.groups.includes(node.group)) {
            return ((node.mode >> 3) & bit) !== 0;
        }
        return (node.mode & bit) !== 0;
    }

    isBlocked(path) {
        while (path !== '/') {
            path = dirname(path);
            const node = this.nodes.get(path);
            if (node && node.type === 'dir' && !this.can(node, 'x')) {
                return true;
            }
        }
        return false;
    }

    list(dir) {
        const prefix = dir === '/' ? '/' : dir + '/';
        const names = [];
        for (const path of this.nodes.keys()) {
            if (path !== '/' && path.startsWith(prefix) && !path.slice(prefix.length).includes('/')) {
                names.push(path.slice(prefix.length));
            }
        }
        return sortStrings(names);
    }

    walk(dir) {
        const children = new Map();
        const prefix = dir === '/' ? '/' : dir + '/';
        for (const path of this.nodes.keys()) {
            if (path !== '/' && path.startsWith(prefix)) {
                const parent = dirname(path);
                if (!children.has(parent)) {
                    children.set(parent, []);
                }
                children.get(parent).push(basename(path));
            }
        }
        const out = [];
        const visit = (current) => {
            const names = children.get(current);
            if (!names) {
                return;
            }
            for (const name of sortStrings(names)) {
                const path = (current === '/' ? '' : current) + '/' + name;
                out.push(path);
                visit(path);
            }
        };
        visit(dir);
        return out;
    }

    read(path, display) {
        if (path === NULL_DEVICE) {
            return '';
        }
        const node = this.nodes.get(path) ?? null;
        if (this.isBlocked(path)) {
            throw new ShellError(display + ': Permission denied');
        }
        if (node === null) {
            throw new ShellError(display + ': No such file or directory');
        }
        if (node.type === 'dir') {
            throw new ShellError(display + ': Is a directory');
        }
        if (!this.can(node, 'r')) {
            throw new ShellError(display + ': Permission denied');
        }
        return node.content;
    }

    write(path, content, append, display) {
        if (path === NULL_DEVICE) {
            return;
        }
        if (this.isBlocked(path)) {
            throw new ShellError(display + ': Permission denied');
        }
        const node = this.nodes.get(path) ?? null;
        if (node !== null) {
            if (node.type === 'dir') {
                throw new ShellError(display + ': Is a directory');
            }
            if (!this.can(node, 'w')) {
                throw new ShellError(display + ': Permission denied');
            }
            this.setNode(path, {...node, content: append ? node.content + content : content});
            return;
        }
        const parent = this.nodes.get(dirname(path)) ?? null;
        if (parent === null) {
            throw new ShellError(display + ': No such file or directory');
        }
        if (parent.type !== 'dir') {
            throw new ShellError(display + ': Not a directory');
        }
        if (!this.can(parent, 'w')) {
            throw new ShellError(display + ': Permission denied');
        }
        this.setNode(path, {type: 'file', mode: 0o644, owner: this.user, group: this.groups[0] ?? this.user, content});
    }

    append(path, content) {
        if (this.isFile(path)) {
            const node = this.nodes.get(path);
            this.setNode(path, {...node, content: node.content + content});
        }
    }

    mkdir(path, parents, display) {
        const existing = this.nodes.get(path);
        if (existing) {
            if (parents && existing.type === 'dir') {
                return;
            }
            throw new ShellError("cannot create directory '" + display + "': File exists");
        }
        if (substrCount(path, '/') > MAX_LEVELS) {
            throw new ShellError("cannot create directory '" + display + "': File name too long");
        }
        const parentpath = dirname(path);
        let parent = this.nodes.get(parentpath) ?? null;
        if (parent === null) {
            if (!parents) {
                throw new ShellError("cannot create directory '" + display + "': No such file or directory");
            }
            this.mkdir(parentpath, true, display);
            parent = this.nodes.get(parentpath);
        }
        if (parent.type !== 'dir') {
            throw new ShellError("cannot create directory '" + display + "': Not a directory");
        }
        if (!this.can(parent, 'w') || this.isBlocked(path)) {
            throw new ShellError("cannot create directory '" + display + "': Permission denied");
        }
        this.setNode(path, {type: 'dir', mode: 0o755, owner: this.user, group: this.groups[0] ?? this.user, content: ''});
    }

    remove(path, recursive, display) {
        const node = this.nodes.get(path) ?? null;
        if (node === null) {
            throw new ShellError("cannot remove '" + display + "': No such file or directory");
        }
        if (path === '/') {
            throw new ShellError("it is dangerous to operate recursively on '/'");
        }
        if (node.type === 'dir' && !recursive) {
            throw new ShellError("cannot remove '" + display + "': Is a directory");
        }
        let reason = this.unlinkError(path);
        if (reason === '' && node.type === 'dir') {
            for (const child of this.walk(path)) {
                reason = reason || this.unlinkError(child);
            }
        }
        if (reason !== '') {
            throw new ShellError("cannot remove '" + display + "': " + reason);
        }
        this.forceRemove(path);
    }

    rmdir(path, display) {
        const node = this.nodes.get(path) ?? null;
        if (node === null) {
            throw new ShellError("failed to remove '" + display + "': No such file or directory");
        }
        if (node.type !== 'dir') {
            throw new ShellError("failed to remove '" + display + "': Not a directory");
        }
        if (this.list(path).length) {
            throw new ShellError("failed to remove '" + display + "': Directory not empty");
        }
        this.remove(path, true, display);
    }

    unlinkError(path) {
        const parent = this.nodes.get(dirname(path));
        if (!this.can(parent, 'w') || this.isBlocked(path)) {
            return 'Permission denied';
        }
        const sticky = (parent.mode & 0o1000) !== 0 && this.user !== 'root';
        if (sticky && this.nodes.get(path).owner !== this.user && parent.owner !== this.user) {
            return 'Operation not permitted';
        }
        return '';
    }

    copyFile(from, to, fromdisplay, todisplay) {
        const node = this.nodes.get(from) ?? null;
        if (node !== null && (!this.can(node, 'r') || this.isBlocked(from))) {
            throw new ShellError("cannot open '" + fromdisplay + "' for reading: Permission denied");
        }
        const isnew = !this.nodes.has(to);
        try {
            this.write(to, node?.content ?? '', false, todisplay);
        } catch (e) {
            if (!(e instanceof ShellError)) {
                throw e;
            }
            throw new ShellError("cannot create regular file '" + todisplay + "': " + e.message.slice(todisplay.length + 2));
        }
        if (isnew && node !== null && this.nodes.has(to)) {
            this.nodes.get(to).mode = node.mode & 0o755;
        }
    }

    rename(from, to, fromdisplay, todisplay) {
        const prefix = "cannot move '" + fromdisplay + "' to '" + todisplay + "': ";
        const parent = this.nodes.get(dirname(to)) ?? null;
        if (parent === null || parent.type !== 'dir') {
            throw new ShellError(prefix + 'No such file or directory');
        }
        let reason = this.unlinkError(from);
        if (reason === '' && this.nodes.has(to)) {
            reason = this.unlinkError(to);
        }
        if (reason !== '' || !this.can(parent, 'w') || this.isBlocked(to)) {
            throw new ShellError(prefix + (reason || 'Permission denied'));
        }
        const moved = new Map();
        for (const path of [from, ...(this.isDir(from) ? this.walk(from) : [])]) {
            moved.set(to + path.slice(from.length), this.nodes.get(path));
        }
        this.forceRemove(to);
        this.forceRemove(from);
        for (const [path, node] of moved) {
            this.setNode(path, node);
        }
    }

    updateMeta(path, changes) {
        const node = {...this.nodes.get(path)};
        for (const key of ['mode', 'owner', 'group']) {
            if (key in changes) {
                node[key] = changes[key];
            }
        }
        this.nodes.set(path, node);
    }

    forceParents(path) {
        const parent = dirname(path);
        const existing = this.nodes.get(parent);
        if (parent === path || existing) {
            if (existing && existing.type !== 'dir') {
                this.bytes -= existing.content.length;
                this.nodes.set(parent, {...existing, type: 'dir', content: '', mode: 0o755});
            }
            return;
        }
        this.forceParents(parent);
        const owner = this.defaultOwner(parent);
        this.setNode(parent, {type: 'dir', mode: 0o755, owner, group: owner, content: ''});
    }

    forceRemove(path) {
        if (path === '/') {
            return;
        }
        const prefix = path + '/';
        for (const key of [...this.nodes.keys()]) {
            if (key === path || key.startsWith(prefix)) {
                this.bytes -= this.nodes.get(key).content.length;
                this.nodes.delete(key);
            }
        }
    }

    setNode(path, node) {
        const current = this.nodes.get(path);
        const old = current ? current.content.length : 0;
        if (!current && this.nodes.size >= MAX_NODES) {
            throw new ShellError('No space left on device (too many files)');
        }
        if (substrCount(path, '/') > MAX_LEVELS) {
            throw new ShellError('File name too long');
        }
        const newbytes = this.bytes - old + node.content.length;
        if (newbytes > MAX_BYTES) {
            throw new ShellError('No space left on device');
        }
        this.bytes = newbytes;
        this.nodes.set(path, node);
    }

    /**
     * Snapshot of the whole tree, sorted by path, as byte strings.
     *
     * @returns {object}
     */
    snapshot() {
        const files = [];
        for (const path of sortStrings([...this.nodes.keys()])) {
            if (path === '/') {
                continue;
            }
            const node = this.nodes.get(path);
            const entry = {path, type: node.type, mode: octal(node.mode, 4), owner: node.owner, group: node.group};
            if (node.type === 'file') {
                entry.content = node.content;
            }
            files.push(entry);
        }
        return {user: this.user, groups: this.groups, home: this.home, hostname: this.hostname, cwd: this.cwd, files};
    }
}
