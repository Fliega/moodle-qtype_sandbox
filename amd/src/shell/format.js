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
 * C-style number and printf formatting shared by printf, awk and the comparators.
 *
 * @module     qtype_sandbox/shell/format
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

//
// Conversions are correctly rounded (ties to even) like glibc, so the output matches
// classes/runtime/shell/format.php byte for byte.
import {LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {fromBytes, ltrim, rtrim, strPad, toBytes, utf8Chars} from 'qtype_sandbox/shell/util';

const MAX_SAFE = 9007199254740991;

/**
 * Exact value of a finite non-negative double as a fraction of BigInts.
 *
 * @param {number} value
 * @returns {bigint[]} [numerator, denominator]
 */
const fraction = (value) => {
    const view = new DataView(new ArrayBuffer(8));
    view.setFloat64(0, value);
    const high = view.getUint32(0);
    const low = view.getUint32(4);
    const exponent = (high >>> 20) & 0x7ff; // eslint-disable-line no-bitwise
    let mantissa = (BigInt(high & 0xfffff) << 32n) | BigInt(low); // eslint-disable-line no-bitwise
    let power = exponent - 1075;
    if (exponent === 0) {
        power = -1074;
    } else {
        mantissa += 1n << 52n; // eslint-disable-line no-bitwise
    }
    return power >= 0 ? [mantissa << BigInt(power), 1n] : [mantissa, 1n << BigInt(-power)]; // eslint-disable-line no-bitwise
};

/**
 * Divide and round half to even.
 *
 * @param {bigint} num
 * @param {bigint} den
 * @returns {bigint}
 */
const roundDivide = (num, den) => {
    const q = num / den;
    const r2 = (num % den) * 2n;
    if (r2 > den || (r2 === den && q % 2n === 1n)) {
        return q + 1n;
    }
    return q;
};

/**
 * Fixed notation of a finite value with prec decimals (PHP sprintf %.nF).
 *
 * @param {number} value
 * @param {number} prec
 * @returns {string}
 */
const fixed = (value, prec) => {
    const negative = value < 0 || Object.is(value, -0);
    const [num, den] = fraction(Math.abs(value));
    const digits = roundDivide(num * 10n ** BigInt(prec), den).toString();
    let out = digits;
    if (prec > 0) {
        const padded = strPad(digits, prec + 1, '0', true);
        out = padded.slice(0, -prec) + '.' + padded.slice(-prec);
    }
    return (negative ? '-' : '') + out;
};

/**
 * Exponent notation of a finite value (PHP sprintf %.ne, before the exponent is padded).
 *
 * @param {number} value
 * @param {number} prec
 * @returns {string}
 */
const exponential = (value, prec) => {
    const negative = value < 0 || Object.is(value, -0);
    const sign = negative ? '-' : '';
    if (value === 0) {
        return sign + '0' + (prec > 0 ? '.' + '0'.repeat(prec) : '') + 'e+0';
    }
    const [num, den] = fraction(Math.abs(value));
    let k = Math.floor(Math.log10(Math.abs(value)));
    const scaled = (exp) => {
        const shift = exp - prec;
        return shift >= 0 ? roundDivide(num, den * 10n ** BigInt(shift)) : roundDivide(num * 10n ** BigInt(-shift), den);
    };
    // Make sure 10^k <= value < 10^(k+1) exactly.
    const ten = (exp) => (exp >= 0 ? [10n ** BigInt(exp), 1n] : [1n, 10n ** BigInt(-exp)]);
    let [tn, td] = ten(k);
    if (num * td < tn * den) {
        k--;
    } else {
        [tn, td] = ten(k + 1);
        if (num * td >= tn * den) {
            k++;
        }
    }
    let n = scaled(k);
    if (n.toString().length > prec + 1) {
        k++;
        n = scaled(k);
    }
    const digits = n.toString();
    const mantissa = digits[0] + (prec > 0 ? '.' + digits.slice(1) : '');
    return sign + mantissa + 'e' + (k < 0 ? '-' : '+') + Math.abs(k);
};

/**
 * PHP sprintf('%.0F') of an integer-valued double.
 *
 * @param {number} value
 * @returns {string}
 */
export const integerText = (value) => fixed(value, 0);

/**
 * Format a number the way awk prints it (integers without decimals, otherwise %.6g).
 *
 * @param {number} value
 * @returns {string}
 */
export const number = (value) => {
    if (Number.isNaN(value)) {
        return '+nan';
    }
    if (!Number.isFinite(value)) {
        return value < 0 ? '-inf' : '+inf';
    }
    if (value === Math.floor(value)) {
        return value === 0 ? '0' : fixed(value, 0);
    }
    return convG(value, 6, false, false);
};

/**
 * Correctly rounded fixed notation with prec decimals.
 *
 * @param {number} value
 * @param {number} prec
 * @returns {string}
 */
export const convF = (value, prec) => {
    if (Number.isNaN(value)) {
        return 'nan';
    }
    if (!Number.isFinite(value)) {
        return value < 0 ? '-inf' : 'inf';
    }
    return fixed(value, Math.max(0, Math.min(prec, 40)));
};

/**
 * Correctly rounded exponent notation with prec decimals and a two-digit exponent.
 *
 * @param {number} value
 * @param {number} prec
 * @param {boolean} upper
 * @returns {string}
 */
export const convE = (value, prec, upper = false) => {
    if (Number.isNaN(value)) {
        return upper ? 'NAN' : 'nan';
    }
    if (!Number.isFinite(value)) {
        return (value < 0 ? '-' : '') + (upper ? 'INF' : 'inf');
    }
    prec = Math.max(0, Math.min(prec, 40));
    const m = /^(-?)(\d)(?:\.(\d+))?e([+-])(\d+)$/.exec(exponential(value, prec));
    const mantissa = m[2] + (prec > 0 ? '.' + strPad(m[3] ?? '', prec, '0') : '');
    return m[1] + mantissa + (upper ? 'E' : 'e') + m[4] + strPad(m[5], 2, '0', true);
};

/**
 * The %g conversion.
 *
 * @param {number} value
 * @param {number} prec
 * @param {boolean} alt
 * @param {boolean} upper
 * @returns {string}
 */
export const convG = (value, prec, alt, upper) => {
    if (!Number.isFinite(value)) {
        return convE(value, 0, upper);
    }
    const p = prec === 0 ? 1 : prec;
    let x = 0;
    if (value !== 0) {
        const e = convE(value, p - 1);
        x = parseInt(e.slice(e.indexOf('e') + 1), 10);
    }
    let out = p > x && x >= -4 ? convF(value, p - 1 - x) : convE(value, p - 1, upper);
    if (!alt) {
        const m = /^([^eE]*)([eE][^]*)?$/.exec(out);
        if (m) {
            let mant = m[1];
            if (mant.includes('.')) {
                mant = rtrim(rtrim(mant, '0'), '.');
            }
            out = mant + (m[2] ?? '');
        }
    }
    return out;
};

/**
 * Convert a value to a number the way awk and printf do (leading numeric prefix, otherwise 0).
 *
 * @param {*} value
 * @returns {number}
 */
export const toNumber = (value) => {
    if (typeof value === 'number') {
        return value;
    }
    if (typeof value === 'boolean') {
        return value ? 1 : 0;
    }
    if (value && typeof value === 'object' && 'number' in value) {
        return value.number;
    }
    const s = ltrim(String(value ?? ''), ' \t\n\r');
    if (/^0[xX][0-9a-fA-F]+/.test(s)) {
        return 0;
    }
    const m = /^[+-]?(\d+\.?\d*([eE][+-]?\d+)?|\.\d+([eE][+-]?\d+)?)/.exec(s);
    if (m) {
        return parseFloat(m[0]);
    }
    return 0;
};

/**
 * Truncate a number to an integer within the range both PHP and JavaScript represent exactly.
 *
 * @param {number} num
 * @returns {number}
 */
export const toInteger = (num) => {
    if (Number.isNaN(num)) {
        return 0;
    }
    return Math.trunc(Math.max(-MAX_SAFE, Math.min(MAX_SAFE, num)));
};

/**
 * Process backslash escapes as echo -e and printf do.
 *
 * @param {string} text
 * @param {boolean} stopatc Whether \c stops the output.
 * @returns {Array} [text, whether \c was seen]
 */
export const escapes = (text, stopatc = true) => {
    const simple = {n: '\n', t: '\t', r: '\r', '\\': '\\', a: '\x07', b: '\x08', f: '\f', v: '\v', e: '\x1b'};
    let out = '';
    const n = text.length;
    for (let i = 0; i < n; i++) {
        const c = text[i];
        if (c !== '\\' || i + 1 >= n) {
            out += c;
            continue;
        }
        const next = text[++i];
        if (next in simple) {
            out += simple[next];
        } else if (next === 'c') {
            if (stopatc) {
                return [out, true];
            }
            out += '\\c';
        } else if (next === 'x') {
            const m = /[0-9a-fA-F]{1,2}/y;
            m.lastIndex = i + 1;
            const hex = m.exec(text);
            if (!hex) {
                out += '\\x';
                continue;
            }
            out += String.fromCharCode(parseInt(hex[0], 16));
            i += hex[0].length;
        } else if (next >= '0' && next <= '7') {
            let digits = next === '0' ? '' : next;
            while (i + 1 < n && digits.length < 3 && text[i + 1] >= '0' && text[i + 1] <= '7') {
                digits += text[++i];
            }
            out += String.fromCharCode(parseInt(digits === '' ? '0' : digits, 8) % 256);
        } else {
            out += '\\' + next;
        }
    }
    return [out, false];
};

/**
 * UTF-8 encoding of a code point as a byte string, or '' when it is not a valid character.
 *
 * @param {number} code
 * @returns {string}
 */
export const chr = (code) => {
    if (!Number.isInteger(code) || code < 0 || code > 0x10ffff || (code >= 0xd800 && code <= 0xdfff)) {
        return '';
    }
    return toBytes(String.fromCodePoint(code));
};

/**
 * Code point of the first character of a byte string (mb_ord).
 *
 * @param {string} bytes
 * @returns {number}
 */
export const ord = (bytes) => {
    const text = fromBytes(bytes);
    return text === '\ufffd' && bytes !== '\xef\xbf\xbd' ? bytes.charCodeAt(0) : text.codePointAt(0);
};

const pad = (body, width, left, zero, sign) => {
    if (width > MAX_OUTPUT) {
        throw new LimitError('output limit reached');
    }
    const len = utf8Chars(sign + body).length;
    if (len >= width) {
        return sign + body;
    }
    const fill = width - len;
    if (left) {
        return sign + body + ' '.repeat(fill);
    }
    if (zero) {
        return sign + '0'.repeat(fill) + body;
    }
    return ' '.repeat(fill) + sign + body;
};

const signOf = (negative, plus, space) => {
    if (negative) {
        return '-';
    }
    if (plus) {
        return '+';
    }
    return space ? ' ' : '';
};

const integerConversion = (conv, flags, width, prec, arg) => {
    const left = flags.includes('-');
    let zero = flags.includes('0') && !left;
    const num = toNumber(arg ?? 0);
    const int = toInteger(num);
    if (conv === 'd' || conv === 'i' || conv === 'u') {
        let digits = Number.isFinite(num) && Math.abs(num) > MAX_SAFE ? fixed(Math.abs(num), 0) : String(Math.abs(int));
        if (prec !== null) {
            digits = strPad(digits, prec, '0', true);
            if (prec === 0 && int === 0) {
                digits = '';
            }
            zero = false;
        }
        return pad(digits, width, left, zero, signOf(int < 0, flags.includes('+'), flags.includes(' ')));
    }
    const unsigned = int < 0 ? BigInt.asUintN(64, BigInt(int)) : BigInt(int);
    let digits = unsigned.toString(conv === 'o' ? 8 : 16);
    if (conv === 'X') {
        digits = digits.toUpperCase();
    }
    if (prec !== null) {
        digits = strPad(digits, prec, '0', true);
        zero = false;
    }
    let sign = '';
    if (flags.includes('#') && int !== 0) {
        sign = {o: '0', x: '0x', X: '0X'}[conv];
    }
    return pad(digits, width, left, zero, sign);
};

const floatConversion = (conv, flags, width, prec, arg) => {
    const left = flags.includes('-');
    let zero = flags.includes('0') && !left;
    const alt = flags.includes('#');
    const num = toNumber(arg ?? 0);
    const p = prec ?? 6;
    let s;
    if (conv === 'f' || conv === 'F') {
        s = convF(Math.abs(num), p);
        if (alt && p === 0) {
            s += '.';
        }
    } else if (conv === 'e' || conv === 'E') {
        s = convE(Math.abs(num), p, conv === 'E');
    } else {
        s = convG(Math.abs(num), p, alt, conv === 'G');
    }
    if (!Number.isFinite(num)) {
        zero = false;
    }
    return pad(s, width, left, zero, signOf(num < 0, flags.includes('+'), flags.includes(' ')));
};

const one = (conv, flags, width, prec, arg) => { // eslint-disable-line complexity
    const left = flags.includes('-');
    switch (conv) {
        case 'b':
            return pad(escapes(String(arg ?? ''), true)[0], width, left, false, '');
        case 's': {
            let s = '';
            if (typeof arg === 'number') {
                s = number(arg);
            } else if (arg !== null && arg !== undefined) {
                s = String(arg);
            }
            if (prec !== null) {
                s = utf8Chars(s).slice(0, prec).join('');
            }
            return pad(s, width, left, false, '');
        }
        case 'c': {
            const value = arg && typeof arg === 'object' && 'number' in arg ? arg.number : arg;
            const s = typeof value === 'number' ? chr(Math.trunc(value)) : (utf8Chars(String(value ?? ''))[0] ?? '');
            return pad(s, width, left, false, '');
        }
        case 'd': case 'i': case 'u': case 'o': case 'x': case 'X':
            return integerConversion(conv, flags, width, prec, arg);
        default:
            return floatConversion(conv, flags, width, prec, arg);
    }
};

/**
 * Numeric argument of the printf command: decimal, octal, hexadecimal or a quoted character.
 *
 * @param {string} text
 * @param {string[]} invalid Collects arguments that are not numbers.
 * @returns {number|string}
 */
const shellNumber = (text, invalid) => {
    const quoted = /^["']([^]+)/.exec(text);
    if (quoted) {
        return ord(utf8Chars(quoted[1])[0]);
    }
    const m = /^[ \t\n\v\f\r]*([-+]?)(0[xX][0-9a-fA-F]+|0[0-7]+)$/.exec(text);
    if (m) {
        const hex = /^0[xX]([0-9a-fA-F]+)$/.exec(m[2]);
        let value = hex ? Number(BigInt('0x' + hex[1].slice(-15))) : Number(BigInt('0o' + m[2].slice(-20)));
        value = Math.min(value, 2 ** 63);
        return (m[1] === '-' ? -1 : 1) * value;
    }
    if (!/^[ \t\n\v\f\r]*[-+]?(\d+\.?\d*|\.\d+)([eE][-+]?\d+)?$/.test(text)) {
        invalid.push(text);
    }
    return text;
};

const SPEC = /%([-+ 0#']*)(\*|\d+)?(?:\.(\*|\d*))?([diouxXcsbfFeEgG])/y;

/**
 * C printf with the conversions awk and the printf command support.
 *
 * @param {string} fmt
 * @param {Array} args
 * @param {boolean} reuse Whether the format is reused for remaining arguments (printf command).
 * @param {string[]} invalid Collects invalid numbers (printf command).
 * @returns {string}
 */
export const sprintf = (fmt, args, reuse = false, invalid = []) => { // eslint-disable-line complexity
    let out = '';
    let argi = 0;
    const nargs = args.length;
    let consumed;
    do {
        consumed = false;
        const len = fmt.length;
        for (let i = 0; i < len; i++) {
            const ch = fmt[i];
            if (ch !== '%') {
                out += ch;
                continue;
            }
            if (i + 1 < len && fmt[i + 1] === '%') {
                out += '%';
                i++;
                continue;
            }
            SPEC.lastIndex = i;
            const m = SPEC.exec(fmt);
            if (!m) {
                out += '%';
                continue;
            }
            i += m[0].length - 1;
            let flags = m[1];
            let width = m[2] ?? '';
            let prec = m[3] ?? null;
            if (m[3] === undefined || (m[3] === '' && !m[0].includes('.'))) {
                prec = null;
            }
            if (width === '*') {
                width = String(Math.trunc(toNumber(args[argi++] ?? 0)));
                consumed = true;
                if (parseInt(width, 10) < 0) {
                    flags += '-';
                    width = String(Math.abs(parseInt(width, 10)));
                }
            }
            if (prec === '*') {
                prec = String(Math.trunc(toNumber(args[argi++] ?? 0)));
                consumed = true;
            }
            const conv = m[4];
            let arg = args[argi] ?? null;
            if (!reuse && argi >= nargs) {
                throw new ShellError('not enough arguments to satisfy format string', 2);
            }
            if (reuse && arg !== null && 'diouxXfFeEgG'.includes(conv)) {
                arg = shellNumber(String(arg), invalid);
            }
            if (argi < nargs) {
                consumed = true;
            }
            argi++;
            out += one(conv, flags, width === '' ? 0 : parseInt(width, 10), prec === null ? null : (parseInt(prec, 10) || 0), arg);
        }
        if (out.length > MAX_OUTPUT) {
            throw new LimitError('output limit reached');
        }
    } while (reuse && consumed && argi < nargs); // eslint-disable-line no-unmodified-loop-condition
    return out;
};
