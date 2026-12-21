// Checks the browser SQL guard against the cases shared with the PHP guard (tests/fixtures/sql_guard.json).
// Usage: node --import ./tests/js/register.mjs tests/js/sql_guard.mjs
import {readFileSync} from 'node:fs';
import {Blocked, Guard, split} from 'qtype_sandbox/sql_guard';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/sql_guard.json', import.meta.url), 'utf8'));
const guards = {
    q: () => new Guard(true, false, false),
    d: () => new Guard(false, false, false),
    r: () => new Guard(true, false, true),
    s: () => new Guard(false, true, true),
};
let failed = 0;
fixture.cases.forEach((c, i) => {
    const statements = split(c.sql);
    const words = statements.map((s) => s.words);
    const verdicts = statements.map((statement) => {
        try {
            guards[c.guard]().check(statement);
            return 'ok';
        } catch (e) {
            if (e instanceof Blocked) {
                return e.reason + ':' + e.detail;
            }
            throw e;
        }
    });
    const got = JSON.stringify({words, verdicts});
    const want = JSON.stringify({words: c.words, verdicts: c.verdicts});
    if (got !== want) {
        failed++;
        process.stdout.write(`#${i} ${JSON.stringify(c.sql)}\n  want ${want}\n  got  ${got}\n`);
    }
});
process.stdout.write(`${fixture.cases.length - failed} of ${fixture.cases.length} SQL guard cases match\n`);
process.exit(failed ? 1 : 0);
