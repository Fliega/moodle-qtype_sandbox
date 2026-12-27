// Checks the pure helpers of the workbench editor, the result grid and the seed tools.
// Usage: node --import ./tests/js/register.mjs tests/js/editor_tools.mjs
import assert from 'node:assert/strict';
import {aliases, completions, enhance} from 'qtype_sandbox/sql_editor';
import {compareValues, sortRows} from 'qtype_sandbox/result_grid';
import {addFileEntry, csvToSql, entryProblem, parseCsv, seedFromUpload, tableName} from 'qtype_sandbox/seed_tools';

const schema = [
    {name: 'customers', columns: [{name: 'id', type: 'INTEGER'}, {name: 'name', type: 'TEXT'}, {name: 'city', type: 'TEXT'}]},
    {name: 'orders', columns: [{name: 'id', type: 'INTEGER'}, {name: 'customer_id', type: 'INTEGER'}, {name: 'total', type: 'REAL'}]},
    {name: 'order lines', columns: [{name: 'qty', type: 'INTEGER'}]},
];
const complete = (marked, forced = false) => {
    const caret = marked.indexOf('|');
    const result = completions(marked.replace('|', ''), caret, schema, forced);
    return [result.start, result.items.map((item) => item.label)];
};
const cases = [];
const check = (name, fn) => cases.push([name, fn]);

check('completes a column', () => assert.deepEqual(complete('SELECT na|'), [7, ['name']]));
check('columns of named tables come first', () => assert.deepEqual(complete('SELECT c| FROM orders')[1],
    ['customer_id', 'customers', 'city']));
check('columns after an alias', () => assert.deepEqual(complete('SELECT o.| FROM orders o'), [9, ['id', 'customer_id', 'total']]));
check('columns after AS alias', () => assert.deepEqual(complete('SELECT x.n| FROM customers AS x JOIN orders ON 1')[1], ['name']));
check('columns after a quoted table', () => assert.deepEqual(complete('SELECT "order lines".| FROM "order lines"')[1], ['qty']));
check('unknown qualifier', () => assert.deepEqual(complete('SELECT z.| FROM orders')[1], []));
check('nothing in strings', () => assert.deepEqual(complete("SELECT 'na|")[1], []));
check('nothing in comments', () => assert.deepEqual(complete('-- cu|')[1], []));
check('nothing for a whole name', () => assert.deepEqual(complete('SELECT name|')[1], []));
check('nothing without a word', () => assert.deepEqual(complete('SELECT |')[1], []));
check('everything when asked', () => assert.equal(complete('SELECT |', true)[1].length, 9));
check('aliases skip keywords', () => assert.deepEqual([...aliases('SELECT * FROM t WHERE a = 1').entries()], [['t', 't']]));

// A page that is just complete enough for the editor.
class Node extends EventTarget {
    constructor() {
        super();
        Object.assign(this, {children: [], dataset: {}, value: '', selectionStart: 0, selectionEnd: 0, scrollTop: 0, scrollLeft: 0,
            offsetTop: 0, offsetLeft: 0, offsetHeight: 100, offsetWidth: 400});
        this.style = {setProperty: () => null};
        this.classList = {add: () => null};
        this.parentNode = {insertBefore: () => null};
    }
    setAttribute(name, value) {
        this[name] = value;
    }
    removeAttribute(name) {
        delete this[name];
    }
    append(...nodes) {
        this.children.push(...nodes);
    }
    replaceChildren(...nodes) {
        this.children = nodes;
    }
    getContext() {
        return null;
    }
}
const fire = (node, type, fields = {}) => node.dispatchEvent(Object.assign(new Event(type, {cancelable: true}), fields));
const editor = () => {
    const made = [];
    globalThis.document = {createElement: () => made[made.push(new Node()) - 1]};
    globalThis.getComputedStyle = () => ({fontSize: '14px', lineHeight: '21px', paddingTop: '0', paddingLeft: '0'});
    const field = new Node();
    const {setSchema} = enhance(field, () => null, true);
    document.activeElement = field;
    const list = made.find((node) => node.role === 'listbox');
    const put = (text, inputType) => {
        field.value += text;
        field.selectionStart = field.selectionEnd = field.value.length;
        fire(field, 'input', {inputType, data: text});
    };
    const type = (text) => [...text].forEach((key) => {
        fire(field, 'keydown', {key});
        put(key, 'insertText');
    });
    return {field, list, put, type, setSchema};
};
check('tables that arrive after typing open the list', () => {
    const {field, list, type, setSchema} = editor();
    type('SELECT na');
    assert.equal(list.hidden, true);
    setSchema(schema);
    assert.equal(list.hidden, false);
    assert.equal(list.children.length, 1);
    fire(field, 'keydown', {key: 'Escape'});
    setSchema(schema);
    assert.equal(list.hidden, true);
});
Object.entries({
    'nobody typed': ({field}) => Object.assign(field, {value: 'SELECT na', selectionStart: 9, selectionEnd: 9}),
    'Escape': ({field}) => fire(field, 'keydown', {key: 'Escape'}),
    'running with the keyboard': ({field}) => fire(field, 'keydown', {key: 'Enter', ctrlKey: true}),
    'a click': ({field}) => fire(field, 'pointerdown'),
    'leaving the field': ({field}) => {
        document.activeElement = null;
        fire(field, 'blur');
    },
    'another field has the focus': () => {
        document.activeElement = null;
    },
    'a moved caret': ({field}) => Object.assign(field, {selectionStart: 8, selectionEnd: 8}),
    'a paste': ({put}) => put(' na', 'insertFromPaste'),
    'a space': ({type}) => type(' '),
    'another text': ({field}) => {
        field.value = 'SELECT ci';
    },
}).forEach(([name, action]) => check('tables that arrive after ' + name + ' open nothing', () => {
    const page = editor();
    if (name !== 'nobody typed') {
        page.type('SELECT na');
    }
    action(page);
    page.setSchema(schema);
    assert.equal(page.list.hidden, true);
}));
check('the list closes with the field, not with the window', () => {
    const {field, list, type, setSchema} = editor();
    setSchema(schema);
    type('SELECT na');
    fire(field, 'blur');
    assert.equal(list.hidden, false);
    document.activeElement = null;
    fire(field, 'blur');
    assert.equal(list.hidden, true);
});
check('tables that are sent again open nothing', () => {
    const {field, list, type, setSchema} = editor();
    setSchema(schema);
    type('SELECT na');
    fire(field, 'keydown', {key: 'Escape'});
    setSchema(schema);
    assert.equal(list.hidden, true);
});

check('NULL sorts first', () => assert.ok(compareValues(null, 1) < 0 && compareValues(1, 'a') < 0));
check('numbers by value', () => assert.ok(compareValues(10, 9) > 0 && compareValues({infinity: '-'}, -1e308) < 0));
check('text by bytes', () => assert.ok(compareValues('B', 'a') < 0));
check('blobs last', () => assert.ok(compareValues({blob: '00'}, 'z') > 0));
check('stable sort', () => assert.deepEqual(sortRows([[2, 'a'], [1, 'b'], [2, 'c'], [null, 'd']], 0, 'descending')
    .map((row) => row[1]), ['a', 'c', 'b', 'd']));

check('CSV with semicolons and quotes', () => assert.deepEqual(parseCsv('a;b\n"x;""y""";2\n'), [['a', 'b'], ['x;"y"', '2']]));
check('CSV to SQL types', () => assert.equal(csvToSql('t', 'id,price,name\n1,2.5,Ann\n2,,Bob\n'),
    'CREATE TABLE "t" ("id" INTEGER, "price" REAL, "name" TEXT);\nINSERT INTO "t" VALUES (1, 2.5, \'Ann\');\n'
    + 'INSERT INTO "t" VALUES (2, NULL, \'Bob\');\n'));
check('CSV columns with codes stay text', () => assert.equal(csvToSql('t', 'zip,code,n\n01234,1234567890123456789,0\n80331,,0.30000000000000004\n'),
    'CREATE TABLE "t" ("zip" TEXT, "code" TEXT, "n" REAL);\nINSERT INTO "t" VALUES (\'01234\', \'1234567890123456789\', 0);\n'
    + 'INSERT INTO "t" VALUES (\'80331\', NULL, 0.30000000000000004);\n'));
check('table names from files', () => {
    assert.equal(tableName('C:\\data\\Sales 2024.csv'), 'Sales_2024');
    assert.equal(tableName('2024.csv'), 't_2024');
    assert.equal(tableName('---.csv'), 'data');
});
check('uploads', () => {
    assert.equal(seedFromUpload('seed.sql', 'CREATE TABLE t (a);'), 'CREATE TABLE t (a);\n');
    assert.match(seedFromUpload('people.CSV', 'a\n1\n'), /^CREATE TABLE "people"/);
});
check('entry problems', () => {
    const entry = (fields) => ({path: '/srv/app.log', mode: '', owner: '', dir: false, ...fields});
    assert.equal(entryProblem(entry({})), '');
    assert.equal(entryProblem(entry({path: '/srv/'})), 'path');
    assert.equal(entryProblem(entry({path: '/srv/', dir: true})), '');
    assert.equal(entryProblem(entry({mode: '0855'})), 'mode');
    assert.equal(entryProblem(entry({owner: 'www-data:adm'})), '');
    assert.equal(entryProblem(entry({owner: 'root;rm'})), 'owner');
});
check('file entries', () => {
    const seed = {user: 'student', files: [{path: '/a', content: 'old'}]};
    assert.deepEqual(addFileEntry(seed, {path: '/a', content: 'new', mode: '0600', owner: 'root:adm', dir: false}),
        {user: 'student', files: [{path: '/a', content: 'new', mode: '0600', owner: 'root:adm'}]});
    assert.deepEqual(addFileEntry({}, {path: '/srv/www/', content: 'x', mode: '0755', owner: '', dir: true}),
        {files: [{path: '/srv/www', type: 'dir'}]});
    assert.deepEqual(seed.files, [{path: '/a', content: 'old'}]);
});

let failed = 0;
for (const [name, fn] of cases) {
    try {
        fn();
    } catch (e) {
        failed++;
        process.stdout.write('FAIL ' + name + '\n' + e.message + '\n');
    }
}
process.stdout.write((cases.length - failed) + ' of ' + cases.length + ' editor and seed tool checks passed\n');
process.exit(failed ? 1 : 0);
