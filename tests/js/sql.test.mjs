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
 * The SQL workbench, as a student.
 *
 * @module     qtype_sandbox/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {server, settle, texts} from './kit/moodle.mjs';
import {engines, until, workbenches} from './sandbox.mjs';

const SHOP = "CREATE TABLE sale (id INTEGER, city TEXT, price REAL); INSERT INTO sale VALUES (1, 'Bern', 2.5), (2, 'Ulm', NULL), (3, '<b>x</b>', 4);";

test('a query shows its rows as text', async() => {
    const bench = await workbenches({seed: SHOP});
    await bench.run('SELECT city, price FROM sale ORDER BY id');
    assert.deepEqual(bench.cells(), [['Bern', '2.5'], ['Ulm', 'NULL'], ['<b>x</b>', '4']]);
});

test('whole numbers with 18 digits keep all of them, and sort by value', async() => {
    const bench = await workbenches({seed: 'CREATE TABLE card (no INTEGER); INSERT INTO card VALUES (123456789012345679), (123456789012345678), (7)'});
    await bench.run('SELECT no FROM card');
    assert.deepEqual(bench.cells(), [['123456789012345679'], ['123456789012345678'], ['7']]);
    bench.results.querySelector('.qsb-sort').click();
    assert.deepEqual(bench.cells(), [['7'], ['123456789012345678'], ['123456789012345679']]);
});

test('only statements that change rows report changed rows', async() => {
    const bench = await workbenches({mode: 'sql_dml', seed: SHOP});
    await bench.run('CREATE INDEX city ON sale (city)');
    const messages = () => [...bench.results.querySelectorAll('.qsb-messages li')].map((line) => line.textContent);
    const changed = (statement, rows) => `${texts.uistatementran.replace('{$a}', statement)} ${texts.uirowschanged.replace('{$a}', rows)}`;
    assert.deepEqual(messages(), [changed(1, 0)], 'Not the three rows that the seed has added.');
    await bench.run('UPDATE sale SET price = 1 WHERE id < 3; DROP INDEX city');
    assert.deepEqual(messages(), [changed(1, 2), changed(2, 0)]);
});

test('a message shows the signs of the statement as they are', async() => {
    const bench = await workbenches({seed: SHOP});
    await bench.run("SELECT \"$&\" FROM [$'$$]");
    assert.match(bench.results.textContent, /no such table: \$'\$\$/);
});

test('a broken and a forbidden statement leave the page usable', async() => {
    const bench = await workbenches({seed: SHOP});
    await bench.run('SELEC 1');
    assert.match(bench.results.textContent, /near "SELEC": syntax error/);
    await bench.run('DELETE FROM sale');
    assert.equal(bench.results.textContent, texts.runreadonly);
    await bench.run('SELECT count(*) FROM sale');
    assert.deepEqual(bench.cells(), [['3']]);
});

test('a query without an end stops, and the next one works', async() => {
    const bench = await workbenches({seed: SHOP, timelimit: 0.05});
    await bench.run("SELECT 'forever'");
    assert.equal(bench.results.textContent, texts.runtimeout);
    assert.equal(engines.running, 0);
    await bench.run('SELECT max(id) FROM sale');
    assert.deepEqual(bench.cells(), [['3']]);
});

test('after such a stop the changes made before are gone, and the page says so', async() => {
    const bench = await workbenches({mode: 'sql_dml', seed: SHOP, timelimit: 0.05});
    await bench.run('DELETE FROM sale');
    await bench.run("SELECT 'forever'");
    assert.equal(bench.results.textContent, `${texts.runtimeout} ${texts.uistartagain}`);
    await bench.run('SELECT count(*) FROM sale');
    assert.deepEqual(bench.cells(), [['3']]);
});

test('without the files of the engine there is a clear message, and Run works when the server is back', async() => {
    const bench = await workbenches({seed: SHOP});
    server.state = 'refused';
    await bench.run('SELECT 1');
    assert.equal(bench.results.textContent, texts.uiunavailable);
    server.state = 'ok';
    await bench.run('SELECT 1 + 1');
    assert.deepEqual(bench.cells(), [['2']]);
});

test('a server that never answers does not block the page for ever', async(t) => {
    const bench = await workbenches({seed: SHOP});
    t.mock.timers.enable({apis: ['setTimeout']});
    server.state = 'hanging';
    bench.answer.value = 'SELECT 1';
    bench.press('Run');
    await settle();
    assert.equal(bench.results.textContent, texts.uiloading);
    t.mock.timers.tick(121000);
    await settle();
    assert.equal(bench.results.textContent, texts.uiunavailable);
    t.mock.timers.reset();
    server.state = 'ok';
    await bench.run('SELECT 5');
    assert.deepEqual(bench.cells(), [['5']]);
});

test('Reset brings deleted rows back, also while a query runs', async() => {
    const bench = await workbenches({mode: 'sql_dml', seed: SHOP});
    await bench.run('DELETE FROM sale');
    bench.answer.value = "SELECT 'forever'";
    bench.press('Run');
    await settle();
    bench.press('Reset');
    await until(() => bench.results.textContent === '' && /3/.test(bench.root.querySelector('.qsb-schema')?.textContent));
    await bench.run('SELECT count(*) FROM sale');
    assert.deepEqual(bench.cells(), [['3']]);
});

test('two questions on one page have their own data', async() => {
    const [first, second] = await workbenches({mode: 'sql_dml', seed: SHOP}, {mode: 'sql_dml', seed: SHOP});
    await first.run('DELETE FROM sale WHERE id > 1');
    await second.run('SELECT count(*) FROM sale');
    assert.deepEqual(second.cells(), [['3']]);
});

test('a query from the history goes back into the answer, and the quiz hears of it', async() => {
    const bench = await workbenches({seed: SHOP});
    await bench.run('SELECT 1');
    await bench.run('SELECT 2');
    let heard = 0;
    document.querySelector('input[name$=":sequencecheck"]').addEventListener('change', () => heard++);
    bench.press('History');
    bench.root.querySelectorAll('.qsb-history button')[1].click();
    assert.equal(bench.answer.value, 'SELECT 1');
    assert.equal(heard, 1);
});
