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
 * Integer arithmetic for $((...)) on 64-bit integers that wrap around.
 *
 * @module     qtype_sandbox/shell/arithmetic
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* eslint-disable no-bitwise */
import {ExpansionError} from 'qtype_sandbox/shell/errors';
import {trim} from 'qtype_sandbox/shell/util';

const LEVELS = [
    ['||'], ['&&'], ['|'], ['^'], ['&'], ['==', '!='], ['<', '<=', '>', '>='], ['<<', '>>'], ['+', '-'], ['*', '/', '%'],
];
const ASSIGNMENTS = ['=', '+=', '-=', '*=', '/=', '%=', '<<=', '>>=', '&=', '^=', '|='];
const MAX_DEPTH = 100;
// eslint-disable-next-line max-len
const TOKEN = /[ \t\n\v\f\r]*(0[xX][0-9a-fA-F]+|\d+(?![a-zA-Z_])|[A-Za-z_][A-Za-z0-9_]*|<<=|>>=|\*\*|\+\+|--|<<|>>|&&|\|\||[-+*/%&^|=!<>]=|[-+*/%&^|=!<>~()?:,])/y;

const wrap = (value) => BigInt.asIntN(64, value);
const isName = (token) => /^[A-Za-z_]/.test(token);

/**
 * Evaluator of one expression.
 */
class Arithmetic {
    /**
     * Prepare an expression.
     *
     * @param {string} expression
     * @param {Function} get Returns the text of a variable.
     * @param {Function} set Sets a variable to a text.
     */
    constructor(expression, get, set) {
        this.expression = expression;
        this.get = get;
        this.set = set;
        this.pos = 0;
        this.skipping = 0;
        this.depth = 0;
        const tokens = [];
        TOKEN.lastIndex = 0;
        let offset = 0;
        let m;
        while ((m = TOKEN.exec(expression)) !== null) {
            tokens.push(m[1]);
            offset = TOKEN.lastIndex;
        }
        if (trim(expression.slice(offset)) !== '') {
            throw new ExpansionError(expression + ': syntax error in expression');
        }
        this.tokens = tokens;
    }

    error() {
        return new ExpansionError(this.expression + ': syntax error in expression');
    }

    accept(token) {
        if (this.tokens[this.pos] !== token) {
            return false;
        }
        this.pos++;
        return true;
    }

    sequence() {
        let value;
        do {
            value = this.assignment();
        } while (this.accept(','));
        return value;
    }

    assignment() {
        const name = this.tokens[this.pos] ?? '';
        const op = this.tokens[this.pos + 1] ?? '';
        if (!isName(name) || !ASSIGNMENTS.includes(op)) {
            return this.conditional();
        }
        this.pos += 2;
        let value = this.assignment();
        if (op !== '=') {
            value = this.apply(op.slice(0, -1), this.read(name), value);
        }
        return this.write(name, value);
    }

    conditional() {
        const condition = this.binary(0);
        if (!this.accept('?')) {
            return condition;
        }
        const yes = this.operand(condition === 0n, () => this.assignment());
        if (!this.accept(':')) {
            throw this.error();
        }
        const no = this.operand(condition !== 0n, () => this.conditional());
        return condition !== 0n ? yes : no;
    }

    operand(skip, parse) {
        this.skipping += skip ? 1 : 0;
        const value = parse();
        this.skipping -= skip ? 1 : 0;
        return value;
    }

    binary(level) {
        if (level === LEVELS.length) {
            return this.power();
        }
        let left = this.binary(level + 1);
        let op;
        while (LEVELS[level].includes(op = this.tokens[this.pos] ?? '')) {
            this.pos++;
            const skip = (op === '&&' && left === 0n) || (op === '||' && left !== 0n);
            const right = this.operand(skip, () => this.binary(level + 1));
            left = this.apply(op, left, right);
        }
        return left;
    }

    power() {
        let base = this.unary();
        if (!this.accept('**')) {
            return base;
        }
        let exponent = this.power();
        if (exponent < 0n) {
            throw new ExpansionError(this.expression + ': exponent less than 0');
        }
        let result = 1n;
        while (exponent > 0n) {
            result = exponent & 1n ? wrap(result * base) : result;
            base = wrap(base * base);
            exponent >>= 1n;
        }
        return result;
    }

    unary() {
        if (++this.depth > MAX_DEPTH) {
            throw new ExpansionError(this.expression + ': expression recursion level exceeded');
        }
        try {
            const token = this.tokens[this.pos++];
            if (token === undefined) {
                throw new ExpansionError(this.expression + ': syntax error: operand expected');
            }
            const next = this.tokens[this.pos] ?? '';
            if ((token === '++' || token === '--') && isName(next)) {
                this.pos++;
                return this.write(next, this.apply(token[0], this.read(next), 1n));
            }
            switch (token) {
                case '-':
                case '--': {
                    const value = this.unary();
                    return token === '-' ? wrap(-value) : value;
                }
                case '+':
                case '++':
                    return this.unary();
                case '!':
                    return this.unary() === 0n ? 1n : 0n;
                case '~':
                    return ~this.unary();
                case '(': {
                    const value = this.sequence();
                    if (!this.accept(')')) {
                        throw this.error();
                    }
                    return value;
                }
            }
            return this.primary(token);
        } finally {
            this.depth--;
        }
    }

    primary(token) {
        if (/^[0-9]/.test(token)) {
            const value = number(token);
            if (value === null) {
                throw new ExpansionError(token + ': value too great for base');
            }
            return value;
        }
        if (!isName(token)) {
            throw this.error();
        }
        const value = this.read(token);
        if (this.accept('++')) {
            this.write(token, this.apply('+', value, 1n));
        } else if (this.accept('--')) {
            this.write(token, this.apply('-', value, 1n));
        }
        return value;
    }

    read(name) {
        const text = trim(this.get(name));
        const m = /^([-+]?)(0[xX][0-9a-fA-F]+|\d+)$/.exec(text);
        if (!m) {
            return 0n;
        }
        const value = number(m[2]);
        if (value === null) {
            throw new ExpansionError(text + ': value too great for base');
        }
        return m[1] === '-' ? wrap(-value) : value;
    }

    write(name, value) {
        if (this.skipping === 0) {
            this.set(name, String(value));
        }
        return value;
    }

    apply(op, a, b) { // eslint-disable-line complexity
        if (op === '/' || op === '%') {
            if (b === 0n) {
                if (this.skipping > 0) {
                    return 0n;
                }
                throw new ExpansionError(this.expression + ': division by 0');
            }
            if (b === -1n) {
                return op === '/' ? wrap(-a) : 0n;
            }
        }
        switch (op) {
            case '||': return (a !== 0n || b !== 0n) ? 1n : 0n;
            case '&&': return (a !== 0n && b !== 0n) ? 1n : 0n;
            case '|': return a | b;
            case '^': return a ^ b;
            case '&': return a & b;
            case '==': return a === b ? 1n : 0n;
            case '!=': return a !== b ? 1n : 0n;
            case '<': return a < b ? 1n : 0n;
            case '<=': return a <= b ? 1n : 0n;
            case '>': return a > b ? 1n : 0n;
            case '>=': return a >= b ? 1n : 0n;
            case '<<': return wrap(a << (b & 63n));
            case '>>': return a >> (b & 63n);
            case '+': return wrap(a + b);
            case '-': return wrap(a - b);
            case '*': return wrap(a * b);
            case '/': return a / b;
            default: return a % b;
        }
    }
}

/**
 * Value of a decimal, octal or hexadecimal number, as PHP converts it.
 *
 * @param {string} text
 * @returns {bigint|null} Null when a digit does not fit the base.
 */
export const number = (text) => {
    const hex = /^0[xX]([0-9a-fA-F]+)$/.exec(text);
    if (hex) {
        return BigInt('0x' + hex[1].slice(-15));
    }
    if (text.length > 1 && text[0] === '0') {
        if (!/^[0-7]+$/.test(text)) {
            return null;
        }
        const value = BigInt('0o' + text.slice(-20));
        return value > 0x7fffffffffffffffn ? -0x8000000000000000n : value;
    }
    const value = BigInt(text);
    return value > 0x7fffffffffffffffn ? 0x7fffffffffffffffn : value;
};

/**
 * Evaluate an expression.
 *
 * @param {string} expression Text in which $-expansions were already replaced.
 * @param {Function} get Returns the text of a variable.
 * @param {Function} set Sets a variable to a text.
 * @returns {bigint}
 */
export const evaluate = (expression, get, set) => {
    const self = new Arithmetic(expression, get, set);
    if (!self.tokens.length) {
        return 0n;
    }
    const value = self.sequence();
    if (self.pos < self.tokens.length) {
        throw self.error();
    }
    return value;
};
