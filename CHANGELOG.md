# Changelog

All notable changes to the SQL and terminal sandbox question type are listed here.

## 0.1.0

First development build: storage, settings, server-side runtimes and grading. Questions can be imported from Moodle XML,
but the authoring form and the student workbench are not part of this build yet.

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
