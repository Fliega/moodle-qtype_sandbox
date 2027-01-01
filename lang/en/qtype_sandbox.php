<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * English language strings for the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['actualresult'] = 'Your result';
$string['adddataset'] = 'Add a hidden dataset';
$string['addrule'] = 'Add a rule';
$string['allowqueryplan'] = 'Offer the query plan';
$string['allowqueryplan_help'] = 'Students can look at the query plan of their SQL in the browser.';
$string['allowrecursive'] = 'Allow recursive queries';
$string['allowrecursive_help'] = 'Without this, WITH RECURSIVE is refused in answers. The reference solution is held to the same limit when it is checked.';
$string['allowsudo'] = 'Allow sudo';
$string['allowsudo_help'] = 'Students can use sudo in the terminal to change files they do not own.';
$string['answer_cli_mutate'] = 'Commands that fix the system';
$string['answer_cli_read'] = 'Command';
$string['answer_sql_dml'] = 'SQL statements';
$string['answer_sql_query'] = 'SQL query';
$string['answervalue'] = 'Your answer';
$string['assertionabsolutepath'] = 'Line {$a->line}: use an absolute path starting with / ("{$a->text}").';
$string['assertionbadmode'] = 'Line {$a->line}: the mode must be three or four octal digits, for example 0640 ("{$a->text}").';
$string['assertionbadowner'] = 'Line {$a->line}: write the owner as user or user:group ("{$a->text}").';
$string['assertionbadregex'] = 'Line {$a->line}: the regular expression is not valid ("{$a->text}").';
$string['assertionextratext'] = 'Line {$a->line}: this check takes only a path ("{$a->text}").';
$string['assertionmissingvalue'] = 'Line {$a->line}: add the text to compare after the path ("{$a->text}").';
$string['assertionnotselect'] = 'Verification query {$a} must be a SELECT or WITH query.';
$string['assertionunclosedquote'] = 'A quoted string in the verification queries is not closed.';
$string['assertionunknowncheck'] = 'Line {$a->line}: unknown check. Use exists, missing, file, dir, content, mode, owner, equals, contains or matches ("{$a->text}").';
$string['cachedef_gradingresults'] = 'Grading results of sandbox answers';
$string['cachedef_referenceresults'] = 'Results of sandbox reference solutions';
$string['checkassets'] = 'Browser SQL engine';
$string['checkassetsmissing'] = 'The bundled sql.js files are missing from thirdparty/sqljs. SQL questions show a plain text editor until they are restored.';
$string['checkassetsok'] = 'sql.js is bundled and served from this site, so exams work without internet access.';
$string['checkisolation'] = 'Process isolation';
$string['checkisolationinprocess'] = 'SQL grading runs inside the web request or cron, as chosen in the isolation setting. A query that never returns a row cannot be stopped there and can block the site. Choose a separate PHP process if this server allows it.';
$string['checkisolationmissing'] = 'SQL answers are not graded automatically: the separate PHP process that runs student SQL does not start on this server, so the answers wait for manual grading. Set the path to the PHP CLI (Site administration > Server > System paths), allow proc_open, and make sure that this PHP has the sqlite3 or pdo_sqlite extension. Then regrade the waiting attempts.';
$string['checkisolationname'] = 'SQL grading of sandbox questions';
$string['checkisolationok'] = 'SQL grading runs in a separate PHP process with a hard time limit.';
$string['checkreference'] = 'Test seeds and reference solution';
$string['checkreference_desc'] = 'Runs the reference solution on every dataset and shows the results here. The question is not saved. The same test runs again when you save, so that students never get a question that does not work.';
$string['checksqlite'] = 'Server-side SQLite';
$string['checksqlitemissing'] = 'Neither the sqlite3 nor the pdo_sqlite PHP extension is available. SQL questions cannot be graded until one of them is enabled.';
$string['checksqliteok'] = 'Using {$a->driver} with SQLite {$a->version}.';
$string['cliresponse'] = 'Students submit';
$string['cliresponse_command'] = 'The command that finds the answer';
$string['cliresponse_help'] = 'A command is run again on every dataset. A value, such as an IP address found in a log, is compared with the output of the reference solution on the visible dataset; hidden datasets, checks and rules are not used.';
$string['cliresponse_value'] = 'The value they found';
$string['datasetassertions'] = 'Checks';
$string['datasetassertions_help'] = 'Optional. For SQL, write verification queries that end with a semicolon; each must return the same after the answer as after the reference solution. A comment before a query (-- Total is right) is its name for students.

For terminal modes, write one check per line: exists, missing, file, dir or content with a path, mode /path 0640, owner /path user:group, or equals, contains or matches with a path and a text.

In the modes that change something, checks replace the comparison of the whole result. Hidden datasets that extend the visible one use its checks unless they have their own.';
$string['datasetconcealed'] = 'Details not shown to students';
$string['datasetexpected'] = 'Fixed expected output';
$string['datasetexpected_help'] = 'Usually empty: the expected result comes from the reference solution. Use it for output that the solution cannot give, such as a regular expression. Terminal output is written as it is; tables and states use the JSON that the test of the reference solution offers for copying.';
$string['datasetextends'] = 'Add to the visible dataset';
$string['datasetextends_help'] = 'The seed runs after the seed of the visible dataset, so it only needs the difference, such as a row with NULL. Without this it starts from nothing.';
$string['datasethidden'] = 'Hidden';
$string['datasethiddendefault'] = 'Hidden dataset {$a}';
$string['datasethint'] = 'Hint';
$string['datasethint_help'] = 'Shown to students whose answer fails on this dataset, for example: Think of customers without orders.';
$string['datasetname'] = 'Hidden dataset: name';
$string['datasetnamevisible'] = 'Visible dataset: name';
$string['datasetseed'] = 'Seed';
$string['datasetseed_help'] = 'For SQL, the CREATE TABLE and INSERT statements that fill the database.

For terminal modes, a virtual filesystem as JSON:

    {"files": [
      {"path": "/home/student/app.log", "content": "error 1\\nok\\n"},
      {"path": "/etc/app", "type": "dir", "mode": "0750"},
      {"path": "/etc/app/key", "content": "x", "mode": "0600", "owner": "root:adm"}
    ]}

Optional keys next to files: user, groups, home, cwd and hostname. In a hidden dataset, "delete": true removes a path.';
$string['datasetsheader'] = 'Datasets';
$string['datasetvisibledefault'] = 'Visible dataset';
$string['datasetweight'] = 'Weight';
$string['defaultgradingmethod'] = 'Default grading strategy';
$string['defaultgradingmethod_desc'] = 'Grading strategy preselected for new questions. Authors can change it per question.';
$string['defaultmode'] = 'Default sandbox mode';
$string['defaultmode_desc'] = 'Mode preselected for new questions. Each author\'s last choice is remembered and takes precedence.';
$string['defaultsheading'] = 'New questions';
$string['defaultsheading_desc'] = 'Defaults for questions created from now on. Existing questions keep their settings.';
$string['difference'] = 'Difference';
$string['differs'] = 'Differs:';
$string['editorlines'] = 'Height of the editor in lines';
$string['editortheme'] = 'Colours of the workbench';
$string['editortheme_auto'] = 'Same as the site';
$string['editortheme_dark'] = 'Dark';
$string['editortheme_help'] = 'Colours of the editor and the terminal.';
$string['editortheme_light'] = 'Light';
$string['errordataset'] = '{$a->name}: {$a->problem}';
$string['errorexpected'] = 'This is not valid expected output for the mode and the way output is compared.';
$string['errornotpassed'] = 'The reference solution does not get full marks on "{$a->name}". {$a->problem}';
$string['errornovalue'] = 'The reference solution prints nothing, so no value could be right.';
$string['errorruleplan'] = 'Query plan rules only work with SQL.';
$string['errorruleregex'] = 'The regular expression is not valid.';
$string['errorruleviolated'] = 'The reference solution breaks this rule.';
$string['errorseedfile'] = 'Entry {$a} of files is not valid. It needs an absolute path; type is file or dir, mode a text such as "0644", and content a text.';
$string['errorseedfiles'] = 'The seed must be an object with a list named files.';
$string['errorseedjson'] = 'The seed is not valid JSON: {$a}.';
$string['errorsolutionmissing'] = 'Enter a reference solution, or a fixed expected output for every dataset without checks.';
$string['errorweight'] = 'Enter a number from 0 to 100.';
$string['eventgradingfailed'] = 'Sandbox answer could not be graded';
$string['expectedpattern'] = 'Expected pattern';
$string['expectedresult'] = 'Expected result';
$string['explorerempty'] = 'There is nothing in this dataset.';
$string['explorerfiles'] = 'Files';
$string['explorertables'] = 'Tables';
$string['fileowner'] = 'Owner';
$string['filepath'] = 'Path';
$string['filepermissions'] = 'Permissions';
$string['filesize'] = 'Size';
$string['floattolerance'] = 'Tolerance for numbers';
$string['floattolerance_help'] = 'Numbers count as equal when they differ by no more than this.';
$string['grading_all_or_nothing'] = 'All or nothing';
$string['grading_rubric_hybrid'] = 'Automatic suggestion, teacher decides';
$string['grading_weighted_partial'] = 'Weighted partial credit';
$string['gradingheader'] = 'Grading';
$string['gradingmethod'] = 'Grading strategy';
$string['gradingmethod_help'] = 'Weighted partial credit adds up the datasets by weight and subtracts the penalties of broken rules. All or nothing gives marks only when every dataset passes and no rule is broken. With the automatic suggestion, a teacher gives every mark and sees the automatic result.';
$string['ignoreextracolumns'] = 'Ignore extra columns';
$string['ignoreextracolumns_help'] = 'A result with more columns than the reference solution can still be right.';
$string['isolation'] = 'SQL execution isolation';
$string['isolation_auto'] = 'Automatic (separate PHP process)';
$string['isolation_desc'] = 'Where student SQL runs during grading. A separate PHP process can be stopped after the time limit even when a query never returns, which protects the site during large exams. If the process cannot start, the answers wait for manual grading. Running inside the web request needs no setup, but there a slow query cannot be stopped and can block the site: choose it only if you trust everyone who answers SQL questions.';
$string['isolation_inprocess'] = 'Inside the web request (not recommended)';
$string['isolation_process'] = 'Separate PHP process (required)';
$string['issuecheck'] = 'Check failed: {$a}';
$string['issuecheckquery'] = 'Verification query {$a} gives a different result.';
$string['issuecolumnnames'] = 'Missing columns: {$a}';
$string['issuecolumnorder'] = 'The columns are in a different order.';
$string['issuecolumns'] = 'Expected {$a->expected} columns, got {$a->actual}.';
$string['issuefilecontent'] = '{$a} does not have the expected content.';
$string['issuefilemissing'] = '{$a} does not exist.';
$string['issuefilemode'] = '{$a} does not have the expected permissions.';
$string['issuefilenotremoved'] = '{$a} still exists.';
$string['issuefileowner'] = '{$a} does not have the expected owner and group.';
$string['issueobject'] = 'The {$a} is missing or different.';
$string['issueoutput'] = 'The output is different from the expected output.';
$string['issuerowcount'] = 'Expected {$a->expected} rows, got {$a->actual}. Matching rows: {$a->matched}.';
$string['issueroworder'] = 'The rows are right, but in a different order.';
$string['issuerowvalues'] = '{$a->matched} of {$a->expected} rows match.';
$string['issuestderr'] = 'The commands reported: {$a}';
$string['issuetabledefinition'] = 'The columns of table {$a} are not defined as expected.';
$string['issuetableforeignkeys'] = 'The foreign keys of table {$a} are not as expected.';
$string['issuetableindexes'] = 'The indexes of table {$a} are not as expected.';
$string['issuetablemissing'] = 'Table {$a} does not exist.';
$string['issuetablenotdropped'] = 'Table {$a} still exists.';
$string['issuetablerows'] = 'The rows of table {$a} are not as expected.';
$string['issuetoomanyrows'] = 'The result has more than {$a} rows and was not compared.';
$string['legacyoptionsmissing'] = 'The sandbox settings of the question "{$a}" were not found, probably because it was created with an earlier build. Default settings are shown; save the question to store them.';
$string['legacytablesrenamed'] = 'Tables of an earlier build of the sandbox question type did not match the current structure. Their data was kept in: {$a}. They are removed when the plugin is uninstalled.';
$string['limitsheading'] = 'Grading limits';
$string['limitsheading_desc'] = 'Limits that protect the server when many students submit at the same time. They apply to every sandbox question on the site.';
$string['maxanswerbytes'] = 'Maximum answer size (bytes)';
$string['maxanswerbytes_desc'] = 'Longer answers are not run and score zero. 64 KB holds several hundred lines of SQL or shell commands.';
$string['maxpreviewrows'] = 'Rows shown in the browser';
$string['maxpreviewrows_desc'] = 'Maximum number of result rows the student\'s results grid shows. Grading always compares the full result up to the server limit.';
$string['maxresultrows'] = 'Maximum result rows compared';
$string['maxresultrows_desc'] = 'Result tables longer than this fail the comparison instead of using more memory.';
$string['maxseedbytes'] = 'Maximum seed size (bytes)';
$string['maxseedbytes_desc'] = 'Upper limit for each dataset\'s SQL seed or virtual filesystem. Large seeds slow down every page that shows the question.';
$string['mode_cli_mutate'] = 'Terminal: fix the system';
$string['mode_cli_read'] = 'Terminal: investigate and extract';
$string['mode_sql_dml'] = 'SQL: change data or schema';
$string['mode_sql_query'] = 'SQL: write a query';
$string['moreitems'] = '{$a} more not shown';
$string['morerows'] = '{$a} more rows not shown';
$string['nooutput'] = 'No output';
$string['norows'] = 'No rows';
$string['outputtruncated'] = 'The output continues.';
$string['partialcredit'] = 'Partial credit within a dataset';
$string['partialcredit_help'] = 'A result that is partly right gets a part of the marks of its dataset. Without this, a dataset counts only when it passes.';
$string['penaltyoption'] = '{$a}%';
$string['planprobe'] = 'Query for the plan rules';
$string['planprobe_help'] = 'Optional. The query plan of this query is checked after the answer has run, for example to see whether an index the student created is used. Without it, the plan of the answer itself is checked.';
$string['pleaseenteranswer'] = 'Enter an answer.';
$string['pluginname'] = 'SQL and terminal sandbox';
$string['pluginname_help'] = 'Students work in an SQL editor or a Linux terminal that runs entirely in their browser. Their final query, statements or commands are run again on the server against the visible dataset and hidden edge-case datasets, and graded on the result.';
$string['pluginname_link'] = 'question/type/sandbox';
$string['pluginnameadding'] = 'Adding an SQL and terminal sandbox question';
$string['pluginnameediting'] = 'Editing an SQL and terminal sandbox question';
$string['pluginnamesummary'] = 'Hands-on SQL or Linux command line task. Runs in the browser with no extra servers; graded on the server against visible and hidden datasets.';
$string['previewexpected'] = 'Copy as fixed expected output';
$string['previewheading'] = 'Results of the reference solution';
$string['previewstderr'] = 'Error output';
$string['previewvariant'] = 'The values of the first variant are used.';
$string['primarykey'] = 'Primary key';
$string['privacy:preference:defaultmark'] = 'The default mark set for a given question.';
$string['privacy:preference:gradingmethod'] = 'The grading strategy last chosen for a new sandbox question.';
$string['privacy:preference:penalty'] = 'The penalty for each incorrect try when questions are run using the \'Interactive with multiple tries\' or \'Adaptive mode\' behaviour.';
$string['privacy:preference:sandboxmode'] = 'The sandbox mode last chosen for a new sandbox question.';
$string['problemexpected'] = 'The fixed expected output of a dataset is not valid.';
$string['problemreference'] = 'The reference solution did not give a result to compare with.';
$string['problemseed'] = 'A dataset of this question could not be prepared.';
$string['problemserver'] = 'The server could not run the answer.';
$string['readiness'] = 'Readiness';
$string['referencesolution'] = 'Reference solution';
$string['referencesolution_help'] = 'SQL or shell commands that solve the task. The expected result of every dataset comes from running it. Students see it only when the review options show the right answer.';
$string['regradeanswertype'] = 'The other version of the question asks for another kind of answer (SQL, terminal commands or a value).';
$string['regradevariables'] = 'The other version of the question uses different variables.';
$string['reportheading'] = 'Test results';
$string['reportheadingteacher'] = 'Automatic result';
$string['reportpenalty'] = 'Penalty {$a}';
$string['reportpending'] = 'This answer could not be graded automatically. Your teacher will grade it.';
$string['reportrules'] = 'Rules that were not followed';
$string['reportsummary'] = '{$a->passed} of {$a->total} tests passed';
$string['requirements'] = 'Task checklist';
$string['requirements_help'] = 'Optional, one item per line. Shown above the editor, for example: The columns are customer_name and total_spend.';
$string['requirementsheading'] = 'Checklist';
$string['revealhidden'] = 'Show details of hidden datasets';
$string['revealhidden_help'] = 'After grading, students see what went wrong on hidden datasets. Without this they see only the name, whether it passed and the hint.';
$string['rightsolution'] = 'Model solution:';
$string['rightvalue'] = 'Right answer:';
$string['rowcount'] = '{$a} rows';
$string['rulefeedback'] = 'Rule feedback';
$string['ruleisregex'] = 'Regular expression';
$string['rulepattern'] = 'Rule';
$string['rulepattern_help'] = 'Rules read the code, they do not search the text: GROUP BY is found however it is spaced, words in comments and strings do not count, and rm -rf also finds rm -f -r. Write the construct as a phrase, such as LEFT JOIN, SELECT * or grep -E.

A regular expression is matched against the code without comments. Query plan rules look at SQLite\'s plan, for example USING INDEX or SCAN orders.

The penalty is the part of the mark that is lost when the rule is broken.';
$string['rulepatterntext'] = 'Construct';
$string['rulepenalty'] = 'Penalty';
$string['rulesheader'] = 'Rules';
$string['ruletype'] = 'Type of rule';
$string['ruletype_forbid'] = 'Must not use';
$string['ruletype_planforbid'] = 'Query plan must not have';
$string['ruletype_planrequire'] = 'Query plan must have';
$string['ruletype_require'] = 'Must use';
$string['ruleviolated_forbid'] = 'The answer must not use: {$a}';
$string['ruleviolated_planforbid'] = 'The query plan must not have: {$a}';
$string['ruleviolated_planrequire'] = 'The query plan must have: {$a}';
$string['ruleviolated_require'] = 'The answer must use: {$a}';
$string['runanswertoolong'] = 'The answer is longer than this site allows, so it was not run.';
$string['runempty'] = 'The answer contains no SQL statement.';
$string['runfilesystem'] = 'The virtual filesystem could not be built: {$a->detail}.';
$string['runfunction'] = 'The function {$a->detail} is not available in this sandbox.';
$string['runinternal'] = 'The commands could not be run because of an unexpected error of the sandbox.';
$string['runnodriver'] = 'This server cannot run SQL because PHP has no SQLite extension.';
$string['runnoprocess'] = 'This server could not start the separate process that runs SQL.';
$string['runnoresult'] = 'The answer did not return a result table.';
$string['runreadonly'] = 'This task only allows queries. Statements that change data or structure are not run.';
$string['runrecursive'] = 'Recursive queries are not allowed in this task.';
$string['runseed'] = 'The dataset could not be prepared. {$a}';
$string['runseedtoolarge'] = 'The dataset is larger than this site allows.';
$string['runshelllimit'] = 'The commands were stopped: {$a->detail}.';
$string['runsqlite'] = 'SQL error: {$a->detail}';
$string['runsqlitestatement'] = 'SQL error in statement {$a->statement}: {$a->detail}';
$string['runstatement'] = '{$a->detail} is not allowed in this sandbox.';
$string['runtimeout'] = 'The answer did not finish within the time limit.';
$string['runtoolarge'] = 'The answer produced more data than this site allows.';
$string['sandboxmode'] = 'Mode';
$string['sandboxmode_help'] = 'What students work with and what is graded: the result table of a query, the database after their statements, the output of a command, or the files after their commands.';
$string['showfiletree'] = 'Show the list of files';
$string['showfiletree_help'] = 'Students see all files with owner and permissions next to the terminal. Turn it off when finding the files is a part of the task.';
$string['showschema'] = 'Show the tables';
$string['showschema_help'] = 'Students see the tables with their columns, keys and first rows next to the editor.';
$string['statuserror'] = 'Action needed';
$string['statusok'] = 'Ready';
$string['statuswarning'] = 'Limited';
$string['stdoutmode'] = 'Compare output';
$string['stdoutmode_exact'] = 'Exactly';
$string['stdoutmode_help'] = 'Ignoring order also ignores repeated lines. A regular expression is written as the fixed expected output of a dataset.';
$string['stdoutmode_ignorecase'] = 'Ignoring case';
$string['stdoutmode_regex'] = 'With a regular expression';
$string['stdoutmode_set'] = 'Ignoring the order of lines';
$string['stdoutmode_trim'] = 'Ignoring space at line ends';
$string['strictcolumnnames'] = 'Column names must match';
$string['strictcolumnnames_help'] = 'The columns need the names they have in the reference solution. Without this, only their content counts.';
$string['strictroworder'] = 'Order of rows matters';
$string['strictroworder_help'] = 'Turn it on when the task asks for sorted rows.';
$string['suggestedmark'] = 'Suggested mark: {$a->mark} out of {$a->max}';
$string['taskheader'] = 'Task and solution';
$string['testfailed'] = 'Failed';
$string['testpassed'] = 'Passed';
$string['timelimit'] = 'Time limit per grading run';
$string['timelimit_desc'] = 'Maximum time one student\'s answer may run on the server, across all datasets. Runs that take longer score zero for the datasets that did not finish.';
$string['uiaddfile'] = 'Add a file';
$string['uiaddtoanswer'] = 'Add last command to answer';
$string['uiaddtoseed'] = 'Add to the seed';
$string['uicancel'] = 'Cancel';
$string['uicheckfailed'] = 'The reference solution could not be checked: {$a}';
$string['uichecking'] = 'Running the reference solution on all datasets...';
$string['uicontent'] = 'Content';
$string['uicsv'] = 'CSV with a header row';
$string['uiduration'] = '{$a} ms';
$string['uifiles'] = 'Files in the sandbox';
$string['uifiletoolarge'] = 'The file {$a} is larger than 1 MB.';
$string['uifolder'] = 'Folder';
$string['uihistory'] = 'History';
$string['uihistoryempty'] = 'Nothing has been run yet.';
$string['uiimportcsv'] = 'Import CSV';
$string['uiloadfile'] = 'Load from a file';
$string['uiloading'] = 'Running...';
$string['uimessages'] = 'Messages';
$string['uimode'] = 'Permissions (octal)';
$string['uimodeinvalid'] = 'Permissions are three or four octal digits, such as 0644.';
$string['uinoplan'] = 'Only queries and data changes have a query plan.';
$string['uinorows'] = 'The query returned no rows.';
$string['uiowner'] = 'Owner';
$string['uiownerhint'] = 'user or user:group';
$string['uiownerinvalid'] = 'The owner is a user name or user:group, such as www-data or root:adm.';
$string['uipath'] = 'Path';
$string['uipathinvalid'] = 'Give the full path of the file, such as /home/student/notes.txt.';
$string['uiplan'] = 'Query plan';
$string['uiready'] = 'The sandbox was reset to the dataset.';
$string['uireset'] = 'Reset';
$string['uiresults'] = 'Results';
$string['uirowcount'] = '{$a} rows';
$string['uirowone'] = '1 row';
$string['uirowschanged'] = '{$a} rows changed.';
$string['uirowstruncated'] = 'Only the first {$a} rows are shown.';
$string['uirun'] = 'Run';
$string['uirunanswer'] = 'Run answer';
$string['uiscratch'] = 'Try queries here';
$string['uiseedinvalid'] = 'The seed is not a JSON object, so the file cannot be added.';
$string['uisortby'] = 'Sort by {$a}';
$string['uistartagain'] = 'The data here is as it was at the start.';
$string['uistatementran'] = 'Statement {$a} ran.';
$string['uitablename'] = 'Table name';
$string['uiterminal'] = 'Terminal';
$string['uiterminalinput'] = 'Command';
$string['uiunavailable'] = 'The SQL engine could not start in this browser. Your answer is still graded on the server.';
$string['uiuploaded'] = 'Added {$a} to the seed.';
$string['uiuploadseed'] = 'Upload .sql or .csv';
$string['uiuse'] = 'Use';
$string['variableduplicate'] = 'Line {$a->line}: this variable is already defined ("{$a->text}").';
$string['variablerange'] = 'Line {$a->line}: the range is empty or has more than a million values ("{$a->text}").';
$string['variables'] = 'Random variables';
$string['variables_help'] = 'Optional, one per line: n = 3..5, price = 1.50..2.00 or city = Berlin|Wien. Write {{n}} in the question text, checklist, seeds, solution, checks and rules. Each student gets one of up to 100 variants.';
$string['variablesyntax'] = 'Line {$a->line}: write name = 1..10 or name = one|two|three ("{$a->text}").';
$string['variabletoomany'] = 'A question can have at most {$a} variables.';
$string['workbenchheader'] = 'What students see';
