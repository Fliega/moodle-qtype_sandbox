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

declare(strict_types=1);

namespace qtype_sandbox;

use qtype_sandbox\grading\rule_checker;
use qtype_sandbox\grading\shell_inspector;
use qtype_sandbox\local\config;

#[\PHPUnit\Framework\Attributes\CoversClass(rule_checker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(shell_inspector::class)]
/**
 * Tests for structural rules.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\grading\rule_checker
 * @covers     \qtype_sandbox\grading\shell_inspector
 */
final class rule_checker_test extends \basic_testcase {
    /**
     * Whether an answer violates a rule.
     *
     * @param string $mode
     * @param string $answer
     * @param string $type
     * @param string $pattern
     * @param bool $isregex
     * @param string[] $plan
     * @return bool
     */
    private static function violates(
        string $mode,
        string $answer,
        string $type,
        string $pattern,
        bool $isregex = false,
        array $plan = []
    ): bool {
        $rule = (object)['ruletype' => $type, 'pattern' => $pattern, 'isregex' => $isregex, 'penalty' => 0.2, 'feedback' => ''];
        return (new rule_checker($mode, $answer, $plan))->check([$rule])[0]['violated'];
    }

    /**
     * SQL constructs.
     *
     * @return array Pattern, SQL, whether the SQL contains the pattern, whether the pattern is a regular expression.
     */
    public static function sql_provider(): array {
        return [
            'keyword' => ['join', 'SELECT * FROM a JOIN b', true],
            'phrase over lines' => ['GROUP BY', "SELECT 1 FROM a group -- x\n by b", true],
            'comment' => ['JOIN', 'SELECT 1 -- JOIN', false],
            'string' => ['JOIN', "SELECT 'JOIN'", false],
            'part of a word' => ['JOIN', 'SELECT joined FROM t', false],
            'all columns' => ['SELECT *', 'SELECT  * FROM t', true],
            'count is not all columns' => ['SELECT *', 'SELECT count(*) FROM t', false],
            'subquery' => ['(SELECT', 'SELECT * FROM ( select 1 )', true],
            'literal' => ["'Alice'", "SELECT 'Alice'", true],
            'other literal' => ["'Alice'", "SELECT 'alice'", false],
            'number' => ['500', 'SELECT 1500', false],
            'operator' => ['a <> 1', 'SELECT a != 1', true],
            'reserved word as name' => ['ORDER', 'SELECT "order" FROM t', false],
            'regex' => ['count\s*\(\s*\*', 'SELECT COUNT( * ) FROM t', true, true],
            'regex in comment' => ['join', "SELECT 1 /* join */", false, true],
            'regex in string' => ["'al", "SELECT 'Alice'", true, true],
        ];
    }

    /**
     * SQL is compared by tokens.
     *
     * @dataProvider sql_provider
     * @param string $pattern
     * @param string $sql
     * @param bool $contained
     * @param bool $isregex
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sql_provider')]
    public function test_sql(string $pattern, string $sql, bool $contained, bool $isregex = false): void {
        $this->assertSame($contained, self::violates(config::MODE_SQL_QUERY, $sql, 'forbid', $pattern, $isregex));
        $this->assertSame(!$contained, self::violates(config::MODE_SQL_QUERY, $sql, 'require', $pattern, $isregex));
    }

    /**
     * Quotes neither hide a forbidden function nor satisfy a requirement.
     */
    public function test_quoted_names(): void {
        $sql = 'SELECT "max"(a) FROM t';
        $this->assertTrue(self::violates(config::MODE_SQL_QUERY, $sql, 'forbid', 'MAX'));
        $this->assertTrue(self::violates(config::MODE_SQL_QUERY, $sql, 'require', 'MAX'));
    }

    /**
     * Shell constructs.
     *
     * @return array Pattern, script, whether the script contains the pattern, whether the pattern is a regular expression.
     */
    public static function shell_provider(): array {
        return [
            'command' => ['rm', 'ls; rm a', true],
            'argument is not a command' => ['rm', 'echo rm', false],
            'quoted command' => ['rm', '\rm a; "r"m b', true],
            'path of command' => ['rm', '/bin/rm a', true],
            'comment' => ['rm', '# rm', false],
            'options apart' => ['rm -rf', 'rm -f x -r', true],
            'options with others' => ['grep -E', 'grep -ciE "a|b" f', true],
            'option missing' => ['rm -rf', 'rm -r x', false],
            'option of another command' => ['rm -rf', 'rm x; ls -rf', false],
            'egrep' => ['grep -E', 'egrep a f', true],
            'long option' => ['sort --key', 'sort --key=2 f', true],
            'find option' => ['find -name', 'find . -type f -name x', true],
            'find option is not split' => ['find -name', 'find . -mane', false],
            'argument' => ['chmod 777', 'chmod -R 777 d', true],
            'pipeline' => ['sort | uniq -c', 'cat f | sort -r | uniq -dc', true],
            'pipeline in other order' => ['sort | uniq', 'uniq f | sort', false],
            'separate commands' => ['sort | uniq', 'sort f; uniq f', false],
            'pipe' => ['|', 'a | b', true],
            'quoted pipe' => ['|', 'grep "a|b" f', false],
            'append' => ['>>', 'echo a >> f', true],
            'overwrite is not append' => ['>>', 'echo a > f', false],
            'or' => ['||', 'a || b', true],
            'loop' => ['for', 'for i in 1 2; do echo $i; done', true],
            'until' => ['while', 'until false; do break; done', false],
            'inside loop' => ['rm', 'while true; do if true; then rm a; fi; done', true],
            'inside else' => ['rm', 'if false; then ls; elif false; then ls; else rm a; fi', true],
            'inside substitution' => ['rm', 'echo "$(rm a)"', true],
            'inside assignment' => ['rm', 'x=$(rm a)', true],
            'inside redirection' => ['rm', 'ls > $(rm a)', true],
            'subshell' => ['rm', '(cd d && rm a)', true],
            'xargs' => ['rm', 'ls | xargs -n 1 rm -f', true],
            'sudo' => ['rm -r', 'sudo rm -r d', true],
            'find exec' => ['rm', 'find . -type f -exec rm {} \;', true],
            'find without exec' => ['rm', 'find rm', false],
            'script in a string' => ['rm', 'sudo bash -c "ls; rm a"', true],
            'syntax error' => ['rm', 'rm a; if', false],
            'regex' => ['^rm\b', "ls\nrm a", true, true],
            'regex in comment' => ['rm', "ls\n  # rm a", false, true],
            'regex is case-sensitive' => ['RM', 'rm a', false, true],
        ];
    }

    /**
     * Shell scripts are compared by commands.
     *
     * @dataProvider shell_provider
     * @param string $pattern
     * @param string $script
     * @param bool $contained
     * @param bool $isregex
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('shell_provider')]
    public function test_shell(string $pattern, string $script, bool $contained, bool $isregex = false): void {
        $this->assertSame($contained, self::violates(config::MODE_CLI_READ, $script, 'forbid', $pattern, $isregex));
        $this->assertSame(!$contained, self::violates(config::MODE_CLI_READ, $script, 'require', $pattern, $isregex));
    }

    /**
     * Scripts made to be slow to read do not take long.
     */
    public function test_hostile_scripts(): void {
        $start = hrtime(true);
        foreach (['sudo ', 'xargs find -exec ', 'bash -c '] as $prefix) {
            $this->assertFalse(self::violates(config::MODE_CLI_READ, str_repeat($prefix, 3000), 'forbid', 'rm'));
        }
        $this->assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    /**
     * Rules for the query plan do not depend on the SQLite version.
     */
    public function test_plan(): void {
        $check = fn(string $type, string $pattern, string $step, bool $isregex = false): bool =>
            self::violates(config::MODE_SQL_QUERY, 'SELECT 1', $type, $pattern, $isregex, ['SCAN x', $step]);
        $this->assertFalse($check('planrequire', 'using index', 'SEARCH t USING INDEX i (a=?)'));
        $this->assertFalse($check('planrequire', 'USING INDEX', 'SEARCH t USING COVERING INDEX i (a=?)'));
        $this->assertTrue($check('planrequire', 'USING INDEX', 'SEARCH t USING AUTOMATIC COVERING INDEX (a=?)'));
        $this->assertTrue($check('planforbid', 'SCAN TABLE t', 'SCAN t'));
        $this->assertTrue($check('planforbid', 'SCAN t', 'SCAN TABLE t'));
        $this->assertTrue($check('planforbid', '^scan t$', 'SCAN t', true));
        $this->assertFalse($check('planforbid', 'SCAN t', 'SEARCH t USING INDEX i'));
        $this->assertFalse(self::violates(config::MODE_CLI_READ, 'ls', 'planrequire', 'SCAN'));
    }

    /**
     * A mistake of the author never costs marks.
     */
    public function test_invalid_patterns(): void {
        foreach (['require', 'forbid'] as $type) {
            $this->assertFalse(self::violates(config::MODE_SQL_QUERY, 'SELECT 1', $type, 'a(', true));
            $this->assertFalse(self::violates(config::MODE_SQL_QUERY, 'SELECT 1', $type, '-- comment'));
            $this->assertFalse(self::violates(config::MODE_CLI_READ, 'ls', $type, 'if ls'));
            $this->assertFalse(self::violates(config::MODE_CLI_READ, 'ls', $type, '# comment'));
        }
    }
}
