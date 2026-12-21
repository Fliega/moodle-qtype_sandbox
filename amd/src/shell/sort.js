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
 * The sort utility with key definitions, comparing in the C locale.
 *
 * @module     qtype_sandbox/shell/sort
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ShellError} from 'qtype_sandbox/shell/errors';
import {lines} from 'qtype_sandbox/shell/command';
import {upper} from 'qtype_sandbox/shell/regex';
import {ltrim, rtrim, strcmp, trim} from 'qtype_sandbox/shell/util';

const MONTHS = {JAN: 1, FEB: 2, MAR: 3, APR: 4, MAY: 5, JUN: 6, JUL: 7, AUG: 8, SEP: 9, OCT: 10, NOV: 11, DEC: 12};

const spaceship = (a, b) => (a < b ? -1 : (a > b ? 1 : 0)); // eslint-disable-line no-nested-ternary

const strspn = (text, chars, start) => {
    let i = start;
    while (i < text.length && chars.includes(text[i])) {
        i++;
    }
    return i - start;
};

const strcspn = (text, chars, start) => {
    let i = start;
    while (i < text.length && !chars.includes(text[i])) {
        i++;
    }
    return i - start;
};

const parseKey = (spec, global) => {
    const m = /^(\d{1,9})(?:\.(\d{1,9}))?([bdfghiMnrV]*)(?:,(\d{1,9})(?:\.(\d{1,9}))?([bdfghiMnrV]*))?$/.exec(spec);
    if (!m) {
        throw new ShellError("invalid field specification '" + spec + "'", 2);
    }
    if (parseInt(m[1], 10) === 0 || (m[4] !== undefined && parseInt(m[4], 10) === 0)) {
        throw new ShellError("field number is zero: invalid field specification '" + spec + "'", 2);
    }
    const own = m[3] + (m[6] ?? '');
    const inherit = own === '';
    return {
        start: [parseInt(m[1], 10) - 1, Math.max(0, parseInt(m[2] ?? '0', 10) - 1)],
        end: m[4] !== undefined ? [parseInt(m[4], 10), parseInt(m[5] ?? '0', 10)] : null,
        options: inherit ? global : own,
        b: (inherit ? global : m[3]).includes('b'),
        eb: (inherit ? global : (m[6] ?? '')).includes('b'),
    };
};

const fieldOffset = (line, field, separator) => {
    let pos = 0;
    const length = line.length;
    while (field-- > 0 && pos < length) {
        if (separator === null) {
            pos += strspn(line, ' \t', pos);
            pos += strcspn(line, ' \t', pos);
        } else {
            pos = Math.min(length, pos + strcspn(line, separator, pos) + 1);
        }
    }
    return pos;
};

const extract = (line, key, separator) => {
    let [field, char] = key.start;
    const length = line.length;
    let start = fieldOffset(line, field, separator);
    if (key.b) {
        start += strspn(line, ' \t', start);
    }
    start = Math.min(length, start + char);
    if (key.end === null) {
        return line.slice(start);
    }
    [field, char] = key.end;
    let end = fieldOffset(line, field - 1, separator);
    if (char === 0) {
        if (separator === null) {
            end += strspn(line, ' \t', end);
            end += strcspn(line, ' \t', end);
        } else {
            end += strcspn(line, separator, end);
        }
    } else {
        if (key.eb) {
            end += strspn(line, ' \t', end);
        }
        end = Math.min(length, end + char);
    }
    return end > start ? line.slice(start, end) : '';
};

const decimal = (text) => {
    const m = /^[ \t]*(-?)(\d*)(?:\.(\d*))?/.exec(text);
    const integer = ltrim(m[2] ?? '', '0');
    const fraction = rtrim(m[3] ?? '', '0');
    const sign = integer === '' && fraction === '' ? 0 : (m[1] === '-' ? -1 : 1); // eslint-disable-line no-nested-ternary
    return [sign, integer, fraction];
};

const keyValue = (text, options) => {
    if (options.includes('n')) {
        return ['n', decimal(text)];
    }
    if (options.includes('h')) {
        const m = /^[ \t]*-?[\d.]+([KkMGTPEZY])/.exec(text);
        const order = m ? 'KMGTPEZY'.indexOf(m[1].toUpperCase()) + 1 : 0;
        return ['h', [order, decimal(text)]];
    }
    if (options.includes('g')) {
        const m = /^[ \t\n\v\f\r]*[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?/.exec(text);
        return ['g', m ? parseFloat(trim(m[0])) : -Infinity];
    }
    if (options.includes('M')) {
        return ['g', MONTHS[upper(ltrim(text, ' \t').slice(0, 3))] ?? 0];
    }
    if (options.includes('V')) {
        return ['V', text];
    }
    if (options.includes('d')) {
        text = text.replace(/[^A-Za-z0-9 \t]/g, '');
    }
    if (options.includes('i')) {
        text = text.replace(/[^ -~]/g, '');
    }
    return ['s', options.includes('f') ? upper(text) : text];
};

const compareDecimal = (a, b) => {
    if (a[0] !== b[0]) {
        return spaceship(a[0], b[0]);
    }
    const result = spaceship(a[1].length, b[1].length) || strcmp(a[1], b[1]) || strcmp(a[2], b[2]);
    return a[0] < 0 ? -result : result;
};

const compareVersions = (a, b) => {
    const first = a.match(/\d+|\D+/g) || [];
    const second = b.match(/\d+|\D+/g) || [];
    for (let i = 0; i < first.length; i++) {
        const left = first[i];
        const right = second[i];
        if (right === undefined) {
            return 1;
        }
        const result = /^\d+$/.test(left) && /^\d+$/.test(right) ? compareDecimal(decimal(left), decimal(right))
            : strcmp(left, right);
        if (result !== 0) {
            return result;
        }
    }
    return spaceship(first.length, second.length);
};

const compare = (a, b) => {
    switch (a[0]) {
        case 'n':
            return compareDecimal(a[1], b[1]);
        case 'h': {
            const [aorder, anumber] = a[1];
            const [border, bnumber] = b[1];
            const scale = spaceship(anumber[0] * aorder, bnumber[0] * border);
            return anumber[0] === bnumber[0] && scale !== 0 ? scale : compareDecimal(anumber, bnumber);
        }
        case 'g':
            return spaceship(a[1], b[1]);
        case 'V':
            return compareVersions(a[1], b[1]);
    }
    return strcmp(a[1], b[1]);
};

const check = (cmd, items, comparator) => {
    for (let i = 1; i < items.length; i++) {
        const result = comparator(items[i - 1], items[i]);
        if (result > 0 || (result === 0 && cmd.has('u'))) {
            cmd.status = 1;
            if (cmd.has('c')) {
                cmd.error((cmd.args[0] ?? '-') + ':' + (i + 1) + ': disorder: ' + items[i][0]);
            }
            return;
        }
    }
};

/**
 * Run sort.
 *
 * @param {object} cmd
 */
export const run = (cmd) => {
    cmd.parseOptions('bdfghiMnrRVuscCk:t:o:zmS:T:', {'ignore-leading-blanks': 'b', 'dictionary-order': 'd',
        'ignore-case': 'f', 'general-numeric-sort': 'g', 'human-numeric-sort': 'h', 'month-sort': 'M',
        'numeric-sort': 'n', reverse: 'r', 'version-sort': 'V', unique: 'u', stable: 's', check: 'c',
        key: 'k', 'field-separator': 't', output: 'o'}, 2);
    if (cmd.has('RzST')) {
        throw new ShellError('options -R, -z, -S and -T are not supported', 2);
    }
    let separator = cmd.value('t');
    separator = separator === '\\0' ? '\0' : separator;
    if (separator !== null && separator.length !== 1) {
        throw new ShellError(separator === '' ? 'empty tab' : "multi-character tab '" + separator + "'", 2);
    }
    const global = [...'bdfghiMnrV'].filter((letter) => cmd.has(letter)).join('');
    let keys = cmd.values('k').map((spec) => parseKey(spec, global));
    if (!keys.length) {
        keys = [{start: [0, 0], end: null, options: global, b: global.includes('b'), eb: false}];
    }
    const all = [];
    for (const [, content] of cmd.readOperands((name, reason) => 'cannot read: ' + name + ': ' + reason, 2)) {
        all.push(...lines(content));
    }
    if (cmd.status !== 0) {
        return;
    }
    const items = all.map((line) => {
        cmd.pulse();
        return [line, keys.map((key) => keyValue(extract(line, key, separator), key.options))];
    });
    const bykeys = (a, b) => {
        cmd.pulse();
        for (let i = 0; i < keys.length; i++) {
            const result = compare(a[1][i], b[1][i]);
            if (result !== 0) {
                return keys[i].options.includes('r') ? -result : result;
            }
        }
        return 0;
    };
    const lastresort = !cmd.has('su');
    const comparator = (a, b) => {
        let result = bykeys(a, b);
        if (result === 0 && lastresort) {
            result = strcmp(a[0], b[0]);
            result = cmd.has('r') ? -result : result;
        }
        return result;
    };
    if (cmd.has('cC')) {
        check(cmd, items, comparator);
        return;
    }
    items.sort(comparator);
    let out = '';
    let previous = null;
    for (const item of items) {
        if (cmd.has('u') && previous !== null && bykeys(previous, item) === 0) {
            continue;
        }
        previous = item;
        out += item[0] + '\n';
    }
    const target = cmd.value('o');
    if (target === null) {
        cmd.out(out);
    } else {
        cmd.fs.write(cmd.fs.resolve(target), out, false, target);
    }
};
