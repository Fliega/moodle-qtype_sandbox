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
 * The jq utility.
 *
 * @module     qtype_sandbox/shell/jq
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {LimitError, MAX_OUTPUT, ShellError} from 'qtype_sandbox/shell/errors';
import {lines} from 'qtype_sandbox/shell/command';
import {ascii, compare, decode, decodeStream, encode, guard, setRunning} from 'qtype_sandbox/shell/jq_json';
import {parse, parseDefinitions} from 'qtype_sandbox/shell/jq_parser';
import * as values from 'qtype_sandbox/shell/jq_values';
import {validUtf8} from 'qtype_sandbox/shell/regex';
import {fromBytes, toBytes} from 'qtype_sandbox/shell/util';

const {JqError, SliceKey, describe, shorten} = values;

const LIBRARY = `
def map(f): [.[] | f];
def select(f): if f then . else empty end;
def recurse(f): def r: ., (f | r); r;
def recurse(f; cond): def r: ., (f | select(cond) | r); r;
def recurse: recurse(.[]?);
def values: select(. != null);
def nulls: select(. == null);
def booleans: select(type == "boolean");
def numbers: select(type == "number");
def strings: select(type == "string");
def arrays: select(type == "array");
def objects: select(type == "object");
def iterables: select(type == "array" or type == "object");
def scalars: select(type != "array" and type != "object");
def add: reduce .[] as $x (null; . + $x);
def add(f): reduce f as $x (null; . + $x);
def to_entries: [keys_unsorted[] as $k | {key: $k, value: .[$k]}];
def from_entries: reduce .[] as $x ({}; . + {($x | if type == "object" then
    (if has("key") then .key elif has("k") then .k elif has("name") then .name elif has("Name") then .Name
    elif has("Key") then .Key else .K end) else . end | if type == "string" then . else tojson end):
    ($x | if has("value") then .value elif has("v") then .v else .Value end)});
def with_entries(f): to_entries | map(f) | from_entries;
def map_values(f): .[] |= f;
def del(f): delpaths([path(f)]);
def paths: path(..) | select(length > 0);
def paths(f): . as $dot | paths | select(. as $p | $dot | getpath($p) | f);
def leaf_paths: paths(scalars);
def isempty(g): first((g | false), true);
def any(g; c): isempty(first(g | c or empty)) | not;
def all(g; c): isempty(first(g | c and empty));
def any(f): any(.[]; f);
def all(f): all(.[]; f);
def any: any(.);
def all: all(.);
def in(xs): . as $x | xs | has($x);
def inside(xs): . as $x | xs | contains($x);
def first(f): limit(1; f);
def first: .[0];
def last: .[-1];
def last(f): reduce f as $x (null; $x);
def nth($n): .[$n];
def nth($n; f): last(limit($n + 1; f));
def until(cond; update): def r: if cond then . else (update | r) end; r;
def while(cond; update): def r: if cond then ., (update | r) else empty end; r;
def repeat(f): def r: ., (f | r); r;
def range($n): range(0; $n; 1);
def range($from; $to): range($from; $to; 1);
def sort_by(f): _sort_by([f]);
def group_by(f): _group_by([f]);
def unique_by(f): [_group_by([f])[] | .[0]];
def min_by(f): _sort_by([f])[0];
def max_by(f): _sort_by([f])[-1];
def unique: unique_by(.);
def min: min_by(.);
def max: max_by(.);
def sort: sort_by(.);
def index($i): indices($i) | .[0];
def rindex($i): indices($i) | .[-1];
def splits($re): splits($re; null);
def splits($re; flags): split($re; flags) | .[];
def match($re): match($re; null);
def test($re): test($re; null);
def capture($re): capture($re; null);
def capture($re; flags): match($re; flags) | [.captures[] | select(.name != null) | {key: .name, value: .string}] | from_entries;
def scan($re): match($re; "g") | if (.captures | length) > 0 then [.captures[].string] else .string end;
def sub($re; f): sub($re; f; "");
def gsub($re; f): sub($re; f; "g");
def gsub($re; f; $flags): sub($re; f; $flags + "g");
def walk(f): def w: if type == "object" then map_values(w) elif type == "array" then map(w) else . end | f; w;
def transpose: if . == [] then [] else . as $in | (map(length) | max) as $max
    | [range(0; $max) as $j | [range(0; $in | length) as $i | $in[$i][$j]]] end;
def env: $ENV;
def combinations: if length == 0 then [] else .[0][] as $x | (.[1:] | combinations) as $w | [$x] + $w end;
def INDEX(f): INDEX(.[]; f);
def INDEX(s; f): reduce s as $row ({}; .[$row | f | tostring] = $row);
def IN(s): any(s == .; .);
def IN(source; s): any(source == s; .);
def todate: todateiso8601;
def fromdate: fromdateiso8601;
def tostream: path(def r: (.[]? | r), .; r) as $p | getpath($p)
    | reduce path(.[]?) as $q ([$p, .]; [$p + $q]);
`;
const HALT = 1000;
const MAX_NESTING = 1000;
const MAX_PROGRAM = 65536;

let library = null;

/**
 * A chain of bindings: lookups walk to the parent, and binding returns a new frame, so scopes are never changed.
 */
class Frame {
    /**
     * Create a frame.
     *
     * @param {Frame|null} parent
     * @param {Map} entries
     */
    constructor(parent, entries) {
        this.parent = parent;
        this.entries = entries;
    }

    has(name) {
        for (let frame = this; frame !== null; frame = frame.parent) {
            if (frame.entries.has(name)) {
                return true;
            }
        }
        return false;
    }

    get(name) {
        for (let frame = this; frame !== null; frame = frame.parent) {
            if (frame.entries.has(name)) {
                return frame.entries.get(name);
            }
        }
        return undefined;
    }

    with(name, value) {
        return new Frame(this, new Map([[name, value]]));
    }
}

const libraryFunctions = () => {
    if (library === null) {
        const entries = new Map();
        for (const definition of parseDefinitions(LIBRARY)) {
            entries.set(definition[0] + '/' + definition[1].length, ['library', definition]);
        }
        library = new Frame(null, entries);
    }
    return library;
};

/**
 * Scope for an expression whose results the current expression waits for. Their nesting is limited as in PHP.
 *
 * @param {object} scope
 * @returns {object}
 */
const deeper = (scope) => {
    const depth = (scope.depth ?? 0) + 1;
    if (depth > MAX_NESTING) {
        throw new LimitError('jq functions are nested too deeply');
    }
    return {...scope, depth};
};

/**
 * Number of results that limit() passes on.
 *
 * @param {*} count
 * @returns {number}
 */
const resultCount = (count) => {
    if (count === true) {
        // Like the real program, which finds that true is not zero and does not count.
        return Infinity;
    }
    if (count !== null && count !== false) {
        // Anything but a number is refused like in the real program, which counts down.
        values.binary('-', count, 1);
    }
    return count;
};

const checkBounds = (bounds) => {
    if (bounds.some((bound) => typeof bound !== 'number')) {
        throw new JqError('Range bounds must be numeric');
    }
};

const truthy = (value) => value !== null && value !== false;

const argument = (text, name) => {
    try {
        return decode(text);
    } catch (e) {
        if (e instanceof ShellError) {
            throw new ShellError('Invalid JSON text passed to --argjson ' + name, 2);
        }
        throw e;
    }
};

const openError = (name, reason) => 'error: Could not open ' + name + ': ' + reason;

/**
 * A generator with PHP's valid(), current() and next(), which run it up to the next value eagerly.
 */
class Peek {
    /**
     * Wrap a generator.
     *
     * @param {Generator} generator
     */
    constructor(generator) {
        this.generator = generator;
        this.result = null;
    }

    valid() {
        if (this.result === null) {
            this.result = this.generator.next();
        }
        return !this.result.done;
    }

    current() {
        return this.valid() ? this.result.value : null;
    }

    next() {
        this.valid();
        this.result = this.generator.next();
    }
}

const first = (generator) => {
    const result = generator.next();
    return result.done ? null : result.value;
};

const append = (path, key) => (path === null ? null : [...path, key]);

/**
 * One run of jq.
 */
class Jq {
    /**
     * Create a run.
     *
     * @param {object} cmd
     */
    constructor(cmd) {
        this.cmd = cmd;
        this.inputs = null;
    }

    namedArguments() {
        const cmd = this.cmd;
        const named = new Map();
        const positional = [];
        const rest = [];
        const args = cmd.args.slice();
        let kind = null;
        while (args.length) {
            const arg = args.shift();
            if (['--arg', '--argjson', '--slurpfile', '--rawfile'].includes(arg)) {
                if (args.length < 2) {
                    throw new ShellError(arg + ' takes two parameters (e.g. ' + arg + ' name value)', 2);
                }
                const name = args.shift();
                let value = args.shift();
                if (arg === '--argjson') {
                    value = argument(value, name);
                } else if (arg !== '--arg') {
                    value = cmd.fs.read(cmd.fs.resolve(value), value);
                    value = arg === '--rawfile' ? value : [...decodeStream(value)];
                }
                named.set(name, value);
            } else if (arg === '--args' || arg === '--jsonargs') {
                kind = arg;
            } else if (kind !== null && (arg === '' || arg[0] !== '-') && rest.length) {
                positional.push(kind === '--args' ? arg : argument(arg, '--jsonargs'));
            } else {
                rest.push(arg);
            }
        }
        cmd.args = rest;
        const vars = new Map(named);
        if (!vars.has('ARGS')) {
            vars.set('ARGS', new Map([['positional', positional], ['named', named]]));
        }
        if (!vars.has('ENV')) {
            vars.set('ENV', new Map(cmd.shell.environment()));
        }
        return vars;
    }

    execute() { // eslint-disable-line complexity
        const cmd = this.cmd;
        const variables = this.namedArguments();
        cmd.parseOptions('nrcsejSRaCMf:I:', {'null-input': 'n', 'raw-output': 'r', 'compact-output': 'c', slurp: 's',
            'exit-status': 'e', 'join-output': 'j', 'sort-keys': 'S', 'raw-input': 'R', 'ascii-output': 'a', tab: 'T',
            indent: 'I', 'from-file': 'f', 'color-output': 'C', 'monochrome-output': 'M'}, 2, true, true);
        let source;
        if (cmd.has('f')) {
            source = cmd.read(cmd.value('f'), openError, 2);
        } else {
            if (!cmd.args.length) {
                throw new ShellError('usage: jq [OPTIONS] FILTER [FILES...]', 2);
            }
            source = cmd.args.shift();
        }
        if (source === null) {
            return;
        }
        if (source.length > MAX_PROGRAM) {
            throw new LimitError('jq program is too long');
        }
        const program = parse(source);
        const scope = {vars: new Frame(null, variables), functions: libraryFunctions()};
        this.inputs = new Peek(this.readInputs());
        let last = null;
        let printed = false;
        try {
            for (const input of cmd.has('n') ? [null] : this.remainingInputs()) {
                try {
                    for (const [value] of this.evaluate(program, input, scope, null)) {
                        this.printValue(value);
                        last = value;
                        printed = true;
                    }
                } catch (e) {
                    if (e instanceof JqError) {
                        cmd.error('error (at <stdin>:0): ' + e.message, 5);
                    } else if (e instanceof Break) {
                        cmd.error('error (at <stdin>:0): break', 5);
                    } else {
                        throw e;
                    }
                }
            }
        } catch (e) {
            if (e instanceof JqError || e instanceof LimitError || !(e instanceof ShellError)) {
                throw e;
            }
            if (e.status >= HALT) {
                cmd.status = e.status - HALT;
                return;
            }
            if (e.status === 3) {
                // The real program finds undefined names before it runs anything.
                cmd.chunks = [];
            }
            cmd.error(e.message, e.status || 5);
        }
        if (cmd.has('e') && cmd.status === 0) {
            if (printed) {
                cmd.status = last === null || last === false ? 1 : 0;
            } else {
                cmd.status = 4;
            }
        }
    }

    *remainingInputs() {
        while (this.inputs.valid()) {
            const value = this.inputs.current();
            this.inputs.next();
            yield value;
        }
    }

    *readInputs() {
        const cmd = this.cmd;
        const text = cmd.readOperands(openError, 2).map(([, content]) => content).join('');
        if (cmd.has('R')) {
            if (cmd.has('s')) {
                yield text;
            } else {
                yield* lines(text);
            }
            return;
        }
        if (cmd.has('s')) {
            yield [...decodeStream(text)];
        } else {
            yield* decodeStream(text);
        }
    }

    printValue(value) {
        const cmd = this.cmd;
        let text;
        if (typeof value === 'string' && cmd.has('rj')) {
            text = value;
        } else {
            const width = Math.max(0, Math.min(7, cmd.number('I', 2, 'indentation', 2)));
            let indent = ' '.repeat(width);
            if (cmd.has('c')) {
                indent = '';
            } else if (cmd.has('T')) {
                indent = '\t';
            }
            text = encode(value, indent, cmd.has('S'));
        }
        if (cmd.has('a')) {
            text = ascii(text);
        }
        cmd.out(text + (cmd.has('j') ? '' : '\n'));
    }

    *evaluate(e, input, scope, path) { // eslint-disable-line complexity
        this.cmd.pulse();
        switch (e[0]) {
            case 'identity':
                yield [input, path];
                return;
            case 'pipe':
                for (const [value, at] of this.evaluate(e[1], input, deeper(scope), path)) {
                    yield* this.evaluate(e[2], value, scope, at);
                }
                return;
            case 'comma':
                yield* this.evaluate(e[1], input, scope, path);
                yield* this.evaluate(e[2], input, scope, path);
                return;
            case 'index':
                for (const [value, at] of this.evaluate(e[1], input, deeper(scope), path)) {
                    for (const key of this.values(e[2], input, scope)) {
                        yield [values.get(value, key), append(at, key)];
                    }
                }
                return;
            case 'slice':
                yield* this.slice(e, input, scope, path);
                return;
            case 'iterate':
                for (const [value, at] of this.evaluate(e[1], input, deeper(scope), path)) {
                    if (value instanceof Map) {
                        for (const [key, item] of value) {
                            yield [item, append(at, key)];
                        }
                    } else if (Array.isArray(value)) {
                        for (let i = 0; i < value.length; i++) {
                            yield [value[i], append(at, i)];
                        }
                    } else {
                        throw new JqError('Cannot iterate over ' + describe(value));
                    }
                }
                return;
            case 'if':
                for (const condition of this.values(e[1], input, scope)) {
                    if (truthy(condition)) {
                        yield* this.evaluate(e[2], input, scope, path);
                    } else if (e[3] !== null) {
                        yield* this.evaluate(e[3], input, scope, path);
                    } else {
                        yield [input, path];
                    }
                }
                return;
            case 'alternative':
                yield* this.alternative(e, input, scope, path);
                return;
            case 'try':
                yield* this.attempt(e, input, scope, path);
                return;
            case 'def': {
                const id = e[1][0] + '/' + e[1][1].length;
                const inner = {...scope, functions: scope.functions.with(id, ['function', e[1], scope])};
                yield* this.evaluate(e[2], input, inner, path);
                return;
            }
            case 'bind':
                for (const value of this.values(e[1], input, scope)) {
                    for (const bound of this.destructure(e[2], value, scope)) {
                        yield* this.evaluate(e[3], input, bound, path);
                    }
                }
                return;
            case 'label': {
                const label = {};
                const inner = {...scope, vars: scope.vars.with('*' + e[1], label)};
                try {
                    yield* this.evaluate(e[2], input, inner, path);
                } catch (jump) {
                    if (!(jump instanceof Break) || jump.label !== label) {
                        throw jump;
                    }
                }
                return;
            }
            case 'break': {
                const label = scope.vars.get('*' + e[1]);
                if (label === undefined) {
                    throw new ShellError('error: $*label-' + e[1] + ' is not defined', 3);
                }
                throw new Break(label);
            }
            case 'reduce':
            case 'foreach':
                yield* this.fold(e, input, scope, path);
                return;
            case 'call':
                yield* this.call(e, input, scope, path);
                return;
        }
        for (const value of this.compute(e, input, scope)) {
            yield [value, path === null ? null : this.noPath(e, value)];
        }
    }

    noPath(e, value) {
        if (e.length === 2 && e[0] === 'literal' && e[1] === null) {
            return [];
        }
        throw new JqError('Invalid path expression with result ' + shorten(value));
    }

    *values(e, input, scope) {
        if (e[0] === 'literal') {
            yield e[1];
            return;
        }
        for (const [value] of this.evaluate(e, input, deeper(scope), null)) {
            yield value;
        }
    }

    *compute(e, input, scope) { // eslint-disable-line complexity
        switch (e[0]) {
            case 'literal':
                yield e[1];
                return;
            case 'var':
                if (!scope.vars.has(e[1])) {
                    throw new ShellError('error: $' + e[1] + ' is not defined', 3);
                }
                yield scope.vars.get(e[1]);
                return;
            case 'string':
                yield* this.interpolate(e[2], e[1], input, scope);
                return;
            case 'format':
                yield values.format(e[1], input);
                return;
            case 'array':
                yield e[1] === null ? [] : guard([...this.values(e[1], input, scope)]);
                return;
            case 'object':
                yield* this.construct(e[1], 0, input, scope, new Map());
                return;
            case 'negate':
                for (const value of this.values(e[1], input, scope)) {
                    if (typeof value !== 'number') {
                        throw new JqError(describe(value) + ' cannot be negated');
                    }
                    yield value === 0 ? 0 : -value;
                }
                return;
            case 'binary':
                for (const right of this.values(e[3], input, scope)) {
                    for (const left of this.values(e[2], input, scope)) {
                        yield values.binary(e[1], left, right);
                    }
                }
                return;
            case 'and':
            case 'or':
                for (const left of this.values(e[1], input, scope)) {
                    const truth = truthy(left);
                    if (truth === (e[0] === 'or')) {
                        yield truth;
                        continue;
                    }
                    for (const right of this.values(e[2], input, scope)) {
                        yield truthy(right);
                    }
                }
                return;
            case 'update':
                yield* this.update(e, input, scope);
                return;
        }
        throw new ShellError('error: unknown syntax', 3);
    }

    *slice(e, input, scope, path) {
        for (const [value, at] of this.evaluate(e[1], input, deeper(scope), path)) {
            for (const to of e[3] === null ? [null] : this.values(e[3], input, scope)) {
                for (const from of e[2] === null ? [null] : this.values(e[2], input, scope)) {
                    const key = new SliceKey(from, to);
                    yield [values.get(value, key), append(at, key)];
                }
            }
        }
    }

    *alternative(e, input, scope, path) {
        let found = false;
        try {
            for (const result of this.evaluate(e[1], input, deeper(scope), path)) {
                if (truthy(result[0])) {
                    found = true;
                    yield result;
                }
            }
        } catch (error) {
            if (!(error instanceof JqError)) {
                throw error;
            }
            // Errors on the left count as "no value".
            if (found) {
                return;
            }
        }
        if (!found) {
            yield* this.evaluate(e[2], input, scope, path);
        }
    }

    *attempt(e, input, scope, path) {
        const results = this.evaluate(e[1], input, deeper(scope), path);
        let error;
        for (;;) {
            // Only errors of the body are caught, not those raised by whoever consumes the results.
            let result;
            try {
                result = results.next();
            } catch (x) {
                if (!(x instanceof JqError)) {
                    throw x;
                }
                error = x;
                break;
            }
            if (result.done) {
                return;
            }
            yield result.value;
        }
        if (e[2] !== null) {
            yield* this.evaluate(e[2], error.value, scope, path === null ? null : []);
        }
    }

    *fold(e, input, scope, path) {
        for (let state of this.evaluate(e[3], input, deeper(scope), path)) {
            for (const item of this.values(e[1], input, scope)) {
                for (const bound of this.destructure(e[2], item, scope)) {
                    let next = [null, state[1]];
                    for (const result of this.evaluate(e[4], state[0], deeper(bound), state[1])) {
                        next = result;
                        if (e[0] === 'foreach' && e[5] === null) { // eslint-disable-line max-depth
                            yield result;
                        } else if (e[0] === 'foreach') {
                            yield* this.evaluate(e[5], result[0], bound, result[1]);
                        }
                    }
                    state = next;
                }
            }
            if (e[0] === 'reduce') {
                yield state;
            }
        }
    }

    *destructure(pattern, value, scope) {
        if (pattern[0] === 'var') {
            yield {...scope, vars: scope.vars.with(pattern[1], value)};
            return;
        }
        let scopes = [scope];
        for (const [i, item] of pattern[1].entries()) {
            const next = [];
            for (const current of scopes) {
                if (pattern[0] === 'array') {
                    next.push(...this.destructure(item, values.get(value, i), current));
                    continue;
                }
                for (const key of this.values(item[0], value, current)) {
                    const member = values.get(value, key);
                    let inner = current;
                    if (item[1] !== null) {
                        inner = {...current, vars: current.vars.with(item[1], member)};
                    }
                    next.push(...(item[2] === null ? [inner] : this.destructure(item[2], member, inner)));
                }
            }
            scopes = next;
        }
        yield* scopes;
    }

    *interpolate(parts, name, input, scope, count = parts.length) {
        if (!count) {
            yield '';
            return;
        }
        const last = parts[count - 1];
        const isText = typeof last === 'string';
        for (const value of isText ? [last] : this.values(last, input, scope)) {
            const text = isText ? last : values.format(name ?? 'text', value);
            for (const before of this.interpolate(parts, name, input, deeper(scope), count - 1)) {
                yield before + text;
            }
        }
    }

    *construct(items, index, input, scope, object) {
        if (index >= items.length) {
            yield object;
            return;
        }
        const [keynode, valuenode] = items[index];
        for (const key of this.values(keynode, input, scope)) {
            if (typeof key !== 'string') {
                throw new JqError('Object keys must be strings');
            }
            for (const value of this.values(valuenode, input, scope)) {
                yield* this.construct(items, index + 1, input, scope, values.set(object, key, guard(value)));
            }
        }
    }

    *update(e, input, scope) {
        const [, op, target, expression] = e;
        const paths = [];
        for (const [, path] of this.evaluate(target, input, deeper(scope), [])) {
            paths.push(path);
        }
        if (op === '|=') {
            let result = input;
            const deleted = [];
            for (const path of paths) {
                const replacement = this.values(expression, values.getPath(result, path), scope).next();
                if (replacement.done) {
                    deleted.push(path);
                } else {
                    result = values.setPath(result, path, replacement.value);
                }
            }
            yield deleted.length ? values.deletePaths(result, deleted) : result;
            return;
        }
        for (const value of this.values(expression, input, scope)) {
            let result = input;
            for (const path of paths) {
                let replacement = value;
                if (op !== '=') {
                    const old = values.getPath(result, path);
                    if (op === '//=') {
                        replacement = truthy(old) ? old : value;
                    } else {
                        replacement = values.binary(op[0], old, value);
                    }
                }
                result = values.setPath(result, path, replacement);
            }
            yield result;
        }
    }

    *call(e, input, scope, path) {
        const [, name, args] = e;
        const id = name + '/' + args.length;
        const fn = scope.functions.get(id);
        if (fn === undefined) {
            yield* this.builtin(id, args, input, scope, path);
            return;
        }
        if (fn[0] === 'closure') {
            yield* this.evaluate(fn[1], input, {...fn[2], depth: scope.depth ?? 0}, path);
            return;
        }
        const [, params, body] = fn[1];
        const inner = fn[0] === 'library' ? {vars: new Frame(null, new Map([['ENV', scope.vars.get('ENV')]])),
            functions: libraryFunctions()} : fn[2];
        // The function itself is visible in its body, so it can recurse.
        let scopes = [{vars: inner.vars, functions: inner.functions.with(id, fn), depth: scope.depth ?? 0}];
        for (const [i, param] of params.entries()) {
            const isvalue = param[0] === '$';
            const bare = isvalue ? param.slice(1) : param;
            const next = [];
            for (const current of scopes) {
                if (!isvalue) {
                    next.push({...current, functions: current.functions.with(bare + '/0', ['closure', args[i], scope])});
                    continue;
                }
                for (const value of this.values(args[i], input, scope)) {
                    next.push({...current, vars: current.vars.with(bare, value),
                        functions: current.functions.with(bare + '/0', ['closure', ['literal', value], scope])});
                }
            }
            scopes = next;
        }
        for (const current of scopes) {
            yield* this.evaluate(body, input, current, path);
        }
    }

    *builtin(id, args, input, scope, path) {
        switch (id) {
            case 'empty/0':
                return;
            case 'error/0':
                throw new JqError(input);
            case 'error/1':
                for (const value of this.values(args[0], input, scope)) {
                    throw new JqError(value);
                }
                return;
            case 'path/1':
                for (const [, at] of this.evaluate(args[0], input, deeper(scope), [])) {
                    yield [at, path === null ? null : this.noPath(['call'], at)];
                }
                return;
            case 'getpath/1':
                for (const keys of this.values(args[0], input, scope)) {
                    if (!Array.isArray(keys)) {
                        throw new JqError('Path must be specified as an array');
                    }
                    yield [values.getPath(input, keys), path === null ? null : [...path, ...keys]];
                }
                return;
            case 'limit/2':
                for (const wanted of this.values(args[0], input, scope)) {
                    let count = resultCount(wanted);
                    if (count <= 0) {
                        continue;
                    }
                    for (const result of this.evaluate(args[1], input, deeper(scope), path)) {
                        yield result;
                        if (--count <= 0) {
                            break;
                        }
                    }
                }
                return;
        }
        for (const value of this.builtinValues(id, args, input, scope)) {
            yield [value, path === null ? null : this.noPath(['call'], value)];
        }
    }

    *builtinValues(id, args, input, scope) {
        switch (id) {
            case 'input/0': {
                if (!this.inputs.valid()) {
                    throw new JqError('No more inputs');
                }
                const value = this.inputs.current();
                this.inputs.next();
                yield value;
                return;
            }
            case 'halt/0':
                throw new ShellError('', HALT);
            case 'halt_error/0':
                this.cmd.emit(2, typeof input === 'string' ? input : encode(input) + '\n');
                throw new ShellError('', HALT + 5);
            case 'inputs/0':
                yield* this.remainingInputs();
                return;
            case 'debug/0':
                this.cmd.emit(2, '["DEBUG:",' + encode(input) + ']\n');
                yield input;
                return;
            case '_sort_by/1':
            case '_group_by/1':
                yield this.sortBy(id === '_group_by/1', args[0], input, scope);
                return;
            case 'sub/3':
                for (const flags of this.values(args[2], input, scope)) {
                    for (const pattern of this.values(args[0], input, scope)) {
                        yield this.substitute(pattern, args[1], values.strval(flags), input, scope);
                    }
                }
                return;
            case 'range/3':
                for (const [from, to, step] of this.arguments(args, args.length, input, scope)) {
                    checkBounds([from, to, step]);
                    for (let i = from; step > 0 ? i < to : (step < 0 && i > to); i += step) {
                        this.cmd.pulse();
                        yield i;
                    }
                }
                return;
        }
        if (!values.hasFunction(id)) {
            throw new ShellError('error: ' + id + ' is not defined', 3);
        }
        for (const list of this.arguments(args, args.length, input, scope)) {
            yield* values.call(id, input, list);
        }
    }

    *arguments(args, count, input, scope) {
        if (!count) {
            yield [];
            return;
        }
        for (const value of this.values(args[count - 1], input, scope)) {
            for (const before of this.arguments(args, count - 1, input, scope)) {
                yield [...before, value];
            }
        }
    }

    sortBy(group, key, input, scope) {
        if (!Array.isArray(input)) {
            throw new JqError(describe(input) + ' cannot be sorted, as it is not an array');
        }
        const items = input.map((item) => [first(this.values(key, item, scope)), item]);
        items.sort((a, b) => {
            this.cmd.pulse();
            return compare(a[0], b[0]);
        });
        if (!group) {
            return items.map(([, item]) => item);
        }
        const groups = [];
        items.forEach(([value, item], i) => {
            if (i > 0 && compare(items[i - 1][0], value) === 0) {
                groups[groups.length - 1].push(item);
            } else {
                groups.push([guard(item)]);
            }
        });
        return groups;
    }

    substitute(pattern, replacement, flags, input, scope) {
        let out = '';
        let last = 0;
        const spans = [];
        const matches = values.matches(input, pattern, flags, spans);
        const text = fromBytes(validUtf8(input));
        for (const [i, match] of matches.entries()) {
            const captures = new Map();
            for (const capture of match.get('captures')) {
                if (capture.get('name') !== null) {
                    captures.set(capture.get('name'), capture.get('string'));
                }
            }
            const result = first(this.values(replacement, captures, scope));
            if (typeof result !== 'string') {
                throw new JqError(describe(captures) + ' cannot be added to a string');
            }
            const [start, end] = spans[i];
            out += toBytes(text.slice(last, start)) + result;
            last = end;
            if (out.length > MAX_OUTPUT) {
                throw new LimitError('output limit reached');
            }
        }
        return out + toBytes(text.slice(last));
    }
}

/**
 * Leaves the enclosing label of a jq program.
 */
class Break {
    /**
     * Create a jump.
     *
     * @param {object} label Identity of the label.
     */
    constructor(label) {
        this.label = label;
    }
}

/**
 * Run the utility.
 *
 * @param {object} cmd
 */
export const run = (cmd) => {
    const previous = setRunning(cmd);
    try {
        new Jq(cmd).execute();
    } finally {
        setRunning(previous);
    }
};
