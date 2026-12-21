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
 * Statement splitting and the static SQL guard of the browser engine.
 *
 * @module     qtype_sandbox/sql_guard
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const LEADING_WORDS = 8;
const TOKEN = new RegExp([
    '(\\s+|--[^\\n]*|/\\*(?:[^*]|\\*(?!/))*(?:\\*/|$))',
    '([A-Za-z_\\u0080-\\uffff][A-Za-z0-9_$\\u0080-\\uffff]*)',
    "('(?:[^']|'')*(?:'|$))",
    '("(?:[^"]|"")*(?:"|$)|`(?:[^`]|``)*(?:`|$)|\\[[^\\]]*(?:\\]|$))',
    '(0[xX][0-9A-Fa-f]+|(?:\\d+(?:\\.\\d*)?|\\.\\d+)(?:[eE][+-]?\\d+)?)',
    '(<>|<=|>=|!=|==|\\|\\||->>|->|<<|>>|[^])',
].join('|'), 'y');
const TYPES = [null, 'word', 'string', 'quoted', 'number', 'operator'];

const READ = ['SELECT', 'WITH', 'VALUES'];
const WRITE = ['INSERT', 'REPLACE', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'BEGIN', 'COMMIT', 'END', 'ROLLBACK',
    'SAVEPOINT', 'RELEASE', 'REINDEX', 'ANALYZE'];
const FORBIDDEN = ['ATTACH', 'DETACH', 'VACUUM', 'PRAGMA'];
const EXPLAINABLE = ['SELECT', 'WITH', 'VALUES', 'INSERT', 'REPLACE', 'UPDATE', 'DELETE'];
const READ_PRAGMAS = ['table_info', 'table_xinfo', 'table_list', 'index_list', 'index_info', 'index_xinfo', 'foreign_key_list',
    'foreign_key_check'];
const SEED_PRAGMAS = ['foreign_keys', 'defer_foreign_keys', 'recursive_triggers', 'case_sensitive_like', 'user_version',
    'application_id', 'encoding'];
const FORBIDDEN_FUNCTIONS = ['load_extension', 'randomblob', 'zeroblob', 'fts3_tokenizer'];

/**
 * A statement the sandbox does not run; reason and detail name the language string, as on the server.
 */
export class Blocked extends Error {
    /**
     * Create a refusal.
     *
     * @param {string} reason
     * @param {string} detail
     */
    constructor(reason, detail = '') {
        super(reason);
        this.reason = reason;
        this.detail = detail;
    }
}

/**
 * Tokens of SQL text as [type, text, offset], without white space and comments.
 *
 * @param {string} sql
 * @returns {Array[]}
 */
export const tokens = (sql) => {
    const list = [];
    let offset = 0;
    while (offset < sql.length) {
        TOKEN.lastIndex = offset;
        const m = TOKEN.exec(sql);
        const type = TYPES.find((name, i) => i > 0 && m[i] !== undefined);
        if (m[1] === undefined && type) {
            list.push([type, m[0], offset]);
        }
        offset += m[0].length;
    }
    return list;
};

/**
 * Words without a leading EXPLAIN or EXPLAIN QUERY PLAN.
 *
 * @param {string[]} words
 * @returns {string[]}
 */
export const withoutExplain = (words) => {
    if (words[0] !== 'EXPLAIN') {
        return words;
    }
    return words.slice(words[1] === 'QUERY' && words[2] === 'PLAN' ? 3 : 1);
};

const endsStatement = (words, recent) => {
    words = withoutExplain(words);
    if (words[0] !== 'CREATE') {
        return true;
    }
    const kind = ['TEMP', 'TEMPORARY'].includes(words[1]) ? words[2] : words[1];
    return kind !== 'TRIGGER' || recent === ';END';
};

/**
 * Split SQL text into statements, keeping trigger bodies whole.
 *
 * @param {string} sql
 * @returns {Array} [{sql, words}]
 */
export const split = (sql) => {
    const statements = [];
    let start = 0;
    let words = [];
    let leading = true;
    let recent = '';
    for (const [type, text, offset] of tokens(sql)) {
        if (text === ';' && endsStatement(words, recent)) {
            if (recent !== '') {
                statements.push({sql: sql.slice(start, offset).trim(), words});
            }
            start = offset + 1;
            words = [];
            leading = true;
            recent = '';
            continue;
        }
        leading = leading && type === 'word' && words.length < LEADING_WORDS;
        if (leading) {
            words.push(text.toUpperCase());
        }
        recent = (recent === ';' ? ';' : '') + text.toUpperCase();
    }
    if (recent !== '') {
        statements.push({sql: sql.slice(start).trim(), words});
    }
    return statements;
};

/**
 * Whether a statement may be run with EXPLAIN QUERY PLAN.
 *
 * @param {object} statement
 * @returns {boolean}
 */
export const isExplainable = (statement) => EXPLAINABLE.includes(statement.words[0] ?? '');

/**
 * The static checks of the server guard; SQLite's authorizer is not available in the browser, so the engine also sets
 * query_only for read-only tasks.
 */
export class Guard {
    /**
     * Create a guard.
     *
     * @param {boolean} readonly
     * @param {boolean} trusted Seeds and checks of the author.
     * @param {boolean} recursive
     */
    constructor(readonly, trusted, recursive) {
        this.readonly = readonly;
        this.trusted = trusted;
        this.recursive = recursive;
    }

    check(statement) {
        const words = withoutExplain(statement.words);
        const first = words[0] ?? '';
        if (first === 'CREATE' && words[1] === 'VIRTUAL') {
            throw new Blocked('statement', 'CREATE VIRTUAL TABLE');
        }
        if (FORBIDDEN.includes(first)) {
            if (first !== 'PRAGMA' || !this.allowedPragma(statement.sql)) {
                throw new Blocked('statement', first);
            }
            return;
        }
        this.checkNames(statement.sql);
        if (READ.includes(first)) {
            return;
        }
        if (!WRITE.includes(first)) {
            const token = first === '' ? (tokens(statement.sql)[0]?.[1] ?? '') : first;
            throw new Blocked('sqlite', 'near "' + token + '": syntax error');
        }
        if (this.readonly) {
            throw new Blocked('readonly', first);
        }
    }

    checkNames(sql) {
        for (const [type, text] of tokens(sql)) {
            if (type !== 'word' && type !== 'quoted') {
                continue;
            }
            const name = text.replace(/^["`[]+|["`\]]+$/g, '').toLowerCase();
            if (FORBIDDEN_FUNCTIONS.includes(name)) {
                throw new Blocked('function', name);
            }
            if (name.startsWith('pragma_') && !this.allowedPragmaName(name.slice(7))) {
                throw new Blocked('statement', 'PRAGMA');
            }
            if (name === 'recursive' && type === 'word' && !this.recursive) {
                throw new Blocked('recursive');
            }
        }
    }

    allowedPragma(sql) {
        const names = tokens(sql).filter(([type, text]) => type === 'word' && text.toLowerCase() !== 'main');
        return (names[0]?.[1] ?? '').toUpperCase() === 'PRAGMA' && this.allowedPragmaName((names[1]?.[1] ?? '').toLowerCase());
    }

    allowedPragmaName(name) {
        return this.trusted && (READ_PRAGMAS.includes(name) || (!this.readonly && SEED_PRAGMAS.includes(name)));
    }
}
