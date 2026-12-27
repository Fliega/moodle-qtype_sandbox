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
 * A light code editor on a textarea: line numbers, SQL highlighting and table and column completion, indentation and
 * Ctrl+Enter to run.
 *
 * @module     qtype_sandbox/sql_editor
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const KEYWORDS = new Set(('select from where and or not in is null like glob between join left right inner outer cross '
    + 'natural on using group by order having limit offset as distinct all union intersect except insert into values '
    + 'update set delete create table view index unique primary key foreign references drop alter add column rename to '
    + 'with recursive case when then else end exists default check constraint asc desc begin commit rollback savepoint '
    + 'release transaction trigger before after instead of for each row if replace cast collate escape autoincrement '
    + 'explain query plan filter over partition window returning conflict do nothing integer text real blob numeric')
    .split(' '));
// eslint-disable-next-line max-len
const TOKEN = /(--[^\n]*|\/\*[^]*?(?:\*\/|$))|('(?:[^']|'')*'?)|("(?:[^"]|"")*"?|`[^`]*`?|\[[^\]]*\]?)|(\b\d+(?:\.\d*)?(?:[eE][+-]?\d+)?\b)|([A-Za-z_][A-Za-z0-9_$]*)/g;

const escape = (text) => text.replace(/[&<>]/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;'})[c]);

/**
 * Highlighted HTML of SQL text.
 *
 * @param {string} sql
 * @returns {string}
 */
export const highlight = (sql) => {
    let html = '';
    let last = 0;
    for (const m of sql.matchAll(TOKEN)) {
        html += escape(sql.slice(last, m.index));
        let kind = '';
        if (m[1] !== undefined) {
            kind = 'comment';
        } else if (m[2] !== undefined) {
            kind = 'string';
        } else if (m[3] !== undefined) {
            kind = 'name';
        } else if (m[4] !== undefined) {
            kind = 'number';
        } else if (KEYWORDS.has(m[5].toLowerCase())) {
            kind = 'keyword';
        }
        html += kind ? '<span class="qsb-hl-' + kind + '">' + escape(m[0]) + '</span>' : escape(m[0]);
        last = m.index + m[0].length;
    }
    // A trailing newline needs a character after it to keep the last line in the overlay.
    return html + escape(sql.slice(last)) + '\n';
};

const NAME = /^[A-Za-z_][A-Za-z0-9_$]*$/;
const MAX_ITEMS = 12;
const quote = (name) => (NAME.test(name) && !KEYWORDS.has(name.toLowerCase()) ? name : '"' + name.replace(/"/g, '""') + '"');
const unquote = (name) => (name.startsWith('"') ? name.slice(1, -1).replace(/""/g, '"') : name);

/**
 * Tables named in FROM, JOIN, UPDATE and INTO, by their alias or name in lower case.
 *
 * @param {string} sql
 * @returns {Map<string, string>}
 */
export const aliases = (sql) => {
    const found = new Map();
    // eslint-disable-next-line max-len
    const pattern = /\b(?:from|join|update|into)\s+("(?:[^"]|"")+"|[A-Za-z_][A-Za-z0-9_$]*)(?:\s+(?:as\s+)?([A-Za-z_][A-Za-z0-9_$]*))?/gi;
    for (const m of sql.matchAll(pattern)) {
        const table = unquote(m[1]);
        found.set(table.toLowerCase(), table);
        if (m[2] && !KEYWORDS.has(m[2].toLowerCase())) {
            found.set(m[2].toLowerCase(), table);
        }
    }
    return found;
};

/**
 * Completions at the caret: tables and columns of the schema that start with the word being typed.
 *
 * After "name." only the columns of that table (or alias) are offered. Columns of tables the statement names come first.
 *
 * @param {string} text
 * @param {number} caret
 * @param {Array} schema Tables as {name, columns: [{name, type}]}.
 * @param {boolean} forced Whether the list was asked for (Ctrl+Space), so an empty word lists everything.
 * @returns {{start: number, items: Array}} Items are {label, kind, detail}.
 */
export const completions = (text, caret, schema, forced = false) => {
    const before = text.slice(0, caret);
    const none = {start: caret, items: []};
    let last = null;
    for (const m of before.matchAll(TOKEN)) {
        last = m;
    }
    if (last && last.index + last[0].length === caret && (last[1] ?? last[2] ?? last[3]) !== undefined) {
        // Inside a comment, a string or a quoted name.
        return none;
    }
    const word = /(?:("(?:[^"]|"")+"|[A-Za-z_][A-Za-z0-9_$]*)\.)?([A-Za-z_][A-Za-z0-9_$]*)?$/.exec(before);
    const prefix = (word[2] ?? '').toLowerCase();
    const start = caret - (word[2] ?? '').length;
    if (!word[1] && prefix === '' && !forced) {
        return none;
    }
    const tables = new Map(schema.map((table) => [table.name.toLowerCase(), table]));
    const named = aliases(text);
    let candidates = [];
    if (word[1]) {
        const qualifier = unquote(word[1]).toLowerCase();
        const table = tables.get((named.get(qualifier) ?? qualifier).toLowerCase());
        if (!table) {
            return none;
        }
        candidates = table.columns.map((column) => ({label: column.name, kind: 'column', detail: column.type ?? ''}));
    } else {
        const used = [...new Set(named.values())].map((name) => tables.get(name.toLowerCase())).filter(Boolean);
        const seen = new Set();
        const columns = (table) => table.columns.filter((column) => !seen.has(column.name.toLowerCase())).map((column) => {
            seen.add(column.name.toLowerCase());
            return {label: column.name, kind: 'column', detail: table.name};
        });
        const first = used.flatMap(columns);
        candidates = [...first, ...schema.map((table) => ({label: table.name, kind: 'table', detail: ''})),
            ...schema.filter((table) => !used.includes(table)).flatMap(columns)];
    }
    const items = candidates.filter((item) => item.label.toLowerCase().startsWith(prefix)
        && !(item.label.toLowerCase() === prefix && !forced)).slice(0, MAX_ITEMS);
    return {start, items};
};

/**
 * Line and column of an offset, with tabs counted as four columns.
 *
 * @param {string} text
 * @param {number} offset
 * @returns {number[]}
 */
const position = (text, offset) => {
    const lines = text.slice(0, offset).split('\n');
    return [lines.length - 1, lines[lines.length - 1].replace(/\t/g, '    ').length];
};

let counter = 0;

/**
 * The completion list of one editor.
 */
class Completer {
    /**
     * Create the list.
     *
     * @param {HTMLTextAreaElement} textarea
     * @param {HTMLElement} wrapper
     */
    constructor(textarea, wrapper) {
        this.textarea = textarea;
        this.schema = [];
        this.items = [];
        this.active = 0;
        this.start = 0;
        this.id = 'qsb-complete-' + (++counter);
        this.list = document.createElement('ul');
        this.list.className = 'qsb-complete list-unstyled';
        this.list.id = this.id;
        this.list.setAttribute('role', 'listbox');
        this.list.hidden = true;
        wrapper.append(this.list);
        textarea.setAttribute('aria-autocomplete', 'list');
        textarea.setAttribute('aria-controls', this.id);
        this.list.addEventListener('mousedown', (event) => {
            const option = event.target.closest('[role="option"]');
            event.preventDefault();
            if (option) {
                this.accept(Number(option.dataset.index));
            }
        });
        textarea.addEventListener('blur', () => {
            // When only the window loses the focus, the field stays the active element and the list stays open.
            if (document.activeElement !== textarea) {
                this.close();
            }
        });
        textarea.addEventListener('click', () => this.close());
    }

    get open() {
        return !this.list.hidden;
    }

    update(forced = false) {
        const caret = this.textarea.selectionStart;
        if (caret !== this.textarea.selectionEnd || !this.schema.length) {
            this.close();
            return;
        }
        const {start, items} = completions(this.textarea.value, caret, this.schema, forced);
        if (!items.length) {
            this.close();
            return;
        }
        this.start = start;
        this.items = items;
        this.active = 0;
        this.render();
        this.place();
    }

    render() {
        this.list.replaceChildren(...this.items.map((item, i) => {
            const option = document.createElement('li');
            option.id = this.id + '-' + i;
            option.dataset.index = String(i);
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', String(i === this.active));
            option.className = 'qsb-option qsb-option-' + item.kind + (i === this.active ? ' qsb-active' : '');
            const label = document.createElement('span');
            label.textContent = item.label;
            option.append(label);
            if (item.detail) {
                const detail = document.createElement('span');
                detail.className = 'qsb-option-detail';
                detail.textContent = item.detail;
                option.append(detail);
            }
            return option;
        }));
        this.list.hidden = false;
        this.textarea.setAttribute('aria-activedescendant', this.id + '-' + this.active);
        this.list.children[this.active]?.scrollIntoView?.({block: 'nearest'});
    }

    place() {
        const style = getComputedStyle(this.textarea);
        const size = parseFloat(style.fontSize) || 14;
        const height = parseFloat(style.lineHeight) || size * 1.5;
        const canvas = Completer.canvas ?? (Completer.canvas = document.createElement('canvas'));
        const context = canvas.getContext('2d');
        let width = size * 0.6;
        if (context) {
            context.font = style.font || size + 'px monospace';
            width = context.measureText('M').width || width;
        }
        const [line, column] = position(this.textarea.value, this.start);
        const top = this.textarea.offsetTop + parseFloat(style.paddingTop) + (line + 1) * height - this.textarea.scrollTop + 2;
        const left = this.textarea.offsetLeft + parseFloat(style.paddingLeft) + column * width - this.textarea.scrollLeft;
        this.list.style.top = Math.min(top, this.textarea.offsetTop + this.textarea.offsetHeight) + 'px';
        this.list.style.left = Math.max(0, Math.min(left, this.textarea.offsetLeft + this.textarea.offsetWidth - 192)) + 'px';
    }

    move(step) {
        this.active = (this.active + step + this.items.length) % this.items.length;
        this.render();
    }

    accept(index = this.active) {
        const item = this.items[index];
        if (!item) {
            return;
        }
        this.textarea.focus();
        this.textarea.setSelectionRange(this.start, this.textarea.selectionStart);
        const text = quote(item.label);
        if (!document.execCommand('insertText', false, text)) {
            this.textarea.setRangeText(text, this.start, this.textarea.selectionEnd, 'end');
            this.textarea.dispatchEvent(new Event('input'));
        }
        this.close();
    }

    close() {
        if (!this.open) {
            return;
        }
        this.list.hidden = true;
        this.list.replaceChildren();
        this.textarea.removeAttribute('aria-activedescendant');
    }

    /**
     * Handle a key while the list is open.
     *
     * @param {KeyboardEvent} event
     * @returns {boolean} Whether the key was used.
     */
    key(event) {
        if (!this.open) {
            return false;
        }
        const plain = !event.shiftKey && !event.altKey && !event.ctrlKey && !event.metaKey;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            this.move(event.key === 'ArrowDown' ? 1 : -1);
        } else if ((event.key === 'Enter' || event.key === 'Tab') && plain) {
            this.accept();
        } else if (event.key === 'Escape') {
            this.close();
        } else {
            return false;
        }
        event.preventDefault();
        return true;
    }
}

/**
 * Turn a textarea into the editor.
 *
 * @param {HTMLTextAreaElement} textarea
 * @param {Function} onRun Called on Ctrl+Enter or Cmd+Enter.
 * @param {boolean} sql Whether to highlight and complete SQL.
 * @returns {{setSchema: Function}} Gives the editor the tables to complete, as {name, columns: [{name, type}]}.
 */
export const enhance = (textarea, onRun, sql) => {
    const wrapper = document.createElement('div');
    wrapper.className = 'qsb-editor-area qsb-numbered';
    textarea.parentNode.insertBefore(wrapper, textarea);
    // Lines do not wrap, so each line number stays next to its line.
    textarea.wrap = 'off';
    const gutter = document.createElement('div');
    gutter.className = 'qsb-gutter';
    gutter.setAttribute('aria-hidden', 'true');
    const numbers = document.createElement('pre');
    gutter.append(numbers);
    wrapper.append(gutter);
    let overlay = null;
    if (sql) {
        overlay = document.createElement('pre');
        overlay.className = 'qsb-code qsb-highlight form-control';
        overlay.setAttribute('aria-hidden', 'true');
        wrapper.append(overlay);
        wrapper.classList.add('qsb-highlighted');
    }
    wrapper.append(textarea);
    const completer = sql ? new Completer(textarea, wrapper) : null;
    let lines = 0;
    const sync = () => {
        const count = textarea.value.split('\n').length;
        if (count !== lines) {
            lines = count;
            numbers.textContent = Array.from({length: count}, (_, i) => i + 1).join('\n');
            wrapper.style.setProperty('--qsb-gutter-digits', String(Math.max(2, String(count).length)));
        }
        numbers.style.transform = 'translateY(' + (-textarea.scrollTop) + 'px)';
        if (overlay) {
            overlay.innerHTML = highlight(textarea.value);
            overlay.scrollTop = textarea.scrollTop;
            overlay.scrollLeft = textarea.scrollLeft;
        }
    };
    // Text and caret after the last typed letter of a word, for tables that arrive while somebody is typing.
    let typed = null;
    const forget = () => {
        typed = null;
    };
    textarea.addEventListener('input', (event) => {
        sync();
        const word = /[\w$.]$/.test(event.data ?? '');
        typed = word && /^insert(Composition)?Text$/.test(event.inputType ?? '')
            ? {value: textarea.value, caret: textarea.selectionStart} : null;
        if (completer && (completer.open || (/^insert/.test(event.inputType ?? '') && word))) {
            completer.update();
        }
    });
    textarea.addEventListener('pointerdown', forget);
    textarea.addEventListener('blur', () => {
        if (document.activeElement !== textarea) {
            forget();
        }
    });
    textarea.addEventListener('scroll', () => {
        sync();
        completer?.close();
    });
    let released = false;
    const indent = (event) => {
        if (event.key === 'Tab' && !event.shiftKey && !event.altKey && !event.ctrlKey && !event.metaKey) {
            event.preventDefault();
            document.execCommand('insertText', false, '    ');
        } else if (event.key === 'Enter' && !event.shiftKey) {
            const start = textarea.value.lastIndexOf('\n', textarea.selectionStart - 1) + 1;
            const space = /^[ \t]*/.exec(textarea.value.slice(start))[0];
            if (space) {
                event.preventDefault();
                document.execCommand('insertText', false, '\n' + space);
            }
        }
    };
    textarea.addEventListener('keydown', (event) => {
        forget();
        if (completer?.key(event)) {
            return;
        }
        if (event.key === 'Escape') {
            // After Escape, Tab moves on to the next field, so keyboard users are never trapped.
            released = true;
            return;
        }
        const wasreleased = released;
        released = false;
        if (completer && event.key === ' ' && event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
            completer.update(true);
        } else if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            onRun();
        } else if (!(wasreleased && event.key === 'Tab')) {
            indent(event);
            if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
                completer?.close();
            }
        }
    });
    sync();
    return {
        setSchema: (schema) => {
            if (!completer) {
                return;
            }
            const late = !completer.schema.length && typed && document.activeElement === textarea
                && typed.value === textarea.value && typed.caret === textarea.selectionStart;
            completer.schema = schema;
            if (late) {
                completer.update();
            }
        },
    };
};
