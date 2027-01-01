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
 * The workbench on the page of a quiz, with the real SQLite of the plugin.
 *
 * @module     qtype_sandbox/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
import {runInNewContext} from 'node:vm';
import {load, page, server, settle, stub, template, texts} from './kit/moodle.mjs';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));

/** What the tests can look at: the number of engines that were started, and those that run. */
export const engines = {started: 0, running: 0};

/**
 * The worker of js/sql_worker.js with the real SQLite of the plugin. It reaches its files as the server allows: see "server.state".
 * A statement with the word "forever" gets no answer, like a query without an end.
 */
class Worker {
    constructor() {
        engines.started++;
        engines.running++;
        this.isrunning = true;
        const scope = {
            // The Node.js build of the engine takes the path of a file, not an address.
            URL: class {
                constructor(...all) {
                    this.href = fileURLToPath(new URL(...all));
                }
            }, Uint8Array, BigInt, Number, console, setTimeout,
            location: {href: import.meta.url.replace('tests/js/sandbox.mjs', 'js/sql_worker.js')},
            importScripts: () => {
                if (server.state === 'refused') {
                    throw new Error("Failed to execute 'importScripts' on 'WorkerGlobalScope': The script failed to load.");
                }
                scope.initSqlJs = server.state === 'hanging' ? () => new Promise(() => undefined) : createRequire(import.meta.url)('../../thirdparty/sqljs/sql-wasm.js');
            },
            postMessage: (data) => this.isrunning && this.onmessage({data: structuredClone(data)}),
        };
        scope.self = scope;
        runInNewContext(readFileSync(ROOT + 'js/sql_worker.js', 'utf8'), scope);
        this.scope = scope;
        this.queue = Promise.resolve();
    }
    postMessage(data) {
        const copy = structuredClone(data);
        this.queue = this.queue.then(() => {
            if (!this.isrunning || /forever/.test(copy.sql)) {
                return new Promise(() => undefined);
            }
            return this.scope.onmessage({data: copy});
        });
    }
    terminate() {
        engines.running -= Number(this.isrunning);
        this.isrunning = false;
    }
}

/** Waits until something is true, for the engine that needs real time to load. */
export const until = async(check, what = String(check)) => {
    for (let i = 0; i < 400; i++) {
        await settle(2);
        if (check()) {
            return;
        }
        await new Promise((resolve) => {
            setTimeout(resolve, 5);
        });
    }
    throw new Error('This never happened: ' + what);
};

/** A page without the texts that the modules fill in by themselves: they ask for them with the placeholders. */
export const open = (html) => {
    page(html);
    Object.assign(engines, {started: 0, running: 0});
    Object.defineProperty(globalThis, 'Worker', {configurable: true, writable: true, value: Worker});
    // Fields with the same name, such as a checkbox and the hidden field in front of it.
    Object.defineProperty(globalThis, 'RadioNodeList', {configurable: true, writable: true, value: Array});
    for (const [name, get] of Object.entries({tHead: (table) => table.querySelector('thead'), tBodies: (table) => table.querySelectorAll('tbody')})) {
        Object.defineProperty(Element.prototype, name, {configurable: true, get() {
            return get(this);
        }});
    }
    stub('core/str', {getStrings: async(list) => list.map(({key}) => {
        if (!(key in texts)) {
            throw new Error(`The language file has no text "${key}"`);
        }
        return texts[key];
    })});
};

const control = (root) => {
    const region = (name) => root.querySelector(name);
    return {
        root,
        answer: root.querySelector('textarea[name]'),
        press: (label) => [...root.querySelectorAll('.qsb-toolbar button')].find((button) => button.textContent === label).click(),
        get results() {
            return region('.qsb-results');
        },
        get terminal() {
            return region('.qsb-terminal-input');
        },
        get output() {
            return region('.qsb-terminal-output').textContent;
        },
        /** Cells of the result table, row by row. */
        cells: () => [...region('.qsb-results').querySelectorAll('tbody tr')].map((row) => [...row.querySelectorAll('td')].map((cell) => cell.textContent)),
        /** Runs the SQL in the answer field and waits for the end. */
        async run(sql) {
            this.answer.value = sql;
            this.press('Run');
            await until(() => region('.qsb-results').textContent !== texts.uiloading, 'an answer to ' + sql);
            await settle();
        },
    };
};

/** Opens the workbenches of one page, one for each list of settings. */
export const workbenches = async(...list) => {
    const configs = list.map((config) => ({mode: 'sql_query', value: false, seed: '', recursive: false, sudo: false, queryplan: true, explorer: true, rows: 500, timelimit: 5, ...config}));
    open(`<form id="responseform">${configs.map((config, i) => `<div class="que"><input type="hidden" name="q1:${i + 1}_:sequencecheck" value="1">${template('workbench', {
        id: `qsb-${i + 1}`, inputname: `q1:${i + 1}_answer`, answer: '', readonly: false, rows: 12, label: 'Answer', mode: config.mode, theme: 'auto', hasrequirements: false, explorerlabel: 'Tables',
        explorer: {hastables: false, tables: [], hasfiles: false, files: [], empty: true, more: ''}, config: JSON.stringify(config),
    })}</div>`).join('')}</form>`);
    const {init} = await load('student_sandbox');
    // A browser drops the line break at the start of a text area.
    document.querySelectorAll('textarea').forEach((area) => {
        area.value = area.value.replace(/^\n/, '');
    });
    await Promise.all(configs.map((config, i) => init(`qsb-${i + 1}`)));
    const shown = configs.map((config, i) => control(document.getElementById(`qsb-${i + 1}-workbench`)));
    return shown.length === 1 ? shown[0] : shown;
};
