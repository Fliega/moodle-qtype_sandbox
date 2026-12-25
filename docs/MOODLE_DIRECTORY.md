# Listing for the Moodle plugins directory

## Name

SQL and terminal sandbox: database and Linux question type

## Short summary

Beta question type for SQL and Linux command line exercises in the Moodle quiz, 4.5 to 5.3. Students practise in the browser; the server runs the query or commands again and marks them, without a separate code execution server.

## Description

### Status: beta

This is version 1.0.0-beta3. Try it on a test site or in a quiz with little weight before you use it in an exam.

### The problem

Whether a student can write a JOIN shows when the query runs. The same is true of a pipeline with grep and awk. Many schools and universities cannot offer such tasks in a quiz, because running code usually means setting up and securing another machine. Marking queries by reading them takes hours, and small differences in style make it unfair.

### Four types of exercises

- SQL, write a query: the result table is marked
- SQL, change data or schema: the final state of the database is marked
- Terminal, investigate and extract: the output of the commands is marked
- Terminal, fix the system: the resulting files, permissions and owners are marked

Suitable courses are databases, data analysis, system administration, and security classes in which students read log files.

### What students work with

For SQL there is an editor with completion, a table list, a results grid, a query plan and a history. For the command line there is a terminal with its own small file system and common tools such as grep, sed, awk, find, jq and chmod. Both run in the browser. The answer field also works without JavaScript.

### Automatic marking

The browser result is never used for the mark. After submission, the server runs the answer on the visible dataset and on up to five hidden ones, for example an empty table, NULL values or a missing file. An answer that contains the expected values as constants does not pass those.

You can also require or forbid certain constructs, such as a window function, SELECT * or rm -rf, and set a penalty for each. Marks are given in parts or as all or nothing, or the plugin suggests a mark and the teacher decides.

If the server cannot run an answer because of a problem with the server or the question, the answer is not counted as wrong. It waits for manual grading.

### What the server needs

Terminal questions have no additional requirements. SQL questions need:

- the PHP extension sqlite3 or pdo_sqlite
- the path to the PHP command line program under Site administration > Server > System paths
- permission for PHP to start a process (proc_open and related functions)

With these, student SQL runs in a separate process that is stopped after a time limit, five seconds by default. Without them, SQL answers wait for manual grading.

### Set up and check

1. Install the plugin under Site administration > Plugins > Install plugins.
2. Open Plugins > Question types > SQL and terminal sandbox and read the readiness list at the top.
3. In a question bank, create a question, enter the data and your own solution, or import a table from a CSV file.
4. Choose Test seeds and reference solution to see the results before saving.

Random variables can give each student different data in the same question.

### Security

Student SQL runs in a temporary in-memory database and has no access to the Moodle database. Statements that would open files or load extensions are refused. Shell commands are emulated and never reach the operating system. An administrator can allow SQL to run inside the web request, but this is not recommended, because a slow query cannot be stopped reliably there.

### Personal data and permissions

Student answers are part of the quiz attempt and are handled by the privacy functions of Moodle. The plugin adds only the last settings of each question author, which its Privacy API provider exports. No data goes to external services. The usual question bank permissions decide who can write questions; there are no new ones.

### What it does not do

- The database language is SQLite. Functions that exist only in MySQL, PostgreSQL or Oracle are not available.
- The terminal imitates a shell. It has no network, no running processes and no package manager.
- If a terminal question asks for a value and not for a command, only the visible dataset is checked.
- The Moodle app is not supported.

## Tags

SQL, database, Linux, command line, bash, programming, question type, automatic grading

## Links

- Source code: https://github.com/Fliega/moodle-qtype_sandbox
- Documentation: https://github.com/Fliega/moodle-qtype_sandbox#readme
- Issue tracker: https://github.com/Fliega/moodle-qtype_sandbox/issues
