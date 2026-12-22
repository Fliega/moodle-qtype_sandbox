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
 * POSIX regular expressions (BRE and ERE) translated into a pattern both PCRE and JavaScript understand.
 *
 * @module     qtype_sandbox/shell/regex
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

//
// Same translation rules as classes/runtime/shell/regex.php. Subjects and offsets are byte strings and
// byte offsets; matching itself runs on the decoded text with the u flag, as PCRE does with /u.
import {LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {fromBytes, isDigits, isUtf8, toBytes, utf8Chars} from 'qtype_sandbox/shell/util';

const CLASSES = {
    alpha: 'a-zA-Z',
    digit: '0-9',
    alnum: 'a-zA-Z0-9',
    upper: 'A-Z',
    lower: 'a-z',
    space: ' \\t\\n\\r\\f\\x0b',
    blank: ' \\t',
    punct: '!-\\/:-@\\[-\\x60{-~',
    xdigit: '0-9A-Fa-f',
    word: 'a-zA-Z0-9_',
    cntrl: '\\x00-\\x1f\\x7f',
    print: ' -~',
    graph: '!-~',
};
const SYNTAX = '^$\\.*+?()[]{}|/';
export const EXTENDED = 1;
export const ICASE = 2;
export const FIXED = 4;
export const WORD = 8;
export const LINE = 16;
export const SEDCLASS = 32;
export const AWKCLASS = 64;
export const PERL = 128;
const WORDCHAR = '[a-zA-Z0-9_]';
const SPACES = ' \\t\\n\\r\\f\\x0b';

/**
 * Replace invalid UTF-8 with '?' (one per maximal invalid subpart), like mb_convert_encoding.
 *
 * @param {string} text Byte string.
 * @param {string} replacement
 * @returns {string}
 */
export const validUtf8 = (text, replacement = '?') => { // eslint-disable-line complexity
    // eslint-disable-next-line no-control-regex
    if (/^[\x00-\x7f]*$/.test(text)) {
        return text;
    }
    let out = '';
    const n = text.length;
    let i = 0;
    while (i < n) {
        const b = text.charCodeAt(i);
        if (b < 0x80) {
            out += text[i++];
            continue;
        }
        let need = 0;
        let low = 0x80;
        let high = 0xbf;
        if (b >= 0xc2 && b <= 0xdf) {
            need = 1;
        } else if (b >= 0xe0 && b <= 0xef) {
            need = 2;
            low = b === 0xe0 ? 0xa0 : 0x80;
            high = b === 0xed ? 0x9f : 0xbf;
        } else if (b >= 0xf0 && b <= 0xf4) {
            need = 3;
            low = b === 0xf0 ? 0x90 : 0x80;
            high = b === 0xf4 ? 0x8f : 0xbf;
        }
        let j = i + 1;
        let ok = need > 0;
        for (let k = 0; k < need; k++, j++) {
            const c = j < n ? text.charCodeAt(j) : -1;
            const lo = k === 0 ? low : 0x80;
            const hi = k === 0 ? high : 0xbf;
            if (c < lo || c > hi) {
                ok = false;
                break;
            }
        }
        if (ok) {
            out += text.slice(i, j);
        } else {
            out += replacement;
        }
        i = j;
    }
    return out;
};

/**
 * Upper-case ASCII letters.
 *
 * @param {string} text
 * @returns {string}
 */
export const upper = (text) => text.replace(/[a-z]+/g, (s) => s.toUpperCase());

/**
 * Lower-case ASCII letters.
 *
 * @param {string} text
 * @returns {string}
 */
export const lower = (text) => text.replace(/[A-Z]+/g, (s) => s.toLowerCase());

const chars = (text) => (text === '' ? [] : utf8Chars(validUtf8(text)));

const literal = (c) => {
    if (c === '\n') {
        return '\\n';
    }
    if (c === '\t') {
        return '\\t';
    }
    return (c.length === 1 && SYNTAX.includes(c)) ? '\\' + c : c;
};

const classLiteral = (c) => ((c.length === 1 && '\\]-[^/'.includes(c)) ? '\\' + c : c);

/**
 * Escape a fixed string so it matches literally.
 *
 * @param {string} text
 * @returns {string}
 */
export const escapeLiteral = (text) => chars(text).map(literal).join('');

const escape = (ch) => {
    const w = WORDCHAR;
    const map = {
        '<': `(?<!${w})(?=${w})`,
        '>': `(?<=${w})(?!${w})`,
        b: `(?:(?<!${w})(?=${w})|(?<=${w})(?!${w}))`,
        B: `(?:(?<!${w})(?!${w})|(?<=${w})(?=${w}))`,
        w: w,
        W: '[^a-zA-Z0-9_]',
        s: '[' + SPACES + ']',
        S: '[^' + SPACES + ']',
        n: '\\n',
        t: '\\t',
    };
    if (ch >= '1' && ch <= '9') {
        return '(?:\\' + ch + ')';
    }
    return map[ch] ?? literal(ch);
};

const interval = (c, i, bre) => {
    let j = i + 1;
    let body = '';
    const n = c.length;
    while (j < n && (isDigits(c[j]) || c[j] === ',')) {
        body += c[j];
        j++;
    }
    let end;
    if (bre) {
        if (j + 1 >= n || c[j] !== '\\' || c[j + 1] !== '}') {
            return [null, i];
        }
        end = j + 1;
    } else {
        if (j >= n || c[j] !== '}') {
            return [null, i];
        }
        end = j;
    }
    if (!/^(\d+)(,(\d*))?$/.test(body)) {
        const m2 = /^,(\d+)$/.exec(body);
        if (m2) {
            return ['{0,' + m2[1] + '}', end];
        }
        return [null, i];
    }
    return ['{' + body + '}', end];
};

const bracketChar = (c, j, flags) => {
    const next = c[j + 1] ?? '';
    if (c[j] === '\\' && next !== '' && (flags & (SEDCLASS | AWKCLASS))) { // eslint-disable-line no-bitwise
        const escapes = {n: '\n', t: '\t'};
        if (next in escapes) {
            return [escapes[next], j + 2];
        }
        if (flags & AWKCLASS) { // eslint-disable-line no-bitwise
            return [next, j + 2];
        }
    }
    return [c[j], j + 1];
};

const codePoint = (bytes) => fromBytes(bytes).codePointAt(0);

const bracket = (c, i, flags) => {
    const n = c.length;
    let j = i + 1;
    let negate = false;
    if (j < n && c[j] === '^') {
        negate = true;
        j++;
    }
    let items = '';
    let first = true;
    while (j < n) {
        const ch = c[j];
        if (ch === ']' && !first) {
            return ['[' + (negate ? '^' : '') + items + ']', j];
        }
        first = false;
        if (ch === '[' && j + 1 < n && c[j + 1] === ':') {
            let close = j + 2;
            let name = '';
            while (close < n && c[close] !== ':') {
                name += c[close];
                close++;
            }
            if (close + 1 < n && c[close + 1] === ']' && Object.prototype.hasOwnProperty.call(CLASSES, name)) {
                items += CLASSES[name];
                j = close + 2;
                continue;
            }
            throw new ShellError('Invalid character class name');
        }
        let from;
        [from, j] = bracketChar(c, j, flags);
        if (j + 1 < n && c[j] === '-' && c[j + 1] !== ']') {
            let to;
            [to, j] = bracketChar(c, j + 1, flags);
            if (codePoint(to) < codePoint(from)) {
                throw new ShellError('Invalid range end');
            }
            items += classLiteral(from) + '-' + classLiteral(to);
            continue;
        }
        items += classLiteral(from);
    }
    throw new ShellError('Unmatched [, [^, [:, [., or [=');
};

/**
 * Translate a Perl pattern (grep -P), limited to what both engines understand.
 *
 * @param {string} pattern
 * @returns {string}
 */
const KEEP = '(?<qsbkeep>)';

const translatePerl = (pattern) => {
    if (/^(?:[^\\]|\\[^])*?(?:\(\*|\(\?(?![:=!]|<[=!a-zA-Z])|\\[QEAZzGRXpPhHvVN]|[*+?}]\+)/.test(pattern)) {
        throw new ShellError('this Perl syntax is not supported');
    }
    let keep = false;
    return pattern.replace(/\\[^]|\//g, (m) => {
        if (m === '\\K' && !keep) {
            // PCRE's \K resets the start of the match; an empty marker group records where.
            keep = true;
            return KEEP;
        }
        return m === '/' ? '\\/' : m;
    });
};

/**
 * Number of the capturing group that starts at an offset of a translated pattern.
 *
 * @param {string} source
 * @param {number} offset
 * @returns {number}
 */
const groupNumber = (source, offset) => {
    let count = 1;
    const re = /\\[^]|\[(?:\\[^]|[^\]])*\]|\((?!\?(?!<[^=!]))/g;
    let m;
    while ((m = re.exec(source)) !== null && m.index < offset) {
        if (m[0] === '(') {
            count++;
        }
    }
    return count;
};

/**
 * Translate a POSIX pattern into the shared PCRE/JavaScript dialect.
 *
 * @param {string} pattern Byte string.
 * @param {number} flags
 * @returns {string} Byte string.
 */
export const translate = (pattern, flags) => { // eslint-disable-line complexity
    /* eslint-disable no-bitwise */
    if (flags & PERL) {
        return translatePerl(pattern);
    }
    const extended = Boolean(flags & EXTENDED);
    /* eslint-enable no-bitwise */
    const c = chars(pattern);
    const n = c.length;
    let out = '';
    const open = [];
    let atom = null;
    let repeated = false;
    for (let i = 0; i < n; i++) {
        let ch = c[i];
        let escaped = false;
        if (ch === '\\') {
            if (i + 1 >= n) {
                throw new ShellError('Trailing backslash');
            }
            ch = c[++i];
            escaped = true;
        }
        const operator = escaped !== extended && ch.length === 1 && '()|+?{'.includes(ch);
        if (operator && ch === '(') {
            open.push(out.length);
            out += '(';
            atom = null;
            continue;
        }
        if (operator && ch === ')') {
            if (!open.length) {
                throw new ShellError('Unmatched ) or \\)');
            }
            out += ')';
            atom = open.pop();
            repeated = false;
            continue;
        }
        if (operator && ch === '|') {
            out += '|';
            atom = null;
            continue;
        }
        let quantifier = null;
        if ((ch === '*' && !escaped) || (operator && (ch === '+' || ch === '?'))) {
            quantifier = ch;
        } else if (operator && ch === '{') {
            let end;
            [quantifier, end] = interval(c, i, !extended);
            if (!extended && (quantifier === null || atom === null)) {
                throw new ShellError('Invalid preceding regular expression');
            }
            if (quantifier !== null && atom !== null) {
                i = end;
            }
        }
        if (quantifier !== null && atom === null && extended && ch !== '{') {
            continue;
        }
        if (quantifier !== null && atom !== null) {
            if (repeated) {
                out = out.slice(0, atom) + '(?:' + out.slice(atom) + ')';
            }
            out += quantifier;
            repeated = true;
            continue;
        }
        if (!escaped && ch === '^' && (extended || i === 0 || (i >= 2 && c[i - 2] === '\\'
                && (c[i - 1] === '(' || c[i - 1] === '|')))) {
            out += '^';
            atom = null;
            continue;
        }
        if (!escaped && ch === '$' && (extended || i === n - 1 || (c[i + 1] === '\\'
                && [')', '|'].includes(c[i + 2] ?? '')))) {
            out += '$';
            atom = null;
            continue;
        }
        atom = out.length;
        repeated = false;
        if (escaped) {
            out += escape(ch);
        } else if (ch === '[') {
            let cls;
            [cls, i] = bracket(c, i, flags);
            out += cls;
        } else {
            out += ch === '.' ? '[\\s\\S]' : literal(ch);
        }
    }
    if (open.length) {
        throw new ShellError('Unmatched ( or \\(');
    }
    return out;
};

const charLength = (subject, offset) => {
    const byte = offset < subject.length ? subject.charCodeAt(offset) : 0;
    if (byte < 0xc0) {
        return 1;
    }
    if (byte < 0xe0) {
        return 2;
    }
    return byte < 0xf0 ? 3 : 4;
};

/**
 * Decoded text of a byte string with the maps between byte and UTF-16 offsets.
 */
class Subject {
    /**
     * Decode a valid UTF-8 byte string.
     *
     * @param {string} bytes
     */
    constructor(bytes) {
        this.bytes = bytes;
        if (!isUtf8(bytes)) {
            throw new LimitError('regular expression is too complex');
        }
        this.text = fromBytes(bytes);
        // eslint-disable-next-line no-control-regex
        this.ascii = !/[^\x00-\x7f]/.test(bytes);
        if (!this.ascii) {
            this.unit = new Int32Array(bytes.length + 1);
            this.byte = new Int32Array(this.text.length + 1);
            let u = 0;
            let b = 0;
            while (b < bytes.length) {
                const len = charLength(bytes, b);
                const units = len === 4 ? 2 : 1;
                for (let k = 0; k < len; k++) {
                    this.unit[b + k] = u;
                }
                for (let k = 0; k < units; k++) {
                    this.byte[u + k] = b;
                }
                b += len;
                u += units;
            }
            this.unit[b] = u;
            this.byte[u] = b;
        }
    }

    toUnit(offset) {
        return this.ascii ? offset : this.unit[Math.min(offset, this.bytes.length)];
    }

    toByte(offset) {
        return this.ascii ? offset : this.byte[offset];
    }
}

/**
 * A compiled regular expression.
 */
export class Regex {
    /**
     * Create a regular expression from a POSIX pattern.
     *
     * @param {string} pattern Byte string.
     * @param {number} flags
     */
    constructor(pattern, flags = 0) {
        /* eslint-disable no-bitwise */
        let source = (flags & FIXED) ? escapeLiteral(pattern) : translate(pattern, flags);
        if (flags & WORD) {
            source = '(?<!' + WORDCHAR + ')(?:' + source + ')(?!' + WORDCHAR + ')';
        }
        if (flags & LINE) {
            source = '^(?:' + source + ')$';
        }
        this.source = source;
        const keep = source.indexOf(KEEP);
        this.keep = keep === -1 ? 0 : groupNumber(source, keep);
        try {
            this.re = new RegExp(fromBytes(validUtf8(source)), 'gu' + ((flags & ICASE) ? 'i' : '') + (this.keep ? 'd' : ''));
        } catch (e) {
            throw new ShellError('Invalid regular expression');
        }
        /* eslint-enable no-bitwise */
        this.subject = null;
    }

    /**
     * Number of groups in the pattern.
     *
     * @returns {number}
     */
    groups() {
        return new RegExp('(?:' + this.re.source + ')|', 'u').exec('').length - (this.keep ? 2 : 1);
    }

    /**
     * Test whether the pattern matches anywhere in the subject.
     *
     * @param {string} subject
     * @returns {boolean}
     */
    test(subject) {
        this.re.lastIndex = 0;
        return this.re.test(fromBytes(validUtf8(subject)));
    }

    /**
     * Find the first match at or after a byte offset.
     *
     * @param {string} subject Valid UTF-8 byte string.
     * @param {number} offset
     * @returns {Array|null} [byte offset, byte length, groups as byte strings or null]
     */
    exec(subject, offset = 0) {
        if (this.subject === null || this.subject.bytes !== subject) {
            this.subject = new Subject(subject);
        }
        const s = this.subject;
        this.re.lastIndex = s.toUnit(offset);
        const m = this.re.exec(s.text);
        if (m === null) {
            return null;
        }
        const end = s.toByte(m.index + m[0].length);
        if (this.keep) {
            const start = s.toByte(m.indices[this.keep][0]);
            const groups = m.map((g) => (g === undefined ? null : toBytes(g)));
            groups.splice(this.keep, 1);
            groups[0] = s.bytes.slice(start, end);
            return [start, end - start, groups];
        }
        const start = s.toByte(m.index);
        return [start, end - start, m.map((g) => (g === undefined ? null : toBytes(g)))];
    }

    /**
     * All non-overlapping matches from an offset on; an empty match right after the previous match is skipped.
     *
     * @param {string} subject
     * @param {number} offset
     * @yields {Array}
     */
    *matchesFrom(subject, offset = 0) {
        let lastend = -1;
        const length = subject.length;
        while (offset <= length) {
            const m = this.exec(subject, offset);
            if (m === null) {
                return;
            }
            const [start, len] = m;
            if (len > 0) {
                yield m;
                offset = lastend = start + len;
                continue;
            }
            if (start !== lastend) {
                yield m;
            }
            offset = start + charLength(subject, start);
        }
    }

    /**
     * All matches.
     *
     * @param {string} subject
     * @returns {Iterator}
     */
    matches(subject) {
        return this.matchesFrom(subject, 0);
    }

    /**
     * Replace matches using sed or awk replacement syntax.
     *
     * @param {string} subject
     * @param {string} replacement
     * @param {number} which First match to replace (1-based).
     * @param {boolean} all
     * @param {boolean} sedstyle
     * @returns {Array} [result, count]
     */
    replace(subject, replacement, which, all, sedstyle) {
        subject = validUtf8(subject);
        let result = '';
        let count = 0;
        let last = 0;
        let index = 0;
        for (const [start, len, groups] of this.matches(subject)) {
            index++;
            if (index < which) {
                continue;
            }
            result += subject.slice(last, start);
            result += sedstyle ? sedReplacement(replacement, groups) : awkReplacement(replacement, groups);
            if (result.length > MAX_OUTPUT) {
                throw new LimitError('output limit reached');
            }
            last = start + len;
            count++;
            if (!all) {
                break;
            }
        }
        return [count === 0 ? subject : result + subject.slice(last), count];
    }
}

const awkReplacement = (replacement, groups) => {
    if (!replacement.includes('&') && !replacement.includes('\\')) {
        return replacement;
    }
    let out = '';
    const n = replacement.length;
    for (let i = 0; i < n; i++) {
        const c = replacement[i];
        const next = replacement[i + 1] ?? '';
        if (c === '\\' && (next === '&' || next === '\\')) {
            out += next;
            i++;
        } else {
            out += c === '&' ? groups[0] : c;
        }
    }
    return out;
};

const sedReplacement = (replacement, groups) => {
    let out = '';
    let kase = '';
    let once = '';
    const n = replacement.length;
    for (let i = 0; i < n; i++) {
        let piece = replacement[i];
        if (piece === '&') {
            piece = groups[0] ?? '';
        } else if (piece === '\\' && i + 1 < n) {
            const next = replacement[++i];
            if ('ULE'.includes(next)) {
                kase = next === 'E' ? '' : next;
                once = '';
                continue;
            }
            if (next === 'u' || next === 'l') {
                once = next;
                continue;
            }
            if (next === 'x') {
                const re = /[0-9a-fA-F]{1,2}/y;
                re.lastIndex = i + 1;
                const m = re.exec(replacement);
                if (m) {
                    out += validUtf8(String.fromCharCode(parseInt(m[0], 16)));
                    i += m[0].length;
                    continue;
                }
            }
            if (isDigits(next)) {
                piece = groups[parseInt(next, 10)] ?? '';
            } else {
                piece = {n: '\n', t: '\t'}[next] ?? next;
            }
        }
        if (piece === '') {
            continue;
        }
        if (kase !== '') {
            piece = kase === 'U' ? upper(piece) : lower(piece);
        }
        if (once !== '') {
            piece = (once === 'u' ? upper(piece[0]) : lower(piece[0])) + piece.slice(1);
            once = '';
        }
        out += piece;
    }
    return out;
};
