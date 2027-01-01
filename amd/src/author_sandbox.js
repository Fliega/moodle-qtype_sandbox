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
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import Pending from 'core/pending';
import {getStrings} from 'core/str';
import {request} from 'qtype_sandbox/request';
import {MAX_UPLOAD, addFileEntry, csvToSql, entryProblem, seedFromUpload, tableName} from 'qtype_sandbox/seed_tools';

const KEYS = ['uichecking', 'uicheckfailed', 'uiimportcsv', 'uitablename', 'uicsv', 'uiaddtoseed', 'uiaddfile', 'uipath',
    'uicontent', 'uimode', 'uiseedinvalid', 'uicancel', 'uiuploadseed', 'uiowner', 'uiownerhint', 'uifolder', 'uiloadfile',
    'uifiletoolarge', 'uipathinvalid', 'uimodeinvalid', 'uiownerinvalid', 'uiuploaded'];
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
        target.replaceChildren(element('p', 'qsb-checking text-body-secondary', this.str.uichecking));
        target.setAttribute('aria-busy', 'true');
        try {
            const result = await request('qtype_sandbox_run_reference', {
                contextid: this.contextid,
                sandboxmode: valueOf(this.form, 'sandboxmode'),
                referencesolution: valueOf(this.form, 'referencesolution'),
                variables: valueOf(this.form, 'variables'),
                comparison: this.comparison(),
                datasets: this.datasets(),
                rules: this.rules(),
            });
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
            const message = this.str.uicheckfailed.replace('{$a}', () => e.message ?? '');
            target.replaceChildren(element('div', 'alert alert-danger', message));
            // The message next to the button is enough when only the session has ended.
            if (e.errorcode !== 'servicerequireslogin') {
                Notification.exception(e);
            }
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
        const file = element('button', 'btn btn-sm btn-outline-secondary me-1', this.str.uiaddfile);
        file.type = 'button';
        file.addEventListener('click', () => toggle(() => this.filePanel(textarea, panel)));
        const upload = this.uploadButton(this.str.uiuploadseed, '.sql,.csv,.tsv,.txt,text/csv,application/sql',
            (name, text) => {
                append(textarea, seedFromUpload(name, text));
                this.notify(bar, this.str.uiuploaded.replace('{$a}', () => name));
            }, bar);
        const update = () => {
            csv.hidden = !this.issql();
            upload.hidden = !this.issql();
            file.hidden = this.issql();
        };
        field(this.form, 'sandboxmode')?.addEventListener('change', () => {
            update();
            panel.hidden = true;
        });
        update();
        bar.append(csv, upload, file);
        textarea.after(bar, panel);
    }

    /**
     * A button that opens the file picker and hands over the text of the chosen file.
     *
     * @param {string} label
     * @param {string} accept
     * @param {Function} onText Called with the file name and its text.
     * @param {HTMLElement} near Where problems are shown.
     * @returns {HTMLElement}
     */
    uploadButton(label, accept, onText, near) {
        const picker = element('input', 'qsb-picker visually-hidden');
        picker.type = 'file';
        picker.accept = accept;
        picker.tabIndex = -1;
        picker.setAttribute('aria-hidden', 'true');
        const open = element('button', 'btn btn-sm btn-outline-secondary me-1', label);
        open.type = 'button';
        open.addEventListener('click', () => picker.click());
        picker.addEventListener('change', async() => {
            const chosen = picker.files?.[0];
            picker.value = '';
            if (!chosen) {
                return;
            }
            if (chosen.size > MAX_UPLOAD) {
                this.notify(near, this.str.uifiletoolarge.replace('{$a}', () => chosen.name), true);
                return;
            }
            const pending = new Pending('qtype_sandbox/upload');
            try {
                onText(chosen.name, await chosen.text());
            } finally {
                pending.resolve();
            }
        });
        const wrap = element('span', 'qsb-upload');
        wrap.append(open, picker);
        return wrap;
    }

    notify(near, text, problem = false) {
        let note = near.querySelector(':scope > .qsb-note');
        if (!note) {
            note = element('div', 'qsb-note small mt-1');
            note.setAttribute('role', 'status');
            near.append(note);
        }
        note.classList.toggle('text-danger', problem);
        note.classList.toggle('text-body-secondary', !problem);
        note.textContent = text;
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
        const csvwrap = this.input(this.str.uicsv, text);
        csvwrap.append(this.uploadButton(this.str.uiloadfile, '.csv,.tsv,.txt,text/csv', (filename, content) => {
            text.value = content;
            name.value = tableName(filename);
        }, csvwrap));
        return [this.input(this.str.uitablename, name), csvwrap,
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
        const folder = element('input', 'form-check-input');
        folder.type = 'checkbox';
        const folderwrap = element('div', 'form-check mb-2');
        folder.id = 'qsb-' + Math.random().toString(36).slice(2);
        const folderlabel = element('label', 'form-check-label small', this.str.uifolder);
        folderlabel.htmlFor = folder.id;
        folderwrap.append(folder, folderlabel);
        const content = element('textarea', 'form-control form-control-sm qsb-code');
        content.rows = 4;
        const contentwrap = this.input(this.str.uicontent, content);
        const load = this.uploadButton(this.str.uiloadfile, '', (name, text) => {
            content.value = text;
            if (path.value.endsWith('/')) {
                path.value += name;
            }
        }, contentwrap);
        contentwrap.append(load);
        const mode = element('input', 'form-control form-control-sm');
        mode.value = '0644';
        mode.size = 6;
        const owner = element('input', 'form-control form-control-sm');
        owner.placeholder = this.str.uiownerhint;
        folder.addEventListener('change', () => {
            contentwrap.hidden = folder.checked;
            if (mode.value === (folder.checked ? '0644' : '0755')) {
                mode.value = folder.checked ? '0755' : '0644';
            }
        });
        const error = element('div', 'text-danger small');
        error.setAttribute('role', 'alert');
        const problems = {path: this.str.uipathinvalid, mode: this.str.uimodeinvalid, owner: this.str.uiownerinvalid};
        return [this.input(this.str.uipath, path), folderwrap, contentwrap, this.input(this.str.uimode, mode),
            this.input(this.str.uiowner, owner), error, this.actions(this.str.uiaddtoseed, () => {
                const entry = {path: path.value, content: content.value, mode: mode.value, owner: owner.value,
                    dir: folder.checked};
                const problem = entryProblem(entry);
                if (problem) {
                    error.textContent = problems[problem];
                    return;
                }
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
                textarea.value = JSON.stringify(addFileEntry(seed, entry), null, 2) + '\n';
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
