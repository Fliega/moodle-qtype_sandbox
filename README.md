<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/hero-dark.svg"><img src="docs/images/hero-light.svg" width="100%" alt="SQL and terminal sandbox, a Moodle question type. In the browser, a query that counts orders per customer looks right. On the server it passes the data the student saw and one hidden dataset, and fails for a customer without orders: 1 instead of 0."></picture>

<p align="center">
<a href="https://github.com/Fliega/moodle-qtype_sandbox/releases"><img src="docs/images/button-download.svg" width="124" alt="Download"></a>
<a href="docs/usage.md"><img src="docs/images/button-usage.svg" width="148" alt="The workbench"></a>
<a href="#before-sql-questions"><img src="docs/images/button-check.svg" width="156" alt="Before you start"></a>
</p>

The query works on the table the student can see. It counts wrongly as soon as a customer has no orders, and a hidden dataset
finds that out. Students get an SQL editor and a terminal in the quiz page, and you need no Docker host, no Jobe server and
no other service.

| Task | Marked by |
|---|---|
| Write a query | the result table |
| Change data or a schema | the database afterwards |
| Find something with `grep`, `awk`, `jq` ... | the output of the commands |
| Repair a broken system | files, permissions and owners afterwards |

You add up to five hidden datasets, and rules such as "must use a `JOIN`" or "no `SELECT *`", each with a penalty. Seeds and
the solution can hold random values, so neighbours get different data.

### Before SQL questions

Terminal questions work at once. SQL questions need three things on the server:

- the PHP extension `sqlite3` or `pdo_sqlite`
- the path to the PHP CLI under *Site administration > Server > System paths*
- the PHP functions `proc_open`, `proc_get_status`, `proc_terminate` and `proc_close`

The readiness list in the plugin settings tells you what is missing. Until *Process isolation* is fine there, SQL answers are
not marked wrong. They wait for you to mark them.

<details>
<summary><b>Is it safe to run what students type?</b> Commands never reach the operating system.</summary>

<br>

The shell is an emulator with its own files. SQL runs in a separate PHP process, in a database in memory, with a hard time
limit and without access to Moodle's database. Statements that reach files, load extensions or change the engine are refused.
Do not switch the isolation to run SQL inside the web request: a slow query can then block a server process.

</details>

<details>
<summary><b>How real is it?</b> SQLite, and a shell without processes or a network</summary>

<br>

The dialect is SQLite on both sides. `ATTACH`, `VACUUM`, `PRAGMA` and virtual tables are not available, and recursive queries
need your permission. The terminal has pipes, redirections and the usual text tools, but no package manager. A badly written
regular expression can freeze the page of the student; the server stops it at a limit.

</details>

## Quality

<details>
<summary>2,042 unit tests, and 1,612 shell commands compared with bash, the GNU tools and jq. Not tried on Safari or Windows servers.</summary>

<br>

| What | How much (version 1.0.1) |
|---|---|
| Unit tests | 2,042 tests with 4,874 checks, Moodle 4.5 and 5.3, each with PostgreSQL and MariaDB |
| Browser tests | 19 scenarios with 287 steps in Chrome on Moodle 4.5 and 5.3; in Firefox with version 1.0.0 |
| JavaScript tests | 62 tests in Node.js 22 for the terminal, the SQL engine and the form of the author |
| Emulator (beta5) | 1,612 commands compared with the real tools, in PHP and in JavaScript |
| Trial (beta5) | 300 students, 12 questions, 7,200 marks compared with a separate calculation |
| Load (beta5) | 60 students finish 12 questions at the same moment: all graded after 7 seconds |
| Attacks (beta5) | 45 hostile SQL answers and more than 100 hostile terminal answers |

The trials marked beta5 were not repeated with 1.0.1. Not tested: Safari, screen readers, Moodle on Windows servers, and more than 60
students who finish at the same moment. Use the [test plan](docs/TEST_PLAN.md) for a trial on your own site.

</details>

**Install** on Moodle 4.5 to 5.3: upload the ZIP under *Site administration > Plugins > Install plugins*, or copy it to
`question/type/sandbox` (from Moodle 5.1 `public/question/type/sandbox`).

---

<p align="center"><a href="docs/reference.md">Reference</a> | <a href="CHANGELOG.md">Changes</a> | <a href="SUPPORT.md">Help</a> | <a href="SECURITY.md">Security</a> | <a href="CONTRIBUTING.md">Contribute</a> | <a href="LICENSE">GPL v3 or later</a>, by <a href="http://fliega.com">Fliega</a>, no warranty</p>
