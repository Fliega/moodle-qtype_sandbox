# SQL and terminal sandbox for Moodle (`qtype_sandbox`)

[![Moodle Plugin CI](https://github.com/Fliega/moodle-qtype_sandbox/actions/workflows/ci.yml/badge.svg)](https://github.com/Fliega/moodle-qtype_sandbox/actions/workflows/ci.yml)
![Moodle 4.5 to 5.3+](https://img.shields.io/badge/Moodle-4.5%20to%205.3%2B-f98012)
![License GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)

A question type for hands-on SQL and Linux command line tasks. Students write queries in an SQL editor or work in a
terminal, both running entirely in their browser. When they submit, the server runs their answer again against the
visible dataset and against hidden edge-case datasets, and grades the result. No Jobe server, Docker host or external
service is involved.

> **Status: beta (1.0.0-beta3).** All features are complete and tested on Moodle 4.5 and 5.3. Try it on a test site or
> in a low-stakes quiz before using it in exams.

![SQL workbench with table explorer, highlighted query and results](docs/screenshots/sql-workbench.png)

## Features

- **Four modes.** Write an SQL query graded on its result table; change data or schema with SQL graded on the final
  database state; investigate files and logs in a terminal graded on the command output; or repair a system in a
  terminal graded on the resulting files, permissions and ownership.
- **Runs in the browser.** SQLite (sql.js, bundled with the plugin) and a virtual filesystem with a POSIX shell
  emulator: pipes, redirections, `grep`, `awk`, `sed`, `find`, `jq`, `sort`, `uniq`, `cut`, `chmod`, `chown` and more.
  Works offline and in Safe Exam Browser.
- **Graded on the server, never in the browser.** SQL runs in an in-memory SQLite database (optionally in a separate
  PHP process with a hard time limit); shell answers are replayed by a PHP twin of the emulator.
- **Hidden datasets.** Up to five extra datasets (empty tables, NULLs, ties, missing files) make hardcoded answers fail.
- **Structural rules.** Require or forbid constructs such as `JOIN`, window functions, `SELECT *` or `rm -rf`, each with
  its own penalty, and check the SQLite query plan for index use.
- **Randomised variables.** Values inserted into the question text, seeds and reference solution, so neighbours get
  different data.
- **Three grading strategies.** Weighted partial credit, all or nothing, or an automatic suggestion the teacher
  confirms.
- **Review diagnostics.** Pass or fail per dataset, expected and actual results side by side, and the model solution.

## Screenshots

| Terminal question | Review with test results |
| --- | --- |
| ![Terminal with file list and command output](docs/screenshots/terminal.png) | ![Review showing passed datasets and the model solution](docs/screenshots/review.png) |
| **Dark colour mode** | **Testing seeds while authoring** |
| ![SQL workbench in dark mode](docs/screenshots/sql-workbench-dark.png) | ![Authoring form with the results of the reference solution](docs/screenshots/authoring.png) |
| **Adding a file to a terminal seed** | |
| ![File form of a terminal seed with path, content, permissions and owner](docs/screenshots/seed-files.png) | |

## The workbench

- **SQL:** type in the editor and press Run or `Ctrl+Enter` (`Cmd+Enter` on a Mac). Selected text runs on its own.
  Table and column names are offered while typing (and with `Ctrl+Space`); after `alias.` only that table's columns
  are offered. Each run shows its time and row count, and a click on a column heading sorts the results.
  Query plan shows how SQLite runs the query, Reset restores the dataset and History brings back earlier queries.
  The table list next to the editor shows columns, keys and the first rows.
- **Terminal:** commands run in a virtual filesystem; arrow keys browse the history, `Tab` completes paths, `Ctrl+C`
  clears the line and `Ctrl+L` the screen. Run answer runs the whole answer from a fresh filesystem, and Add last command
  to answer copies the latest command into the answer field.
- Everything in the workbench is a convenience for the student: what counts is the answer field, which the server runs
  again on every dataset when the attempt is submitted. Without JavaScript the answer field still works.
- Press `Escape` in the editor before `Tab` to move on to the next field with the keyboard.

## Authoring tools

Below each seed field of the question form:

- **SQL:** Import CSV turns pasted CSV (or a loaded `.csv` file) into `CREATE TABLE` and `INSERT` statements, with
  `INTEGER` and `REAL` columns where every value is a number and empty values as `NULL`. Upload .sql or .csv appends a
  `.sql` file as it is, or a CSV file as a table named after the file (up to 1 MB).
- **Terminal:** Add a file adds a file or folder to the seed with its content (typed or loaded from a file),
  permissions and owner (`user` or `user:group`).
- Test seeds and reference solution runs the reference solution on every dataset without saving the question.

## Use cases

- Database courses: joins, aggregation, window functions, data cleaning, schema changes and indexes.
- Linux and DevOps courses: file permissions, configuration repair, shell scripts.
- Security and incident response: log forensics with `grep`, `awk` and `jq`.

## Requirements

- Moodle 4.5 LTS to 5.3 (also tested against Moodle main).
- PHP 8.1 or later with the `sqlite3` or `pdo_sqlite` extension for grading SQL questions.
- For automatic grading of SQL questions: the path to the PHP CLI set under Site administration > Server > System paths,
  and `proc_open`, `proc_get_status`, `proc_terminate` and `proc_close` allowed. Student SQL then runs in a separate
  process with a hard time limit. Without that process, SQL answers wait for manual grading. Terminal questions do not
  need it.

## Installation

1. Download the latest release zip from the [releases page](https://github.com/Fliega/moodle-qtype_sandbox/releases).
2. Install it under Site administration > Plugins > Install plugins, or unzip it to `question/type/sandbox`
   (`public/question/type/sandbox` from Moodle 5.1).
3. Visit Site administration > Notifications to complete the installation.
4. Open Site administration > Plugins > Question types > SQL and terminal sandbox and check the readiness list.
   "Process isolation" must be fine before you use SQL questions; Reports > System status shows the same check.

To uninstall, use Site administration > Plugins > Plugins overview. All plugin tables, settings and preferences are
removed. To hide the question type without uninstalling it, disable it under Site administration > Plugins >
Question types > Manage question types.

## Configuration

| Setting | Default | What it does |
| --- | --- | --- |
| Default sandbox mode | SQL: write a query | Mode preselected for new questions. |
| Default grading strategy | Weighted partial credit | Strategy preselected for new questions. |
| SQL execution isolation | Automatic | Run student SQL in a separate PHP process, or leave the answers for manual grading when it cannot start. Running inside the web request has to be chosen explicitly and is not recommended. |
| Time limit per grading run | 5 seconds | Hard limit for one answer across all datasets. |
| Maximum answer size | 64 KB | Longer answers are not run. |
| Maximum seed size | 2 MB | Upper limit for each dataset. |
| Maximum result rows compared | 5000 | Larger results fail the comparison. |
| Rows shown in the browser | 500 | Size of the student's results grid. |

## Capabilities, privacy and web services

The question type uses the core question capabilities (`moodle/question:add`, `moodle/question:editall` and so on).
Student answers are stored in the question engine's attempt data, which the core privacy provider covers. The plugin itself
stores only the defaults an author last used for new questions, and its privacy provider exports them.

One web service, `qtype_sandbox_run_reference`, runs the seeds and the reference solution of a question that is being
edited and returns the problems found and the result tables. It needs `moodle/question:add`, `moodle/question:editmine` or
`moodle/question:editall` in the given context and is available through AJAX only.

## When an answer cannot be graded

If the server cannot run SQL or start the separate process for it, or a seed or the reference solution of a question fails,
the answer is not marked wrong. It waits for manual grading, and the event "Sandbox answer could not be graded" in the logs
names the reason. Fix the cause and regrade the attempts.

## Known limitations

- The shell is an emulator, not a real Linux system: there are no processes, networking or package managers.
- SQL answers cannot use `ATTACH`, `VACUUM`, `PRAGMA`, virtual tables, `zeroblob()` or `randomblob()`. Recursive queries
  need the author's permission.
- Structural rules do not find a command whose name comes from a variable, or commands in script files the student writes.
- If the isolation setting is changed to run SQL inside the web request, the time limit is only checked between result rows
  and statements. A query that works for a long time without returning a row can then block a web server process or cron.
- SQL dialect is SQLite in the browser and on the server; the two SQLite versions should be close for identical results.

## Roadmap

- Statistics per dataset and rule across all attempts of a quiz.
- More shell utilities and a step-by-step replay of a student's terminal session for teachers.
- Moodle App support.

## Development

- PHPUnit and Behat run with `moodle-plugin-ci`. The browser engines are checked with Node.js 20 or later:

  ```bash
  node --import ./tests/js/register.mjs tests/js/shell_conformance.mjs
  node --import ./tests/js/register.mjs tests/js/shell_seed.mjs
  node --import ./tests/js/register.mjs tests/js/editor_tools.mjs
  node --import ./tests/js/register.mjs tests/js/sql_guard.mjs
  ```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Security problems: see [SECURITY.md](SECURITY.md).

## License

GNU General Public License v3 or later. See [LICENSE](LICENSE).

Copyright 2026 [Fliega](https://github.com/Fliega). Use at your own risk.
