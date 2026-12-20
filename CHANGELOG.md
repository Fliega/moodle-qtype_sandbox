# Changelog

All notable changes to the SQL and terminal sandbox question type are listed here.

## 0.1.0

First development build: storage, settings and repository setup. Questions of this type cannot be created or
attempted yet.

- Database tables for question options, visible and hidden datasets, and structural rules.
- Upgrade step that compares existing tables with `install.xml` and keeps the data of tables left behind by an
  earlier build as `qtype_sandbox_old_*`.
- Moodle XML import and export of all question settings, datasets, rules, combined feedback and hints.
- Site settings: default mode and grading strategy, SQL isolation, time limit and size limits, with a readiness check
  for the server's SQLite driver, process isolation and the bundled browser SQL engine.
