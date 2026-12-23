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
 * Recursive-descent parser for awk programs.
 *
 * @module     qtype_sandbox/shell/awk_parser
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, ShellError} from 'qtype_sandbox/shell/errors';
import {tokens} from 'qtype_sandbox/shell/awk_lexer';
import {AWKCLASS, EXTENDED, Regex} from 'qtype_sandbox/shell/regex';

const MAX_NESTING = 200;
const ASSIGNMENTS = ['=', '+=', '-=', '*=', '/=', '%=', '^='];
const TARGETS = ['var', 'field', 'index'];

/**
 * Attach an assignment to the rightmost operand that can be assigned to.
 *
 * @param {Array} left
 * @param {string} op
 * @param {Array} value
 * @returns {Array|null}
 */
const assign = (left, op, value) => {
    if (TARGETS.includes(left[0])) {
        return ['assign', op, left, value];
    }
    if (['and', 'or', 'not', 'binary', 'compare', 'match', 'concat'].includes(left[0])) {
        const last = left.length - 1;
        const right = assign(left[last], op, value);
        if (right !== null) {
            const copy = left.slice();
            copy[last] = right;
            return copy;
        }
    }
    return null;
};

/**
 * Parser state.
 */
class Parser {
    /**
     * Create a parser.
     *
     * @param {string} src
     */
    constructor(src) {
        this.tokens = tokens(src);
        this.pos = 0;
        this.nesting = 0;
        this.redirects = false;
        this.program = {begin: [], rules: [], end: [], functions: new Map()};
    }

    get token() {
        return this.tokens[this.pos];
    }

    is(type, value) {
        const [t, v] = this.tokens[this.pos];
        return t === type && v === value;
    }

    accept(op) {
        if (this.is('op', op)) {
            this.pos++;
            return true;
        }
        return false;
    }

    expect(op) {
        if (!this.accept(op)) {
            throw this.unexpected();
        }
    }

    unexpected() {
        const [type, value] = this.token;
        let shown = String(value);
        if (type === 'eof') {
            shown = 'end of file';
        } else if (value === '\n') {
            shown = 'newline';
        }
        return new ShellError('syntax error at or near ' + shown, 1);
    }

    skipNewlines() {
        while (this.is('op', '\n')) {
            this.pos++;
        }
    }

    skipTerminators() {
        while (this.is('op', '\n') || this.is('op', ';')) {
            this.pos++;
        }
    }

    expectName() {
        const [type, value] = this.token;
        if (type !== 'name') {
            throw this.unexpected();
        }
        this.pos++;
        return value;
    }

    parse() {
        this.skipTerminators();
        while (this.token[0] !== 'eof') {
            this.parseItem();
            this.skipTerminators();
        }
        return this.program;
    }

    parseItem() {
        if (this.is('key', 'function')) {
            this.pos++;
            const [type, name] = this.tokens[this.pos++];
            if (type !== 'name' && type !== 'call') {
                this.pos--;
                throw this.unexpected();
            }
            this.expect('(');
            const params = [];
            while (!this.accept(')')) {
                params.push(this.expectName());
                this.accept(',');
                this.skipNewlines();
            }
            this.skipNewlines();
            this.program.functions.set(name, [params, this.parseBlock()]);
            return;
        }
        for (const [keyword, section] of [['BEGIN', 'begin'], ['END', 'end']]) {
            if (this.is('key', keyword)) {
                this.pos++;
                this.program[section].push(this.parseBlock());
                return;
            }
        }
        let pattern = null;
        let until = null;
        if (!this.is('op', '{')) {
            pattern = this.parseExpression();
            if (this.accept(',')) {
                this.skipNewlines();
                until = this.parseExpression();
            }
        }
        const body = this.is('op', '{') ? this.parseBlock() : ['print', [], null, null];
        this.program.rules.push([pattern, until, body]);
    }

    parseBlock() {
        this.expect('{');
        const statements = [];
        this.skipTerminators();
        while (!this.accept('}')) {
            statements.push(this.parseStatement());
            this.skipTerminators();
        }
        return ['block', statements];
    }

    parseBody() {
        this.skipNewlines();
        return this.accept(';') ? ['block', []] : this.parseStatement();
    }

    parseStatement() {
        this.enter();
        const [type, value] = this.token;
        let node;
        if (this.is('op', '{')) {
            node = this.parseBlock();
        } else if (type === 'key' && ['if', 'while', 'do', 'for'].includes(value)) {
            this.pos++;
            switch (value) {
                case 'if': node = this.parseIf(); break;
                case 'while': node = this.parseWhile(); break;
                case 'do': node = this.parseDo(); break;
                default: node = this.parseFor();
            }
        } else {
            node = this.parseSimple();
            this.endSimple();
        }
        this.nesting--;
        return node;
    }

    enter() {
        if (++this.nesting > MAX_NESTING) {
            throw new LimitError('awk program is nested too deeply');
        }
    }

    endSimple() {
        if (this.accept(';') || this.accept('\n') || this.is('op', '}') || this.token[0] === 'eof') {
            return;
        }
        throw this.unexpected();
    }

    parseIf() {
        this.expect('(');
        const condition = this.parseExpression();
        this.expect(')');
        const then = this.parseBody();
        const saved = this.pos;
        this.skipTerminators();
        if (!this.is('key', 'else')) {
            this.pos = saved;
            return ['if', condition, then, null];
        }
        this.pos++;
        return ['if', condition, then, this.parseBody()];
    }

    parseWhile() {
        this.expect('(');
        const condition = this.parseExpression();
        this.expect(')');
        return ['while', condition, this.parseBody()];
    }

    parseDo() {
        const body = this.parseBody();
        this.skipTerminators();
        if (!this.is('key', 'while')) {
            throw this.unexpected();
        }
        this.pos++;
        this.expect('(');
        const condition = this.parseExpression();
        this.expect(')');
        return ['do', body, condition];
    }

    parseFor() {
        this.expect('(');
        const ahead = this.tokens.slice(this.pos, this.pos + 4);
        if (ahead.length === 4 && ahead[0][0] === 'name' && ahead[1][0] === 'key' && ahead[1][1] === 'in'
                && ahead[2][0] === 'name' && ahead[3][0] === 'op' && ahead[3][1] === ')') {
            this.pos += 4;
            return ['forin', ahead[0][1], ahead[2][1], this.parseBody()];
        }
        const first = this.is('op', ';') ? null : this.parseSimple();
        this.expect(';');
        this.skipNewlines();
        const condition = this.is('op', ';') ? null : this.parseExpression();
        this.expect(';');
        this.skipNewlines();
        const step = this.is('op', ')') ? null : this.parseSimple();
        this.expect(')');
        return ['for', first, condition, step, this.parseBody()];
    }

    parseSimple() {
        const [type, value] = this.token;
        if (type !== 'key' || value === 'getline') {
            return ['expr', this.parseExpression()];
        }
        this.pos++;
        switch (value) {
            case 'print':
            case 'printf':
                return this.parsePrint(value);
            case 'break':
            case 'continue':
            case 'next':
            case 'nextfile':
                return [value];
            case 'exit':
            case 'return':
                return [value, this.atEnd() ? null : this.parseExpression()];
            case 'delete': {
                const name = this.expectName();
                return ['delete', name, this.accept('[') ? this.parseList(']') : null];
            }
        }
        this.pos--;
        throw this.unexpected();
    }

    atEnd() {
        const [type, value] = this.token;
        return type === 'eof' || (type === 'op' && [';', '\n', '}', '>', '>>', '|'].includes(value));
    }

    parsePrint(kind) {
        let args = [];
        this.redirects = true;
        while (!this.atEnd()) {
            args.push(this.parseExpression());
            if (!this.accept(',')) {
                break;
            }
            this.skipNewlines();
        }
        this.redirects = false;
        if (args.length === 1 && args[0][0] === 'group') {
            args = args[0][1];
        }
        if (kind === 'printf' && !args.length) {
            throw this.unexpected();
        }
        for (const op of ['>', '>>', '|']) {
            if (this.accept(op)) {
                this.redirects = true;
                const target = this.parseConcat();
                this.redirects = false;
                return [kind, args, op, target];
            }
        }
        return [kind, args, null, null];
    }

    parseList(close) {
        const saved = this.redirects;
        this.redirects = false;
        const items = [];
        this.skipNewlines();
        while (!this.accept(close)) {
            items.push(this.parseExpression());
            this.skipNewlines();
            if (!this.accept(',') && !this.is('op', close)) {
                throw this.unexpected();
            }
            this.skipNewlines();
        }
        this.redirects = saved;
        return items;
    }

    parseExpression() {
        this.enter();
        let left = this.parseOr();
        if (this.accept('?')) {
            this.skipNewlines();
            const then = this.parseExpression();
            this.skipNewlines();
            this.expect(':');
            this.skipNewlines();
            left = ['cond', left, then, this.parseExpression()];
        } else if (this.token[0] === 'op' && ASSIGNMENTS.includes(this.token[1])) {
            const op = this.tokens[this.pos++][1];
            this.skipNewlines();
            const value = this.parseExpression();
            // In "a && b = 1" or "!x = y" the assignment belongs to the last operand.
            left = assign(left, op, value);
            if (left === null) {
                throw this.unexpected();
            }
        }
        this.nesting--;
        return left;
    }

    parseOr() {
        let left = this.parseAnd();
        while (this.accept('||')) {
            this.skipNewlines();
            left = ['or', left, this.parseAnd()];
        }
        return left;
    }

    parseAnd() {
        let left = this.parseIn();
        while (this.accept('&&')) {
            this.skipNewlines();
            left = ['and', left, this.parseIn()];
        }
        return left;
    }

    parseIn() {
        let left = this.parseMatch();
        while (this.is('key', 'in')) {
            this.pos++;
            left = ['in', left[0] === 'group' ? left[1] : [left], this.expectName()];
        }
        return left;
    }

    parseMatch() {
        let left = this.parseComparison();
        while (this.is('op', '~') || this.is('op', '!~')) {
            const negate = this.tokens[this.pos++][1] === '!~';
            left = ['match', negate, left, this.parseComparison()];
        }
        return left;
    }

    parseComparison() {
        let left = this.parsePiped();
        const [type, value] = this.token;
        if (type === 'op' && ['<', '<=', '==', '!=', '>', '>='].includes(value) && !(value === '>' && this.redirects)) {
            this.pos++;
            left = ['compare', value, left, this.parsePiped()];
        }
        return left;
    }

    parsePiped() {
        let left = this.parseConcat();
        while (this.is('op', '|') && this.tokens[this.pos + 1][0] === 'key' && this.tokens[this.pos + 1][1] === 'getline') {
            this.pos += 2;
            left = ['getline', 'command', this.parseTarget(), left];
        }
        return left;
    }

    parseTarget() {
        return this.token[0] === 'name' || this.is('op', '$') ? this.parsePrimary() : null;
    }

    parseConcat() {
        let left = this.parseAdditive();
        while (['num', 'str', 'regex', 'name', 'call', 'builtin'].includes(this.token[0]) || this.is('op', '$')
                || this.is('op', '(') || this.is('op', '!') || this.is('op', '++') || this.is('op', '--')) {
            left = ['concat', left, this.parseAdditive()];
        }
        return left;
    }

    parseAdditive() {
        let left = this.parseTerm();
        while (this.is('op', '+') || this.is('op', '-')) {
            const op = this.tokens[this.pos++][1];
            left = ['binary', op, left, this.parseTerm()];
        }
        return left;
    }

    parseTerm() {
        let left = this.parseUnary();
        while (this.is('op', '*') || this.is('op', '/') || this.is('op', '%')) {
            const op = this.tokens[this.pos++][1];
            left = ['binary', op, left, this.parseUnary()];
        }
        return left;
    }

    parseUnary() {
        for (const [op, kind] of [['!', 'not'], ['-', 'negate'], ['+', 'number']]) {
            if (this.accept(op)) {
                this.enter();
                const operand = this.parseUnary();
                this.nesting--;
                return [kind, operand];
            }
        }
        const base = this.parsePostfix();
        // Powers bind tighter than a sign on the left, and group from the right.
        return this.accept('^') ? ['binary', '^', base, this.parseUnary()] : base;
    }

    parsePostfix() {
        for (const [op, delta] of [['++', 1], ['--', -1]]) {
            if (this.accept(op)) {
                const target = this.parsePrimary();
                if (!TARGETS.includes(target[0])) {
                    throw this.unexpected();
                }
                return ['pre', delta, target];
            }
        }
        const node = this.parsePrimary();
        if (TARGETS.includes(node[0])) {
            for (const [op, delta] of [['++', 1], ['--', -1]]) {
                if (this.accept(op)) {
                    return ['post', delta, node];
                }
            }
        }
        return node;
    }

    parsePrimary() { // eslint-disable-line complexity
        const [type, value] = this.tokens[this.pos++];
        switch (type) {
            case 'num':
            case 'str':
                return ['const', value];
            case 'regex':
                return ['regex', new Regex(value, EXTENDED | AWKCLASS)]; // eslint-disable-line no-bitwise
            case 'name':
                return this.accept('[') ? ['index', value, this.parseList(']')] : ['var', value];
            case 'call':
                this.expect('(');
                return ['call', value, this.parseList(')')];
            case 'builtin':
                if (value === 'length' && !this.is('op', '(')) {
                    return ['builtin', value, []];
                }
                this.expect('(');
                return ['builtin', value, this.parseList(')')];
        }
        if (type === 'key' && value === 'getline') {
            const target = this.parseTarget();
            return this.accept('<') ? ['getline', 'file', target, this.parsePostfix()] : ['getline', 'input', target, null];
        }
        if (type === 'op' && value === '$') {
            this.enter();
            for (const [op, delta] of [['++', 1], ['--', -1]]) {
                if (this.accept(op)) {
                    this.nesting--;
                    const target = this.parsePrimary();
                    if (!TARGETS.includes(target[0])) {
                        throw this.unexpected();
                    }
                    return ['field', ['pre', delta, target]];
                }
            }
            const index = this.accept('-') ? ['negate', this.parsePrimary()] : this.parsePrimary();
            this.nesting--;
            return ['field', index];
        }
        if (type === 'op' && value === '(') {
            const items = this.parseList(')');
            if (items.length) {
                // The grouping node keeps "(a) = 1" and "(x, y) in array" apart from their unparenthesised forms.
                return items.length === 1 ? ['paren', items[0]] : ['group', items];
            }
        }
        this.pos--;
        throw this.unexpected();
    }
}

/**
 * Parse a program.
 *
 * @param {string} src
 * @returns {object} {begin, rules, end, functions}
 */
export const parse = (src) => new Parser(src).parse();
