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
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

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
$string['checkisolationmissing'] = 'SQL grading runs inside the web request with static guards. Set the path to the PHP CLI (Site administration > Server > System paths) and allow proc_open to give every grading run a hard time limit.';
$string['checkisolationok'] = 'SQL grading runs in a separate PHP process with a hard time limit.';
$string['checksqlite'] = 'Server-side SQLite';
$string['checksqlitemissing'] = 'Neither the sqlite3 nor the pdo_sqlite PHP extension is available. SQL questions cannot be graded until one of them is enabled.';
$string['checksqliteok'] = 'Using {$a->driver} with SQLite {$a->version}.';
$string['datasethiddendefault'] = 'Hidden dataset {$a}';
$string['datasetvisibledefault'] = 'Visible dataset';
$string['defaultgradingmethod'] = 'Default grading strategy';
$string['defaultgradingmethod_desc'] = 'Grading strategy preselected for new questions. Authors can change it per question.';
$string['defaultmode'] = 'Default sandbox mode';
$string['defaultmode_desc'] = 'Mode preselected for new questions. Each author\'s last choice is remembered and takes precedence.';
$string['defaultsheading'] = 'New questions';
$string['defaultsheading_desc'] = 'Defaults for questions created from now on. Existing questions keep their settings.';
$string['eventgradingfailed'] = 'Sandbox answer could not be graded';
$string['grading_all_or_nothing'] = 'All or nothing';
$string['grading_rubric_hybrid'] = 'Automatic suggestion, teacher decides';
$string['grading_weighted_partial'] = 'Weighted partial credit';
$string['isolation'] = 'SQL execution isolation';
$string['isolation_auto'] = 'Automatic (separate process when available)';
$string['isolation_desc'] = 'Where student SQL runs during grading. A separate PHP process can be stopped after the time limit even when a query never returns, which protects the site during large exams. Running inside the request needs no setup but relies on static guards against runaway queries.';
$string['isolation_inprocess'] = 'Inside the web request';
$string['isolation_process'] = 'Separate PHP process (required)';
$string['issuecheck'] = 'Check failed: {$a}';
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
$string['pleaseenteranswer'] = 'Enter an answer.';
$string['pluginname'] = 'SQL and terminal sandbox';
$string['pluginname_help'] = 'Students work in an SQL editor or a Linux terminal that runs entirely in their browser. Their final query, statements or commands are run again on the server against the visible dataset and hidden edge-case datasets, and graded on the result.';
$string['pluginname_link'] = 'question/type/sandbox';
$string['pluginnameadding'] = 'Adding an SQL and terminal sandbox question';
$string['pluginnameediting'] = 'Editing an SQL and terminal sandbox question';
$string['pluginnamesummary'] = 'Hands-on SQL or Linux command line task. Runs in the browser with no extra servers; graded on the server against visible and hidden datasets.';
$string['privacy:preference:defaultmark'] = 'The default mark set for a given question.';
$string['privacy:preference:gradingmethod'] = 'The grading strategy last chosen for a new sandbox question.';
$string['privacy:preference:penalty'] = 'The penalty for each incorrect try when questions are run using the \'Interactive with multiple tries\' or \'Adaptive mode\' behaviour.';
$string['privacy:preference:sandboxmode'] = 'The sandbox mode last chosen for a new sandbox question.';
$string['problemexpected'] = 'The fixed expected output of a dataset is not valid.';
$string['problemreference'] = 'The reference solution did not give a result to compare with.';
$string['problemseed'] = 'A dataset of this question could not be prepared.';
$string['problemserver'] = 'The server could not run the answer.';
$string['readiness'] = 'Readiness';
$string['regradevariables'] = 'The other version of the question uses different variables.';
$string['runanswertoolong'] = 'The answer is longer than this site allows, so it was not run.';
$string['runempty'] = 'The answer contains no SQL statement.';
$string['runfilesystem'] = 'The virtual filesystem could not be built: {$a->detail}.';
$string['runfunction'] = 'The function {$a->detail} is not available in this sandbox.';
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
$string['statuserror'] = 'Action needed';
$string['statusok'] = 'Ready';
$string['statuswarning'] = 'Limited';
$string['timelimit'] = 'Time limit per grading run';
$string['timelimit_desc'] = 'Maximum time one student\'s answer may run on the server, across all datasets. Runs that take longer score zero for the datasets that did not finish.';
$string['variableduplicate'] = 'Line {$a->line}: this variable is already defined ("{$a->text}").';
$string['variablerange'] = 'Line {$a->line}: the range is empty or has more than a million values ("{$a->text}").';
$string['variablesyntax'] = 'Line {$a->line}: write name = 1..10 or name = one|two|three ("{$a->text}").';
$string['variabletoomany'] = 'A question can have at most {$a} variables.';
