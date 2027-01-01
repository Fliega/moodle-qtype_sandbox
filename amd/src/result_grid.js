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
 * Result grids of the SQL workbench: sortable columns and a row count badge.
 *
 * @module     qtype_sandbox/result_grid
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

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

/**
 * Sort class of a value, in the order SQLite sorts: NULL, numbers, text, blobs.
 *
 * @param {*} value
 * @returns {number}
 */
const rank = (value) => {
    if (value === null) {
        return 0;
    }
    if (typeof value === 'number' || typeof value === 'bigint' || (typeof value === 'object' && 'infinity' in value)) {
        return 1;
    }
    return typeof value === 'object' ? 3 : 2;
};

const number = (value) => {
    if (typeof value === 'object') {
        return value.infinity === '+' ? Infinity : -Infinity;
    }
    return value;
};

const order = (x, y) => (x < y ? -1 : Number(x > y));

/**
 * Compare two result values the way ORDER BY does with the BINARY collation.
 *
 * @param {*} a
 * @param {*} b
 * @returns {number}
 */
export const compareValues = (a, b) => {
    const ra = rank(a);
    const rb = rank(b);
    if (ra !== rb || ra === 0) {
        return ra - rb;
    }
    if (ra === 1) {
        return order(number(a), number(b));
    }
    return ra === 3 ? order(a.blob, b.blob) : order(String(a), String(b));
};

/**
 * Rows sorted by one column; equal rows keep their order.
 *
 * @param {Array[]} rows
 * @param {number} column
 * @param {string} direction 'ascending' or 'descending'.
 * @returns {Array[]}
 */
export const sortRows = (rows, column, direction) => {
    const sign = direction === 'descending' ? -1 : 1;
    return rows.map((row, i) => [row, i])
        .sort(([a, i], [b, j]) => sign * compareValues(a[column], b[column]) || i - j)
        .map(([row]) => row);
};

const cell = (value) => {
    const td = element('td');
    if (value === null) {
        td.className = 'qsb-null';
        td.textContent = 'NULL';
    } else if (typeof value === 'object' && 'blob' in value) {
        td.textContent = "x'" + value.blob + "'";
    } else if (typeof value === 'object' && 'infinity' in value) {
        td.className = 'qsb-number';
        td.textContent = value.infinity === '+' ? 'Inf' : '-Inf';
    } else {
        td.className = ['number', 'bigint'].includes(typeof value) ? 'qsb-number' : '';
        td.textContent = String(value);
    }
    return td;
};

const NEXT = {none: 'ascending', ascending: 'descending', descending: 'none'};

/**
 * A result grid. A click on a column heading sorts by it, ascending, then descending, then back to the order of the query.
 *
 * @param {string[]} columns
 * @param {Array[]} rows
 * @param {object} str Language strings: uirowcount, uirowone, uisortby.
 * @param {boolean} badge Whether to show the row count above the grid.
 * @returns {HTMLElement}
 */
export const grid = (columns, rows, str, badge = true) => {
    const wrap = element('div', 'qsb-grid');
    if (badge) {
        const count = element('span', 'qsb-tag qsb-rowcount',
            rows.length === 1 ? str.uirowone : str.uirowcount.replace('{$a}', rows.length));
        const bar = element('div', 'qsb-resultbar');
        bar.append(count);
        wrap.append(bar);
    }
    const table = element('table', 'table table-sm table-bordered qsb-table');
    table.append(element('thead'), element('tbody'));
    const head = element('tr');
    const fill = (list) => {
        table.tBodies[0].replaceChildren(...list.map((row) => {
            const tr = element('tr');
            row.forEach((value) => tr.append(cell(value)));
            return tr;
        }));
    };
    const headings = columns.map((name, i) => {
        const th = element('th');
        th.scope = 'col';
        th.setAttribute('aria-sort', 'none');
        const sort = element('button', 'qsb-sort', name);
        sort.type = 'button';
        sort.title = str.uisortby.replace('{$a}', () => name);
        sort.addEventListener('click', () => {
            const direction = NEXT[th.getAttribute('aria-sort')] ?? 'ascending';
            headings.forEach((other) => other.setAttribute('aria-sort', 'none'));
            th.setAttribute('aria-sort', direction);
            fill(direction === 'none' ? rows : sortRows(rows, i, direction));
        });
        th.append(sort);
        head.append(th);
        return th;
    });
    table.tHead.append(head);
    fill(rows);
    const scroll = element('div', 'qsb-scroll');
    scroll.append(table);
    wrap.append(scroll);
    return wrap;
};
