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
 * JSON input, output and ordering for jq.
 *
 * @module     qtype_sandbox/shell/jq_json
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, ShellError} from 'qtype_sandbox/shell/errors';
import {validUtf8} from 'qtype_sandbox/shell/regex';
import {fromBytes, isUtf8, strcmp, strPad, toBytes} from 'qtype_sandbox/shell/util';

export const MAX_NESTING = 1000;
const MAX_DEPTH = 256;
const ESCAPES = {'"': '\\"', '\\': '\\\\', '\b': '\\b', '\f': '\\f', '\n': '\\n', '\r': '\\r', '\t': '\\t'};
const UNESCAPES = {'"': '"', '\\': '\\', '/': '/', b: '\b', f: '\f', n: '\n', r: '\r', t: '\t'};

let running = null;

/**
 * Name the command whose limits apply to long operations on values from now on.
 *
 * @param {object|null} cmd
 * @returns {object|null} The command that was running before.
 */
export const setRunning = (cmd) => {
    const previous = running;
    running = cmd;
    return previous;
};

/**
 * Check the limits now and then; for operations that are cheap but repeated very often.
 */
export const pulse = () => {
    running?.pulse();
};

/**
 * Check the limits at once; for operations that copy or search a whole value.
 */
export const check = () => {
    running?.shell.checkTime();
};

/**
 * Walk through a value and check how deeply it is nested.
 *
 * @param {*} value
 * @param {number} depth
 */
export const checkNesting = (value, depth) => {
    if (!Array.isArray(value) && !(value instanceof Map)) {
        return;
    }
    if (depth > MAX_NESTING) {
        throw new LimitError('JSON value is nested too deeply');
    }
    for (const item of value.values()) {
        checkNesting(item, depth + 1);
    }
};

/**
 * Refuse values that are nested too deeply for the server. Like there, only a random sample is checked, because a value
 * grows by one level at a time.
 *
 * @param {*} value
 * @returns {*} The value.
 */
export const guard = (value) => {
    if (Math.random() < 1 / 256) {
        checkNesting(value, 0);
    }
    return value;
};

/**
 * Malformed JSON text.
 */
class Invalid extends Error {
}

const span = (text, pos, set) => {
    let end = pos;
    while (end < text.length && set.includes(text[end])) {
        end++;
    }
    return end - pos;
};

const cspan = (text, pos, set) => {
    let end = pos;
    while (end < text.length && !set.includes(text[end])) {
        end++;
    }
    return end - pos;
};

/**
 * A strict JSON parser over a byte string; objects become Maps so the member order is kept.
 */
class Decoder {
    /**
     * Create a decoder.
     *
     * @param {string} text
     */
    constructor(text) {
        this.text = text;
        this.pos = 0;
        this.depth = 0;
    }

    space() {
        this.pos += span(this.text, this.pos, ' \t\n\r');
    }

    document() {
        if (!isUtf8(this.text)) {
            throw new Invalid();
        }
        this.space();
        const value = this.value();
        this.space();
        if (this.pos !== this.text.length) {
            throw new Invalid();
        }
        return value;
    }

    value() {
        const text = this.text;
        const c = text[this.pos];
        if (c === '{' || c === '[') {
            if (++this.depth > MAX_DEPTH) {
                throw new Invalid();
            }
            const value = c === '{' ? this.object() : this.array();
            this.depth--;
            return value;
        }
        if (c === '"') {
            return this.string();
        }
        for (const [word, value] of [['true', true], ['false', false], ['null', null]]) {
            if (text.startsWith(word, this.pos)) {
                this.pos += word.length;
                return value;
            }
        }
        const m = /^-?(?:0|[1-9]\d*)(\.\d+)?([eE][+-]?\d+)?/.exec(text.slice(this.pos, this.pos + 1100));
        if (!m) {
            throw new Invalid();
        }
        this.pos += m[0].length;
        const num = Number(m[0]);
        // Integers have no negative zero.
        return m[1] === undefined && m[2] === undefined && num === 0 ? 0 : num;
    }

    array() {
        this.pos++;
        const items = [];
        this.space();
        if (this.text[this.pos] === ']') {
            this.pos++;
            return items;
        }
        for (;;) {
            this.space();
            items.push(this.value());
            this.space();
            const c = this.text[this.pos++];
            if (c === ']') {
                return items;
            }
            if (c !== ',') {
                throw new Invalid();
            }
        }
    }

    object() {
        this.pos++;
        const object = new Map();
        this.space();
        if (this.text[this.pos] === '}') {
            this.pos++;
            return object;
        }
        for (;;) {
            this.space();
            if (this.text[this.pos] !== '"') {
                throw new Invalid();
            }
            const key = this.string();
            if (key[0] === '\0') {
                throw new Invalid();
            }
            this.space();
            if (this.text[this.pos++] !== ':') {
                throw new Invalid();
            }
            this.space();
            object.set(key, this.value());
            this.space();
            const c = this.text[this.pos++];
            if (c === '}') {
                return object;
            }
            if (c !== ',') {
                throw new Invalid();
            }
        }
    }

    string() {
        const text = this.text;
        let pos = this.pos + 1;
        let out = '';
        for (;;) {
            const run = cspan(text, pos, '"\\');
            const raw = text.slice(pos, pos + run);
            // eslint-disable-next-line no-control-regex
            if (/[\x00-\x1f]/.test(raw)) {
                throw new Invalid();
            }
            out += raw;
            pos += run;
            if (pos >= text.length) {
                throw new Invalid();
            }
            if (text[pos] === '"') {
                break;
            }
            const c = text[pos + 1];
            if (c !== 'u') {
                if (!Object.hasOwn(UNESCAPES, c ?? '')) {
                    throw new Invalid();
                }
                out += UNESCAPES[c];
                pos += 2;
                continue;
            }
            let code = this.hex(pos + 2);
            pos += 6;
            if (code >= 0xdc00 && code <= 0xdfff) {
                throw new Invalid();
            }
            if (code >= 0xd800 && code <= 0xdbff) {
                const low = text[pos] === '\\' && text[pos + 1] === 'u' ? this.hex(pos + 2) : -1;
                if (low < 0xdc00 || low > 0xdfff) {
                    throw new Invalid();
                }
                code = 0x10000 + ((code - 0xd800) * 0x400) + (low - 0xdc00);
                pos += 6;
            }
            out += toBytes(String.fromCodePoint(code));
        }
        this.pos = pos + 1;
        return out;
    }

    hex(pos) {
        const digits = this.text.slice(pos, pos + 4);
        if (!/^[0-9a-fA-F]{4}$/.test(digits)) {
            throw new Invalid();
        }
        return parseInt(digits, 16);
    }
}

/**
 * Decode one JSON text.
 *
 * @param {string} text
 * @param {number} line Line where the text starts, for the error message.
 * @returns {*}
 */
export const decode = (text, line = 1) => {
    try {
        return new Decoder(text).document();
    } catch (e) {
        if (e instanceof Invalid || e instanceof RangeError) {
            throw new ShellError('parse error: Invalid JSON text starting at line ' + line, 4);
        }
        throw e;
    }
};

const scan = (text, start) => {
    const size = text.length;
    if (!'{["'.includes(text[start])) {
        return Math.max(1, cspan(text, start, ' \t\r\n{}[]",'));
    }
    let depth = 0;
    let pos = start;
    while (pos < size) {
        const c = text[pos++];
        if (c === '"') {
            while (pos < size && text[pos] !== '"') {
                pos += text[pos] === '\\' ? 2 : 1;
                pos += pos < size ? cspan(text, pos, '"\\') : 0;
            }
            pos++;
        } else if (c === '{' || c === '[') {
            depth++;
        } else if (c === '}' || c === ']') {
            depth--;
        }
        if (depth === 0) {
            break;
        }
        pos += pos < size ? cspan(text, pos, '"{}[]') : 0;
    }
    return Math.min(pos, size) - start;
};

/**
 * Decode a sequence of JSON texts separated by white space.
 *
 * @param {string} text
 * @yields {*}
 */
export function* decodeStream(text) {
    let pos = span(text, 0, ' \t\r\n');
    let line = 1;
    let counted = 0;
    while (pos < text.length) {
        pulse();
        const length = scan(text, pos);
        for (; counted < pos; counted++) {
            line += text[counted] === '\n' ? 1 : 0;
        }
        yield decode(text.slice(pos, pos + length), line);
        pos += length;
        pos += span(text, pos, ' \t\r\n');
    }
}

/**
 * Format a number with the fewest digits that identify it.
 *
 * @param {number} value
 * @returns {string}
 */
export const number = (value) => {
    if (Number.isNaN(value)) {
        return 'null';
    }
    value = Math.max(-Number.MAX_VALUE, Math.min(Number.MAX_VALUE, value));
    if (value === 0) {
        return Object.is(value, -0) ? '-0' : '0';
    }
    const sign = value < 0 ? '-' : '';
    const [mantissa, exp] = Math.abs(value).toExponential().split('e');
    const digits = mantissa.replace('.', '');
    const count = digits.length;
    const point = parseInt(exp, 10) + 1;
    if (point > count + 15 || point <= -4) {
        const exponent = point - 1;
        return sign + digits[0] + (count > 1 ? '.' + digits.slice(1) : '') + 'e' + (exponent < 0 ? '-' : '+')
            + strPad(String(Math.abs(exponent)), 2, '0', true);
    }
    if (point <= 0) {
        return sign + '0.' + '0'.repeat(-point) + digits;
    }
    if (point >= count) {
        return sign + digits + '0'.repeat(point - count);
    }
    return sign + digits.slice(0, point) + '.' + digits.slice(point);
};

const encodeString = (text) => {
    // eslint-disable-next-line no-control-regex
    const body = validUtf8(text, '\xef\xbf\xbd').replace(/["\\\x00-\x1f\x7f]/g, (c) => ESCAPES[c]
        ?? '\\u' + strPad(c.charCodeAt(0).toString(16), 4, '0', true));
    return '"' + body + '"';
};

/**
 * Encode a value.
 *
 * @param {*} value
 * @param {string} indent
 * @param {boolean} sort
 * @param {string} margin
 * @param {number} depth Current level.
 * @returns {string}
 */
export const encode = (value, indent = '', sort = false, margin = '', depth = 0) => {
    pulse();
    if (typeof value === 'number') {
        return number(value);
    }
    if (typeof value === 'string') {
        return encodeString(value);
    }
    if (!Array.isArray(value) && !(value instanceof Map)) {
        return value === null || value === undefined ? 'null' : (value ? 'true' : 'false'); // eslint-disable-line no-nested-ternary
    }
    const isobject = value instanceof Map;
    let items = isobject ? [...value] : value.map((item) => [null, item]);
    if (!items.length) {
        return isobject ? '{}' : '[]';
    }
    if (isobject && sort) {
        items = items.sort((a, b) => strcmp(a[0], b[0]));
    }
    if (depth > MAX_NESTING) {
        throw new LimitError('JSON value is nested too deeply');
    }
    const inner = margin + indent;
    const parts = items.map(([key, item]) => (isobject ? encodeString(key) + (indent === '' ? ':' : ': ') : '')
        + encode(item, indent, sort, inner, depth + 1));
    const [open, close] = isobject ? ['{', '}'] : ['[', ']'];
    if (indent === '') {
        return open + parts.join(',') + close;
    }
    return open + '\n' + inner + parts.join(',\n' + inner) + '\n' + margin + close;
};

/**
 * Name of the JSON type of a value.
 *
 * @param {*} value
 * @returns {string}
 */
export const type = (value) => {
    if (value === null || value === undefined) {
        return 'null';
    }
    if (typeof value === 'boolean') {
        return 'boolean';
    }
    if (typeof value === 'number') {
        return 'number';
    }
    if (typeof value === 'string') {
        return 'string';
    }
    return Array.isArray(value) ? 'array' : 'object';
};

/**
 * Sorted keys of an object.
 *
 * @param {Map} object
 * @returns {string[]}
 */
export const keys = (object) => [...object.keys()].sort(strcmp);

const ORDER = {'null': 0, 'boolean': 1, number: 3, string: 4, array: 5, object: 6};

/**
 * Compare two values in jq's order: null, false, true, numbers, strings, arrays, objects.
 *
 * @param {*} a
 * @param {*} b
 * @param {number} depth Current level.
 * @returns {number}
 */
export const compare = (a, b, depth = 0) => { // eslint-disable-line complexity
    pulse();
    if (depth > MAX_NESTING + 1) {
        throw new LimitError('JSON value is nested too deeply');
    }
    const kind = type(a);
    const left = ORDER[kind] + (a === true ? 1 : 0);
    const right = ORDER[type(b)] + (b === true ? 1 : 0);
    if (left !== right) {
        return left < right ? -1 : 1;
    }
    switch (kind) {
        case 'number':
            if (Number.isNaN(a)) {
                return -1;
            }
            return a === b ? 0 : (a < b ? -1 : 1); // eslint-disable-line no-nested-ternary
        case 'string':
            return strcmp(a, b);
        case 'array':
            for (let i = 0; i < a.length; i++) {
                const result = i < b.length ? compare(a[i], b[i], depth + 1) : 1;
                if (result !== 0) {
                    return result;
                }
            }
            return a.length === b.length ? 0 : (a.length < b.length ? -1 : 1); // eslint-disable-line no-nested-ternary
        case 'object': {
            const akeys = keys(a);
            let result = compare(akeys, keys(b));
            for (const key of akeys) {
                result = result || compare(a.get(key) ?? null, b.get(key) ?? null, depth + 1);
            }
            return result;
        }
    }
    return 0;
};

/**
 * Escape characters outside ASCII as \uXXXX, for --ascii-output.
 *
 * @param {string} text
 * @returns {string}
 */
export const ascii = (text) => {
    if (!isUtf8(text)) {
        return '';
    }
    return toBytes(fromBytes(text).replace(/[^\x00-\x7f]/g, // eslint-disable-line no-control-regex
        (c) => '\\u' + strPad(c.charCodeAt(0).toString(16), 4, '0', true)));
};
