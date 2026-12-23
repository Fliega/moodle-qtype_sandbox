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
 * Operators, paths and plain functions on JSON values for jq.
 *
 * @module     qtype_sandbox/shell/jq_values
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {chars} from 'qtype_sandbox/shell/command';
import {toInteger} from 'qtype_sandbox/shell/format';
import {check, checkNesting, compare, decode, encode, guard, keys, MAX_NESTING, pulse, type} from 'qtype_sandbox/shell/jq_json';
import {lower, upper, validUtf8} from 'qtype_sandbox/shell/regex';
import {fromBytes, ltrim, round, rtrim, strPad, toBytes, trim, utf8Chars} from 'qtype_sandbox/shell/util';

const MAX_INDEX = 500000;
const FUNCTIONS = ['not/0', 'length/0', 'utf8bytelength/0', 'keys/0', 'keys_unsorted/0', 'has/1', 'contains/1', 'type/0',
    'tostring/0', 'tonumber/0', 'tojson/0', 'fromjson/0', 'reverse/0', 'flatten/0', 'flatten/1', 'join/1', 'split/1',
    'split/2', 'match/2', 'test/2', 'startswith/1', 'endswith/1', 'ltrimstr/1', 'rtrimstr/1', 'trim/0', 'ltrim/0', 'rtrim/0',
    'ascii_downcase/0', 'ascii_upcase/0', 'explode/0', 'implode/0', 'indices/1', 'setpath/2', 'delpaths/1', 'floor/0',
    'ceil/0', 'round/0', 'sqrt/0', 'fabs/0', 'abs/0', 'exp/0', 'log/0', 'log2/0', 'log10/0', 'exp10/0', 'exp2/0', 'pow/2',
    'infinite/0', 'nan/0', 'isnan/0', 'isinfinite/0', 'isnormal/0', 'toarray/0', 'todateiso8601/0', 'fromdateiso8601/0'];
const SPACE = ' \t\n\r\f\x0b';

/**
 * Error raised by a jq program; try and ? catch it, and its value is what catch receives.
 */
export class JqError extends ShellError {
    /**
     * Create an error.
     *
     * @param {*} value JSON value, usually a message.
     */
    constructor(value) {
        super(typeof value === 'string' ? value : encode(value) + ' (not a string)', 5);
        this.value = value;
    }
}

/**
 * Slice keys are plain objects with start and end, so they never clash with JSON objects.
 */
export class SliceKey {
    /**
     * Create a key.
     *
     * @param {*} start
     * @param {*} end
     */
    constructor(start, end) {
        this.start = start;
        this.end = end;
    }
}

const isNumber = (value) => typeof value === 'number';
const isObject = (value) => value instanceof Map;
const isString = (value) => typeof value === 'string';

/**
 * Integer part as PHP's (int) cast gives it: zero for values out of range.
 *
 * @param {number} value
 * @returns {number}
 */
const int = (value) => (Number.isFinite(value) && Math.abs(value) < 9.2e18 ? Math.trunc(value) + 0 : 0);

/**
 * Turn integral results into integers, which have no negative zero.
 *
 * @param {number} value
 * @returns {number}
 */
const whole = (value) => (Math.abs(value) < 1e15 && value === Math.floor(value) ? value + 0 : value);

/**
 * Number of characters, as mb_strlen counts them.
 *
 * @param {string} text
 * @returns {number}
 */
export const mbLength = (text) => utf8Chars(text).length;

/**
 * Whether call() knows a function.
 *
 * @param {string} id
 * @returns {boolean}
 */
export const hasFunction = (id) => FUNCTIONS.includes(id);

/**
 * Shortened JSON text of a value for error messages.
 *
 * @param {*} value
 * @returns {string}
 */
export const shorten = (value) => {
    const text = encode(value);
    if (text.length <= 11) {
        return text;
    }
    let cut = 10;
    while (cut > 0 && (text.charCodeAt(cut) & 0xc0) === 0x80) { // eslint-disable-line no-bitwise
        cut--;
    }
    return text.slice(0, cut) + '...';
};

/**
 * Type and value for error messages.
 *
 * @param {*} value
 * @returns {string}
 */
export const describe = (value) => type(value) + ' (' + shorten(value) + ')';

const indexError = (value, key) => new JqError('Cannot index ' + type(value) + ' with '
    + (isString(key) ? 'string "' + key + '"' : type(key)));

const bounds = (key, length) => {
    let start = key.start ?? 0;
    let end = key.end ?? length;
    if (!isNumber(start) || !isNumber(end)) {
        throw new JqError('Start and end indices of an array slice must be numbers');
    }
    start = Math.max(0, Math.min(length, int(Math.floor(start < 0 ? start + length : start))));
    end = Math.max(start, Math.min(length, int(Math.ceil(end < 0 ? end + length : end))));
    return [start, end];
};

/**
 * Look up a member, element or slice.
 *
 * @param {*} value
 * @param {*} key
 * @returns {*}
 */
export const get = (value, key) => {
    if (value === null && (key === null || isString(key) || isNumber(key) || key instanceof SliceKey)) {
        return null;
    }
    if (isObject(value) && isString(key)) {
        return value.get(key) ?? null;
    }
    if (Array.isArray(value) && isNumber(key)) {
        const index = Number.isNaN(key) ? -1 : int(Math.floor(key));
        return value[index < 0 ? index + value.length : index] ?? null;
    }
    if (key instanceof SliceKey && Array.isArray(value)) {
        const [start, end] = bounds(key, value.length);
        return value.slice(start, end);
    }
    if (key instanceof SliceKey && isString(value)) {
        const list = utf8Chars(value);
        const [start, end] = bounds(key, list.length);
        return list.slice(start, end).join('');
    }
    if (Array.isArray(value) && Array.isArray(key)) {
        return indices(value, key);
    }
    throw indexError(value, key);
};

/**
 * Copy a value with one member, element or slice replaced.
 *
 * @param {*} value
 * @param {*} key
 * @param {*} replacement
 * @returns {*}
 */
export const set = (value, key, replacement) => {
    check();
    if (isString(key) && (value === null || isObject(value))) {
        if (key !== '' && key[0] === '\0') {
            throw new JqError('Object keys must not start with a null character');
        }
        const copy = value === null ? new Map() : new Map(value);
        copy.set(key, replacement);
        return copy;
    }
    if (isNumber(key) && (value === null || Array.isArray(value))) {
        value = value === null ? [] : value.slice();
        const index = int(Math.floor(key)) + (key < 0 ? value.length : 0);
        if (index < 0) {
            throw new JqError('Out of bounds negative array index');
        }
        if (index > MAX_INDEX) {
            throw new JqError('Array index too large');
        }
        while (value.length < index) {
            value.push(null);
        }
        value[index] = replacement;
        return value;
    }
    if (key instanceof SliceKey && (value === null || Array.isArray(value))) {
        if (!Array.isArray(replacement)) {
            throw new JqError('A slice of an array can only be assigned another array');
        }
        value = value === null ? [] : value.slice();
        const [start, end] = bounds(key, value.length);
        value.splice(start, end - start, ...replacement);
        return value;
    }
    throw indexError(value, key);
};

/**
 * Value at a path.
 *
 * @param {*} value
 * @param {Array} path
 * @returns {*}
 */
export const getPath = (value, path) => {
    for (const key of path) {
        if (value === null) {
            return null;
        }
        value = get(value, key);
    }
    return value;
};

const checkCount = (count) => {
    pulse();
    if (count > MAX_INDEX) {
        throw new LimitError('array is too large');
    }
};

const checkPath = (path) => {
    if (path.length > MAX_NESTING) {
        throw new LimitError('JSON value is nested too deeply');
    }
};

const replace = (value, path, replacement) => {
    if (!path.length) {
        return replacement;
    }
    const [key, ...rest] = path;
    return set(value, key, rest.length ? replace(get(value, key), rest, replacement) : replacement);
};

/**
 * Copy a value with the value at a path replaced.
 *
 * @param {*} value
 * @param {Array} path
 * @param {*} replacement
 * @returns {*}
 */
export const setPath = (value, path, replacement) => {
    checkPath(path);
    if (path.length > 4) {
        // A long path adds many levels at once.
        checkNesting(replacement, path.length);
    } else {
        guard(replacement);
    }
    return replace(value, path, replacement);
};

const deletePath = (value, path) => {
    if (!path.length || value === null) {
        return null;
    }
    const [key, ...rest] = path;
    if (rest.length) {
        const child = get(value, key);
        return child === null ? value : set(value, key, deletePath(child, rest));
    }
    if (isObject(value) && isString(key)) {
        const copy = new Map(value);
        copy.delete(key);
        return copy;
    }
    if (Array.isArray(value) && isNumber(key)) {
        const index = int(Math.floor(key)) + (key < 0 ? value.length : 0);
        if (index >= 0 && index < value.length) {
            value = value.slice();
            value.splice(index, 1);
        }
        return value;
    }
    if (Array.isArray(value) && key instanceof SliceKey) {
        return set(value, key, []);
    }
    throw new JqError('Cannot delete field at ' + (isString(key) ? 'object index of ' : 'array index of ') + type(value));
};

/**
 * Copy a value without the given paths.
 *
 * @param {*} value
 * @param {Array} paths
 * @returns {*}
 */
export const deletePaths = (value, paths) => {
    // The last paths go first, so earlier indexes stay valid.
    paths = paths.slice().sort((a, b) => compare(b, a));
    for (const path of paths) {
        if (!Array.isArray(path)) {
            throw new JqError('Path must be specified as an array');
        }
        checkPath(path);
        check();
        value = deletePath(value, path);
    }
    return value;
};

const characters = (text) => {
    checkCount(mbLength(text));
    return chars(text);
};

const split = (text, separator) => {
    if (text === '') {
        return [];
    }
    if (separator === '') {
        return characters(text);
    }
    const parts = text.split(separator);
    checkCount(parts.length - 2);
    return parts;
};

const arithmetic = (op, a, b) => {
    if ((op === '/' && b === 0) || (op === '%' && toInteger(b) === 0)) {
        throw new JqError(describe(a) + ' and ' + describe(b) + ' cannot be divided because the divisor is zero');
    }
    let result;
    switch (op) {
        case '+': result = a + b; break;
        case '-': result = a - b; break;
        case '*': result = a * b; break;
        case '/': result = a / b; break;
        default: result = toInteger(a) % Math.abs(toInteger(b));
    }
    // Integer arithmetic has no negative zero.
    return Object.is(result, -0) && !Object.is(a, -0) && !Object.is(b, -0) ? 0 : result;
};

const add = (a, b) => {
    if (a === null || b === null) {
        return a ?? b;
    }
    if (isString(a) && isString(b)) {
        if (a.length + b.length > MAX_OUTPUT) {
            throw new LimitError('output limit reached');
        }
        return a + b;
    }
    if (Array.isArray(a) && Array.isArray(b)) {
        if (a.length + b.length > MAX_INDEX) {
            throw new LimitError('array is too large');
        }
        return a.concat(b);
    }
    if (isObject(a) && isObject(b)) {
        const copy = new Map(a);
        for (const [key, value] of b) {
            copy.set(key, value);
        }
        return copy;
    }
    throw new JqError(describe(a) + ' and ' + describe(b) + ' cannot be added');
};

const merge = (a, b) => {
    const copy = new Map(a);
    for (const [key, value] of b) {
        pulse();
        const old = copy.get(key) ?? null;
        copy.set(key, isObject(old) && isObject(value) ? merge(old, value) : value);
    }
    return copy;
};

/**
 * Apply a binary operator.
 *
 * @param {string} op
 * @param {*} a
 * @param {*} b
 * @returns {*}
 */
export const binary = (op, a, b) => { // eslint-disable-line complexity
    switch (op) {
        case '==': return compare(a, b) === 0;
        case '!=': return compare(a, b) !== 0;
        case '<': return compare(a, b) < 0;
        case '<=': return compare(a, b) <= 0;
        case '>': return compare(a, b) > 0;
        case '>=': return compare(a, b) >= 0;
    }
    if (isNumber(a) && isNumber(b)) {
        return arithmetic(op, a, b);
    }
    if (op === '+') {
        return add(a, b);
    }
    if (op === '-' && Array.isArray(a) && Array.isArray(b)) {
        return a.filter((item) => !b.some((other) => compare(item, other) === 0));
    }
    if (op === '*' && isObject(a) && isObject(b)) {
        return merge(a, b);
    }
    if (op === '*' && ((isString(a) && isNumber(b)) || (isString(b) && isNumber(a)))) {
        const [text, count] = isString(a) ? [a, b] : [b, a];
        if (count <= 0) {
            return null;
        }
        if (text.length * count > MAX_OUTPUT) {
            throw new LimitError('output limit reached');
        }
        return text.repeat(Math.max(1, Math.ceil(count)));
    }
    if (op === '/' && isString(a) && isString(b)) {
        return split(a, b);
    }
    const verb = {'-': 'subtracted', '*': 'multiplied', '/': 'divided', '%': 'divided'}[op];
    throw new JqError(describe(a) + ' and ' + describe(b) + ' cannot be ' + verb);
};

const string = (value, message) => {
    if (!isString(value)) {
        throw new JqError(describe(value) + ' ' + message);
    }
    return value;
};

const number = (value) => {
    if (!isNumber(value)) {
        throw new JqError(describe(value) + ' number required');
    }
    return value;
};

/**
 * String conversion as PHP's (string) cast does it for flags.
 *
 * @param {*} value
 * @returns {string}
 */
export const strval = (value) => {
    if (value === null || value === false) {
        return '';
    }
    if (value === true) {
        return '1';
    }
    return isString(value) ? value : encode(value);
};

const math = (name, input, args) => { // eslint-disable-line complexity
    switch (name) {
        case 'infinite': return Infinity;
        case 'nan': return NaN;
        case 'pow': return whole(number(args[0]) ** number(args[1]));
        case 'isnan': return Number.isNaN(number(input));
        case 'isinfinite': {
            const x = number(input);
            return !Number.isFinite(x) && !Number.isNaN(x);
        }
        case 'isnormal': return Number.isFinite(number(input)) && input !== 0;
    }
    const functions = ['floor', 'ceil', 'round', 'sqrt', 'exp', 'log', 'log2', 'log10', 'exp2', 'exp10', 'fabs', 'abs'];
    if (!functions.includes(name)) {
        return null;
    }
    const x = number(input);
    switch (name) {
        case 'floor': return whole(Math.floor(x));
        case 'ceil': return whole(Math.ceil(x));
        case 'round': return whole(round(x));
        case 'sqrt': return whole(Math.sqrt(x));
        case 'exp': return whole(Math.exp(x));
        case 'log': return whole(x === 0 ? -Infinity : Math.log(x));
        case 'log2': return whole(x === 0 ? -Infinity : Math.log2(x));
        case 'log10': return whole(x === 0 ? -Infinity : Math.log10(x));
        case 'exp2': return whole(2 ** x);
        case 'exp10': return whole(10 ** x);
    }
    return whole(Math.abs(x));
};

const codePoint = (char) => {
    if (char.length === 1) {
        return char.charCodeAt(0);
    }
    return fromBytes(char).codePointAt(0);
};

const fromCodePoint = (code) => {
    if (code < 0 || code > 0x10ffff || (code >= 0xd800 && code <= 0xdfff)) {
        return '\xef\xbf\xbd';
    }
    return toBytes(String.fromCodePoint(code));
};

/**
 * Apply a format such as @csv.
 *
 * @param {string} name
 * @param {*} value
 * @returns {string}
 */
export const format = (name, value) => {
    const text = isString(value) ? value : encode(value);
    switch (name) {
        case 'text':
            return text;
        case 'json':
            return encode(value);
        case 'html':
            return text.replace(/[&<>'"]/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;'})[c]);
        case 'uri':
            return text.replace(/[^A-Za-z0-9_.~-]/g, (c) => '%' + strPad(c.charCodeAt(0).toString(16).toUpperCase(), 2, '0', true));
        case 'base64':
            return btoa(text);
        case 'base64d': {
            let decoded;
            try {
                if (!/^[A-Za-z0-9+/ \t\r\n]*={0,2}[ \t\r\n]*$/.test(text)) {
                    throw new Error('invalid');
                }
                decoded = atob(text.replace(/[ \t\r\n]/g, ''));
            } catch (e) {
                throw new JqError(describe(value) + ' is not valid base64 data');
            }
            return validUtf8(decoded);
        }
        case 'csv':
        case 'tsv':
        case 'sh':
            return row(name, value);
    }
    throw new JqError(name + ' is not a valid format');
};

const row = (name, value) => {
    if (!Array.isArray(value)) {
        if (name !== 'sh') {
            throw new JqError(describe(value) + ' cannot be ' + name + '-formatted, only an array can be');
        }
        value = [value];
    }
    const cells = value.map((cell) => {
        if (Array.isArray(cell) || isObject(cell)) {
            throw new JqError(describe(cell) + (name === 'sh' ? ' can not be escaped for shell' : ' is not valid in a csv row'));
        }
        if (!isString(cell)) {
            return cell === null && name !== 'sh' ? '' : encode(cell);
        }
        if (name === 'csv') {
            return '"' + cell.split('"').join('""') + '"';
        }
        if (name === 'tsv') {
            return cell.replace(/[\\\t\n\r]/g, (c) => ({'\\': '\\\\', '\t': '\\t', '\n': '\\n', '\r': '\\r'})[c]);
        }
        return "'" + cell.split("'").join("'\\''") + "'";
    });
    return cells.join({csv: ',', tsv: '\t', sh: ' '}[name]);
};

const join = (input, separator) => {
    if (!Array.isArray(input)) {
        throw new JqError('Cannot iterate over ' + describe(input));
    }
    const parts = input.map((item) => {
        if (Array.isArray(item) || isObject(item)) {
            throw new JqError('string and ' + describe(item) + ' cannot be added');
        }
        return item === null ? '' : format('text', item);
    });
    return parts.join(parts.length > 1 ? string(separator, 'cannot be added to a string') : '');
};

const POSIX = {alpha: '\\p{L}', digit: '\\p{Nd}', alnum: '\\p{L}\\p{N}', upper: '\\p{Lu}', lower: '\\p{Ll}',
    space: '\\s', punct: '!-\\/:-@\\[-`{-~', xdigit: '0-9A-Fa-f', word: '\\p{L}\\p{N}_', blank: ' \\t', cntrl: '\\x00-\\x1f\\x7f',
    print: '\\x20-\\x7e', graph: '\\x21-\\x7e'};
const WORD = '[\\p{L}\\p{N}_]';

/**
 * Translate a PCRE pattern (with PHP's /u, so character classes are Unicode-aware) into a JavaScript pattern.
 *
 * @param {string} pattern Decoded text.
 * @param {boolean} extended The x flag: white space and comments are ignored.
 * @param {boolean} dotall
 * @returns {Array} [source, group names by number]
 */
const translate = (pattern, extended, dotall) => { // eslint-disable-line complexity
    let out = '';
    const names = [null];
    let inclass = false;
    const list = [...pattern];
    for (let i = 0; i < list.length; i++) {
        const c = list[i];
        if (inclass) {
            if (c === '\\' && i + 1 < list.length) {
                const next = list[++i];
                out += {w: '\\p{L}\\p{N}_', d: '\\p{Nd}'}[next] ?? (/[A-Za-z0-9]/.test(next) ? '\\' + next : '\\' + next);
            } else if (c === '[' && list[i + 1] === ':') {
                const m = /^\[:([a-z]+):\]/.exec(list.slice(i).join(''));
                if (!m || !Object.hasOwn(POSIX, m[1])) {
                    throw new Error('class');
                }
                out += POSIX[m[1]];
                i += m[0].length - 1;
            } else if (c === ']') {
                inclass = false;
                out += c;
            } else {
                out += '[{}()|/'.includes(c) ? '\\' + c : c;
            }
            continue;
        }
        if (extended && /\s/.test(c)) {
            continue;
        }
        if (extended && c === '#') {
            while (i + 1 < list.length && list[i + 1] !== '\n') {
                i++;
            }
            continue;
        }
        if (c === '\\' && i + 1 < list.length) {
            const next = list[++i];
            const special = {w: WORD, W: '[^\\p{L}\\p{N}_]', d: '\\p{Nd}', D: '\\P{Nd}', A: '^', z: '$', Z: '(?=\\n?$)',
                b: '(?:(?<=' + WORD + ')(?!' + WORD + ')|(?<!' + WORD + ')(?=' + WORD + '))',
                B: '(?:(?<=' + WORD + ')(?=' + WORD + ')|(?<!' + WORD + ')(?!' + WORD + '))', e: '\\x1b', h: '[ \\t]'};
            if (Object.hasOwn(special, next)) {
                out += special[next];
            } else if (/[A-Za-z0-9]/.test(next)) {
                out += '\\' + next;
            } else {
                out += '^$\\.*+?()[]{}|/-'.includes(next) ? '\\' + next : next;
            }
            continue;
        }
        if (c === '[') {
            inclass = true;
            out += c;
            if (list[i + 1] === '^') {
                out += list[++i];
            }
            if (list[i + 1] === ']') {
                out += '\\]';
                i++;
            }
            continue;
        }
        if (c === '(') {
            const rest = list.slice(i + 1, i + 40).join('');
            const named = /^\?P?<([A-Za-z_]\w*)>/.exec(rest);
            if (named) {
                names.push(named[1]);
                out += '(?<' + named[1] + '>';
                i += named[0].length;
                continue;
            }
            if (rest[0] !== '?' && rest[0] !== '*') {
                names.push(null);
            }
            out += c;
            continue;
        }
        if (c === '{') {
            const m = /^\{\d+(?:,\d*)?\}/.exec(list.slice(i, i + 30).join(''));
            out += m && out !== '' ? c : '\\{';
            continue;
        }
        if (c === '}' || c === ']' || c === '/') {
            out += '\\' + c;
            continue;
        }
        if (c === '.') {
            out += dotall ? '[^]' : '[^\\n]';
            continue;
        }
        out += c;
    }
    return [out.replace(/\\\{(\d+(?:,\d*)?)\\\}/g, '{$1}'), names];
};

/**
 * Matches of a regular expression as match objects.
 *
 * @param {*} input
 * @param {*} pattern
 * @param {string} flags
 * @param {Array} spans Receives the positions at which each match starts and ends in the decoded input.
 * @returns {Map[]}
 */
export const matches = (input, pattern, flags, spans = []) => {
    if (Array.isArray(pattern)) {
        flags += strval(pattern[1] ?? '');
        pattern = pattern[0] ?? null;
    }
    if (!isString(input) || !isString(pattern)) {
        throw new JqError(describe(isString(input) ? pattern : input) + ' cannot be matched, as it is not a string');
    }
    if (!/^[gixsnlp]*$/.test(flags)) {
        throw new JqError(flags + ' is not a valid modifier string');
    }
    let re;
    let names;
    try {
        let source;
        [source, names] = translate(fromBytes(validUtf8(pattern)), flags.includes('x'), /[sp]/.test(flags));
        re = new RegExp(source, 'gdu' + (flags.includes('i') ? 'i' : ''));
    } catch (e) {
        throw new JqError(pattern + ' (at offset 0) is not a valid regex');
    }
    const text = fromBytes(validUtf8(input));
    const results = [];
    // Position and character offset of the latest match.
    let at = [0, 0];
    for (const m of text.matchAll(re)) {
        check();
        checkCount(results.length);
        at = [m.index, charOffset(text, m.index, at)];
        if (!flags.includes('n') || m[0] !== '') {
            results.push(matchObject(text, m, names, at));
            spans.push([m.index, m.index + m[0].length]);
        }
        if (!flags.includes('g')) {
            break;
        }
    }
    return results;
};

const points = (text) => [...text].length;

/**
 * Turn a position in a string into an offset in characters, counting from a known position.
 *
 * @param {string} text
 * @param {number} position
 * @param {Array} known Position and offset in characters.
 * @returns {number}
 */
const charOffset = (text, position, known) => (position >= known[0] ? known[1] + points(text.slice(known[0], position))
    : known[1] - points(text.slice(position, known[0])));

const matchObject = (text, m, names, at) => {
    const captures = [];
    for (let i = 1; i < m.length; i++) {
        const name = names[i] ?? null;
        if (m[i] === undefined) {
            captures.push(new Map([['offset', -1], ['string', null], ['length', 0], ['name', name]]));
        } else {
            captures.push(new Map([['offset', charOffset(text, m.indices[i][0], at)], ['length', points(m[i])],
                ['string', toBytes(m[i])], ['name', name]]));
        }
    }
    return new Map([['offset', at[1]], ['length', points(m[0])], ['string', toBytes(m[0])],
        ['captures', captures]]);
};

const text = (id, input, args) => { // eslint-disable-line complexity
    switch (id) {
        case 'ascii_downcase/0':
            return lower(string(input, 'cannot be lowercased'));
        case 'ascii_upcase/0':
            return upper(string(input, 'cannot be uppercased'));
        case 'explode/0':
            return characters(string(input, 'cannot be exploded')).map(codePoint);
        case 'implode/0':
            if (!Array.isArray(input)) {
                throw new JqError(describe(input) + ' cannot be imploded');
            }
            return input.map((code) => fromCodePoint(int(number(code)))).join('');
        case 'split/1':
            if (!isString(input) || !isString(args[0])) {
                throw new JqError('split input and separator must be strings');
            }
            return split(input, args[0]);
        case 'split/2': {
            const spans = [];
            matches(input, args[0], strval(args[1]) + 'g', spans);
            const decoded = fromBytes(validUtf8(input));
            const parts = [];
            let last = 0;
            for (const [start, end] of spans) {
                parts.push(toBytes(decoded.slice(last, start)));
                last = end;
            }
            parts.push(toBytes(decoded.slice(last)));
            return parts;
        }
        case 'test/2':
            return matches(input, args[0], strval(args[1])).length > 0;
        case 'startswith/1':
        case 'endswith/1':
            if (!isString(input) || !isString(args[0])) {
                throw new JqError(id.slice(0, id.indexOf('/')) + '() requires string inputs');
            }
            return id === 'startswith/1' ? input.startsWith(args[0]) : input.endsWith(args[0]);
        case 'ltrimstr/1':
            return isString(input) && isString(args[0]) && input.startsWith(args[0]) ? input.slice(args[0].length) : input;
        case 'rtrimstr/1':
            return isString(input) && isString(args[0]) && args[0] !== '' && input.endsWith(args[0])
                ? input.slice(0, -args[0].length) : input;
        case 'trim/0':
            return trim(string(input, 'cannot be trimmed'), SPACE);
        case 'ltrim/0':
            return ltrim(string(input, 'cannot be trimmed'), SPACE);
        case 'rtrim/0':
            return rtrim(string(input, 'cannot be trimmed'), SPACE);
        case 'join/1':
            return join(input, args[0]);
    }
    return undefined;
};

const flatten = (items, depth) => {
    const out = [];
    for (const item of items) {
        pulse();
        if (Array.isArray(item) && depth > 0) {
            out.push(...flatten(item, depth - 1));
        } else {
            out.push(item);
        }
    }
    return out;
};

const contains = (a, b) => {
    if (type(a) !== type(b)) {
        throw new JqError(describe(a) + ' and ' + describe(b) + ' cannot have their containment checked');
    }
    if (isString(a)) {
        return a.includes(b);
    }
    pulse();
    const inside = (x, y) => type(x) === type(y) && contains(x, y);
    if (isObject(a)) {
        for (const [key, value] of b) {
            if (!a.has(key) || !inside(a.get(key), value)) {
                return false;
            }
        }
        return true;
    }
    if (!Array.isArray(a)) {
        return compare(a, b) === 0;
    }
    return b.every((wanted) => a.some((item) => inside(item, wanted)));
};

const indices = (input, search) => {
    const found = [];
    if (isString(input) && isString(search)) {
        let offset = 0;
        let counted = 0;
        for (let pos = search === '' ? -1 : input.indexOf(search); pos !== -1; pos = input.indexOf(search, pos + 1)) {
            checkCount(found.length);
            offset += mbLength(input.slice(counted, pos));
            counted = pos;
            found.push(offset);
        }
        return found;
    }
    if (!Array.isArray(input)) {
        throw new JqError('Cannot index ' + type(input) + ' with ' + type(search));
    }
    const length = Array.isArray(search) ? search.length : 1;
    search = Array.isArray(search) ? search : [search];
    for (let i = 0; i <= (length > 0 ? input.length - length : -1); i++) {
        let same = 0;
        while (same < length && compare(input[i + same], search[same]) === 0) {
            same++;
        }
        if (same === length) {
            found.push(i);
        }
    }
    return found;
};

const pad2 = (n) => strPad(String(n), 2, '0', true);

const isoDate = (seconds) => {
    const date = new Date(seconds * 1000);
    if (Number.isNaN(date.getTime())) {
        throw new JqError('date is out of range');
    }
    const year = date.getUTCFullYear();
    return (year < 0 ? '-' : '') + strPad(String(Math.abs(year)), 4, '0', true) + '-' + pad2(date.getUTCMonth() + 1) + '-'
        + pad2(date.getUTCDate()) + 'T' + pad2(date.getUTCHours()) + ':' + pad2(date.getUTCMinutes()) + ':'
        + pad2(date.getUTCSeconds()) + 'Z';
};

const parseDate = (input) => {
    const m = isString(input) ? /^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)Z$/.exec(input) : null;
    if (m) {
        const [year, month, day, hour, minute, second] = m.slice(1).map(Number);
        if (month >= 1 && month <= 12 && day >= 1 && day <= 31 && hour <= 24 && minute <= 59 && second <= 60) {
            return Date.UTC(year, month - 1, day, hour, minute, second) / 1000;
        }
    }
    throw new JqError('date ' + encode(input) + ' does not match format "%Y-%m-%dT%H:%M:%SZ"');
};

const general = (id, input, args) => { // eslint-disable-line complexity
    switch (id) {
        case 'not/0':
            return input === null || input === false;
        case 'type/0':
            return type(input);
        case 'length/0':
            if (typeof input === 'boolean') {
                throw new JqError(describe(input) + ' has no length');
            }
            if (input === null || isNumber(input)) {
                return input === null ? 0 : Math.abs(input);
            }
            if (isString(input)) {
                return mbLength(input);
            }
            return isObject(input) ? input.size : input.length;
        case 'utf8bytelength/0':
            return string(input, 'only strings have UTF-8 byte length').length;
        case 'keys/0':
        case 'keys_unsorted/0':
            if (Array.isArray(input)) {
                return input.map((item, i) => i);
            }
            if (!isObject(input)) {
                throw new JqError(describe(input) + ' has no keys');
            }
            return id === 'keys/0' ? keys(input) : [...input.keys()];
        case 'has/1':
            if (isObject(input) && isString(args[0])) {
                return input.has(args[0]);
            }
            if (Array.isArray(input) && isNumber(args[0])) {
                return args[0] >= 0 && args[0] < input.length;
            }
            throw new JqError('Cannot check whether ' + type(input) + ' has a ' + type(args[0]) + ' key');
        case 'contains/1':
            return contains(input, args[0]);
        case 'tostring/0':
            return format('text', input);
        case 'tojson/0':
            return encode(input);
        case 'fromjson/0':
            try {
                return decode(string(input, 'only strings can be parsed'));
            } catch (e) {
                if (e instanceof JqError || !(e instanceof ShellError)) {
                    throw e;
                }
                throw new JqError(e.message + " (while parsing '" + input + "')");
            }
        case 'tonumber/0':
            if (isString(input) && /^[ \t\n\v\f\r]*-?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?[ \t\n\v\f\r]*$/.test(input)) {
                return whole(parseFloat(trim(input, SPACE)));
            }
            if (!isNumber(input)) {
                throw new JqError(describe(input) + ' cannot be parsed as a number');
            }
            return input;
        case 'reverse/0':
            if (isString(input)) {
                return chars(input).reverse().join('');
            }
            if (input !== null && !Array.isArray(input)) {
                throw new JqError('Cannot reverse ' + describe(input));
            }
            return (input ?? []).slice().reverse();
        case 'flatten/0':
        case 'flatten/1': {
            const depth = args.length ? number(args[0]) : Infinity;
            if (depth < 0) {
                throw new JqError('flatten depth must not be negative');
            }
            if (!Array.isArray(input) && !isObject(input)) {
                throw new JqError('Cannot iterate over ' + describe(input));
            }
            return flatten(isObject(input) ? [...input.values()] : input, depth);
        }
        case 'indices/1':
            return input === null ? null : indices(input, args[0]);
        case 'setpath/2':
            if (!Array.isArray(args[0])) {
                throw new JqError('Path must be specified as an array');
            }
            return setPath(input, args[0], args[1]);
        case 'delpaths/1':
            if (!Array.isArray(args[0])) {
                throw new JqError('Paths must be specified as an array');
            }
            return deletePaths(input, args[0]);
        case 'todateiso8601/0':
            return isoDate(toInteger(number(input)));
        case 'fromdateiso8601/0':
            return parseDate(input);
        case 'toarray/0':
            return Array.isArray(input) ? input : [guard(input)];
    }
    return null;
};

/**
 * Call a function.
 *
 * @param {string} id Name and number of arguments.
 * @param {*} input
 * @param {Array} args
 * @returns {Array} Results.
 */
export const call = (id, input, args) => {
    if (id === 'match/2') {
        return matches(input, args[0], strval(args[1]));
    }
    const result = math(id.slice(0, id.indexOf('/')), input, args);
    if (result !== null) {
        return [result];
    }
    const value = text(id, input, args);
    return [value === undefined || value === null ? general(id, input, args) : value];
};
