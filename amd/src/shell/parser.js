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
 * Lexer and recursive-descent parser for the POSIX shell subset the sandbox supports.
 *
 * @module     qtype_sandbox/shell/parser
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

//
// It produces the same AST as classes/runtime/shell/parser.php.
import {LimitError, ShellError} from 'qtype_sandbox/shell/errors';
import {escapes} from 'qtype_sandbox/shell/format';

const REDIRECTS = ['>', '>>', '<', '<<<', '2>', '2>>', '2>&1', '>&2', '&>', '&>>'];
const BACKQUOTE = '`';
const OPERATORS = ['1>&2', '2>&1', '>&2', '&>>', '1>>', '2>>', '<<<', '&&', '||', '>>', '<<', ';;', '1>', '2>',
    '&>', '|', ';', '>', '<', '(', ')', '&'];
const MAX_NESTING = 100;
const WORD_END = [' ', '\t', '\n', '\r', ';', '|', '&', '<', '>', '(', ')'];

const plain = (token) => {
    if (token.t !== 'word' || token.v.length !== 1) {
        return null;
    }
    const seg = token.v[0];
    return (seg.k === 'lit' && !seg.q) ? seg.v : null;
};

const unexpected = (text) => new ShellError("syntax error near unexpected token '" + text + "'");

/**
 * The parser.
 */
class Parser {
    /**
     * Create a parser.
     *
     * @param {string} src
     */
    constructor(src) {
        this.src = src;
        this.pos = 0;
        this.tokens = [];
        this.tok = 0;
        this.nesting = 0;
    }

    lex() {
        const tokens = [];
        const src = this.src;
        const len = src.length;
        for (;;) {
            while (this.pos < len) {
                const c = src[this.pos];
                if (c === ' ' || c === '\t' || c === '\r') {
                    this.pos++;
                } else if (c === '\\' && src[this.pos + 1] === '\n') {
                    this.pos += 2;
                } else {
                    break;
                }
            }
            if (this.pos >= len) {
                tokens.push({t: 'eof'});
                return tokens;
            }
            const c = src[this.pos];
            if (c === '#') {
                while (this.pos < len && src[this.pos] !== '\n') {
                    this.pos++;
                }
                continue;
            }
            if (c === '\n') {
                tokens.push({t: 'op', v: '\n'});
                this.pos++;
                continue;
            }
            const op = this.matchOperator();
            if (op !== null) {
                tokens.push({t: 'op', v: op});
                continue;
            }
            tokens.push(this.lexWord());
        }
    }

    matchOperator() {
        for (const op of OPERATORS) {
            if (this.src.startsWith(op, this.pos)) {
                if (op[0] >= '0' && op[0] <= '9') {
                    const prev = this.pos > 0 ? this.src[this.pos - 1] : ' ';
                    if (![' ', '\t', '\n', ';', '|', '&'].includes(prev)) {
                        continue;
                    }
                }
                this.pos += op.length;
                return op[0] === '1' ? op.slice(1) : op;
            }
        }
        return null;
    }

    lexWord() {
        const segments = [];
        let lit = '';
        const src = this.src;
        const len = src.length;
        const flush = () => {
            if (lit !== '') {
                segments.push({k: 'lit', v: lit, q: false});
                lit = '';
            }
        };
        while (this.pos < len) {
            const c = src[this.pos];
            if (WORD_END.includes(c)) {
                break;
            }
            if (c === '\\') {
                flush();
                segments.push({k: 'lit', v: src[this.pos + 1] ?? '\\', q: true});
                this.pos += 2;
                continue;
            }
            if (c === "'") {
                const end = src.indexOf("'", this.pos + 1);
                if (end === -1) {
                    throw new ShellError("unexpected EOF while looking for matching '''");
                }
                flush();
                segments.push({k: 'lit', v: src.slice(this.pos + 1, end), q: true});
                this.pos = end + 1;
                continue;
            }
            if (c === '"') {
                flush();
                this.pos++;
                segments.push(...this.lexDoubleQuoted());
                continue;
            }
            if (c === '$') {
                const re = /\$'((?:[^'\\]|\\[^])*)'/y;
                re.lastIndex = this.pos;
                const m = re.exec(src);
                if (m) {
                    flush();
                    segments.push({k: 'lit', v: escapes(m[1].split("\\'").join("'"), false)[0], q: true});
                    this.pos += m[0].length;
                    continue;
                }
            }
            if (c === '$' || c === BACKQUOTE) {
                const sub = this.lexDollar(false);
                if (sub !== null) {
                    flush();
                    segments.push(sub);
                    continue;
                }
                lit += c;
                this.pos++;
                continue;
            }
            lit += c;
            this.pos++;
        }
        flush();
        return {t: 'word', v: segments};
    }

    lexDoubleQuoted() {
        const segments = [];
        let lit = '';
        const src = this.src;
        const len = src.length;
        for (;;) {
            if (this.pos >= len) {
                throw new ShellError('unexpected EOF while looking for matching \'"\'');
            }
            const c = src[this.pos];
            if (c === '"') {
                this.pos++;
                break;
            }
            if (c === '\\' && this.pos + 1 < len && (BACKQUOTE + '$"\\\n').includes(src[this.pos + 1])) {
                if (src[this.pos + 1] !== '\n') {
                    lit += src[this.pos + 1];
                }
                this.pos += 2;
                continue;
            }
            if (c === '$' || c === BACKQUOTE) {
                const sub = this.lexDollar(true);
                if (sub !== null) {
                    if (lit !== '') {
                        segments.push({k: 'lit', v: lit, q: true});
                        lit = '';
                    }
                    segments.push(sub);
                    continue;
                }
            }
            lit += c;
            this.pos++;
        }
        if (lit !== '' || !segments.length) {
            segments.push({k: 'lit', v: lit, q: true});
        }
        return segments;
    }

    lexDollar(quoted) {
        const src = this.src;
        const len = src.length;
        if (src[this.pos] === BACKQUOTE) {
            const re = /`((?:[^`\\]|\\[^])*)`/y;
            re.lastIndex = this.pos;
            const m = re.exec(src);
            if (!m) {
                throw new ShellError('unexpected EOF while looking for matching ' + BACKQUOTE);
            }
            const body = m[1].replace(/\\([$`\\])/g, '$1');
            this.pos += m[0].length;
            return {k: 'cmd', v: body, q: quoted};
        }
        const next = src[this.pos + 1] ?? '';
        if (next === '(' && src[this.pos + 2] === '(') {
            const start = this.pos + 3;
            let depth = 2;
            let i = start;
            while (i < len && depth > 0) {
                if (src[i] === '(') {
                    depth++;
                } else if (src[i] === ')') {
                    depth--;
                }
                i++;
            }
            if (depth !== 0) {
                throw new ShellError('unexpected EOF while looking for matching \'))\'');
            }
            this.pos = i;
            return {k: 'arith', v: src.slice(start, i - 2), q: quoted};
        }
        if (next === '(') {
            return this.lexCommandSubstitution(quoted);
        }
        if (next === '{') {
            const end = src.indexOf('}', this.pos + 2);
            if (end === -1) {
                throw new ShellError('bad substitution');
            }
            const name = src.slice(this.pos + 2, end);
            if (!/^(?:[A-Za-z_][A-Za-z0-9_]*|[0-9]+|[?#@$])$/.test(name)) {
                throw new ShellError('${' + name + '}: bad substitution');
            }
            this.pos = end + 1;
            return {k: 'var', v: name, q: quoted};
        }
        const re = /\$([A-Za-z_][A-Za-z0-9_]*|[0-9?#@$])/y;
        re.lastIndex = this.pos;
        const m = re.exec(src);
        if (m) {
            this.pos += m[0].length;
            return {k: 'var', v: m[1], q: quoted};
        }
        return null;
    }

    lexCommandSubstitution(quoted) {
        const src = this.src;
        const len = src.length;
        const start = this.pos + 2;
        let depth = 1;
        let i = start;
        let inquote = '';
        while (i < len && depth > 0) {
            const ch = src[i];
            if (inquote !== '') {
                if (ch === inquote) {
                    inquote = '';
                } else if (ch === '\\' && inquote === '"') {
                    i++;
                }
            } else if (ch === "'" || ch === '"') {
                inquote = ch;
            } else if (ch === '\\') {
                i++;
            } else if (ch === '(') {
                depth++;
            } else if (ch === ')') {
                depth--;
            }
            i++;
        }
        if (depth !== 0) {
            throw new ShellError('unexpected EOF while looking for matching \')\'');
        }
        this.pos = i;
        return {k: 'cmd', v: src.slice(start, i - 1), q: quoted};
    }

    peek() {
        return this.tokens[this.tok];
    }

    isOp(op) {
        const t = this.peek();
        return t.t === 'op' && t.v === op;
    }

    isKeyword(word) {
        return plain(this.peek()) === word;
    }

    tokenText(token) {
        if (token.t === 'op') {
            return token.v === '\n' ? 'newline' : token.v;
        }
        if (token.t === 'eof') {
            return 'end of file';
        }
        return token.v.map((s) => String(s.v)).join('');
    }

    skipNewlines() {
        while (this.isOp('\n')) {
            this.tok++;
        }
    }

    parseList(terminators) {
        const items = [];
        for (;;) {
            this.skipNewlines();
            const t = this.peek();
            if (t.t === 'eof') {
                break;
            }
            const word = plain(t);
            if (word !== null && terminators.includes(word)) {
                break;
            }
            if (t.t === 'op' && t.v === ')' && terminators.includes(')')) {
                break;
            }
            items.push(this.parseAndOr());
            if (this.isOp('&') || this.isOp(';')) {
                this.tok++;
            }
        }
        if (!items.length && !(terminators.length === 1 && terminators[0] === '')) {
            throw unexpected(this.tokenText(this.peek()));
        }
        return {type: 'list', items};
    }

    parseAndOr() {
        const node = {type: 'andor', first: this.parsePipeline(), rest: []};
        while (this.isOp('&&') || this.isOp('||')) {
            const op = this.peek().v;
            this.tok++;
            this.skipNewlines();
            node.rest.push([op, this.parsePipeline()]);
        }
        return node;
    }

    parsePipeline() {
        let negate = false;
        if (this.isKeyword('!')) {
            negate = true;
            this.tok++;
        }
        const commands = [this.parseCommand()];
        while (this.isOp('|')) {
            this.tok++;
            this.skipNewlines();
            commands.push(this.parseCommand());
        }
        return {type: 'pipeline', negate, commands};
    }

    expectKeyword(word) {
        this.skipNewlines();
        if (!this.isKeyword(word)) {
            throw unexpected(this.tokenText(this.peek()));
        }
        this.tok++;
    }

    parseCommand() {
        if (++this.nesting > MAX_NESTING) {
            throw new LimitError('commands are nested too deeply');
        }
        const node = this.parseAnyCommand();
        this.nesting--;
        return node;
    }

    parseIf() {
        const branches = [];
        let cond = this.parseList(['then']);
        this.expectKeyword('then');
        branches.push([cond, this.parseList(['elif', 'else', 'fi'])]);
        let otherwise = null;
        while (this.isKeyword('elif')) {
            this.tok++;
            cond = this.parseList(['then']);
            this.expectKeyword('then');
            branches.push([cond, this.parseList(['elif', 'else', 'fi'])]);
        }
        if (this.isKeyword('else')) {
            this.tok++;
            otherwise = this.parseList(['fi']);
        }
        this.expectKeyword('fi');
        return this.withRedirects({type: 'if', branches, 'else': otherwise});
    }

    parseFor() {
        const name = plain(this.peek());
        if (name === null || !/^[A-Za-z_][A-Za-z0-9_]*$/.test(name)) {
            throw unexpected(this.tokenText(this.peek()));
        }
        this.tok++;
        let words = null;
        this.skipNewlines();
        if (this.isKeyword('in')) {
            this.tok++;
            words = [];
            while (this.peek().t === 'word') {
                words.push(this.peek().v);
                this.tok++;
            }
        }
        if (this.isOp(';')) {
            this.tok++;
        }
        this.expectKeyword('do');
        const body = this.parseList(['done']);
        this.expectKeyword('done');
        return this.withRedirects({type: 'for', 'var': name, words, body});
    }

    parseAnyCommand() {
        const t = this.peek();
        const word = plain(t);
        if (word === 'if') {
            this.tok++;
            return this.parseIf();
        }
        if (word === 'for') {
            this.tok++;
            return this.parseFor();
        }
        if (word === 'while' || word === 'until') {
            this.tok++;
            const cond = this.parseList(['do']);
            this.expectKeyword('do');
            const body = this.parseList(['done']);
            this.expectKeyword('done');
            return this.withRedirects({type: 'while', until: word === 'until', cond, body});
        }
        if (word === '{') {
            this.tok++;
            const body = this.parseList(['}']);
            this.expectKeyword('}');
            return this.withRedirects({type: 'group', body});
        }
        if (t.t === 'op' && t.v === '(') {
            this.tok++;
            const body = this.parseList([')']);
            if (!this.isOp(')')) {
                throw unexpected(this.tokenText(this.peek()));
            }
            this.tok++;
            return this.withRedirects({type: 'subshell', body});
        }
        if (word !== null && ['then', 'elif', 'else', 'fi', 'do', 'done', '}'].includes(word)) {
            throw unexpected(word);
        }
        return this.parseSimple();
    }

    withRedirects(node) {
        node.redirects = [];
        while (this.peek().t === 'op' && REDIRECTS.includes(this.peek().v)) {
            node.redirects.push(this.parseRedirect());
        }
        return node;
    }

    parseRedirect() {
        const op = this.peek().v;
        this.tok++;
        if (op === '2>&1' || op === '>&2') {
            return {op, target: null};
        }
        const target = this.peek();
        if (target.t !== 'word') {
            throw unexpected(this.tokenText(target));
        }
        this.tok++;
        return {op, target: target.v};
    }

    parseSimple() {
        const assigns = [];
        const words = [];
        const redirects = [];
        for (;;) {
            const t = this.peek();
            if (t.t === 'op' && REDIRECTS.includes(t.v)) {
                redirects.push(this.parseRedirect());
                continue;
            }
            if (t.t !== 'word') {
                break;
            }
            const first = t.v[0] ?? null;
            const m = !words.length && first !== null && first.k === 'lit' && !first.q
                ? /^([A-Za-z_][A-Za-z0-9_]*)=/.exec(first.v) : null;
            if (m) {
                const value = t.v.slice();
                value[0] = {k: 'lit', v: first.v.slice(m[0].length), q: false};
                assigns.push({name: m[1], value});
                this.tok++;
                continue;
            }
            words.push(t.v);
            this.tok++;
        }
        if (!words.length && !assigns.length && !redirects.length) {
            throw unexpected(this.tokenText(this.peek()));
        }
        return {type: 'simple', assigns, words, redirects};
    }
}

/**
 * Parse a script into an AST.
 *
 * @param {string} src Byte string.
 * @returns {object} The list node.
 */
export const parse = (src) => {
    const p = new Parser(src);
    p.tokens = p.lex();
    const list = p.parseList(['']);
    if (p.peek().t !== 'eof') {
        throw unexpected(p.tokenText(p.peek()));
    }
    return list;
};

/**
 * Segments of a text that is expanded like the inside of double quotes.
 *
 * @param {string} text
 * @returns {Array}
 */
export const quoted = (text) => {
    const lexer = new Parser(text.split('"').join('') + '"');
    return lexer.lexDoubleQuoted();
};
