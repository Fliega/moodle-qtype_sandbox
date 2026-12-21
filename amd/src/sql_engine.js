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
 * SQLite in a web worker, with the server's static guard and time limit.
 *
 * @module     qtype_sandbox/sql_engine
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Config from 'core/config';
import {Blocked, Guard, isExplainable, split} from 'qtype_sandbox/sql_guard';

const PREVIEW_ROWS = 5;

/**
 * Error with the reason and detail of a language string, as the server reports it.
 */
export class EngineError extends Error {
    /**
     * Create an error.
     *
     * @param {string} reason timeout, unavailable, empty, sqlite, statement, function, readonly or recursive.
     * @param {string} detail
     * @param {number} statement Number of the statement, from 1.
     */
    constructor(reason, detail = '', statement = 0) {
        super(reason + (detail ? ': ' + detail : ''));
        this.reason = reason;
        this.detail = detail;
        this.statement = statement;
    }
}

/**
 * The browser SQL engine of one workbench.
 */
export default class SqlEngine {
    /**
     * Create an engine.
     *
     * @param {object} config The workbench configuration: seed, recursive, rows, timelimit.
     * @param {boolean} readonly Whether only queries may run.
     */
    constructor(config, readonly) {
        this.config = config;
        this.readonly = readonly;
        this.worker = null;
        this.pending = new Map();
        this.next = 1;
        this.opened = null;
    }

    url() {
        return Config.wwwroot + '/question/type/sandbox/js/sql_worker.js';
    }

    start() {
        if (this.opened === null) {
            this.worker = new Worker(this.url());
            this.worker.onmessage = (event) => {
                const {id, ok, result, error} = event.data;
                const handlers = this.pending.get(id);
                if (handlers) {
                    this.pending.delete(id);
                    handlers[ok ? 0 : 1](ok ? result : new EngineError('sqlite', error));
                }
            };
            this.worker.onerror = (event) => {
                event.preventDefault();
                this.stop(new EngineError('unavailable'));
            };
            this.opened = this.send({action: 'open', seed: this.config.seed || ''}, 0);
        }
        return this.opened;
    }

    stop(error) {
        if (this.worker) {
            this.worker.terminate();
        }
        this.worker = null;
        this.opened = null;
        for (const [, handlers] of this.pending) {
            handlers[1](error);
        }
        this.pending.clear();
    }

    send(message, timelimit) {
        const id = this.next++;
        return new Promise((resolve, reject) => {
            this.pending.set(id, [resolve, reject]);
            this.worker.postMessage({id, ...message});
            if (timelimit > 0) {
                setTimeout(() => {
                    if (this.pending.has(id)) {
                        // A runaway query cannot be interrupted, so the database starts again from the seed.
                        this.stop(new EngineError('timeout'));
                    }
                }, timelimit * 1000);
            }
        });
    }

    /**
     * Throw away all changes.
     *
     * @returns {Promise}
     */
    reset() {
        this.stop(new EngineError('reset'));
        return this.start();
    }

    /**
     * Run statements one after another.
     *
     * @param {string} sql
     * @param {boolean} plan Run EXPLAIN QUERY PLAN for the explainable ones instead.
     * @returns {Promise<Array>} One result per statement: {sql, columns, rows, truncated, changes}.
     */
    async run(sql, plan = false) {
        const statements = split(sql);
        if (!statements.length) {
            throw new EngineError('empty');
        }
        const guard = new Guard(this.readonly, false, Boolean(this.config.recursive));
        statements.forEach((statement, i) => {
            try {
                guard.check(statement);
            } catch (e) {
                if (e instanceof Blocked) {
                    throw new EngineError(e.reason, e.detail, statements.length > 1 ? i + 1 : 0);
                }
                throw e;
            }
        });
        await this.start();
        const results = [];
        for (const [i, statement] of statements.entries()) {
            if (plan && !isExplainable(statement)) {
                continue;
            }
            const text = plan ? 'EXPLAIN QUERY PLAN ' + statement.sql : statement.sql;
            try {
                const result = await this.send({action: 'exec', sql: text, readonly: this.readonly, rows: this.config.rows},
                    this.config.timelimit);
                results.push({sql: statement.sql, ...result});
            } catch (e) {
                if (e instanceof EngineError && e.reason === 'sqlite') {
                    throw new EngineError('sqlite', e.detail, statements.length > 1 ? i + 1 : 0);
                }
                throw e;
            }
        }
        return results;
    }

    /**
     * Tables and views with their columns, row counts and first rows.
     *
     * @returns {Promise<Array>}
     */
    async schema() {
        await this.start();
        return this.send({action: 'schema', preview: PREVIEW_ROWS}, this.config.timelimit);
    }
}
