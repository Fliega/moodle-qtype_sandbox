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
 * The tools of the editing form.
 *
 * @module     qtype_sandbox/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {choose, load, seen, server, settle, texts} from './kit/moodle.mjs';
import {open} from './sandbox.mjs';

const SERVICE = 'qtype_sandbox_run_reference';

/** The editing form with one visible and one hidden dataset. */
const form = async(mode = 'sql_query') => {
    open(`<form class="mform"><select name="sandboxmode"><option value="sql_query">SQL</option><option value="cli_read">Terminal</option></select>
        <textarea name="referencesolution">SELECT 1</textarea><textarea name="variables"></textarea><input type="text" name="floattolerance" value="0,5">
        <input type="hidden" name="partialcredit" value="0"><input type="checkbox" name="partialcredit" value="1" checked>
        ${[0, 1].map((i) => `<input type="text" name="datasetname[${i}]" value="n<${i}"><textarea name="datasetseed[${i}]"></textarea><textarea name="datasetexpected[${i}]"></textarea>
        <textarea name="datasetassertions[${i}]"></textarea>`).join('')}<input type="hidden" name="datasetextends[1]" value="0"><input type="checkbox" name="datasetextends[1]" value="1">
        <select name="ruletype[0]"><option value="forbid">F</option></select><input type="text" name="rulepattern[0]" value="JOIN">
        <input type="submit" name="checkreference" value="Test"><div id="fitem_id_referencepreview"><div class="felement">About</div></div></form>`);
    document.querySelector('select').value = mode;
    // Several fields with one name come back as a list, as in a browser.
    const {elements} = document.querySelector('form');
    const one = elements.namedItem;
    elements.namedItem = (name) => {
        const all = [...elements].filter((field) => field.name === name);
        return all.length > 1 ? all : one(name);
    };
    Object.defineProperty(document.querySelector('form'), 'elements', {value: elements});
    await (await load('author_sandbox')).init(7);
    return {field: (name) => elements.namedItem(name), target: document.querySelector('.felement'), check: async() => {
        elements.namedItem('checkreference').click();
        await settle();
    }, button: (label) => [...document.querySelectorAll('button')].find((one) => one.textContent === label && !one.closest('[hidden]'))};
};

test('the check sends what the form holds and shows problems as text', async() => {
    const page = await form();
    server.answers({[SERVICE]: {problems: [{field: 'referencesolution', message: 'no such table: <b>x</b>'}], html: '<p>Results</p>', expected: []}});
    await page.check();
    const {args} = server.requests[0];
    assert.equal(args.contextid, 7);
    assert.deepEqual(args.datasets.map((one) => [one.name, one.extends]), [['n<0', true], ['n<1', false]]);
    assert.equal(JSON.parse(args.comparison).partialcredit, '1');
    assert.deepEqual(args.rules, [{type: 'forbid', pattern: 'JOIN', isregex: false}]);
    assert.equal(page.target.querySelector('li').textContent, 'no such table: <b>x</b>');
    assert.match(page.target.textContent, /Results/);
});

for (const state of ['loggedout', 'refused', 'down', 'garbage']) {
    test(`the form stays and the button works again: ${state}`, async() => {
        const page = await form();
        page.field('referencesolution').value = 'SELECT 42';
        server.answers({[SERVICE]: {problems: [], html: '<p>Results</p>', expected: []}});
        server.state = state;
        await page.check();
        assert.equal(page.target.querySelectorAll('.alert-danger').length, 1);
        assert.equal(seen.pending.length, 0);
        assert.deepEqual(seen.went, []);
        server.state = 'ok';
        await page.check();
        assert.equal(page.target.textContent, 'Results');
        assert.equal(page.field('referencesolution').value, 'SELECT 42');
    });
}

test('a pasted CSV becomes a table behind the seed that is there', async() => {
    const page = await form();
    page.field('datasetseed[0]').value = 'CREATE TABLE a (b);';
    page.button(texts.uiimportcsv).click();
    const [name, text] = document.querySelectorAll('.qsb-seedpanel input, .qsb-seedpanel textarea');
    name.value = 'my "sales"';
    text.value = "zip;note\r\n01234;it's\r\n";
    page.button(texts.uiaddtoseed).click();
    assert.equal(page.field('datasetseed[0]').value, 'CREATE TABLE a (b);\nCREATE TABLE "my ""sales""" ("zip" TEXT, "note" TEXT);\nINSERT INTO "my ""sales""" VALUES (\'01234\', \'it\'\'s\');\n');
});

test('a file is not added to a seed that is no JSON, and nothing is lost', async() => {
    const page = await form('cli_read');
    page.field('datasetseed[0]').value = '{"files": [';
    page.button(texts.uiaddfile).click();
    choose(document.querySelector('.qsb-seedpanel input'), '/srv/app.log');
    page.button(texts.uiaddtoseed).click();
    assert.equal(page.field('datasetseed[0]').value, '{"files": [');
    assert.match(document.querySelector('.qsb-seedpanel').textContent, new RegExp(texts.uiseedinvalid));
});
