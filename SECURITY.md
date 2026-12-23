# Security policy

## Supported versions

Security fixes are made for the latest release. SQL and terminal sandbox supports Moodle 4.5 LTS and later; see the README for the tested
versions.

## Reporting a vulnerability

Do not report security problems in public issues, discussions or pull requests. Use
[private vulnerability reporting](https://github.com/Fliega/moodle-qtype_sandbox/security/advisories/new) instead (**Security** tab, **Report a vulnerability**).

Include the plugin version, the Moodle version, the steps to reproduce the problem and the impact you see. Leave out
personal data, passwords and tokens.

## Scope

Two kinds of problem matter most for this plugin. First, anything that lets student SQL or shell input touch the
server outside the sandbox (files, other databases, PHP execution) or keep a grading run alive past the time limit.
Second, answer leaks: if a student can see the reference solution, a hidden dataset or the expected output before the
quiz review settings allow it, please report it here.

## Process

1. Reports are acknowledged within 5 working days.
2. The problem is confirmed and fixed, and a new version is released.
3. The advisory is published after the fixed release is available (coordinated disclosure). Reporters are credited unless
   they prefer to stay anonymous.
