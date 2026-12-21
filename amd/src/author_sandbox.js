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
 * Tools of the question form: try the reference solution on all datasets, import CSV, and build files of a seed.
 *
 * @module     qtype_sandbox/author_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import Pending from 'core/pending';
import {getStrings} from 'core/str';

const KEYS = ['uichecking', 'uicheckfailed', 'uiimportcsv', 'uitablename', 'uicsv', 'uiaddtoseed', 'uiaddfile', 'uipath',
    'uicontent', 'uimode', 'uiseedinvalid', 'uicancel'];
const COMPARISON = ['strictcolumnnames', 'strictroworder', 'ignoreextracolumns', 'floattolerance', 'partialcredit',
    'stdoutmode', 'cliresponse', 'allowrecursive', 'allowsudo', 'planprobe'];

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

const field = (form, name) => form.elements.namedItem(name);

const valueOf = (form, name) => {
    const node = field(form, name);
    if (!node) {
        return '';
    }
    if (node instanceof RadioNodeList) {
        // Advanced checkboxes are a hidden field followed by the checkbox of the same name.
        const box = [...node].find((item) => item.type === 'checkbox');
        return box ? String(Number(box.checked)) : node.value;
    }
    return node.type === 'checkbox' ? String(Number(node.checked)) : node.value;
};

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

const append = (textarea, text) => {
    const current = textarea.value;
    textarea.value = current + (current === '' || current.endsWith('\n') ? '' : '\n') + text;
    textarea.dispatchEvent(new Event('change', {bubbles: true}));
};

/**
 * Form controller.
 */
class AuthorTools {
    /**
     * Create the controller.
     *
     * @param {HTMLFormElement} form
     * @param {number} contextid
     * @param {object} str
     */
    constructor(form, contextid, str) {
        this.form = form;
        this.contextid = contextid;
        this.str = str;
        const check = field(form, 'checkreference');
        if (check) {
            check.addEventListener('click', (event) => {
                event.preventDefault();
                this.check();
            });
        }
        form.querySelectorAll('textarea[name^="datasetseed["]').forEach((textarea) => this.addSeedTools(textarea));
    }

    issql() {
        return valueOf(this.form, 'sandboxmode').startsWith('sql_');
    }

    datasets() {
        const list = [];
        for (let i = 0; field(this.form, 'datasetseed[' + i + ']'); i++) {
            list.push({
                name: valueOf(this.form, 'datasetname[' + i + ']'),
                seed: valueOf(this.form, 'datasetseed[' + i + ']'),
                'extends': i === 0 || valueOf(this.form, 'datasetextends[' + i + ']') !== '0',
                expected: valueOf(this.form, 'datasetexpected[' + i + ']'),
                assertions: valueOf(this.form, 'datasetassertions[' + i + ']'),
            });
        }
        return list;
    }

    rules() {
        const list = [];
        for (let i = 0; field(this.form, 'rulepattern[' + i + ']'); i++) {
            const pattern = valueOf(this.form, 'rulepattern[' + i + ']');
            if (pattern.trim() !== '') {
                list.push({type: valueOf(this.form, 'ruletype[' + i + ']'), pattern,
                    isregex: valueOf(this.form, 'ruleisregex[' + i + ']') === '1'});
            }
        }
        return list;
    }

    comparison() {
        const values = {};
        COMPARISON.forEach((name) => {
            if (field(this.form, name)) {
                values[name] = valueOf(this.form, name);
            }
        });
        return JSON.stringify(values);
    }

    target() {
        const item = this.form.querySelector('#fitem_id_referencepreview');
        return item?.querySelector('.felement, [data-fieldtype="static"]') ?? item;
    }

    async check() {
        const target = this.target();
        if (!target) {
            return;
        }
        const pending = new Pending('qtype_sandbox/check');
        target.replaceChildren(element('p', 'text-body-secondary', this.str.uichecking));
        target.setAttribute('aria-busy', 'true');
        try {
            const [result] = await Promise.all(Ajax.call([{methodname: 'qtype_sandbox_run_reference', args: {
                contextid: this.contextid,
                sandboxmode: valueOf(this.form, 'sandboxmode'),
                referencesolution: valueOf(this.form, 'referencesolution'),
                variables: valueOf(this.form, 'variables'),
                comparison: this.comparison(),
                datasets: this.datasets(),
                rules: this.rules(),
            }}]));
            const parts = [];
            if (result.problems.length) {
                const alert = element('div', 'alert alert-warning');
                alert.setAttribute('role', 'alert');
                const list = element('ul', 'mb-0');
                result.problems.forEach((problem) => list.append(element('li', '', problem.message)));
                alert.append(list);
                parts.push(alert);
            }
            const html = element('div', 'qsb-reference');
            html.innerHTML = result.html;
            parts.push(html);
            target.replaceChildren(...parts);
        } catch (e) {
            target.replaceChildren(element('div', 'alert alert-danger', this.str.uicheckfailed.replace('{$a}', e.message ?? '')));
            Notification.exception(e);
        } finally {
            target.removeAttribute('aria-busy');
            pending.resolve();
        }
    }

    addSeedTools(textarea) {
        const bar = element('div', 'qsb-seedtools mt-1');
        const panel = element('div', 'qsb-seedpanel border rounded p-2 mt-1');
        panel.hidden = true;
        const toggle = (build) => {
            if (!panel.hidden) {
                panel.hidden = true;
                return;
            }
            panel.replaceChildren(...build());
            panel.hidden = false;
            panel.querySelector('input, textarea')?.focus();
        };
        const csv = element('button', 'btn btn-sm btn-outline-secondary me-1', this.str.uiimportcsv);
        csv.type = 'button';
        csv.addEventListener('click', () => toggle(() => this.csvPanel(textarea, panel)));
        const file = element('button', 'btn btn-sm btn-outline-secondary', this.str.uiaddfile);
        file.type = 'button';
        file.addEventListener('click', () => toggle(() => this.filePanel(textarea, panel)));
        const update = () => {
            csv.hidden = !this.issql();
            file.hidden = this.issql();
        };
        field(this.form, 'sandboxmode')?.addEventListener('change', () => {
            update();
            panel.hidden = true;
        });
        update();
        bar.append(csv, file);
        textarea.after(bar, panel);
    }

    input(label, node) {
        const id = 'qsb-' + Math.random().toString(36).slice(2);
        node.id = id;
        const wrap = element('div', 'mb-2');
        const caption = element('label', 'form-label small', label);
        caption.htmlFor = id;
        wrap.append(caption, node);
        return wrap;
    }

    actions(label, onClick, panel) {
        const wrap = element('div');
        const add = element('button', 'btn btn-sm btn-primary me-1', label);
        add.type = 'button';
        add.addEventListener('click', onClick);
        const cancel = element('button', 'btn btn-sm btn-secondary', this.str.uicancel);
        cancel.type = 'button';
        cancel.addEventListener('click', () => {
            panel.hidden = true;
        });
        wrap.append(add, cancel);
        return wrap;
    }

    csvPanel(textarea, panel) {
        const name = element('input', 'form-control form-control-sm');
        name.value = 'data';
        const text = element('textarea', 'form-control form-control-sm qsb-code');
        text.rows = 5;
        return [this.input(this.str.uitablename, name), this.input(this.str.uicsv, text),
            this.actions(this.str.uiaddtoseed, () => {
                const sql = csvToSql(name.value.trim() || 'data', text.value);
                if (sql) {
                    append(textarea, sql);
                    panel.hidden = true;
                }
            }, panel)];
    }

    filePanel(textarea, panel) {
        const path = element('input', 'form-control form-control-sm');
        path.value = '/home/student/';
        const content = element('textarea', 'form-control form-control-sm qsb-code');
        content.rows = 4;
        const mode = element('input', 'form-control form-control-sm');
        mode.value = '0644';
        mode.size = 6;
        const error = element('div', 'text-danger small');
        error.setAttribute('role', 'alert');
        return [this.input(this.str.uipath, path), this.input(this.str.uicontent, content), this.input(this.str.uimode, mode),
            error, this.actions(this.str.uiaddtoseed, () => {
                let seed = {};
                try {
                    seed = textarea.value.trim() === '' ? {} : JSON.parse(textarea.value);
                } catch (e) {
                    error.textContent = this.str.uiseedinvalid;
                    return;
                }
                if (!seed || typeof seed !== 'object' || Array.isArray(seed)) {
                    error.textContent = this.str.uiseedinvalid;
                    return;
                }
                const files = Array.isArray(seed.files) ? seed.files.filter((entry) => entry?.path !== path.value) : [];
                const entry = {path: path.value, content: content.value};
                if (mode.value.trim() !== '' && mode.value.trim() !== '0644') {
                    entry.mode = mode.value.trim();
                }
                seed.files = [...files, entry];
                textarea.value = JSON.stringify(seed, null, 2) + '\n';
                textarea.dispatchEvent(new Event('change', {bubbles: true}));
                panel.hidden = true;
            }, panel)];
    }
}

/**
 * Start the tools of the question form.
 *
 * @param {number} contextid Context of the question category.
 */
export const init = async(contextid) => {
    const form = document.querySelector('form.mform textarea[name="referencesolution"]')?.form;
    if (!form || form.dataset.qsbReady) {
        return;
    }
    form.dataset.qsbReady = '1';
    const values = await getStrings(KEYS.map((key) => ({key, component: 'qtype_sandbox'})));
    new AuthorTools(form, contextid, Object.fromEntries(KEYS.map((key, i) => [key, values[i]])));
};
