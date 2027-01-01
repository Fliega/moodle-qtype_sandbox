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
 * The workbench of a question: runs the answer in the browser sandbox and shows results, plans and files.
 *
 * @module     qtype_sandbox/student_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';
import Pending from 'core/pending';
import {EngineError, SqlEngine} from 'qtype_sandbox/sql_engine';
import {enhance} from 'qtype_sandbox/sql_editor';
import {grid} from 'qtype_sandbox/result_grid';
import ShellSession from 'qtype_sandbox/shell_session';
import Terminal from 'qtype_sandbox/terminal';

const MAX_HISTORY = 20;
const KEYS = ['uirun', 'uireset', 'uiplan', 'uiresults', 'uimessages', 'uihistory', 'uihistoryempty', 'uiuse', 'uirowschanged',
    'uirowstruncated', 'uinorows', 'uistatementran', 'uiloading', 'uiunavailable', 'uiterminal', 'uiterminalinput',
    'uirunanswer', 'uiaddtoanswer', 'uiscratch', 'uinoplan', 'uiready', 'uifiles', 'uirowcount', 'uirowone', 'uisortby',
    'uiduration', 'uistartagain', 'runtimeout', 'runempty',
    'runsqlite', 'runsqlitestatement', 'runstatement', 'runfunction', 'runreadonly', 'runrecursive'];

const element = (tag, className = '', text = '') => {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text) {
        node.textContent = text;
    }
    return node;
};

const button = (label, onClick, primary = false) => {
    const node = element('button', 'btn btn-sm ' + (primary ? 'btn-primary' : 'btn-outline-secondary'), label);
    node.type = 'button';
    node.addEventListener('click', onClick);
    return node;
};

/**
 * Workbench controller.
 */
class Workbench {
    /**
     * Create the controller.
     *
     * @param {HTMLElement} root
     * @param {object} config
     * @param {object} str Language strings by key.
     */
    constructor(root, config, str) {
        this.root = root;
        this.config = config;
        this.str = str;
        this.issql = config.mode.startsWith('sql_');
        this.answer = root.querySelector('textarea.qsb-code');
        this.explorer = root.querySelector('[data-region="qsb-explorer"]');
        this.history = [];
        this.panel = element('div', 'qsb-sandbox');
        this.toolbar = element('div', 'qsb-toolbar');
        this.status = element('div', 'qsb-status visually-hidden');
        this.status.setAttribute('role', 'status');
        this.body = element('div', 'qsb-panel');
        this.panel.append(this.toolbar, this.body, this.status);
        root.querySelector('[data-region="qsb-editor"]').after(this.panel);
        if (this.issql) {
            this.buildSql();
        } else {
            this.buildShell();
        }
    }

    announce(text) {
        this.status.textContent = text;
    }

    source() {
        return this.scratch ?? this.answer;
    }

    buildSql() {
        const str = this.str;
        this.engine = new SqlEngine(this.config, this.config.mode === 'sql_query');
        if (this.config.value) {
            this.scratch = element('textarea', 'form-control qsb-code');
            this.scratch.rows = 6;
            this.scratch.spellcheck = false;
            this.scratch.setAttribute('aria-label', str.uiscratch);
            const label = element('label', 'form-label', str.uiscratch);
            this.body.before(label, this.scratch);
            this.editor = enhance(this.scratch, () => this.runSql(false), true);
        } else if (!this.answer.readOnly) {
            this.editor = enhance(this.answer, () => this.runSql(false), true);
        }
        this.toolbar.append(button(str.uirun, () => this.runSql(false), true));
        if (this.config.queryplan) {
            this.toolbar.append(button(str.uiplan, () => this.runSql(true)));
        }
        this.toolbar.append(button(str.uireset, () => this.resetSql()));
        this.historyButton = button(str.uihistory, () => this.toggleHistory());
        this.historyButton.setAttribute('aria-expanded', 'false');
        this.toolbar.append(this.historyButton);
        this.drawer = element('div', 'qsb-history');
        this.drawer.hidden = true;
        this.results = element('div', 'qsb-results');
        this.results.setAttribute('aria-live', 'polite');
        this.body.append(this.drawer, this.results);
        if (this.editor) {
            // The editor completes table and column names. The engine starts on first focus, not with the page.
            this.source().addEventListener('focus', () => {
                const pending = new Pending('qtype_sandbox/schema');
                this.engine.schema().then((tables) => this.editor.setSchema(tables)).catch(() => null)
                    .finally(() => pending.resolve());
            }, {once: true});
        }
    }

    buildShell() {
        const str = this.str;
        this.session = new ShellSession(this.config);
        this.terminal = new Terminal(this.body, this.session, {input: str.uiterminalinput}, () => this.refreshFiles());
        this.toolbar.append(button(str.uireset, () => {
            this.terminal.reset();
            this.refreshFiles();
            this.announce(str.uiready);
        }));
        if (!this.config.value && !this.answer.readOnly) {
            this.toolbar.prepend(button(str.uirunanswer, () => this.runAnswer(), true));
            this.toolbar.append(button(str.uiaddtoanswer, () => this.addToAnswer()));
            enhance(this.answer, () => this.runAnswer(), false);
        }
    }

    runAnswer() {
        this.terminal.reset();
        this.terminal.submit(this.answer.value.replace(/\s+$/, ''));
    }

    addToAnswer() {
        const last = this.terminal.history[this.terminal.history.length - 1];
        if (last === undefined) {
            return;
        }
        const text = this.answer.value;
        this.replaceText(this.answer, text + (text === '' || text.endsWith('\n') ? '' : '\n') + last + '\n');
    }

    /**
     * Put a text into an editor as if the student had typed it.
     *
     * @param {HTMLTextAreaElement} editor
     * @param {string} text
     */
    replaceText(editor, text) {
        editor.value = text;
        editor.dispatchEvent(new Event('input'));
        editor.dispatchEvent(new Event('change', {bubbles: true}));
        // The quiz saves by itself after the change of an input. It does not listen to the change of a textarea.
        const input = this.root.closest('.que')?.querySelector('input[name$=":sequencecheck"]');
        input?.dispatchEvent(new Event('change', {bubbles: true}));
    }

    refreshFiles() {
        if (!this.config.explorer || !this.explorer) {
            return;
        }
        const pre = element('pre', 'qsb-output qsb-files', this.session.listing());
        pre.setAttribute('aria-label', this.str.uifiles);
        this.explorer.querySelector('summary').after(pre);
        [...this.explorer.children].filter((node) => node.tagName !== 'SUMMARY' && node !== pre).forEach((node) => node.remove());
    }

    message(error) {
        const str = this.str;
        if (!(error instanceof EngineError)) {
            return String(error.message || error);
        }
        const detail = error.detail;
        switch (error.reason) {
            case 'timeout': return str.runtimeout + (this.config.mode === 'sql_dml' ? ' ' + str.uistartagain : '');
            case 'empty': return str.runempty;
            case 'unavailable': return str.uiunavailable;
            case 'readonly': return str.runreadonly;
            case 'recursive': return str.runrecursive;
            case 'function': return str.runfunction.replace('{$a->detail}', () => detail);
            case 'statement': return str.runstatement.replace('{$a->detail}', () => detail);
        }
        if (error.statement) {
            return str.runsqlitestatement.replace('{$a->statement}', error.statement).replace('{$a->detail}', () => detail);
        }
        return str.runsqlite.replace('{$a->detail}', () => detail);
    }

    async runSql(plan) {
        const pending = new Pending('qtype_sandbox/run');
        const editor = this.source();
        const selected = editor.value.slice(editor.selectionStart, editor.selectionEnd);
        const sql = selected.trim() !== '' ? selected : editor.value;
        this.results.replaceChildren(element('p', 'text-body-secondary', this.str.uiloading));
        try {
            const started = performance.now();
            const results = await this.engine.run(sql, plan);
            const duration = Math.round(performance.now() - started);
            this.remember(sql);
            this.show(results, plan, duration);
            await this.refreshSchema();
        } catch (e) {
            const alert = element('div', 'alert alert-danger qsb-error', this.message(e));
            alert.setAttribute('role', 'alert');
            this.results.replaceChildren(alert);
        } finally {
            pending.resolve();
        }
    }

    show(results, plan, duration) {
        const str = this.str;
        const timer = element('span', 'qsb-tag qsb-timer', str.uiduration.replace('{$a}', duration));
        const out = [element('div', 'qsb-resultbar')];
        out[0].append(timer);
        const messages = element('ul', 'qsb-messages list-unstyled');
        results.forEach((result, i) => {
            if (result.columns.length) {
                if (plan) {
                    const depth = new Map();
                    const lines = result.rows.map(([node, parent, , detail]) => {
                        const level = (depth.get(parent) ?? -1) + 1;
                        depth.set(node, level);
                        return '  '.repeat(level) + detail;
                    });
                    out.push(element('pre', 'qsb-output qsb-plan', lines.join('\n')));
                    return;
                }
                out.push(grid(result.columns, result.rows, str));
                if (result.truncated) {
                    out.push(element('p', 'text-body-secondary small', str.uirowstruncated.replace('{$a}', this.config.rows)));
                } else if (!result.rows.length) {
                    out.push(element('p', 'text-body-secondary small', str.uinorows));
                }
            } else {
                messages.append(element('li', '', str.uistatementran.replace('{$a}', i + 1) + ' '
                    + str.uirowschanged.replace('{$a}', result.changes)));
            }
        });
        if (plan && out.length === 1) {
            out.push(element('p', 'text-body-secondary', str.uinoplan));
        }
        if (messages.childNodes.length) {
            out.push(messages);
        }
        // The run time joins the row count of the first grid, so both sit on one line.
        const bar = out.find((node) => node.classList.contains('qsb-grid'))?.querySelector('.qsb-resultbar');
        if (bar) {
            bar.prepend(timer);
            out.shift();
        }
        this.results.replaceChildren(...out);
        this.announce(plan ? str.uiplan : str.uiresults);
    }

    async refreshSchema() {
        if ((!this.config.explorer || !this.explorer) && !this.editor) {
            return;
        }
        const tables = await this.engine.schema();
        this.editor?.setSchema(tables);
        if (!this.config.explorer || !this.explorer) {
            return;
        }
        const list = element('div', 'qsb-schema');
        tables.forEach((table) => {
            const details = element('details', 'qsb-schema-table');
            const summary = element('summary', '', table.name + ' ');
            summary.append(element('span', 'qsb-tag', this.str.uirowcount.replace('{$a}', table.count)));
            details.append(summary);
            const columns = element('ul', 'qsb-columns list-unstyled small');
            table.columns.forEach((column) => columns.append(element('li', column.pk ? 'fw-bold' : '',
                column.name + (column.type ? ' ' + column.type : ''))));
            details.append(columns, grid(table.columns.map((column) => column.name), table.rows, this.str, false));
            list.append(details);
        });
        [...this.explorer.children].filter((node) => node.tagName !== 'SUMMARY').forEach((node) => node.remove());
        this.explorer.append(list);
    }

    async resetSql() {
        const pending = new Pending('qtype_sandbox/reset');
        try {
            await this.engine.reset();
            this.results.replaceChildren();
            this.announce(this.str.uiready);
            await this.refreshSchema();
        } catch (e) {
            this.results.replaceChildren(element('div', 'alert alert-danger', this.message(e)));
        } finally {
            pending.resolve();
        }
    }

    remember(sql) {
        this.history = [sql, ...this.history.filter((item) => item !== sql)].slice(0, MAX_HISTORY);
        this.renderHistory();
    }

    toggleHistory() {
        this.drawer.hidden = !this.drawer.hidden;
        this.historyButton.setAttribute('aria-expanded', String(!this.drawer.hidden));
        this.renderHistory();
    }

    renderHistory() {
        if (this.drawer.hidden) {
            return;
        }
        if (!this.history.length) {
            this.drawer.replaceChildren(element('p', 'text-body-secondary small', this.str.uihistoryempty));
            return;
        }
        const list = element('ol', 'qsb-history-list');
        this.history.forEach((sql) => {
            const item = element('li');
            item.append(element('pre', 'qsb-code', sql), button(this.str.uiuse, () => {
                const editor = this.source();
                this.replaceText(editor, sql);
                editor.focus();
            }));
            list.append(item);
        });
        this.drawer.replaceChildren(list);
    }
}

/**
 * Start the workbench of a question.
 *
 * @param {string} id Id of the answer field.
 */
export const init = async(id) => {
    const root = document.getElementById(id + '-workbench');
    const script = root?.querySelector('script[data-region="qsb-config"]');
    if (!script || root.dataset.qsbReady) {
        return;
    }
    root.dataset.qsbReady = '1';
    const pending = new Pending('qtype_sandbox/init');
    try {
        const config = JSON.parse(script.textContent);
        const values = await getStrings(KEYS.map((key) => ({key, component: 'qtype_sandbox'})));
        const str = Object.fromEntries(KEYS.map((key, i) => [key, values[i]]));
        new Workbench(root, config, str);
    } finally {
        pending.resolve();
    }
};
