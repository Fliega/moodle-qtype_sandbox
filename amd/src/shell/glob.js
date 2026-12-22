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
 * Shell glob patterns, as interpreter::glob_regex() translates them.
 *
 * @module     qtype_sandbox/shell/glob
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {fromBytes, isUtf8} from 'qtype_sandbox/shell/util';

const quote = (c) => ('^$\\.*+?()[]{}|/'.includes(c) ? '\\' + c : c);

/**
 * Convert a glob segment to the source of a regular expression.
 *
 * @param {string} glob Byte string.
 * @returns {string} Byte string.
 */
export const globSource = (glob) => {
    let out = '';
    const n = glob.length;
    for (let i = 0; i < n; i++) {
        const c = glob[i];
        if (c === '\\' && i + 1 < n) {
            out += quote(glob[++i]);
        } else if (c === '*') {
            out += '.*';
        } else if (c === '?') {
            out += '.';
        } else if (c === '[') {
            const end = i + 2 < n ? glob.indexOf(']', i + 2) : -1;
            if (end === -1) {
                out += '\\[';
                continue;
            }
            let body = glob.slice(i + 1, end);
            const negate = body !== '' && (body[0] === '!' || body[0] === '^');
            if (negate) {
                body = body.slice(1);
            }
            out += '[' + (negate ? '^' : '') + body.replace(/[\\/\]]/g, '\\$&') + ']';
            i = end;
        } else {
            out += quote(c);
        }
    }
    return '^' + out + '$';
};

const cache = new Map();

/**
 * Whether a name matches a glob segment.
 *
 * @param {string} glob Byte string.
 * @param {string} name Byte string.
 * @param {boolean} icase
 * @returns {boolean}
 */
export const globMatch = (glob, name, icase = false) => {
    const key = (icase ? 'i' : 's') + glob;
    let re = cache.get(key);
    if (re === undefined) {
        try {
            re = isUtf8(glob) ? new RegExp(fromBytes(globSource(glob)), 'su' + (icase ? 'i' : '')) : null;
        } catch (e) {
            re = null;
        }
        if (cache.size > 500) {
            cache.clear();
        }
        cache.set(key, re);
    }
    return re !== null && isUtf8(name) && re.test(fromBytes(name));
};
