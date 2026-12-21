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
 * A light SQL editor on a textarea: highlighting, indentation and Ctrl+Enter to run.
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

/**
 * Turn a textarea into the editor.
 *
 * @param {HTMLTextAreaElement} textarea
 * @param {Function} onRun Called on Ctrl+Enter or Cmd+Enter.
 * @param {boolean} sql Whether to highlight SQL.
 */
export const enhance = (textarea, onRun, sql) => {
    const wrapper = document.createElement('div');
    wrapper.className = 'qsb-editor-area';
    textarea.parentNode.insertBefore(wrapper, textarea);
    let overlay = null;
    if (sql) {
        overlay = document.createElement('pre');
        overlay.className = 'qsb-code qsb-highlight form-control';
        overlay.setAttribute('aria-hidden', 'true');
        wrapper.append(overlay);
        wrapper.classList.add('qsb-highlighted');
    }
    wrapper.append(textarea);
    const sync = () => {
        if (overlay) {
            overlay.innerHTML = highlight(textarea.value);
            overlay.scrollTop = textarea.scrollTop;
            overlay.scrollLeft = textarea.scrollLeft;
        }
    };
    textarea.addEventListener('input', sync);
    textarea.addEventListener('scroll', sync);
    let released = false;
    textarea.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            // After Escape, Tab moves on to the next field, so keyboard users are never trapped.
            released = true;
            return;
        }
        const wasreleased = released;
        released = false;
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            onRun();
            return;
        }
        if (event.key === 'Tab' && !wasreleased && !event.shiftKey && !event.altKey && !event.ctrlKey && !event.metaKey) {
            event.preventDefault();
            document.execCommand('insertText', false, '    ');
        } else if (event.key === 'Enter' && !event.shiftKey) {
            const start = textarea.value.lastIndexOf('\n', textarea.selectionStart - 1) + 1;
            const indent = /^[ \t]*/.exec(textarea.value.slice(start))[0];
            if (indent) {
                event.preventDefault();
                document.execCommand('insertText', false, '\n' + indent);
            }
        }
    });
    sync();
};
