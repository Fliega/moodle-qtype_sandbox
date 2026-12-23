# Security policy

## Supported versions

| Version | Supported |
| --- | --- |
| 1.0.x | Yes |
| 0.1.x | No |

The sandbox question type runs on Moodle 4.5 LTS and later.

## Reporting a problem

Please don't open a public issue for security problems. Report them privately through
[GitHub security advisories](https://github.com/Fliega/moodle-qtype_sandbox/security/advisories/new)
(the **Security** tab, then **Report a vulnerability**).

Include what you found, the Moodle and plugin versions, and the steps to reproduce it.

Two kinds of problem matter most for this plugin. First, anything that lets student SQL or shell input touch the
server outside the sandbox (files, other databases, PHP execution) or keep a grading run alive past the time limit.
Second, answer leaks: if a student can see the reference solution, a hidden dataset or the expected output before the
quiz review settings allow it, please report it here.

## What happens next

- You get an acknowledgement within 5 working days.
- The problem is confirmed, fixed and released as a new version.
- The advisory is published after the fixed release is out (coordinated disclosure). You are credited in the release
  notes unless you'd rather stay anonymous.
