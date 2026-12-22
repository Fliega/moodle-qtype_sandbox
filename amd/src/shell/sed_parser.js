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
 * Parser for sed scripts.
 *
 * @module     qtype_sandbox/shell/sed_parser
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* eslint-disable no-bitwise */
import {LimitError, ShellError} from 'qtype_sandbox/shell/errors';
import {chars} from 'qtype_sandbox/shell/command';
import {EXTENDED, ICASE, Regex, SEDCLASS} from 'qtype_sandbox/shell/regex';

const BAD_LABEL = 4;

const span = (text, set, start) => {
    let i = start;
    while (i < text.length && set.includes(text[i])) {
        i++;
    }
    return i - start;
};

const cspan = (text, set, start) => {
    let i = start;
    while (i < text.length && !set.includes(text[i])) {
        i++;
    }
    return i - start;
};

/**
 * The parser.
 */
class SedParser {
    /**
     * Create a parser.
     *
     * @param {string} script
     * @param {number} flags
     */
    constructor(script, flags) {
        this.src = script;
        this.flags = flags;
        this.pos = 0;
        this.program = [];
        this.blocks = [];
        this.labels = new Map();
    }

    parseScript() {
        for (;;) {
            this.pos += span(this.src, ' \t\n;', this.pos);
            if (this.pos >= this.src.length) {
                break;
            }
            this.parseCommand();
        }
        if (this.blocks.length) {
            this.pos = 0;
            throw new ShellError("unmatched '{'");
        }
        this.program.forEach((instruction) => {
            if (['b', 't', 'T'].includes(instruction.name)) {
                const label = instruction.label;
                if (label !== '' && !this.labels.has(label)) {
                    throw new ShellError("can't find label for jump to '" + label + "'", BAD_LABEL);
                }
                instruction.target = label === '' ? this.program.length : this.labels.get(label);
            }
        });
        return this.program;
    }

    peek() {
        return this.src[this.pos] ?? '';
    }

    skipBlanks() {
        this.pos += span(this.src, ' \t', this.pos);
    }

    parseCommand() {
        const from = this.parseAddress();
        let to = null;
        this.skipBlanks();
        if (from !== null && this.peek() === ',') {
            this.pos++;
            this.skipBlanks();
            to = this.parseAddress(true);
            if (to === null) {
                throw new ShellError("unexpected ','");
            }
            this.skipBlanks();
        }
        if (from !== null && from[0] === 'line' && from[1] === 0 && (to === null || to[0] !== 'regex')) {
            throw new ShellError('invalid usage of line address 0');
        }
        let negate = false;
        while (this.peek() === '!') {
            negate = true;
            this.pos++;
            this.skipBlanks();
        }
        const name = this.peek();
        this.pos++;
        if (name === '') {
            throw new ShellError('missing command');
        }
        if (name === '#') {
            this.readLine();
            return;
        }
        if (name === '}') {
            if (!this.blocks.length) {
                throw new ShellError("unexpected '}'");
            }
            this.program[this.blocks.pop()].end = this.program.length;
            this.endCommand();
            return;
        }
        if (name === ':') {
            this.skipBlanks();
            const label = this.readLabel();
            if (label === '' || from !== null) {
                throw new ShellError(label === '' ? '":" lacks a label' : ": doesn't want any addresses");
            }
            this.labels.set(label, this.program.length);
            return;
        }
        this.program.push({from, to, negate, name, ...this.parseArguments(name)});
    }

    parseArguments(name) {
        switch (name) {
            case '{':
                this.blocks.push(this.program.length);
                return {end: 0};
            case 's':
                return this.parseSubstitute();
            case 'y':
                return this.parseTransliterate();
            case 'a':
            case 'i':
            case 'c':
                return {text: this.parseText()};
            case 'b':
            case 't':
            case 'T':
                this.skipBlanks();
                return {label: this.readLabel()};
            case 'r':
            case 'w': {
                this.skipBlanks();
                const file = this.readLine();
                if (file === '') {
                    throw new ShellError('missing filename in r/R/w/W commands');
                }
                return {file};
            }
            case 'q':
            case 'Q':
            case 'l': {
                this.skipBlanks();
                const digits = span(this.src, '0123456789', this.pos);
                const code = parseInt(this.src.substr(this.pos, Math.min(digits, 9)) || '0', 10);
                this.pos += digits;
                this.endCommand();
                return {code};
            }
        }
        if (!'=dDgGhHnNpPxz'.includes(name)) {
            throw new ShellError("unknown command: '" + name + "'");
        }
        this.endCommand();
        return {};
    }

    endCommand() {
        this.skipBlanks();
        const c = this.peek();
        if (c === '' || c === ';' || c === '\n' || c === '}' || c === '#') {
            return;
        }
        throw new ShellError('extra characters after command');
    }

    readLine() {
        const length = cspan(this.src, '\n', this.pos);
        const line = this.src.substr(this.pos, length);
        this.pos += length;
        return line;
    }

    readLabel() {
        const length = cspan(this.src, '; \t\n}', this.pos);
        const label = this.src.substr(this.pos, length);
        this.pos += length;
        return label;
    }

    parseAddress(second = false) {
        const c = this.peek();
        const re = second ? /([+~]?)(\d{1,9})/y : /()(\d{1,9})(?:~(\d{1,9}))?/y;
        re.lastIndex = this.pos;
        const m = re.exec(this.src);
        if (m) {
            this.pos += m[0].length;
            if (m[3] !== undefined) {
                return ['step', parseInt(m[2], 10), parseInt(m[3], 10)];
            }
            return [{'': 'line', '+': 'plus', '~': 'multiple'}[m[1]], parseInt(m[2], 10)];
        }
        if (c === '$') {
            this.pos++;
            return ['last'];
        }
        if (c !== '/' && c !== '\\') {
            return null;
        }
        this.pos += c === '\\' ? 1 : 0;
        const delimiter = this.peek();
        this.pos++;
        const pattern = this.readDelimited(delimiter, true);
        let flags = 0;
        while (['I', 'M'].includes(this.peek())) {
            flags |= this.peek() === 'I' ? ICASE : 0;
            this.pos++;
        }
        return ['regex', this.compile(pattern, flags)];
    }

    compile(pattern, flags) {
        return pattern === '' ? null : new Regex(pattern, this.flags | flags);
    }

    readDelimited(delimiter, isregex) {
        if (delimiter === '' || delimiter === '\n' || delimiter === '\\') {
            throw new ShellError('unterminated address regex');
        }
        let out = '';
        const length = this.src.length;
        while (this.pos < length) {
            const c = this.src[this.pos++];
            if (c === delimiter) {
                return out;
            }
            if (c === '\\' && this.pos < length) {
                const next = this.src[this.pos++];
                if (next === delimiter) {
                    out += isregex || next !== '&' ? next : '\\&';
                } else {
                    out += '\\' + next;
                }
                continue;
            }
            if (c === '[' && isregex) {
                const re = /\^?\]?(?:\[:[a-z]+:\]|[^\]\n])*\]/y;
                re.lastIndex = this.pos;
                const m = re.exec(this.src);
                if (m) {
                    out += c + m[0];
                    this.pos += m[0].length;
                    continue;
                }
            }
            out += c;
        }
        throw new ShellError("unterminated 's' command");
    }

    parseSubstitute() {
        const delimiter = this.peek();
        this.pos++;
        const pattern = this.readDelimited(delimiter, true);
        const replacement = this.readDelimited(delimiter, false);
        const options = {global: false, which: 1, print: false, file: null};
        let flags = 0;
        let c;
        while ((c = this.peek()) !== '') {
            if (c >= '0' && c <= '9') {
                const digits = span(this.src, '0123456789', this.pos);
                options.which = parseInt(this.src.substr(this.pos, Math.min(digits, 9)), 10);
                if (options.which === 0) {
                    throw new ShellError("number option to 's' command may not be zero");
                }
                this.pos += digits;
                continue;
            }
            if (c === 'w') {
                this.pos++;
                this.skipBlanks();
                options.file = this.readLine();
                break;
            }
            if (!'gpiI'.includes(c)) {
                break;
            }
            options.global = options.global || c === 'g';
            options.print = options.print || c === 'p';
            flags |= c === 'i' || c === 'I' ? ICASE : 0;
            this.pos++;
        }
        if (!['', ';', '\n', '}', '#', ' ', '\t'].includes(this.peek())) {
            this.pos++;
            throw new ShellError("unknown option to 's'");
        }
        this.endCommand();
        const regex = this.compile(pattern, flags);
        if (regex !== null) {
            let highest = 0;
            for (const m of replacement.matchAll(/\\(?:([1-9])|[^])/g)) {
                highest = Math.max(highest, parseInt(m[1] ?? '0', 10));
            }
            if (highest > regex.groups()) {
                throw new ShellError('invalid reference \\' + highest + " on 's' command's RHS");
            }
        }
        return {regex, replacement, ...options};
    }

    parseTransliterate() {
        const delimiter = this.peek();
        this.pos++;
        const sets = [];
        for (let i = 0; i < 2; i++) {
            const text = this.readDelimited(delimiter, false)
                .replace(/\\\\|\\n|\\t/g, (m) => ({'\\\\': '\\', '\\n': '\n', '\\t': '\t'}[m]));
            sets.push(chars(text));
        }
        if (sets[0].length !== sets[1].length) {
            throw new ShellError("strings for 'y' command are different lengths");
        }
        this.endCommand();
        const map = new Map();
        sets[0].forEach((c, i) => map.set(c, sets[1][i]));
        return {map};
    }

    parseText() {
        this.skipBlanks();
        const re = /\\[ \t]*\n/y;
        re.lastIndex = this.pos;
        const m = re.exec(this.src);
        if (m) {
            this.pos += m[0].length;
        } else if (this.peek() === '\\') {
            this.pos++;
        }
        if (this.pos >= this.src.length) {
            throw new ShellError("expected \\ after 'a', 'c' or 'i'");
        }
        let text = '';
        while (this.pos < this.src.length) {
            let c = this.src[this.pos++];
            if (c === '\n') {
                break;
            }
            if (c === '\\' && this.pos < this.src.length) {
                c = this.src[this.pos++];
                c = {t: '\t', n: '\n'}[c] ?? c;
            }
            text += c;
        }
        return text + '\n';
    }
}

/**
 * Parse a script into a flat list of instructions.
 *
 * @param {string} script
 * @param {boolean} extended
 * @returns {Array}
 */
export const parse = (script, extended) => {
    const parser = new SedParser(script, SEDCLASS | (extended ? EXTENDED : 0));
    try {
        return parser.parseScript();
    } catch (e) {
        if (e instanceof LimitError || !(e instanceof ShellError) || e.status === BAD_LABEL) {
            throw e;
        }
        throw new ShellError('-e expression #1, char ' + Math.min(parser.pos, script.length) + ': ' + e.message, 1);
    }
};
