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
 * Built-in awk functions, numeric strings and the record reader.
 *
 * @module     qtype_sandbox/shell/awk_functions
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ShellError} from 'qtype_sandbox/shell/errors';
import {chars} from 'qtype_sandbox/shell/command';
import {toNumber} from 'qtype_sandbox/shell/format';
import {AWKCLASS, EXTENDED, Regex, validUtf8} from 'qtype_sandbox/shell/regex';
import {rtrim, trim, utf8Chars} from 'qtype_sandbox/shell/util';

const ARITY = {length: [0, 1], substr: [2, 3], index: [2, 2], split: [2, 3], sub: [2, 3], gsub: [2, 3], gensub: [3, 4],
    match: [2, 3], sprintf: [1, 100], sin: [1, 1], cos: [1, 1], atan2: [2, 2], exp: [1, 1], log: [1, 1], sqrt: [1, 1],
    'int': [1, 1], rand: [0, 0], srand: [0, 1], tolower: [1, 1], toupper: [1, 1], system: [1, 1], close: [1, 2],
    fflush: [0, 1], asort: [1, 2], asorti: [1, 2]};

/**
 * Text from the input that looks like a number: compared as a number, printed as it was read.
 */
export class Strnum {
    /**
     * Create a value.
     *
     * @param {string} text
     * @param {number} num
     */
    constructor(text, num) {
        this.text = text;
        this.number = num;
    }

    toString() {
        return this.text;
    }
}

/**
 * Wrap input text if it looks numeric.
 *
 * @param {string} text
 * @returns {Strnum|string}
 */
export const wrap = (text) => {
    if (/^[ \t\r\n]*[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?[ \t\r\n]*$/.test(text)) {
        return new Strnum(text, parseFloat(trim(text)));
    }
    return text;
};

/**
 * Number of characters, as mb_strlen counts them.
 *
 * @param {string} text
 * @returns {number}
 */
export const mbLength = (text) => utf8Chars(text).length;

/**
 * Splits a text into awk records.
 */
export class Reader {
    /**
     * Create a reader.
     *
     * @param {string} text
     */
    constructor(text) {
        this.text = text;
        this.pos = 0;
    }

    next(rs) {
        const text = this.text;
        if (rs === '') {
            while (text[this.pos] === '\n') {
                this.pos++;
            }
        }
        if (this.pos >= text.length) {
            return null;
        }
        let end;
        let length;
        if (rs.length > 1) {
            const m = new Regex(rs, EXTENDED | AWKCLASS).exec(text, this.pos); // eslint-disable-line no-bitwise
            [end, length] = m === null || m[1] === 0 ? [-1, 0] : m;
        } else {
            const separator = rs === '' ? '\n\n' : rs;
            end = text.indexOf(separator, this.pos);
            length = separator.length;
        }
        if (end === -1) {
            const record = text.slice(this.pos);
            this.pos = text.length;
            // The newline that ends the text belongs to the last paragraph or regex-separated record.
            return rs === '' ? rtrim(record, '\n') : record;
        }
        const record = text.slice(this.pos, end);
        this.pos = end + length;
        return record;
    }
}

/**
 * Whether a name is a built-in function.
 *
 * @param {string} name
 * @returns {boolean}
 */
export const has = (name) => Object.hasOwn(ARITY, name);

/**
 * Check the number of arguments of a call.
 *
 * @param {string} name
 * @param {number} count
 */
export const check = (name, count) => {
    const [min, max] = ARITY[name];
    if (count < min || count > max) {
        throw new ShellError('wrong number of arguments to ' + name, 2);
    }
};

/**
 * Numeric functions.
 *
 * @param {string} name
 * @param {number} x
 * @param {number} y
 * @returns {number}
 */
export const math = (name, x, y) => {
    switch (name) {
        case 'sin': return Math.sin(x);
        case 'cos': return Math.cos(x);
        case 'atan2': return Math.atan2(x, y);
        case 'exp': return Math.exp(x);
        case 'log': return x === 0 ? -Infinity : Math.log(x);
        case 'sqrt': return Math.sqrt(x);
    }
    return Number.isFinite(x) ? Math.trunc(x) : x;
};

/**
 * The substr function. Fractions are cut off, and a start before the first character means the first one.
 *
 * @param {string} text
 * @param {number} start
 * @param {number|null} length
 * @returns {string}
 */
export const substr = (text, start, length) => {
    if (Number.isNaN(start) || (length !== null && Number.isNaN(length))) {
        return '';
    }
    const list = utf8Chars(text);
    const from = Math.max(1, Math.trunc(start));
    const to = Math.min(list.length + 1, length === null ? Infinity : from + Math.trunc(length));
    return to <= from ? '' : list.slice(from - 1, to - 1).join('');
};

/**
 * The index function.
 *
 * @param {string} text
 * @param {string} search
 * @returns {number}
 */
export const index = (text, search) => {
    const pos = text.indexOf(search);
    return pos === -1 ? 0 : mbLength(text.slice(0, pos)) + 1;
};

const pieces = (text, paragraph) => (paragraph ? text.split('\n') : [text]);

/**
 * Split text into fields.
 *
 * @param {string} text
 * @param {Regex|string} separator
 * @param {boolean} paragraph
 * @returns {string[]}
 */
export const split = (text, separator, paragraph = false) => {
    if (text === '') {
        return [];
    }
    if (separator === ' ') {
        return trim(text, ' \t\n').split(/[ \t\n]+/).filter((s) => s !== '');
    }
    if (separator === '') {
        return chars(text);
    }
    if (typeof separator === 'string') {
        return (paragraph ? text.split('\n').join(separator) : text).split(separator);
    }
    text = validUtf8(text);
    const fields = [];
    let last = 0;
    for (const [start, length] of separator.matches(text)) {
        if (length > 0) {
            fields.push(...pieces(text.slice(last, start), paragraph));
            last = start + length;
        }
    }
    fields.push(...pieces(text.slice(last), paragraph));
    return fields;
};

/**
 * The gensub function of gawk.
 *
 * @param {Regex} regex
 * @param {string} replacement
 * @param {string} how
 * @param {string} text
 * @returns {string}
 */
export const gensub = (regex, replacement, how, text) => {
    const all = how !== '' && (how[0] === 'g' || how[0] === 'G');
    const which = all ? 1 : Math.max(1, Math.trunc(toNumber(how)));
    return regex.replace(text, replacement, which, all, true)[0];
};
