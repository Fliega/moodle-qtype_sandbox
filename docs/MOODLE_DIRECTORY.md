# Listing for the Moodle Marketplace

## Name

SQL and terminal sandbox: database and Linux question type

## Short summary

SQL and Linux command line questions for the Moodle quiz. Students write queries or shell commands in the browser; the server runs them again on hidden data and marks them. No Docker host or code server needed. For Moodle 4.5 to 5.3.

## Description

`Question type [question/type/sandbox]`

Students write SQL queries or Linux commands in the quiz, and Moodle runs and marks them. Both work in the browser, so you need no other plugin and no extra server.

**Highlights**

- **SQL editor**: with tables to look at, results below and query plans
- **Hidden data**: the answer runs again on data students have never seen
- **Terminal**: search log files with grep and awk, or repair wrong permissions
- **Safe for the server**: the terminal is imitated, and no command reaches the operating system
- **Helpful review**: own result beside the expected one, with a hint
- **Rules**: for example no SELECT *, with a small deduction
- **Quick to write**: import a table from CSV and test your solution before saving
- **Random values**: neighbours work on different data

*Limits: The database is SQLite, so nothing that exists only in MySQL, PostgreSQL or Oracle. SQL marking needs a PHP extension for SQLite on the server. Not available in the Moodle app. Not yet tried in Safari.*

## Pictures

The first picture is the header drawing of the README as a still PNG. The others are screenshots of a running Moodle, in this order:

1. SQL and terminal sandbox, a Moodle question type. In the browser, a query that counts orders per customer looks right. On the server it passes the data the student saw and one hidden dataset, and fails for a customer without orders: 1 instead of 0.
2. An SQL question in a quiz. The student has written a query that counts the orders of each customer, and the result with four customers is shown below the editor.
3. The feedback after submitting. The visible dataset passed, the hidden one failed: for a customer without orders the query shows 1, but the expected result is 0. Both tables stand side by side.
4. A Linux question. The student looks for the address with the most failed logins in a log file. The command is in the answer box, and the terminal below shows its output: 23 attempts from one address.
5. A question about file permissions. In the terminal, the student lists the files, changes the key with chmod 600 and lists them again. The command is also in the answer box.
6. The editing form for teachers with a hidden dataset. One SQL line adds a customer without orders, with a hint and a weight. A button tests the datasets and the reference solution.

## Tags

SQL, database, Linux, command line, bash, programming, question type, automatic grading

## Links

- Source code: https://github.com/Fliega/moodle-qtype_sandbox
- Documentation: https://github.com/Fliega/moodle-qtype_sandbox#readme
- Issue tracker: https://github.com/Fliega/moodle-qtype_sandbox/issues
