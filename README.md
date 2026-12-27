# SQL and terminal sandbox question type for Moodle

A question type for practical SQL and Linux command line tasks. Students work in an SQL editor or a terminal that runs in
their browser, and the server runs the submitted answer again to grade it.

[![CI](https://github.com/Fliega/moodle-qtype_sandbox/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Fliega/moodle-qtype_sandbox/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/Fliega/moodle-qtype_sandbox?include_prereleases&label=release)](https://github.com/Fliega/moodle-qtype_sandbox/releases)
![Moodle 4.5 to 5.3](https://img.shields.io/badge/Moodle-4.5%20to%205.3-f98012)
[![License: GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

[Features](#features) · [Compatibility](#compatibility) · [Quality](#quality) · [Installation](#installation) ·
[Usage](docs/usage.md) · [Changelog](CHANGELOG.md) · [Support](SUPPORT.md)

![SQL workbench with table explorer, highlighted query and results](docs/screenshots/sql-workbench.png)

## Overview

Practical database and command line tasks usually require a separate execution server. This question type runs the
workbench of the student in the browser, with SQLite compiled to WebAssembly and an emulated shell. No Jobe server, Docker
host or external service is involved.

On submission, the server runs the answer against the visible dataset and against hidden datasets with edge cases, and
grades the result. What the browser shows is never used for grading.

> **Status:** This is a beta release (1.0.0-beta5), tested on Moodle 4.5 to 5.3. Test it on a staging site or in a
> low-stakes quiz before using it in exams.

## Features

### Question modes

| Mode | Graded on |
| --- | --- |
| SQL: write a query | The result table |
| SQL: change data or schema | The final state of the database |
| Terminal: investigate and extract | The command output |
| Terminal: fix the system | The resulting files, permissions and ownership |

### Workbench

- SQL editor with highlighting, completion, table explorer, query plan and history, based on SQLite (sql.js, included in
  the plugin)
- Terminal with a virtual filesystem and a POSIX shell emulator: pipes, redirections, `grep`, `awk`, `sed`, `find`, `jq`,
  `sort`, `uniq`, `cut`, `chmod`, `chown` and more

### Grading

- Grading on the server only. SQL runs in an in-memory SQLite database in a separate PHP process with a hard time limit.
  Shell answers are replayed by a PHP implementation of the emulator.
- Up to five hidden datasets, for example with empty tables, NULLs, ties or missing files, so that hardcoded answers fail
- Structural rules that require or forbid constructs such as `JOIN`, window functions, `SELECT *` or `rm -rf`, each with
  its own penalty, and checks of the SQLite query plan for index use
- Three strategies: weighted partial credit, all or nothing, or an automatic suggestion that the teacher confirms
- Review with the result per dataset, expected and actual results side by side, and the model solution

### Authoring

- Random variables in the question text, seeds and reference solution, so that students receive different data
- CSV import, file upload and a form for terminal files
- Test of the seeds and the reference solution without saving the question

## Screenshots

| Terminal question | Review with test results |
| --- | --- |
| ![Terminal with file list and command output](docs/screenshots/terminal.png) | ![Review showing passed datasets and the model solution](docs/screenshots/review.png) |
| **Dark theme** | **Testing seeds while authoring** |
| ![SQL workbench in the dark theme](docs/screenshots/sql-workbench-dark.png) | ![Authoring form with the results of the reference solution](docs/screenshots/authoring.png) |

**Adding a file to a terminal seed**

![File form of a terminal seed with path, content, permissions and owner](docs/screenshots/seed-files.png)

## Compatibility

| | |
| --- | --- |
| Component | `qtype_sandbox` |
| Install path | `question/type/sandbox` |
| Moodle | 4.5 LTS to 5.3 LTS |
| PHP | 8.1 or later, as required by the Moodle release |
| Databases | PostgreSQL and MariaDB (tested) |
| Release | 1.0.0-beta5 (beta) |
| Dependencies | No other plugins. sql.js 1.17.0 (MIT) is included. |

Grading SQL questions has additional server requirements. Terminal questions do not need them.

- The PHP extension `sqlite3` or `pdo_sqlite`
- The path to the PHP CLI under *Site administration > Server > System paths*
- The PHP functions `proc_open`, `proc_get_status`, `proc_terminate` and `proc_close`

Student SQL then runs in a separate process with a hard time limit. Without that process, SQL answers wait for manual
grading.

## Quality

| What | How much, version 1.0.0-beta5 |
| --- | --- |
| Unit tests | 2,034 tests with 4,846 checks, on Moodle 4.5 (PostgreSQL) and 5.3 (PostgreSQL, MariaDB) |
| Browser tests | 18 scenarios with 255 steps in Chrome on Moodle 5.3 |
| Shell and SQL engine | 1,612 commands compared with the output of bash, the GNU tools and jq, in PHP and in JavaScript, and 104 further checks of the browser code |
| Trial with realistic data | 300 students, 12 questions of all modes and grading strategies, two quizzes with 300 attempts each: 7,200 marks compared with a separate calculation, 384 answers in eight question behaviours, regrading, backup and two restores, copy, course reset, deletion of personal data |
| Load | 60 students finish a quiz of 12 questions at the same moment: all graded after 7 seconds |
| Security | 45 hostile SQL answers and more than 100 hostile terminal answers (files of the server, endless loops, very large output), broken answers sent directly to the site, and the web service called by every role |

Not tested: Safari, screen readers, Moodle on Windows servers, and more than 60 students who finish at the same moment. The
figures do not replace a trial on your own site. The [test
plan](https://github.com/Fliega/moodle-qtype_sandbox/blob/main/docs/TEST_PLAN.md) describes all cases, the test data and the
measured times.

## Installation

1. Download the ZIP file from the [releases page](https://github.com/Fliega/moodle-qtype_sandbox/releases) and upload it
   under *Site administration > Plugins > Install plugins*. Alternatively, copy the plugin to `question/type/sandbox`
   (`public/question/type/sandbox` in Moodle 5.1 and later).
2. Open *Site administration > Notifications* and complete the installation.
3. Open *Site administration > Plugins > Question types > SQL and terminal sandbox* and check the readiness list. *Process
   isolation* must be fine before SQL questions are used. *Reports > System status* shows the same check.

To uninstall the plugin, delete its questions and use *Site administration > Plugins > Plugins overview*. All plugin
tables, settings and preferences are removed. To hide the question type without uninstalling it, disable it under *Site
administration > Plugins > Question types > Manage question types*.

## Configuration

| Setting | Default | Purpose |
| --- | --- | --- |
| Default sandbox mode | SQL: write a query | Mode preselected for new questions |
| Default grading strategy | Weighted partial credit | Strategy preselected for new questions |
| SQL execution isolation | Automatic | Run student SQL in a separate PHP process, or leave the answers for manual grading when it cannot start. Running inside the web request has to be chosen explicitly and is not recommended. |
| Time limit per grading run | 5 seconds | Hard limit for one answer across all datasets |
| Maximum answer size | 64 KB | Longer answers are not run |
| Maximum seed size | 2 MB | Upper limit for each dataset |
| Maximum result rows compared | 5000 | Larger results fail the comparison |
| Rows shown in the browser | 500 | Size of the results grid of the student |

## Usage

Typical uses are database courses (joins, aggregation, window functions, data cleaning, schema changes and indexes),
Linux and DevOps courses (file permissions, configuration repair, shell scripts) and incident response (log analysis with
`grep`, `awk` and `jq`).

The answer field is what counts. The server runs it again on every dataset when the attempt is submitted, and it also
works without JavaScript. The workbench, its keyboard shortcuts and the authoring tools are described in
[docs/usage.md](docs/usage.md).

### Answers that cannot be graded

If the server cannot run SQL or start the separate process, or if a seed or the reference solution of a question fails,
the answer is not marked wrong. It waits for manual grading, and the event *Sandbox answer could not be graded* in the
logs names the reason. After the cause is fixed, the attempts can be regraded.

## Web services

| Function | Purpose |
| --- | --- |
| `qtype_sandbox_run_reference` | Runs the seeds and the reference solution of a question that is being edited, and returns the problems found and the result tables. Available through AJAX only. Needs `moodle/question:add`, `moodle/question:editmine` or `moodle/question:editall` in the given context. |

## Security and privacy

- The question type adds no capabilities. The core question capabilities apply.
- Terminal commands are emulated. Nothing is executed on the operating system of the server.
- Student SQL runs in an in-memory database without access to the Moodle database. Statements that reach files, load
  extensions or change engine settings are refused.
- Time, memory, output and nesting are limited for terminal answers; time, rows and data size are limited for SQL answers.
- Student answers are stored in the attempt data of the Moodle question engine, which the core privacy provider covers.
  The plugin itself stores only the defaults an author last used for new questions, and its privacy provider exports them.

## Backup and restore

Backups and Moodle XML files contain the question options, datasets and rules.

## Known limitations

- The shell is an emulator, not a real Linux system. There are no processes, networking or package managers.
- SQL answers cannot use `ATTACH`, `VACUUM`, `PRAGMA`, virtual tables, `zeroblob()` or `randomblob()`. Recursive queries
  need the permission of the author.
- Structural rules do not find a command whose name comes from a variable, or commands in script files that the student
  writes.
- When a terminal question asks for a value instead of a command, the value is compared on the visible dataset only.
  Hidden datasets, checks and rules are not used.
- The terminal of the browser cannot interrupt a single regular expression. A pattern such as `(a+)+$` on a long line can
  make the page of the student unresponsive. On the server such a pattern ends at a limit.
- If the isolation setting is changed to run SQL inside the web request, the time limit is only checked between result
  rows and statements. A query that works for a long time without returning a row can then block a web server process or
  cron.
- The SQL dialect is SQLite in the browser and on the server. The two SQLite versions should be close for identical
  results.

## Roadmap

- Statistics per dataset and rule across all attempts of a quiz
- More shell utilities, and a step-by-step replay of the terminal session of a student for teachers
- Moodle app support

## Support and contributing

- Questions, bug reports and feature requests: [SUPPORT.md](SUPPORT.md)
- Security problems: [SECURITY.md](SECURITY.md)
- Development and pull requests: [CONTRIBUTING.md](CONTRIBUTING.md)
- Version history: [CHANGELOG.md](CHANGELOG.md)

## License

Copyright 2026 [Fliega](https://github.com/Fliega). Licensed under the [GNU General Public License v3 or later](LICENSE).
Provided without warranty; use at your own risk.
