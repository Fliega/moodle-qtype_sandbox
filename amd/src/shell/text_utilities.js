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
 * Line-oriented text utilities.
 *
 * @module     qtype_sandbox/shell/text_utilities
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {chars, lines} from 'qtype_sandbox/shell/command';
import {chr, convF, escapes, ord, sprintf} from 'qtype_sandbox/shell/format';
import {Regex, lower} from 'qtype_sandbox/shell/regex';
import {falsy, replaceAll, round, strPad, substr, substrCount, trim, utf8Chars} from 'qtype_sandbox/shell/util';

const pad = (value, width, fill = ' ', left = true) => strPad(String(value), width, fill, left);

const visible = (line) => line.replace(/[^\t -~]/g, (c) => {
    let code = c.charCodeAt(0);
    const prefix = code >= 128 ? 'M-' : '';
    code %= 128;
    // eslint-disable-next-line no-bitwise
    const shown = code < 32 || code === 127 ? '^' + String.fromCharCode(code ^ 64) : String.fromCharCode(code);
    return prefix + shown;
});

/**
 * The cat utility.
 *
 * @param {object} cmd
 */
export const cat = (cmd) => {
    cmd.parseOptions('nbsvETAetu', {number: 'n', 'number-nonblank': 'b', 'squeeze-blank': 's', 'show-ends': 'E',
        'show-tabs': 'T', 'show-all': 'A'});
    const text = cmd.readOperands().map((c) => c[1]).join('');
    if (!cmd.has('nbsETAetv')) {
        cmd.out(text);
        return;
    }
    const terminated = text.endsWith('\n');
    const list = lines(text);
    let number = 0;
    let blank = false;
    list.forEach((line, i) => {
        if (line === '' && blank && cmd.has('s')) {
            return;
        }
        blank = line === '';
        let prefix = '';
        if (cmd.has('b') ? line !== '' : cmd.has('n')) {
            prefix = pad(++number, 6) + '\t';
        }
        if (cmd.has('TAt')) {
            line = line.split('\t').join('^I');
        }
        if (cmd.has('vAet')) {
            line = visible(line);
        }
        const newline = i < list.length - 1 || terminated;
        cmd.out(prefix + line + (newline && cmd.has('EAe') ? '$' : '') + (newline ? '\n' : ''));
    });
};

const historicCount = (cmd) => {
    const m = cmd.args.length ? /^(-|\+)(\d+)$/.exec(cmd.args[0]) : null;
    if (m && (m[1] === '-' || cmd.name === 'tail')) {
        cmd.args.splice(0, 1, '-n', (m[1] === '+' ? '+' : '') + m[2]);
    }
    cmd.parseOptions('n:c:qvf', {lines: 'n', bytes: 'c', quiet: 'q', silent: 'q', verbose: 'v', follow: 'f'});
};

const headTail = (cmd, select) => {
    historicCount(cmd);
    const bytes = cmd.has('c');
    const count = cmd.value(bytes ? 'c' : 'n', '10');
    const m = /^([-+]?)(\d{1,9})$/.exec(count);
    if (!m) {
        throw new ShellError('invalid number of ' + (bytes ? 'bytes' : 'lines') + ": '" + count + "'");
    }
    const headers = cmd.has('v') || (cmd.args.length > 1 && !cmd.has('q'));
    let separator = '';
    for (const file of cmd.args.length ? cmd.args : ['-']) {
        const text = cmd.read(file, (name, reason) => "cannot open '" + name + "' for reading: " + reason);
        if (text === null) {
            continue;
        }
        if (headers) {
            cmd.out(separator + '==> ' + (file === '-' ? 'standard input' : file) + ' <==\n');
            separator = '\n';
        }
        cmd.out(select(text, parseInt(m[2], 10), m[1], bytes));
    }
};

const lineOffset = (text, count) => {
    let pos = 0;
    while (count-- > 0) {
        const end = text.indexOf('\n', pos);
        if (end === -1) {
            return text.length;
        }
        pos = end + 1;
    }
    return pos;
};

const countLines = (text) => substrCount(text, '\n') + (text !== '' && !text.endsWith('\n') ? 1 : 0);

/**
 * The head utility.
 *
 * @param {object} cmd
 */
export const head = (cmd) => headTail(cmd, (text, count, sign, bytes) => {
    if (sign === '-') {
        count = Math.max(0, (bytes ? text.length : countLines(text)) - count);
    }
    return text.slice(0, bytes ? count : lineOffset(text, count));
});

/**
 * The tail utility.
 *
 * @param {object} cmd
 */
export const tail = (cmd) => headTail(cmd, (text, count, sign, bytes) => {
    const skip = sign === '+' ? Math.max(0, count - 1) : Math.max(0, (bytes ? text.length : countLines(text)) - count);
    return text.slice(bytes ? skip : lineOffset(text, skip));
});

const count = (text, column) => {
    switch (column) {
        case 'l':
            return substrCount(text, '\n');
        case 'w':
            return (text.match(/[^ \t\n\r\f\x0b]+/g) || []).length; // eslint-disable-line no-control-regex
        case 'm':
            return utf8Chars(text).length;
        case 'L':
            return lines(text).reduce((max, line) => Math.max(max, utf8Chars(line).length), 0);
    }
    return text.length;
};

/**
 * The wc utility.
 *
 * @param {object} cmd
 */
export const wc = (cmd) => {
    cmd.parseOptions('lwcmL', {lines: 'l', words: 'w', bytes: 'c', chars: 'm', 'max-line-length': 'L'});
    let columns = ['l', 'w', 'm', 'c', 'L'].filter((c) => cmd.has(c));
    if (!columns.length) {
        columns = ['l', 'w', 'c'];
    }
    const rows = [];
    const total = Object.fromEntries(columns.map((c) => [c, 0]));
    let size = 0;
    let piped = !cmd.args.length;
    for (const [name, text] of cmd.readOperands()) {
        const row = {};
        for (const column of columns) {
            row[column] = count(text, column);
            total[column] = column === 'L' ? Math.max(total[column], row[column]) : total[column] + row[column];
        }
        rows.push([row, cmd.args.length ? ' ' + name : '']);
        size += text.length;
        piped = piped || name === '-';
    }
    if (cmd.args.length > 1) {
        rows.push([total, ' total']);
    }
    let width = piped ? 7 : String(size).length;
    if (columns.length === 1 && cmd.args.length < 2) {
        width = 1;
    }
    for (const [row, name] of rows) {
        cmd.out(columns.map((c) => pad(row[c], width)).join(' ') + name + '\n');
    }
};

/**
 * The uniq utility.
 *
 * @param {object} cmd
 */
export const uniq = (cmd) => {
    cmd.parseOptions('cdDuif:s:w:', {count: 'c', repeated: 'd', unique: 'u', 'ignore-case': 'i',
        'skip-fields': 'f', 'skip-chars': 's', 'check-chars': 'w', 'all-repeated': 'D'});
    const skipfields = cmd.number('f', 0, 'number of fields to skip');
    const skipchars = cmd.number('s', 0, 'number of bytes to skip');
    const width = cmd.has('w') ? cmd.number('w', 0, 'number of bytes to compare') : null;
    const target = cmd.args[1] ?? null;
    cmd.args = cmd.args.slice(0, 1);
    const groups = [];
    let last = null;
    const skip = skipfields > 0 ? new RegExp('^([ \\t]*[^ \\t]+){0,' + skipfields + '}') : null;
    for (const line of cmd.operandLines()) {
        let key = skip ? line.replace(skip, '') : line;
        key = substr(key, skipchars, width);
        key = cmd.has('i') ? lower(key) : key;
        if (key === last) {
            groups[groups.length - 1][1]++;
        } else {
            groups.push([line, 1]);
            last = key;
        }
    }
    let out = '';
    for (const [line, n] of groups) {
        if ((cmd.has('dD') && n < 2) || (cmd.has('u') && n > 1)) {
            continue;
        }
        const row = (cmd.has('c') ? pad(n, 7) + ' ' : '') + line + '\n';
        out += cmd.has('D') ? row.repeat(n) : row;
    }
    if (target === null) {
        cmd.out(out);
    } else {
        cmd.fs.write(cmd.fs.resolve(target), out, false, target);
    }
};

const cutRanges = (list, byfield) => {
    const what = byfield ? 'field' : 'byte/character position';
    const ranges = [];
    for (const item of list.split(/[, \t]/)) {
        const m = /^(\d{0,9})(-?)(\d{0,9})$/.exec(item);
        if (!m || item === '' || item === '-') {
            throw new ShellError('invalid ' + what + " value '" + item + "'");
        }
        const first = m[1] === '' ? 1 : parseInt(m[1], 10);
        let last = first;
        if (m[2] !== '') {
            last = m[3] === '' ? Infinity : parseInt(m[3], 10);
        }
        if (first === 0) {
            throw new ShellError(byfield ? 'fields are numbered from 1' : 'byte/character positions are numbered from 1');
        }
        if (last < first) {
            throw new ShellError('invalid decreasing range');
        }
        ranges.push([first, last]);
    }
    return ranges;
};

const inRanges = (ranges, position) => ranges.some(([first, last]) => position >= first && position <= last);

/**
 * The cut utility.
 *
 * @param {object} cmd
 */
export const cut = (cmd) => {
    cmd.parseOptions('d:f:c:b:snC', {delimiter: 'd', fields: 'f', characters: 'c', bytes: 'b',
        'only-delimited': 's', complement: 'C', 'output-delimiter': 'o:'});
    const kinds = ['f', 'c', 'b'].filter((k) => cmd.has(k));
    if (!kinds.length) {
        throw new ShellError('you must specify a list of bytes, characters, or fields');
    }
    if (kinds.length > 1) {
        throw new ShellError('only one type of list may be specified');
    }
    const byfield = kinds[0] === 'f';
    if (!byfield && cmd.has('d')) {
        throw new ShellError('an input delimiter may be specified only when operating on fields');
    }
    let delimiter = cmd.value('d', '\t');
    if (utf8Chars(delimiter).length > 1) {
        throw new ShellError('the delimiter must be a single character');
    }
    delimiter = delimiter === '' ? '\0' : delimiter;
    const ranges = cutRanges(cmd.value(kinds[0]), byfield);
    const glue = cmd.value('o', byfield ? delimiter : '');
    let out = '';
    for (const line of cmd.operandLines()) {
        cmd.pulse();
        if (byfield && !line.includes(delimiter)) {
            out += cmd.has('s') ? '' : line + '\n';
            continue;
        }
        const parts = byfield ? line.split(delimiter) : chars(line);
        const chosen = parts.filter((part, i) => inRanges(ranges, i + 1) !== cmd.has('C'));
        out += chosen.join(glue) + '\n';
    }
    cmd.out(out);
};

const TR_CLASSES = {alpha: 'A-Za-z', digit: '0-9', alnum: '0-9A-Za-z', upper: 'A-Z', lower: 'a-z',
    space: '\t-\r ', blank: '\t ', punct: '!-/:-@[-`{-~', cntrl: '\0-\x1f\x7f', print: ' -~',
    graph: '!-~', xdigit: '0-9A-Fa-f'};

const same = (item, c) => item !== undefined && item[0] === c && item[1] === false;

const trSet = (spec, length) => { // eslint-disable-line complexity
    spec = spec.replace(/\[:([a-z]+):\]/g, (m, name) => {
        if (!Object.prototype.hasOwnProperty.call(TR_CLASSES, name)) {
            throw new ShellError("invalid character class '" + name + "'");
        }
        return TR_CLASSES[name];
    });
    const items = [];
    const list = chars(spec);
    let n = list.length;
    const simple = {n: '\n', t: '\t', r: '\r', a: '\x07', b: '\x08', f: '\f', v: '\x0b'};
    for (let i = 0; i < n; i++) {
        if (list[i] !== '\\' || i + 1 >= n) {
            items.push([list[i], false]);
            continue;
        }
        let octal = '';
        while (octal.length < 3 && /^[0-7]$/.test(list[i + 1] ?? '')) {
            octal += list[++i];
        }
        if (octal !== '') {
            items.push([String.fromCharCode(parseInt(octal, 8) % 128), true]);
        } else {
            const c = list[++i];
            items.push([simple[c] ?? c, true]);
        }
    }
    let set = [];
    n = items.length;
    for (let i = 0; i < n; i++) {
        if (same(items[i], '[') && same(items[i + 2], '*')) {
            let digits = '';
            let j = i + 3;
            while (/^[0-9]+$/.test(items[j]?.[0] ?? '')) {
                digits += items[j++][0];
            }
            if (same(items[j], ']')) {
                const value = parseInt(digits || '0', 10);
                const times = value > 0 ? value : Math.max(0, length - set.length - (n - j - 1));
                set = set.concat(Array(Math.min(times, 65536)).fill(items[i + 1][0]));
                i = j;
                continue;
            }
        }
        if (items[i + 2] !== undefined && same(items[i + 1], '-')) {
            const first = ord(items[i][0]);
            const last = ord(items[i + 2][0]);
            if (last < first) {
                throw new ShellError("range-endpoints of '" + items[i][0] + '-' + items[i + 2][0]
                    + "' are in reverse collating sequence order");
            }
            for (let code = first; code <= Math.min(last, first + 65536); code++) {
                set.push(chr(code));
            }
            i += 2;
            continue;
        }
        set.push(items[i][0]);
    }
    return set;
};

/**
 * The tr utility.
 *
 * @param {object} cmd
 */
export const tr = (cmd) => { // eslint-disable-line complexity
    cmd.parseOptions('cCdst', {complement: 'c', 'delete': 'd', 'squeeze-repeats': 's', 'truncate-set1': 't'}, 1, false);
    cmd.needOperands(cmd.has('d') !== cmd.has('s') ? 1 : 2);
    if (cmd.args.length > (cmd.has('d') && !cmd.has('s') ? 1 : 2)) {
        throw new ShellError("extra operand '" + cmd.args[cmd.args.length - 1] + "'");
    }
    const from = trSet(cmd.args[0], 0);
    const to = cmd.args.length > 1 ? trSet(cmd.args[1], from.length) : null;
    const complement = cmd.has('cC');
    const member = new Set(from);
    const map = new Map();
    if (!cmd.has('d') && to !== null) {
        if (!to.length) {
            throw new ShellError('when not truncating set1, string2 must be non-empty');
        }
        (complement ? [] : from).forEach((c, i) => {
            if (i < to.length || !cmd.has('t')) {
                map.set(c, to[i] ?? to[to.length - 1]);
            }
        });
    }
    let squeeze = new Set();
    if (cmd.has('s')) {
        squeeze = to === null ? member : new Set(to);
    }
    let out = '';
    let previous = null;
    for (let c of chars(cmd.stdin.readAll())) {
        cmd.pulse();
        const inset = member.has(c) !== complement;
        if (inset && cmd.has('d')) {
            continue;
        }
        if (inset && to !== null && !cmd.has('d')) {
            c = complement ? to[to.length - 1] : (map.get(c) ?? c);
        }
        const squeezable = to === null ? squeeze.has(c) !== complement : squeeze.has(c);
        if (cmd.has('s') && c === previous && squeezable) {
            continue;
        }
        previous = c;
        out += c;
    }
    cmd.out(out);
};

/**
 * The rev utility.
 *
 * @param {object} cmd
 */
export const rev = (cmd) => {
    cmd.parseOptions('');
    for (const [, text] of cmd.readOperands((name, reason) => 'cannot open ' + name + ': ' + reason)) {
        const reversed = lines(text).map((line) => chars(line).reverse().join(''));
        cmd.out(reversed.join('\n') + (text.endsWith('\n') ? '\n' : ''));
    }
};

/**
 * The tac utility.
 *
 * @param {object} cmd
 */
export const tac = (cmd) => {
    cmd.parseOptions('');
    for (const [, text] of cmd.readOperands((name, reason) => "failed to open '" + name + "' for reading: " + reason)) {
        cmd.out(text.split(/(?<=\n)/).filter((s) => s !== '').reverse().join(''));
    }
};

/**
 * The paste utility.
 *
 * @param {object} cmd
 */
export const paste = (cmd) => {
    cmd.parseOptions('d:s', {delimiters: 'd', serial: 's'});
    let delimiters = chars(escapes(cmd.value('d', '\t'), false)[0]);
    if (!delimiters.length) {
        delimiters = [''];
    }
    let columns = [];
    for (const file of cmd.args.length ? cmd.args : ['-']) {
        const text = file === '-' ? null : cmd.read(file);
        if (file !== '-' && text === null) {
            return;
        }
        columns.push(file === '-' ? null : lines(text));
    }
    const shared = [];
    columns.forEach((column, i) => {
        if (column === null) {
            shared.push(i);
        }
    });
    if (shared.length) {
        const list = lines(cmd.stdin.readAll());
        shared.forEach((column, offset) => {
            columns[column] = [];
            const step = cmd.has('s') ? 1 : shared.length;
            for (let i = offset; i < list.length; i += step) {
                columns[column].push(list[i]);
            }
        });
    }
    if (!cmd.has('s')) {
        const rows = [];
        const height = Math.max(...columns.map((c) => c.length));
        for (let i = 0; i < height; i++) {
            rows.push(columns.map((column) => column[i] ?? ''));
        }
        columns = rows;
    }
    for (const cells of columns) {
        let row = '';
        cells.forEach((cell, i) => {
            row += (i > 0 ? delimiters[(i - 1) % delimiters.length] : '') + cell;
        });
        cmd.out(row + '\n');
    }
};

/**
 * The seq utility.
 *
 * @param {object} cmd
 */
export const seq = (cmd) => {
    cmd.parseOptions('ws:f:', {'equal-width': 'w', separator: 's', format: 'f'}, 1, true, true);
    cmd.needOperands(1);
    for (const arg of cmd.args) {
        if (!/^[+-]?(\d+\.?\d*|\.\d+)$/.test(arg)) {
            throw new ShellError("invalid floating point argument: '" + arg + "'");
        }
    }
    if (cmd.args.length > 3) {
        throw new ShellError("extra operand '" + cmd.args[3] + "'");
    }
    const last = cmd.args.pop();
    const first = cmd.args[0] ?? '1';
    const step = cmd.args[1] ?? '1';
    if (parseFloat(step) === 0) {
        throw new ShellError("invalid Zero increment value: '" + step + "'");
    }
    const digits = Math.max((first.split('.')[1] ?? '').length, (step.split('.')[1] ?? '').length);
    const scale = 10 ** Math.min(digits, 9);
    const n = Math.floor((parseFloat(last) - parseFloat(first)) / parseFloat(step) + 1e-9);
    if (n > MAX_OUTPUT) {
        throw new LimitError('output limit reached');
    }
    let values = [];
    for (let i = 0; i <= n; i++) {
        const value = round(parseFloat(first) * scale + i * round(parseFloat(step) * scale)) / scale;
        values.push(cmd.has('f') ? sprintf(cmd.value('f'), [value]) : convF(value, digits));
    }
    if (cmd.has('w') && values.length) {
        const width = Math.max(...values.map((v) => v.length));
        values = values.map((v) => sprintf('%0' + width + '.' + digits + 'f', [v]));
    }
    cmd.out(values.length ? values.join(cmd.value('s', '\n')) + '\n' : '');
};

/**
 * The nl utility.
 *
 * @param {object} cmd
 */
export const nl = (cmd) => {
    cmd.parseOptions('b:w:s:n:v:i:', {'body-numbering': 'b', 'number-width': 'w', 'number-separator': 's',
        'number-format': 'n', 'starting-line-number': 'v', 'line-increment': 'i'});
    const style = cmd.value('b', 't');
    const width = Math.max(1, Math.min(1000, cmd.number('w', 6, 'line number field width')));
    const separator = cmd.value('s', '\t');
    const format = cmd.value('n', 'rn');
    let number = cmd.number('v', 1, 'starting line number');
    const step = cmd.number('i', 1, 'line number increment');
    if (!['ln', 'rn', 'rz'].includes(format) || !/^(?:[atn]|p[^]*)$/.test(style)) {
        throw new ShellError('invalid numbering format or style');
    }
    const regex = style[0] === 'p' ? new Regex(style.slice(1)) : null;
    let out = '';
    for (const line of cmd.operandLines()) {
        const numbered = regex ? regex.test(line) : (style === 'a' || (style === 't' && line !== ''));
        if (!numbered) {
            out += ' '.repeat(width + separator.length) + line + '\n';
            continue;
        }
        out += pad(number, width, format === 'rz' ? '0' : ' ', format !== 'ln') + separator + line + '\n';
        number += step;
    }
    cmd.out(out);
};

const xargsWords = (input) => {
    if (input === null) {
        return [null];
    }
    const words = [];
    const matches = input.match(/(?:[^ \t\n\v\f\r'"\\]+|'[^'\n]*'|"[^"\n]*"|\\[^]|['"])+/g) || [];
    for (const word of matches) {
        words.push(word.replace(/'([^'\n]*)'|"([^"\n]*)"|\\([^])|(['"])/g, (m, single, double, escaped, quote) => {
            if (quote !== undefined) {
                throw new ShellError('unmatched ' + (quote === '"' ? 'double' : 'single') + ' quote');
            }
            return escaped ?? double ?? single;
        }));
    }
    return words;
};

/**
 * The xargs utility.
 *
 * @param {object} cmd
 */
export const xargs = (cmd) => {
    cmd.parseOptions('n:I:d:0rtL:P:', {'max-args': 'n', delimiter: 'd', 'null': '0', 'no-run-if-empty': 'r',
        'max-lines': 'L', replace: 'I', 'max-procs': 'P'}, 1, false);
    const base = cmd.args.length ? cmd.args : ['echo'];
    const input = cmd.stdin.readAll();
    const replace = cmd.value('I');
    let items;
    if (cmd.has('0d')) {
        const delimiter = escapes(cmd.value('d') ?? '', false)[0];
        items = lines(input, cmd.has('0') ? '\0' : (falsy(delimiter) ? '\0' : delimiter)); // eslint-disable-line no-nested-ternary
    } else if (replace !== null || cmd.has('L')) {
        items = lines(input).map((line) => trim(line)).filter((line) => line !== '');
    } else {
        items = xargsWords(input);
    }
    const batch = replace !== null ? 1 : cmd.number('n', cmd.number('L', 5000, 'number'), 'number');
    if (batch < 1) {
        throw new ShellError('value for -n option should be >= 1');
    }
    if (!items.length && replace === null && !cmd.has('r')) {
        items = [null];
    }
    for (let start = 0; start < items.length; start += batch) {
        const chunk = items.slice(start, start + batch);
        cmd.shell.tick();
        let argv;
        if (replace !== null) {
            argv = base.map((arg) => replaceAll(replace, chunk[0], arg));
        } else {
            const words = cmd.has('L') ? [].concat(...chunk.map(xargsWords)) : chunk;
            argv = base.concat(words.filter((word) => word !== null));
        }
        const [chunks, status] = cmd.shell.call(argv);
        for (const [fd, text] of chunks) {
            cmd.emit(fd, text);
        }
        if (status === 127 || status === 126) {
            cmd.status = status;
            return;
        }
        cmd.status = status !== 0 ? 123 : cmd.status;
    }
};
