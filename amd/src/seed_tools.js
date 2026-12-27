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
 * Helpers of the seed tools in the question form: CSV to SQL, table names from file names and file entries of a shell seed.
 *
 * Kept free of Moodle modules, so the same code runs in the browser and in the Node checks of tests/js.
 *
 * @module     qtype_sandbox/seed_tools
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** Largest file the seed tools read, in bytes. */
export const MAX_UPLOAD = 1048576;

/**
 * Split CSV text into rows (RFC 4180, with comma, semicolon or tab found from the header).
 *
 * @param {string} text
 * @returns {string[][]}
 */
export const parseCsv = (text) => {
    const header = text.split('\n', 1)[0];
    const separator = [',', ';', '\t'].reduce((best, c) => (header.split(c).length > header.split(best).length ? c : best), ',');
    const rows = [];
    let row = [];
    let value = '';
    let quoted = false;
    for (let i = 0; i < text.length; i++) {
        const c = text[i];
        if (quoted) {
            if (c === '"' && text[i + 1] === '"') {
                value += '"';
                i++;
            } else if (c === '"') {
                quoted = false;
            } else {
                value += c;
            }
        } else if (c === '"' && value === '') {
            quoted = true;
        } else if (c === separator) {
            row.push(value);
            value = '';
        } else if (c === '\n' || c === '\r') {
            if (c === '\r' && text[i + 1] === '\n') {
                i++;
            }
            row.push(value);
            rows.push(row);
            row = [];
            value = '';
        } else {
            value += c;
        }
    }
    if (value !== '' || row.length) {
        row.push(value);
        rows.push(row);
    }
    return rows.filter((cells) => cells.some((cellvalue) => cellvalue !== ''));
};

const identifier = (name) => '"' + name.replace(/"/g, '""') + '"';

/**
 * Whether a number would lose digits: a leading zero as in a postal code, or a whole number too long for SQLite.
 *
 * @param {string} value
 * @returns {boolean}
 */
const isCode = (value) => /^-?(0\d|\d{19})/.test(value);

/**
 * CREATE TABLE and INSERT statements for CSV text; columns whose values are all numbers become INTEGER or REAL.
 *
 * @param {string} table
 * @param {string} text
 * @returns {string}
 */
export const csvToSql = (table, text) => {
    const [header, ...rows] = parseCsv(text);
    if (!header) {
        return '';
    }
    const types = header.map((name, i) => {
        const values = rows.map((row) => row[i] ?? '').filter((v) => v !== '');
        if (values.some(isCode)) {
            return 'TEXT';
        }
        if (values.length && values.every((v) => /^-?\d+$/.test(v))) {
            return 'INTEGER';
        }
        if (values.length && values.every((v) => /^-?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/.test(v))) {
            return 'REAL';
        }
        return 'TEXT';
    });
    const literal = (v, i) => {
        if (v === '') {
            return 'NULL';
        }
        return types[i] === 'TEXT' ? "'" + v.replace(/'/g, "''") + "'" : v;
    };
    const lines = ['CREATE TABLE ' + identifier(table) + ' (' + header.map((name, i) => identifier(name.trim()) + ' '
        + types[i]).join(', ') + ');'];
    rows.forEach((row) => lines.push('INSERT INTO ' + identifier(table) + ' VALUES (' + header.map((name, i) =>
        literal(row[i] ?? '', i)).join(', ') + ');'));
    return lines.join('\n') + '\n';
};

/**
 * Table name for an uploaded file: its base name, reduced to letters, digits and underscores.
 *
 * @param {string} filename
 * @returns {string}
 */
export const tableName = (filename) => {
    const base = filename.replace(/^.*[\\/]/, '').replace(/\.[^.]*$/, '');
    const name = base.replace(/[^A-Za-z0-9_]+/g, '_').replace(/^_+|_+$/g, '');
    if (name === '') {
        return 'data';
    }
    return /^\d/.test(name) ? 't_' + name : name;
};

/**
 * Seed text for an uploaded file: SQL as it is, CSV and TSV as CREATE TABLE and INSERT statements.
 *
 * @param {string} filename
 * @param {string} text
 * @returns {string}
 */
export const seedFromUpload = (filename, text) => {
    if (/\.(csv|tsv)$/i.test(filename)) {
        return csvToSql(tableName(filename), text);
    }
    return text.endsWith('\n') || text === '' ? text : text + '\n';
};

const OWNER = /^[A-Za-z_][A-Za-z0-9_.-]{0,31}(:[A-Za-z_][A-Za-z0-9_.-]{0,31})?$/;

/**
 * Check the fields of a file entry before it goes into a shell seed.
 *
 * @param {object} entry {path, mode, owner, dir}
 * @returns {string} Key of the problem ('path', 'mode' or 'owner'), or '' when the entry is fine.
 */
export const entryProblem = (entry) => {
    const path = entry.path.trim();
    if (path === '' || path === '/' || (!entry.dir && path.endsWith('/'))) {
        return 'path';
    }
    if (entry.mode.trim() !== '' && !/^[0-7]{3,4}$/.test(entry.mode.trim())) {
        return 'mode';
    }
    if (entry.owner.trim() !== '' && !OWNER.test(entry.owner.trim())) {
        return 'owner';
    }
    return '';
};

/**
 * Add a file or folder to a shell seed, replacing an entry with the same path.
 *
 * Mode and owner are only written when they differ from what the sandbox gives an entry without them.
 *
 * @param {object} seed The seed object; it is not changed.
 * @param {object} entry {path, content, mode, owner, dir}
 * @returns {object} The new seed.
 */
export const addFileEntry = (seed, entry) => {
    const path = entry.path.trim().replace(/(.)\/+$/, '$1');
    const files = Array.isArray(seed.files) ? seed.files.filter((item) => item?.path !== path) : [];
    const item = {path};
    const mode = entry.mode.trim();
    if (entry.dir) {
        item.type = 'dir';
        if (mode !== '' && mode !== '0755' && mode !== '755') {
            item.mode = mode;
        }
    } else {
        item.content = entry.content;
        if (mode !== '' && mode !== '0644' && mode !== '644') {
            item.mode = mode;
        }
    }
    if (entry.owner.trim() !== '') {
        item.owner = entry.owner.trim();
    }
    return {...seed, files: [...files, item]};
};
