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
 * Web worker that runs the bundled SQLite (sql.js) for the SQL workbench, so a slow query never blocks the page.
 *
 * Messages are {id, action, ...}; every answer is {id, ok, result} or {id, ok: false, error}. The page checks each
 * statement with the same static guard as the server before it is sent here, and ends the worker on a timeout.
 *
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* eslint-env worker */
/* global initSqlJs */

let db = null;
let ready = null;

const base = new URL('../thirdparty/sqljs/', self.location.href).href;

const load = async() => {
    try {
        if (ready === null) {
            importScripts(base + 'sql-wasm.js');
            ready = initSqlJs({locateFile: (file) => base + file});
        }
        return await ready;
    } catch (e) {
        throw Object.assign(new Error(String(e)), {unavailable: true});
    }
};

const value = (cell) => {
    if (cell instanceof Uint8Array) {
        return {blob: Array.from(cell, (b) => b.toString(16).padStart(2, '0')).join('')};
    }
    if (typeof cell === 'number' && !Number.isFinite(cell)) {
        return {infinity: cell > 0 ? '+' : '-'};
    }
    if (typeof cell === 'bigint' && Number.isSafeInteger(Number(cell))) {
        return Number(cell);
    }
    return cell;
};

const totalChanges = () => db.exec('SELECT total_changes()')[0].values[0][0];

const run = (sql, limit) => {
    const before = totalChanges();
    const stmt = db.prepare(sql);
    try {
        const columns = stmt.getColumnNames();
        const rows = [];
        let truncated = false;
        while (stmt.step()) {
            if (rows.length >= limit) {
                truncated = true;
                break;
            }
            // Large whole numbers would lose their last digits as a Number.
            rows.push(stmt.get(null, {useBigInt: true}).map(value));
        }
        // SQLite keeps the number of the last INSERT, UPDATE or DELETE, also after a CREATE or DROP.
        const changes = columns.length || totalChanges() === before ? 0 : db.getRowsModified();
        return {columns, rows, truncated, changes};
    } finally {
        stmt.free();
    }
};

const schema = (preview) => {
    const tables = [];
    const list = db.exec("SELECT name, type FROM sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%' "
        + 'ORDER BY name');
    for (const [name, type] of list.length ? list[0].values : []) {
        const quoted = '"' + name.replace(/"/g, '""') + '"';
        const info = db.exec('PRAGMA table_info(' + quoted + ')');
        const columns = info.length ? info[0].values.map((row) => ({name: row[1], type: row[2], pk: row[5] > 0})) : [];
        const sample = run('SELECT * FROM ' + quoted, preview);
        const count = db.exec('SELECT COUNT(*) FROM ' + quoted);
        tables.push({name, type, columns, rows: sample.rows, count: count.length ? count[0].values[0][0] : 0});
    }
    return tables;
};

const actions = {
    open: async(message) => {
        const SQL = await load();
        if (db) {
            db.close();
        }
        db = new SQL.Database();
        db.exec('PRAGMA foreign_keys = ON');
        if (message.seed) {
            db.exec(message.seed);
        }
        return true;
    },
    exec: (message) => {
        db.exec('PRAGMA query_only = ' + (message.readonly ? 'ON' : 'OFF'));
        try {
            return run(message.sql, message.rows);
        } finally {
            db.exec('PRAGMA query_only = OFF');
        }
    },
    schema: (message) => schema(message.preview),
};

self.onmessage = async(event) => {
    const message = event.data;
    try {
        const result = await actions[message.action](message);
        self.postMessage({id: message.id, ok: true, result});
    } catch (e) {
        self.postMessage({id: message.id, ok: false, error: String(e && e.message ? e.message : e),
            unavailable: Boolean(e && e.unavailable)});
    }
};
