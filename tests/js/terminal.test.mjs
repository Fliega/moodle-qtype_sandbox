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
 * The terminal, as a student.
 *
 * @module     qtype_sandbox/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {key} from './kit/moodle.mjs';
import {workbenches} from './sandbox.mjs';

const LOG = {mode: 'cli_read', timelimit: 1, seed: JSON.stringify({files: [{path: '/home/student/access.log', content: 'GET /login 403\nGET / 200\n'},
    {path: '/home/student/Übung 1.txt', content: 'ä\n'}]})};
const enter = (bench, command) => {
    bench.terminal.value = command;
    key(bench.terminal, 'Enter');
};

test('the last command goes into the answer, and the quiz hears of it', async() => {
    const bench = await workbenches(LOG);
    enter(bench, 'cat access.log');
    enter(bench, 'grep 403 access.log');
    assert.match(bench.output, /GET \/login 403\n.*GET \/login 403\n$/s);
    let heard = 0;
    document.querySelector('input[name$=":sequencecheck"]').addEventListener('change', () => heard++);
    bench.press('Add last command to answer');
    bench.press('Add last command to answer');
    assert.equal(bench.answer.value, 'grep 403 access.log\ngrep 403 access.log\n');
    assert.equal(heard, 2);
});

test('arrows, Tab and Ctrl+C', async() => {
    const bench = await workbenches(LOG);
    enter(bench, 'echo one');
    enter(bench, 'echo two');
    bench.terminal.value = 'cat acc';
    key(bench.terminal, 'ArrowUp');
    key(bench.terminal, 'ArrowUp');
    assert.equal(bench.terminal.value, 'echo one');
    key(bench.terminal, 'ArrowDown');
    key(bench.terminal, 'ArrowDown');
    assert.equal(bench.terminal.value, 'cat acc', 'The line that was begun comes back.');
    bench.terminal.setSelectionRange(7, 7);
    key(bench.terminal, 'Tab');
    assert.equal(bench.terminal.value, 'cat access.log ');
    key(bench.terminal, 'c', {ctrlKey: true});
    assert.equal(bench.terminal.value, '');
    assert.ok(key(bench.terminal, 'Tab'), 'In an empty line Tab leaves the terminal.');
});

test('markup and letters with accents are text', async() => {
    const bench = await workbenches(LOG);
    enter(bench, 'echo "<img src=x onerror=alert(1)>"; cat Ü*');
    assert.equal(bench.root.querySelectorAll('img').length, 0);
    assert.match(bench.output, /<img src=x onerror=alert\(1\)>\nä\n$/);
});

test('a loop without an end stops, and the terminal goes on', async() => {
    const bench = await workbenches(LOG);
    enter(bench, 'while true; do :; done');
    assert.match(bench.output, /sandbox: /);
    enter(bench, 'echo again');
    assert.match(bench.output, /again\n$/);
});

test('Run answer starts from fresh files, and Reset brings a deleted file back', async() => {
    const bench = await workbenches({...LOG, mode: 'cli_mutate'});
    enter(bench, 'rm access.log');
    bench.answer.value = 'mkdir old\nmv access.log old/\nls old\n';
    bench.press('Run answer');
    assert.match(bench.output, /access\.log\n$/);
    assert.match(bench.root.querySelector('.qsb-files').textContent, /old/);
    bench.press('Reset');
    assert.equal(bench.output, '');
    assert.doesNotMatch(bench.root.querySelector('.qsb-files').textContent, /old/);
});

test('a question that asks for a value has no buttons for commands', async() => {
    const bench = await workbenches({...LOG, value: true});
    assert.deepEqual([...bench.root.querySelectorAll('.qsb-toolbar button')].map((button) => button.textContent), ['Reset']);
});
