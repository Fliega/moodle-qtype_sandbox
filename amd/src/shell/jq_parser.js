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
 * Lexer and recursive-descent parser for jq programs.
 *
 * @module     qtype_sandbox/shell/jq_parser
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, ShellError} from 'qtype_sandbox/shell/errors';
import {decode} from 'qtype_sandbox/shell/jq_json';

const MAX_NESTING = 200;
const KEYWORDS = ['def', 'if', 'then', 'elif', 'else', 'end', 'as', 'reduce', 'foreach', 'try', 'catch', 'label', 'and', 'or',
    'import', 'include', '__loc__'];
const PATTERNS = [
    ['num', /(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/y],
    ['field', /\.[A-Za-z_]\w*/y],
    ['var', /\$(?:__loc__|[A-Za-z_]\w*)/y],
    ['format', /@[A-Za-z0-9]+/y],
    ['word', /[A-Za-z_]\w*(?:::[A-Za-z_]\w*)*/y],
    ['op', /\?\/\/|\/\/=|\|=|\+=|-=|\*=|\/=|%=|==|!=|<=|>=|\/\/|\.\.|[.[\](){}|,:;=<>+\-*/%?]/y],
];

const sticky = (re, src, pos) => {
    re.lastIndex = pos;
    return re.exec(src);
};

/**
 * Source text and position shared by nested lexers of string interpolations.
 */
class Source {
    /**
     * Create a source.
     *
     * @param {string} text
     */
    constructor(text) {
        this.text = text;
        this.pos = 0;
    }
}

/**
 * Parser over a token list.
 */
class Parser {
    /**
     * Create a parser.
     *
     * @param {Array[]} tokens
     */
    constructor(tokens) {
        this.tokens = tokens;
        this.pos = 0;
        this.nesting = 0;
    }

    is(type, value) {
        const [t, v] = this.tokens[this.pos];
        return t === type && v === value;
    }

    accept(type, value) {
        if (this.is(type, value)) {
            this.pos++;
            return true;
        }
        return false;
    }

    expect(type, value) {
        if (!this.accept(type, value)) {
            throw this.unexpected();
        }
    }

    take(type) {
        const [found, value] = this.tokens[this.pos];
        if (found !== type) {
            throw this.unexpected();
        }
        this.pos++;
        return value;
    }

    unexpected() {
        const [type, value] = this.tokens[this.pos];
        let shown = Array.isArray(value) ? 'string' : value;
        if (type === 'eof') {
            shown = 'end of program';
        }
        return new ShellError('error: syntax error, unexpected ' + shown, 3);
    }

    peekOp(ops) {
        const [type, value] = this.tokens[this.pos];
        return type === 'op' && ops.includes(value) ? value : null;
    }

    parsePipe(comma = true) {
        if (++this.nesting > MAX_NESTING) {
            throw new LimitError('jq program is nested too deeply');
        }
        let node;
        if (this.accept('key', 'def')) {
            const definition = this.parseDefinition();
            node = ['def', definition, this.parsePipe(comma)];
        } else if (this.accept('key', 'label')) {
            const name = this.take('var');
            this.expect('op', '|');
            node = ['label', name, this.parsePipe(comma)];
        } else {
            node = comma ? this.parseComma() : this.parseBinary(0);
            if (this.accept('op', '|')) {
                node = ['pipe', node, this.parsePipe(comma)];
            }
        }
        this.nesting--;
        return node;
    }

    parseDefinition() {
        const name = this.take('word');
        const params = [];
        if (this.accept('op', '(')) {
            do {
                const isvalue = this.tokens[this.pos][0] === 'var';
                params.push((isvalue ? '$' : '') + this.take(isvalue ? 'var' : 'word'));
            } while (this.accept('op', ';'));
            this.expect('op', ')');
        }
        this.expect('op', ':');
        const body = this.parsePipe();
        this.expect('op', ';');
        return [name, params, body];
    }

    parseComma() {
        let node = this.parseBinary(0);
        while (this.accept('op', ',')) {
            node = ['comma', node, this.parseBinary(0)];
        }
        return node;
    }

    parseBinary(level) {
        let left;
        let op;
        switch (level) {
            case 0:
                left = this.parseBinary(1);
                return this.accept('op', '//') ? ['alternative', left, this.parseBinary(0)] : left;
            case 1:
                left = this.parseBinary(2);
                op = this.peekOp(['=', '|=', '+=', '-=', '*=', '/=', '%=', '//=']);
                if (op === null) {
                    return left;
                }
                this.pos++;
                return ['update', op, left, this.parseBinary(0)];
            case 2:
            case 3: {
                const word = level === 2 ? 'or' : 'and';
                left = this.parseBinary(level + 1);
                while (this.accept('key', word)) {
                    left = [word, left, this.parseBinary(level + 1)];
                }
                return left;
            }
            case 4:
                left = this.parseBinary(5);
                op = this.peekOp(['==', '!=', '<', '<=', '>', '>=']);
                if (op !== null) {
                    this.pos++;
                    left = ['binary', op, left, this.parseBinary(5)];
                }
                return left;
            case 5:
            case 6:
                left = this.parseBinary(level + 1);
                while ((op = this.peekOp(level === 5 ? ['+', '-'] : ['*', '/', '%'])) !== null) {
                    this.pos++;
                    left = ['binary', op, left, this.parseBinary(level + 1)];
                }
                return left;
        }
        return this.accept('op', '-') ? ['negate', this.parsePostfix()] : this.parsePostfix();
    }

    parsePostfix() {
        const node = this.parseSuffixes(this.parseTerm());
        if (this.accept('key', 'as')) {
            const pattern = this.parsePattern();
            this.expect('op', '|');
            return ['bind', node, pattern, this.parsePipe()];
        }
        return node;
    }

    parseSuffixes(node) {
        for (;;) {
            const [type, value] = this.tokens[this.pos];
            const next = this.tokens[this.pos + 1];
            if (type === 'field') {
                this.pos++;
                node = ['index', node, ['literal', value]];
            } else if (this.accept('op', '?')) {
                node = ['try', node, null];
            } else if (this.accept('op', '[')) {
                node = this.parseBrackets(node);
            } else if (type === 'op' && value === '.' && next[0] === 'op' && next[1] === '[') {
                this.pos++;
            } else if (type === 'op' && value === '.' && next[0] === 'string') {
                this.pos++;
                node = ['index', node, ['string', null, this.take('string')]];
            } else {
                return node;
            }
        }
    }

    parseBrackets(node) {
        if (this.accept('op', ']')) {
            return ['iterate', node];
        }
        let from = null;
        if (!this.accept('op', ':')) {
            from = this.parsePipe();
            if (this.accept('op', ']')) {
                return ['index', node, from];
            }
            this.expect('op', ':');
        }
        const to = this.accept('op', ']') ? null : this.parsePipe();
        if (to !== null) {
            this.expect('op', ']');
        } else if (from === null) {
            throw this.unexpected();
        }
        return ['slice', node, from, to];
    }

    parseTerm() {
        const [type, value] = this.tokens[this.pos++];
        switch (type) {
            case 'num':
                return ['literal', parseFloat(value)];
            case 'string':
                return ['string', null, value];
            case 'format':
                if (this.tokens[this.pos][0] === 'string') {
                    return ['string', value.slice(1), this.take('string')];
                }
                return ['format', value.slice(1)];
            case 'field':
                return ['index', ['identity'], ['literal', value]];
            case 'var':
                return ['var', value];
            case 'word':
                return this.parseCall(value);
            case 'key':
                return this.parseKeyword(value);
        }
        if (type === 'op') {
            switch (value) {
                case '.':
                    if (this.tokens[this.pos][0] === 'string') {
                        return ['index', ['identity'], ['string', null, this.take('string')]];
                    }
                    return ['identity'];
                case '..':
                    return ['call', 'recurse', []];
                case '(': {
                    const node = this.parsePipe();
                    this.expect('op', ')');
                    return node;
                }
                case '[': {
                    if (this.accept('op', ']')) {
                        return ['array', null];
                    }
                    const node = ['array', this.parsePipe()];
                    this.expect('op', ']');
                    return node;
                }
                case '{':
                    return this.parseObject();
            }
        }
        this.pos--;
        throw this.unexpected();
    }

    parseCall(name) {
        if (name === 'break') {
            return ['break', this.take('var')];
        }
        const constants = {'null': null, 'true': true, 'false': false};
        if (Object.hasOwn(constants, name)) {
            return ['literal', constants[name]];
        }
        const args = [];
        if (this.accept('op', '(')) {
            do {
                args.push(this.parsePipe());
            } while (this.accept('op', ';'));
            this.expect('op', ')');
        }
        return ['call', name, args];
    }

    parseKeyword(word) {
        switch (word) {
            case 'if': {
                const condition = this.parsePipe();
                this.expect('key', 'then');
                const then = this.parsePipe();
                let otherwise = null;
                if (this.accept('key', 'elif')) {
                    return ['if', condition, then, this.parseKeyword('if')];
                }
                if (this.accept('key', 'else')) {
                    otherwise = this.parsePipe();
                }
                this.expect('key', 'end');
                return ['if', condition, then, otherwise];
            }
            case 'try': {
                const body = this.parseSuffixes(this.parseTerm());
                return ['try', body, this.accept('key', 'catch') ? this.parseSuffixes(this.parseTerm()) : null];
            }
            case 'reduce':
            case 'foreach': {
                const source = this.parseSuffixes(this.parseTerm());
                this.expect('key', 'as');
                const pattern = this.parsePattern();
                this.expect('op', '(');
                const parts = [this.parsePipe()];
                while (this.accept('op', ';')) {
                    parts.push(this.parsePipe());
                }
                this.expect('op', ')');
                if (parts.length !== 2 && (word === 'reduce' || parts.length !== 3)) {
                    throw this.unexpected();
                }
                return [word, source, pattern, parts[0], parts[1], parts[2] ?? null];
            }
        }
        this.pos--;
        throw this.unexpected();
    }

    parsePattern() {
        if (this.tokens[this.pos][0] === 'var') {
            return ['var', this.take('var')];
        }
        const items = [];
        if (this.accept('op', '[')) {
            do {
                items.push(this.parsePattern());
            } while (this.accept('op', ','));
            this.expect('op', ']');
            return ['array', items];
        }
        this.expect('op', '{');
        do {
            const [type, value] = this.tokens[this.pos];
            let variable = null;
            let key;
            if (type === 'var') {
                this.pos++;
                variable = value;
                key = ['literal', value];
            } else {
                key = this.parseKey();
            }
            items.push([key, variable, this.accept('op', ':') ? this.parsePattern() : null]);
        } while (this.accept('op', ','));
        this.expect('op', '}');
        return ['object', items];
    }

    parseKey() {
        const [type, value] = this.tokens[this.pos];
        if (type === 'word' || type === 'key') {
            this.pos++;
            return ['literal', value];
        }
        if (type === 'string') {
            this.pos++;
            return ['string', null, value];
        }
        this.expect('op', '(');
        const node = this.parsePipe();
        this.expect('op', ')');
        return node;
    }

    parseObject() {
        const items = [];
        while (!this.accept('op', '}')) {
            const [type, value] = this.tokens[this.pos];
            if (type === 'var') {
                this.pos++;
                items.push([['literal', value], ['var', value]]);
            } else {
                const key = this.parseKey();
                items.push([key, this.accept('op', ':') ? this.parsePipe(false) : ['index', ['identity'], key]]);
            }
            if (!this.accept('op', ',') && this.peekOp(['}']) === null) {
                throw this.unexpected();
            }
        }
        return ['object', items];
    }
}

const parseTokens = (tokens) => {
    const parser = new Parser(tokens);
    if (parser.tokens[0][0] === 'eof') {
        return ['identity'];
    }
    const node = parser.parsePipe();
    if (parser.tokens[parser.pos][0] !== 'eof') {
        throw parser.unexpected();
    }
    return node;
};

/**
 * Split source text into tokens.
 *
 * @param {Source} src
 * @param {boolean} nested Inside a string interpolation, which ends at the unmatched parenthesis.
 * @returns {Array[]}
 */
const lex = (src, nested) => {
    const tokens = [];
    const text = src.text;
    let depth = 0;
    for (;;) {
        const space = sticky(/(?:[ \t\r\n]+|#[^\n]*)+/y, text, src.pos);
        src.pos += space ? space[0].length : 0;
        if (src.pos >= text.length) {
            break;
        }
        if (text[src.pos] === '"') {
            src.pos++;
            tokens.push(['string', lexString(src)]);
            continue;
        }
        let type = null;
        let m = null;
        for (const [name, re] of PATTERNS) {
            m = sticky(re, text, src.pos);
            if (m) {
                type = name;
                break;
            }
        }
        if (!m) {
            throw new ShellError('syntax error, unexpected INVALID_CHARACTER', 3);
        }
        if (nested && type === 'op') {
            depth += {'(': 1, ')': -1}[m[0]] ?? 0;
            if (depth < 0) {
                src.pos++;
                tokens.push(['eof', '']);
                return tokens;
            }
        }
        src.pos += m[0].length;
        const value = m[0];
        if (type === 'word' && KEYWORDS.includes(value)) {
            type = 'key';
        }
        tokens.push([type, type === 'field' || type === 'var' ? value.slice(1) : value]);
    }
    if (nested) {
        throw new ShellError('syntax error, unterminated string interpolation', 3);
    }
    tokens.push(['eof', '']);
    return tokens;
};

const lexString = (src) => {
    const parts = [];
    const text = src.text;
    let out = '';
    while (src.pos < text.length) {
        let m = sticky(/[^"\\]+/y, text, src.pos);
        if (m) {
            out += m[0];
            src.pos += m[0].length;
            continue;
        }
        if (text[src.pos] === '"') {
            src.pos++;
            if (out !== '' || !parts.length) {
                parts.push(out);
            }
            return parts;
        }
        if (text[src.pos + 1] === '(') {
            src.pos += 2;
            if (out !== '') {
                parts.push(out);
                out = '';
            }
            parts.push(parseTokens(lex(src, true)));
            continue;
        }
        m = sticky(/(?:\\u[0-9a-fA-F]{4})+|\\["\\/bfnrt]/y, text, src.pos);
        if (!m) {
            throw new ShellError('syntax error, invalid escape in string literal', 3);
        }
        try {
            out += decode('"' + m[0] + '"');
        } catch (e) {
            out += '\xef\xbf\xbd';
        }
        src.pos += m[0].length;
    }
    throw new ShellError('syntax error, unterminated string literal', 3);
};

/**
 * Parse a program.
 *
 * @param {string} text
 * @returns {Array}
 */
export const parse = (text) => parseTokens(lex(new Source(text), false));

/**
 * Parse the function definitions of a library.
 *
 * @param {string} text
 * @returns {Array[]}
 */
export const parseDefinitions = (text) => {
    const parser = new Parser(lex(new Source(text), false));
    const definitions = [];
    while (parser.accept('key', 'def')) {
        definitions.push(parser.parseDefinition());
    }
    return definitions;
};
