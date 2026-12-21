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
 * Splits an awk program into tokens.
 *
 * @module     qtype_sandbox/shell/awk_lexer
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ShellError} from 'qtype_sandbox/shell/errors';
import {has} from 'qtype_sandbox/shell/awk_functions';

const KEYWORDS = ['BEGIN', 'END', 'function', 'func', 'if', 'else', 'while', 'for', 'do', 'break', 'continue', 'next',
    'nextfile', 'exit', 'return', 'delete', 'in', 'getline', 'print', 'printf'];
const OPERATORS = ['**=', '&&', '||', '++', '--', '+=', '-=', '*=', '/=', '%=', '^=', '**', '==', '<=', '>=', '!=', '!~',
    '>>', '{', '}', '(', ')', '[', ']', ';', ',', '+', '-', '*', '/', '%', '^', '!', '<', '>', '|', '?', ':', '~', '$', '='];
const ESCAPES = {n: '\n', t: '\t', r: '\r', '\\': '\\', '"': '"', '/': '/', a: '\x07', b: '\x08', f: '\f', v: '\x0b'};

const sticky = (re, src, pos) => {
    re.lastIndex = pos;
    return re.exec(src);
};

const word = (name, called) => {
    if (KEYWORDS.includes(name)) {
        return ['key', name === 'func' ? 'function' : name];
    }
    if (has(name)) {
        return ['builtin', name];
    }
    return [called ? 'call' : 'name', name];
};

const operator = (src, pos) => {
    for (const op of OPERATORS) {
        if (src.startsWith(op, pos)) {
            return op;
        }
    }
    throw new ShellError('syntax error near ' + src.slice(pos, pos + 10), 1);
};

const regexAllowed = (tokens) => {
    if (!tokens.length) {
        return true;
    }
    const [type, value] = tokens[tokens.length - 1];
    if (type === 'op') {
        return ![')', ']', '$', '++', '--'].includes(value);
    }
    return type === 'key';
};

const string = (src, pos) => {
    let out = '';
    const length = src.length;
    while (pos < length) {
        const c = src[pos++];
        if (c === '"') {
            return [out, pos];
        }
        if (c === '\n') {
            break;
        }
        if (c !== '\\' || pos >= length) {
            out += c;
            continue;
        }
        const m = sticky(/[0-7]{1,3}/y, src, pos);
        if (m) {
            out += String.fromCharCode(parseInt(m[0], 8) & 255); // eslint-disable-line no-bitwise
            pos += m[0].length;
            continue;
        }
        const next = src[pos++];
        // An unknown escape keeps its backslash, so "\." still works as a regular expression.
        out += next === '\n' ? '' : (ESCAPES[next] ?? '\\' + next);
    }
    throw new ShellError('unterminated string', 1);
};

const regex = (src, pos) => {
    let out = '';
    const length = src.length;
    let inclass = false;
    while (pos < length && src[pos] !== '\n') {
        let c = src[pos++];
        if (c === '/' && !inclass) {
            return [out, pos];
        }
        if (c === '\\' && pos < length) {
            const next = src[pos++];
            out += next === '/' ? '/' : '\\' + next;
            continue;
        }
        let m;
        if (c === '[' && !inclass) {
            inclass = true;
            // A bracket that comes first in the class is literal.
            m = sticky(/\^?\]?/y, src, pos);
            c += m[0];
            pos += m[0].length;
        } else if (c === '[' && (m = sticky(/:[a-z]+:\]/y, src, pos))) {
            c += m[0];
            pos += m[0].length;
        } else if (c === ']') {
            inclass = false;
        }
        out += c;
    }
    throw new ShellError('unterminated regexp', 1);
};

/**
 * Tokenise a program. Token types: num, str, regex, name, call, builtin, key, op, eof.
 *
 * @param {string} src
 * @returns {Array[]}
 */
export const tokens = (src) => {
    const list = [];
    let pos = 0;
    const length = src.length;
    while (pos < length) {
        let m = sticky(/(?:[ \t\r]+|\\\r?\n|#[^\n]*)/y, src, pos);
        if (m) {
            pos += m[0].length;
            continue;
        }
        const c = src[pos];
        if (c === '\n') {
            list.push(['op', '\n']);
            pos++;
        } else if (c === '"') {
            let text;
            [text, pos] = string(src, pos + 1);
            list.push(['str', text]);
        } else if (c === '/' && regexAllowed(list)) {
            let text;
            [text, pos] = regex(src, pos + 1);
            list.push(['regex', text]);
        } else if ((m = sticky(/(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/y, src, pos))) {
            // A leading zero marks an octal number in program text.
            list.push(['num', /^0[0-7]+$/.test(m[0]) ? parseInt(m[0], 8) : parseFloat(m[0])]);
            pos += m[0].length;
        } else if ((m = sticky(/[A-Za-z_]\w*/y, src, pos))) {
            pos += m[0].length;
            list.push(word(m[0], src[pos] === '('));
        } else {
            const op = operator(src, pos);
            list.push(['op', {'**': '^', '**=': '^='}[op] ?? op]);
            pos += op.length;
        }
    }
    list.push(['eof', '']);
    return list;
};
