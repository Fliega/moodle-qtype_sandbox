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
 * Helpers that give JavaScript strings the byte semantics of PHP strings.
 *
 * @module     qtype_sandbox/shell/util
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

//
// The shell works on byte strings: every character of a string stands for one byte (0-255), exactly like
// a PHP string. Text from the page is converted with toBytes() and output is converted back with fromBytes().

const encoder = new TextEncoder();
const decoder = new TextDecoder('utf-8', {fatal: false});

/**
 * Convert a JavaScript string to a byte string (UTF-8).
 *
 * @param {string} text
 * @returns {string}
 */
export const toBytes = (text) => {
    if (!/[^\x00-\x7f]/.test(text)) { // eslint-disable-line no-control-regex
        return text;
    }
    const bytes = encoder.encode(text);
    let out = '';
    for (let i = 0; i < bytes.length; i += 8192) {
        out += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
    }
    return out;
};

/**
 * Convert a byte string back to a JavaScript string; invalid UTF-8 becomes U+FFFD.
 *
 * @param {string} bytes
 * @returns {string}
 */
export const fromBytes = (bytes) => {
    if (!/[^\x00-\x7f]/.test(bytes)) { // eslint-disable-line no-control-regex
        return bytes;
    }
    const array = new Uint8Array(bytes.length);
    for (let i = 0; i < bytes.length; i++) {
        array[i] = bytes.charCodeAt(i);
    }
    return decoder.decode(array);
};

const TRIM = ' \t\n\r\0\x0B';

/**
 * PHP trim(), ltrim() and rtrim().
 *
 * @param {string} text
 * @param {string} chars Characters to remove.
 * @param {number} sides 1 left, 2 right, 3 both.
 * @returns {string}
 */
export const trim = (text, chars = TRIM, sides = 3) => {
    let start = 0;
    let end = text.length;
    if (sides !== 2) {
        while (start < end && chars.includes(text[start])) {
            start++;
        }
    }
    if (sides !== 1) {
        while (end > start && chars.includes(text[end - 1])) {
            end--;
        }
    }
    return text.slice(start, end);
};

export const ltrim = (text, chars = TRIM) => trim(text, chars, 1);
export const rtrim = (text, chars = TRIM) => trim(text, chars, 2);

/**
 * PHP strcmp(): byte order, as -1, 0 or 1.
 *
 * @param {string} a
 * @param {string} b
 * @returns {number}
 */
export const strcmp = (a, b) => (a < b ? -1 : (a > b ? 1 : 0)); // eslint-disable-line no-nested-ternary

/**
 * PHP substr_count().
 *
 * @param {string} text
 * @param {string} needle
 * @returns {number}
 */
export const substrCount = (text, needle) => {
    let count = 0;
    let pos = text.indexOf(needle);
    while (pos !== -1) {
        count++;
        pos = text.indexOf(needle, pos + needle.length);
    }
    return count;
};

/**
 * PHP str_pad() with STR_PAD_LEFT or STR_PAD_RIGHT.
 *
 * @param {string} text
 * @param {number} length
 * @param {string} pad
 * @param {boolean} left
 * @returns {string}
 */
export const strPad = (text, length, pad = ' ', left = false) => {
    if (length <= text.length) {
        return text;
    }
    const fill = pad.repeat(Math.ceil((length - text.length) / pad.length)).slice(0, length - text.length);
    return left ? fill + text : text + fill;
};

/**
 * Whether a string is a valid UTF-8 byte string.
 *
 * @param {string} bytes
 * @returns {boolean}
 */
export const isUtf8 = (bytes) => /^(?:[\x00-\x7f]|[\xc2-\xdf][\x80-\xbf]|\xe0[\xa0-\xbf][\x80-\xbf]|[\xe1-\xec\xee\xef][\x80-\xbf]{2}|\xed[\x80-\x9f][\x80-\xbf]|\xf0[\x90-\xbf][\x80-\xbf]{2}|[\xf1-\xf3][\x80-\xbf]{3}|\xf4[\x80-\x8f][\x80-\xbf]{2})*$/.test(bytes); // eslint-disable-line max-len, no-control-regex

/**
 * Split a valid UTF-8 byte string into its characters (each a byte string).
 *
 * @param {string} bytes
 * @returns {string[]}
 */
export const utf8Chars = (bytes) => bytes.match(/[\x00-\x7f]|[\xc0-\xdf][\x80-\xbf]|[\xe0-\xef][\x80-\xbf]{2}|[\xf0-\xf7][\x80-\xbf]{3}|[\x80-\xff]/g) || []; // eslint-disable-line max-len, no-control-regex

/**
 * Escape a string for use in a regular expression.
 *
 * @param {string} text
 * @returns {string}
 */
export const quote = (text) => text.replace(/[.*+?^${}()|[\]\\/-]/g, '\\$&');

/**
 * Whether a string only has decimal digits (PHP ctype_digit).
 *
 * @param {string} text
 * @returns {boolean}
 */
export const isDigits = (text) => /^[0-9]+$/.test(text);

/**
 * Format an integer in octal with leading zeros.
 *
 * @param {number} value
 * @param {number} width
 * @returns {string}
 */
export const octal = (value, width) => strPad(value.toString(8), width, '0', true);

/**
 * PHP (int) cast of a string: leading whitespace, sign and digits; saturates at the 64-bit limits.
 *
 * @param {string} text
 * @returns {bigint}
 */
export const toBigInt = (text) => {
    const m = /^[ \t\n\r\v\f]*([+-]?\d+)/.exec(String(text));
    if (!m) {
        return 0n;
    }
    const value = BigInt(m[1]);
    if (value > 0x7fffffffffffffffn) {
        return 0x7fffffffffffffffn;
    }
    return value < -0x8000000000000000n ? -0x8000000000000000n : value;
};

/**
 * PHP (int) cast of a string as a number (exact up to 2^53).
 *
 * @param {string} text
 * @returns {number}
 */
export const toInt = (text) => Number(toBigInt(text));

/**
 * PHP preg_split() with a limit: the last field keeps the rest of the subject.
 *
 * @param {RegExp} re Global regular expression.
 * @param {string} subject
 * @param {number} limit -1 for no limit.
 * @returns {string[]}
 */
export const split = (re, subject, limit = -1) => {
    const out = [];
    let last = 0;
    re.lastIndex = 0;
    let m;
    // eslint-disable-next-line no-unmodified-loop-condition
    while ((limit < 0 || out.length < limit - 1) && (m = re.exec(subject)) !== null) {
        if (m[0] === '') {
            re.lastIndex++;
            if (m.index >= subject.length) {
                break;
            }
            if (m.index === last) {
                continue;
            }
        }
        out.push(subject.slice(last, m.index));
        last = m.index + m[0].length;
    }
    out.push(subject.slice(last));
    return out;
};

/**
 * PHP wordwrap() with a newline as break and without cutting long words.
 *
 * @param {string} text
 * @param {number} width
 * @returns {string}
 */
export const wordwrap = (text, width) => {
    const words = text.split(' ');
    const out = [];
    let line = '';
    for (const word of words) {
        if (line === '') {
            line = word;
        } else if (line.length + 1 + word.length <= width) {
            line += ' ' + word;
        } else {
            out.push(line);
            line = word;
        }
    }
    out.push(line);
    return out.join('\n');
};

/**
 * PHP substr() with negative offsets and lengths.
 *
 * @param {string} text
 * @param {number} start
 * @param {number|null} length
 * @returns {string}
 */
export const substr = (text, start, length = null) => {
    const n = text.length;
    if (start < 0) {
        start = Math.max(0, n + start);
    }
    if (start > n) {
        return '';
    }
    let end = n;
    if (length !== null) {
        end = length < 0 ? n + length : start + length;
    }
    return end <= start ? '' : text.slice(start, end);
};

/**
 * PHP round() to an integer: halves away from zero.
 *
 * @param {number} value
 * @returns {number}
 */
export const round = (value) => (value < 0 ? -Math.round(-value) : Math.round(value));

/**
 * Whether PHP considers a string false ('' and '0').
 *
 * @param {string} text
 * @returns {boolean}
 */
export const falsy = (text) => text === '' || text === '0' || text === null || text === undefined;

/**
 * PHP str_replace() with one search string; an empty search leaves the subject alone.
 *
 * @param {string} search
 * @param {string} replace
 * @param {string} subject
 * @returns {string}
 */
export const replaceAll = (search, replace, subject) => (search === '' ? subject : subject.split(search).join(replace));
