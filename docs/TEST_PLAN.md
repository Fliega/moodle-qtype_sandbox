# Test plan

Tester: ______  Date: ______  Version: ______  Moodle: ______  Database: ______  Browser: ______

## Setup

- Moodle 4.5 to 5.3 with PHP 8.1 or later, PostgreSQL or MariaDB, on a site that is only for testing
- The plugin in `question/type/sandbox` (from Moodle 5.1 on `public/question/type/sandbox`) and installed under *Site
  administration > Notifications*
- The path to the PHP CLI under *Site administration > Server > System paths*. *Reports > System status* must show "SQL
  grading of sandbox questions" as OK, otherwise SQL answers wait for manual grading.
- *Site administration > Development > Debugging* on DEVELOPER, and `composer install` in the folder of Moodle. The
  script below needs both.
- Chrome or Firefox, and the phone view of the browser with 390 pixels width

From the folder of Moodle (below `public` from Moodle 5.1 on):

```bash
php question/type/sandbox/tests/real/seed.php --students=300 --password=choose-one
```

The script takes about a minute. It prints the addresses of the quizzes and the names of the people. Delete the course
afterwards to remove everything except the people.

## Test data

| Data | Content |
|---|---|
| Course | "Trial A & B (sandbox)", six separate groups, among them `Lab "B" & <i>co</i>` |
| Students | 300, names such as `<b>Ann</b>`, D'Arcy, 李 and Мария; every fiftieth is in no group |
| `...teacher` | teacher, sees all groups |
| `...tutor` | non-editing teacher, only in `Lab "B" & <i>co</i>` |
| `...nogroup` | non-editing teacher without a group |
| Quiz "Sandbox: all kinds" | 12 questions, deferred feedback, one finished attempt per student |
| Quiz "Sandbox: several tries" | the same questions, "Interactive with multiple tries" |
| Answers | right, partly right, wrong and empty for each question |

| Question | Setting | Partly right answer | Mark |
|---|---|---|---|
| SQL 1 | three datasets, two of them hidden with hints | the second column is missing | 0.50 |
| SQL 2 | exact order and column names, all or nothing | ascending instead of descending | 0 |
| SQL 3 | variables, two rules with 20 % and 10 % | `SELECT *` and no `JOIN` | 0.70 |
| SQL 4 | change data | one of two tables is right | 0.50 |
| SQL 5 | index, query plan must use it | index on another column | 0 |
| SQL 6 | the teacher decides | waits for manual grading | - |
| SQL 7 | recursive query allowed | 9 of 10 rows | 0.95 |
| Terminal 1 | output of a command, hidden dataset | one address too many | 0.83 |
| Terminal 2 | the value counts, not the command | `/log` instead of `/login` | 0 |
| Terminal 3 | content and permissions, rule against `rm` | permissions not changed | 0.50 |
| Terminal 4 | two checks for files | folder without the file | 0.50 |
| Terminal 5 | order of lines ignored | one of three lines | 0.67 |

The right and partly right answers are in `tests/real/sample_data.php`.

## Automatic tests

| What | Command | Passed when |
|---|---|---|
| Unit tests | `vendor/bin/phpunit --testsuite qtype_sandbox_testsuite` | no failures, no deprecations |
| One test | `vendor/bin/phpunit --filter test_memory_of_large_texts` | no failures |
| Browser tests | `php admin/tool/behat/cli/run.php --tags=@qtype_sandbox` | all scenarios pass |
| JavaScript tests, in the folder of the plugin, Node.js 22.15 or later | `node --test 'tests/js/*.test.mjs'` | `fail 0` |
| Browser shell | `node --import ./tests/js/register.mjs tests/js/shell_conformance.mjs` in the plugin | all commands pass |
| Editor, seeds, SQL guard | the same with `editor_tools.mjs`, `shell_seed.mjs` and `sql_guard.mjs` | all checks pass |
| Style | `moodle-plugin-ci phpcs --max-warnings 0 question/type/sandbox` | no output |
| JavaScript and styles | `npx grunt amd stylelint` in the plugin | no changes in `amd/build` |

Cases marked (automatic) are also covered by one of these tests. Try them by hand after changes to the page.

## Short round

- [ ] TP-01 *Reports > System status*: "SQL grading of sandbox questions" is OK.
- [ ] TP-02 Preview SQL 1 as `...teacher`, write `SELECT * FROM customers` and press *Run*. Four rows appear, a click on a
  column sorts them. (automatic)
- [ ] TP-03 Submit the right answer of SQL 1. The review lists three datasets as passed. (automatic)
- [ ] TP-04 Preview Terminal 1, type `cat access.log`, then `grep 403 access.log`, and press *Add last command to answer*.
  The second command is in the answer field. (automatic)
- [ ] TP-05 Terminal 3: `chmod 600 key.pem` in the terminal changes the file list next to it; *Reset* brings the old
  permissions back. (automatic)
- [ ] TP-06 Edit SQL 1 and press *Test seeds and reference solution*. The result of each dataset appears, nothing is
  saved. (automatic)
- [ ] TP-07 Load a small CSV file into a seed. A table with its columns and rows is added. (automatic)
- [ ] TP-08 Export the category as Moodle XML and import it elsewhere. The preview works. (automatic)
- [ ] TP-09 Open a review and an attempt with 390 pixels width. Long lines scroll inside their box, not the page.
- [ ] TP-10 The same pages in the dark theme. Editor, terminal, results and test report are readable.
- [ ] TP-11 Look at the browser console on the attempt, the review and the form. No errors of the plugin.
- [ ] TP-82 On Moodle 4.5, open an attempt, a review, the form and the settings with 390 and with 1366 pixels width. No
  text such as "differs" is visible next to a marked line, each *Load file* button stands alone, and "Ready" and "Action
  needed" are green and red.

## SQL workbench, as a student

- [ ] TP-20 `SELECT * FROM nosuch`: the message names the missing table, the page stays usable. (automatic)
- [ ] TP-21 SQL 1: `DELETE FROM customers` is refused with a sentence, because the question only allows queries.
- [ ] TP-22 SQL 4: delete rows, run a `SELECT`, press *Reset*. All rows are back.
- [ ] TP-23 `SELECT '<b>x</b>' AS "<i>y"`: value and column name appear as text, in the editor and in the result.
- [ ] TP-24 SQL 7: a recursive query without an end stops after the time limit with a message, and the next query works.
- [ ] TP-25 *History* lists the queries. *Use* puts one back into the editor, and the quiz saves it automatically after a
  minute.
- [ ] TP-26 Type `SELECT na` and wait: the editor offers `name`. Tab moves on to the next control. (automatic)
- [ ] TP-83 Set the browser to a slow network, open the preview, click into the editor and type `SELECT na` at once. The
  list with `name` opens by itself when the tables have arrived. Do it again and press Escape, click into the text or
  paste something before that: no list opens. (automatic)
- [ ] TP-28 `SELECT 123456789012345678 AS id`: all 18 digits are in the result, and a click on the column sorts such numbers
  by their value. (automatic)
- [ ] TP-29 SQL 4: `INSERT` one row, then `CREATE INDEX i ON customers (name)`. The second statement does not report the row
  of the first one. (automatic)
- [ ] TP-12 Block `sql_worker.js` or the SQLite file in the browser tools, reload, press *Run*. A message says that the
  database could not be loaded. Allow the file and press *Run* again: it works without *Reset*. (automatic)
- [ ] TP-13 SQL 4: delete a row, then run a recursive query without an end. The message of the time limit adds that the data
  is as it was at the start, and a `SELECT` shows all rows. (automatic)
- [ ] TP-27 Press *Run* in every question of a page with 12 questions. Each has its own data and result.

## Terminal, as a student

- [ ] TP-30 Arrow up shows the last command, Tab completes `acc` to `access.log`, Ctrl+C clears the line.
- [ ] TP-31 `while true; do :; done` stops with "execution limit reached". (automatic)
- [ ] TP-32 `cat /etc/passwd` and `curl http://example.com`: no such file, command not found.
- [ ] TP-33 `seq 1 2000000 | sort` stops at a limit in the terminal. As an answer it is marked wrong, and the attempt can
  be submitted. (automatic)
- [ ] TP-34 Terminal 2 asks for a value. `/login` and `/login` with a space behind it are right.
- [ ] TP-35 *Run answer* runs all lines of the answer from a fresh filesystem. (automatic)
- [ ] TP-36 In a quiz, press *Add last command to answer*, wait a minute and close the browser without saving. The command
  is in the answer when the attempt is opened again. (automatic)

## Attempts and behaviours

- [ ] TP-40 Give each of the 12 questions its partly right answer. The marks are those of the table above.
- [ ] TP-41 Quiz "several tries", SQL 1: wrong answer, *Check*, *Try again*, right answer. 0.75 of 1.00. (automatic)
- [ ] TP-42 Preview SQL 1 with adaptive mode: partly right, then right. 0.75. With certainty-based marking and high
  certainty: 3.00 when right, -6.00 when wrong.
- [ ] TP-43 SQL 6 waits for manual grading in every behaviour. The report shows a suggestion to the teacher only.
- [ ] TP-44 Leave an answer empty. "Not answered", no mark, no test report.
- [ ] TP-45 Switch off JavaScript, write an answer into the field and submit. It is graded. (automatic)
- [ ] TP-46 SQL 3: two attempts show different limits and cities. Reload and review keep the values. (automatic)
- [ ] TP-47 Open the attempt in a second tab, answer in both. Moodle warns, and the answer saved last counts.
- [ ] TP-48 End the session in another tab and press *Next page*. After the login the last saved answer is there.
- [ ] TP-49 Submit an answer of 1 MB. No marks, the reason is the size limit, the attempt is finished. (automatic)

## Hidden data and refused access

- [ ] TP-55 Answer SQL 1, go to the next page, come back, delete the answer, next page, submit. The response history lists
  every step without a placeholder such as `{$a}`. (automatic)
- [ ] TP-56 Put SQL 1 and Terminal 1 on one page, answer both, next page, back. Each has its own answer, schema and files.
  (automatic)
- [ ] TP-50 Review SQL 1 as a student with a wrong answer: the hidden datasets show name and hint, but neither data nor
  results. The page source does not contain them.
- [ ] TP-51 During an attempt, the page source contains no reference solution and no hidden seed.
- [ ] TP-52 Switch off "Right answer" in the quiz. The model solution is gone from the review.
- [ ] TP-53 Open the editing form as `...tutor` and as a student. Both are refused.
- [ ] TP-54 Answers with `ATTACH`, `load_extension()`, `readfile()`, `PRAGMA` and `VACUUM INTO` are refused. (automatic)

## Authoring, as a teacher

- [ ] TP-60 Save a reference solution with a mistake. The form names the dataset and the error. (automatic)
- [ ] TP-61 Enter the hint "What if p<0.05?", the dataset name "n<30" and a rule feedback with "x<y". After saving and
  opening again they are complete. (automatic)
- [ ] TP-62 Log out in a second tab, then press *Test seeds and reference solution*. The form stays with all texts, a
  message says that the session has ended. (automatic)
- [ ] TP-63 Stop the web server and press the button. A message appears, and the button works again when the server is
  back.
- [ ] TP-64 Import a CSV with the columns `zip` (01234, 80331) and `price` (2.5, 3). `zip` is text with its leading zero,
  `price` is a number. (automatic)
- [ ] TP-65 Checks of an SQL seed: `SELECT count(*) -- rows` on one line and `FROM t;` on the next. The check works.
  (automatic)
- [ ] TP-66 Add a file with owner `root;rm` to a terminal seed. The owner is refused. (automatic)
- [ ] TP-68 Terminal question with the comparison "exact" and an expected output that ends with a line break: export, import,
  preview with the reference solution. It is still right. (automatic)
- [ ] TP-69 Put a control character (`printf 'a\001b'` copied from a terminal) into a seed file, export and import. The
  import works. (automatic)
- [ ] TP-84 Edit an exported XML file: a list instead of a path in the checks, `1e999` as the weight of a dataset. The import
  gives a question or a message, never an error page. (automatic)
- [ ] TP-67 Save every question without a change and compare the XML export before and after. No difference.

## Reports, regrading and copies, as a teacher

- [ ] TP-70 Open Grades, Responses, Statistics and Manual grading of "Sandbox: all kinds". 300 attempts, no error.
- [ ] TP-71 As `...tutor`, the reports list only the own group. As `...nogroup`, they show no students.
- [ ] TP-72 Change a hidden dataset, save, regrade. Only marks of this question change.
- [ ] TP-73 Rename the question and regrade. No mark changes. (automatic)
- [ ] TP-74 Change the mode from terminal to SQL, or from command to value, and regrade. The regrade is refused with an
  explanation. (automatic)
- [ ] TP-75 Rename a variable and regrade. The regrade is refused. (automatic)
- [ ] TP-76 Duplicate the quiz. The copy has 12 questions and no attempts.
- [ ] TP-77 Back up the course with users and restore it twice. Attempts, marks and answers are the same. (automatic)
- [ ] TP-78 Reset the course with "Remove all quiz attempts". The questions still work.
- [ ] TP-79 Export and delete the data of one student under *Data requests*. The answers are in the export, afterwards the
  attempts of this student are gone.

## Server without isolation

- [ ] TP-80 Empty the path to the PHP CLI and submit an SQL answer. It waits for manual grading, the system status and
  the log name the reason. (automatic)
- [ ] TP-81 Set the path again and regrade. The answer gets its mark.

## Real test

300 students, 12 questions of all modes, two quizzes with one finished attempt per student.

1. Run the script. Open every report of both quizzes as teacher, tutor and the teacher without a group.
2. Answer both quizzes yourself, once with the workbench, once with the keyboard only, once on a phone.
3. Compare the marks of all attempts with the table above.
4. Regrade everything without a change. No mark may differ.
5. Let 60 students submit their attempts at the same moment. Every attempt is finished and no right answer is marked wrong
   because of the time limit.
6. Submit an attempt in which every answer runs without an end. It takes the time limit for each SQL question. Other
   students can work meanwhile.
7. Install the previous release, make attempts, then update. Marks and texts are the same as before.

| Measured with version 1.0.0-beta5 | Result | Limit |
|---|---|---|
| Review of 12 questions | 0.3 s, 74 database reads | 1.5 s |
| Editing form | 0.4 s, 223 database reads | 2 s |
| Responses report with 300 rows | 0.6 s | 3 s |
| 300 attempts with 12 answers each, submitted and graded one after the other | 32 s | 90 s |
| 60 attempts submitted at the same moment | all after 7.2 s, median 5.7 s | 30 s |
| Attempt with 12 answers that never end | 31 s | time limit × SQL questions + 10 s |
| Regrading of 3,708 answers | 13 s | 60 s |
| Backup, and each restore, with 600 attempts | 19 s, 40 s | 3 minutes |

Moodle 5.3, PHP 8.3, PostgreSQL, December 2026, one computer for server, database and browser.

## Tracing a problem

- An answer waits for manual grading although the question is graded automatically: open *Reports > System status*, then
  look in the logs for the event *Sandbox answer could not be graded*. It names the reason.
- Answers are in the table `question_attempt_step_data`, name `answer`; the values of the variables are in the first step,
  name `_values`. Datasets are in `qtype_sandbox_datasets`, rules in `qtype_sandbox_rules`.
- A mark looks wrong: run the answer in the workbench of the preview, and compare the datasets in the review as a teacher.
  Results are cached. Purge the caches after a change on the server.
- The time limit is reached for a harmless query: the limit counts real time, so a server that is overloaded needs a higher
  one.
- A command behaves differently from a real shell: add it to `tests/fixtures/shell_conformance.json` with the output of the
  real tool. Both shells are checked with this file.
- A report needs the version of the plugin, Moodle, PHP and the browser, the question as Moodle XML, the answer as text, and
  the messages of the browser console.
