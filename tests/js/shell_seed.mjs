// Checks the owners the browser filesystem gives seed entries against tests/fixtures/shell_seed_owners.json,
// which tests/shell_filesystem_test.php checks for the PHP filesystem.
// Usage: node --import ./tests/js/register.mjs tests/js/shell_seed.mjs
import {readFileSync} from 'node:fs';
import {Filesystem} from 'qtype_sandbox/shell/filesystem';
import {toBytes} from 'qtype_sandbox/shell/util';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/shell_seed_owners.json', import.meta.url), 'utf8'));
const seed = {...fixture.seed, files: fixture.seed.files.map((f) => ({...f, ...(f.content === undefined ? {} : {content: toBytes(f.content)})}))};
const fs = Filesystem.fromSeed(seed);
let failed = 0;
for (const [path, expected] of Object.entries(fixture.expected)) {
    const node = fs.get(path);
    const actual = node ? node.owner + ':' + node.group : 'missing';
    if (actual !== expected) {
        failed++;
        process.stdout.write(`${path}: want ${expected}, got ${actual}\n`);
    }
}
process.stdout.write(`${Object.keys(fixture.expected).length - failed} of ${Object.keys(fixture.expected).length} seed owners match\n`);
process.exit(failed ? 1 : 0);
