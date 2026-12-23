// Runs the recorded shell commands through the JavaScript shell and compares output and exit status.
// Usage: node --import ./tests/js/register.mjs tests/js/shell_conformance.mjs [filter]
import {readFileSync} from 'node:fs';
import {Filesystem} from 'qtype_sandbox/shell/filesystem';
import {Interpreter} from 'qtype_sandbox/shell/interpreter';
import {fromBytes, toBytes} from 'qtype_sandbox/shell/util';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/shell_conformance.json', import.meta.url), 'utf8'));
const bytes = (value) => {
    if (typeof value === 'string') {
        return toBytes(value);
    }
    if (Array.isArray(value)) {
        return value.map(bytes);
    }
    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, bytes(v)]));
    }
    return value;
};
const seed = bytes(fixture.seed);
const filter = process.argv[2] ?? '';
let failed = 0;
let total = 0;
fixture.cases.forEach((c, i) => {
    if (filter && !c.command.includes(filter) && String(i) !== filter) {
        return;
    }
    total++;
    let result;
    try {
        result = new Interpreter(Filesystem.fromSeed(seed), 10).run(toBytes(c.command));
    } catch (e) {
        result = {stdout: '', stderr: 'EXCEPTION ' + (e.stack || e), exit: -1};
    }
    const stdout = fromBytes(result.stdout);
    if (stdout !== c.stdout || result.exit !== c.exit) {
        failed++;
        if (failed <= 400 && !String(result.stderr).includes('EXCEPTION Error: todo')) {
            process.stdout.write(`#${i} ${JSON.stringify(c.command)}\n  want ${JSON.stringify(c.stdout).slice(0, 300)} (${c.exit})\n`
                + `  got  ${JSON.stringify(stdout).slice(0, 300)} (${result.exit}) ${JSON.stringify(fromBytes(result.stderr)).slice(0, 300)}\n`);
        }
    }
});
process.stdout.write(`${total - failed}/${total} passed\n`);

// Programs that must end at a limit, and results of the functions that check the limits.
const shared = JSON.parse(readFileSync(new URL('../fixtures/shell_limits.json', import.meta.url), 'utf8'));
let wrong = 0;
for (const c of [...shared.limits, ...shared.results]) {
    const result = new Interpreter(Filesystem.fromSeed({}), 'name' in c ? 1 : 10).run(toBytes(c.command));
    const right = 'name' in c ? result.exit === 124 && result.stderr.startsWith('sandbox: ')
        : result.exit === c.exit && fromBytes(result.stdout) === c.stdout;
    if (!right) {
        wrong++;
        process.stdout.write(`${JSON.stringify(c)}\n  got ${JSON.stringify(result).slice(0, 300)}\n`);
    }
}
const count = shared.limits.length + shared.results.length;
process.stdout.write(`${count - wrong}/${count} limit cases passed\n`);
process.exitCode = failed || wrong ? 1 : 0;
