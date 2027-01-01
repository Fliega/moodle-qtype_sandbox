# Changelog

All notable changes to the SQL and terminal sandbox question type are listed here.

## 1.0.2

- Every template and stylesheet names its copyright holder and licence, as Moodle asks for. Nothing changes in use.

## 1.0.1

- Terminal questions with the comparison "exact": after an export and import, the line break at the end of the expected
  output was missing, and right answers were marked wrong.
- SQL results in the browser show whole numbers of more than 15 digits exactly. The last digits were wrong before.
- `CREATE` and `DROP` no longer report the number of rows that an earlier statement changed.
- If the SQL database could not be loaded in the browser, *Run* tries again. Before, every *Run* failed until *Reset* was
  pressed. A server that does not answer is given up after two minutes.
- When a statement runs into the time limit in a question that changes data, the message says that the data is back at the
  start.
- Messages and names with "$&" or "$$" are shown as they are.
- Questions with control characters in a seed can be imported again after an export.
- Files that were edited by hand no longer stop the import when a check holds a list instead of a path.
- The response history names steps without an answer. Before, it showed "Saved: {$a}".

## 1.0.0

Released on 2026-12-27. First stable version. The code is the same as in 1.0.0-beta5.

- All browser tests also run in Firefox now.

## 1.0.0-beta5

Released on 2026-12-26.

- Terminal questions: some commands could use up the memory of the server process before the memory limit applied, for
  example `seq` with a very large number or `sort` with the same file named forty times. The attempt of this student could
  then not be submitted. The limits now apply before the text is built. Many writes with `tee` stop at the time limit too.
- An answer above the size limit was still read for the rules. A very long answer could prevent the attempt from being
  submitted. It now gets no marks without being read.
- Names of datasets, hints and rule feedback were cut at a "<", so "What if p<0.05?" became "What if p" when the question
  was saved. They are kept as typed. Texts that were cut before have to be entered again.
- The editing form was replaced by the login page, and everything typed into it was lost, when somebody pressed *Test seeds
  and reference solution* after the session had ended. The form now stays and shows a message.
- CSV import: columns with leading zeros, such as postal codes, and whole numbers of more than 18 digits became numbers and
  lost digits. They stay text.
- Regrading with a version that asks for another kind of answer (SQL, terminal commands or a value) is refused with an
  explanation. Before, all answers silently became wrong.
- A comment at the end of a line inside a verification query joined the words of two lines.
- Answers filled in with *Use* in the history or *Add last command to answer* were not saved automatically by the quiz
  until the student typed something. If the browser was closed before, they were lost.
- On Moodle 4.5, texts for screen readers were visible in results and in the test report, a second file field stood next
  to *Load file*, the readiness list in the settings had no colours, and the editor had no background of its own. These
  pages look the same as on Moodle 5.3 now.
- SQL editor: when the tables were loaded only after the first word had been typed, no names were offered until the next
  key. The list opens now as soon as the tables arrive, but only while somebody is typing a word. An open list
  stays when another window comes to the front.

## 1.0.0-beta4

- Layout: a long line of code scrolls inside its box and no longer widens the page of a quiz.

## 1.0.0-beta3

Security release. Please update, and check the isolation setting afterwards (see `UPGRADING.md`).

- SQL isolation "Automatic" runs student SQL only in the separate PHP process. If that process cannot start, the answers
  wait for manual grading instead of running inside the web request or cron, where a slow query could not be stopped.
  Administrators can still choose to run SQL inside the request, with a clear warning.
- New check "SQL grading of sandbox questions" under Reports > System status. The check starts the process once instead of
  only looking at the settings.
- Terminal questions: the time and memory limits also apply inside long steps of `jq`, `awk`, `test` and brace expansion.
- Terminal questions: programs that nest functions or values very deeply, or give a function a value of the wrong type, no
  longer stop the submission with a PHP error. An unexpected error of the emulator leaves the answer for manual grading.
- Error messages in the authoring form escape texts from the question.
- Fixed: `jq`'s `limit` and `range` refuse values that are not numbers, and `awk` refuses `$--1`, like the real programs.
- The browser terminal has the same limits, and both are tested with the same cases.

## 1.0.0-beta2

- SQL editor: line numbers, completion of table and column names (also after an alias, and with `Ctrl+Space`).
- SQL results: run time, a row count badge and columns that sort on a click (ascending, descending, query order).
- Seed tools: upload a `.sql` or `.csv` file into an SQL seed, and load a CSV file into Import CSV.
- Terminal seed files: owner (`user` or `user:group`), folders and loading the content from a file, with checks of the
  path, permissions and owner before the entry is added.
- Behat scenarios for the editor, the results grid, the upload and the file form; Node checks of the new helpers in CI.

## 1.0.0-beta

First beta: the browser workbench, end-to-end tests and documentation.

- Student workbench. SQL questions get an editor with syntax highlighting, a table explorer with columns, keys and
  the first rows, a results grid, the query plan, a history of earlier queries and a reset to the dataset. Terminal
  questions get a terminal with history, tab completion, `Ctrl+C` and `Ctrl+L`, a file list with permissions and
  owners, "Run answer" and "Add last command to answer".
- SQL runs in a web worker on the bundled sql.js 1.17.0 and is stopped and reset after the time limit. It refuses the
  same statements as the server. The terminal is a JavaScript twin of the server's shell emulator.
- Light and dark colours follow the site's colour mode, or the author can fix one per question.
- Authoring form: "Test seeds and reference solution" runs on the server without reloading the form, CSV files can be
  imported as SQL tables, and files can be added to a terminal seed with a small form.
- Owners in terminal seeds may be written as `user:group`, as for `chown`.
- Fixed: the browser refused every SQL statement as a syntax error, and SQL errors left the workbench at "Running...".
- Fixed: the code editor and answer fields of the workbench did not use the full width of the question.
- Fixed: field labels in the authoring form were shown in a monospace font.
- Behat scenarios for creating, editing, previewing, grading, exporting and importing questions, with and without
  JavaScript.
- The JavaScript shell and SQL guard are checked in CI against the same cases as the PHP code.
- Screenshots and documentation of the workbench.

## 0.1.0

First development build: storage, settings, server-side runtimes, grading, authoring and review. Students answer in a
plain text field; the browser workbench is not part of this build yet.

- Database tables for question options, visible and hidden datasets, and structural rules.
- Upgrade step that compares existing tables with `install.xml` and keeps the data of tables left behind by an
  earlier build as `qtype_sandbox_old_*`.
- Moodle XML import and export of all question settings, datasets, rules, combined feedback and hints.
- Site settings: default mode and grading strategy, SQL isolation, time limit and size limits, with a readiness check
  for the server's SQLite driver, process isolation and the bundled browser SQL engine.
- Emulated shell for terminal questions: a virtual filesystem with permissions, pipes, redirections, loops, scripts and
  the common text utilities including `find`, `grep`, `sed`, `awk`, `jq` and `diff`. Nothing runs on the server itself,
  and time, memory, output and nesting are limited. Its output is tested against more than 1,600 commands recorded from
  the GNU tools.
- Server-side SQL runtime for both SQLite extensions of PHP. Each run gets its own in-memory database; statements that
  reach files, load extensions or change engine settings are refused, and rows, data size and time are limited.
- SQL runs in a separate PHP process when the PHP CLI path is set, so a query that never ends is stopped after the time
  limit and the datasets finished before it keep their result.
- Results of reference solutions are cached, unless they depend on the current time or on random values.
- Grading on the visible and hidden datasets with weights, partial credit for rows, columns, output lines and state
  changes, tolerance for numbers, and verification queries or filesystem checks.
- Final states are compared by what changed: an answer that does nothing scores zero, and damage costs marks.
- Structural rules that read the code instead of searching the text: comments and strings do not count, `rm -rf` also
  finds `rm -f -r`, and commands behind `sudo`, `xargs`, `find -exec` and `bash -c` are found. Query plan rules work with
  old and new SQLite versions.
- Random variables such as `n = 3..5` or `city = Berlin|Wien`, used as `{{name}}` in the question, seeds, solution, checks
  and rules.
- Answers that cannot be graded because of a problem of the server or the question wait for manual grading instead of being
  marked wrong, and are logged with the reason.
- Grading strategy where the teacher decides, with the automatic result as a suggestion.
- Privacy provider for the remembered defaults of question authors.
- Authoring form with sections for the task, datasets, grading, structural rules and what students see. On saving, the
  seeds and the reference solution run for up to three variants, the solution must get full marks, and each problem is
  shown at the field that causes it. A server without SQL support never blocks saving.
- "Test seeds and reference solution" button that shows the result of the reference solution, the tables and files of
  each seed, and fills empty expected results.
- Review report per dataset with passed checks, differences to the expected result, violated rules and penalties. Hidden
  datasets show students only their name, result and hint unless the author reveals them, and expected values appear
  only when the right answer is shown.
- Suggested mark and full report for teachers when the teacher grades.
- Web service `qtype_sandbox_run_reference` for the authoring form.
- Backup and restore of question options, datasets and rules, including duplicate detection on restore.
