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

namespace qtype_sandbox\local;

#[\PHPUnit\Framework\Attributes\CoversClass(assertions::class)]
/**
 * Tests for reading and writing the checks of a dataset.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\local\assertions
 */
final class assertions_test extends \advanced_testcase {
    /**
     * Verification queries split on semicolons outside strings, with a comment as label.
     *
     * @return void
     */
    public function test_sql_queries(): void {
        $text = "-- Row count\nSELECT COUNT(*) FROM t;\nSELECT ';' FROM t WHERE a = 'x;y'\n;\nPRAGMA table_info(t)";
        [$items, $errors] = assertions::parse(config::MODE_SQL_DML, $text);
        $this->assertSame([], $errors);
        $this->assertSame([
            ['type' => 'query', 'label' => 'Row count', 'sql' => 'SELECT COUNT(*) FROM t'],
            ['type' => 'query', 'label' => '', 'sql' => "SELECT ';' FROM t WHERE a = 'x;y'"],
            ['type' => 'query', 'label' => '', 'sql' => 'PRAGMA table_info(t)'],
        ], $items);
        $this->assertSame($items, assertions::parse(config::MODE_SQL_DML, assertions::format(assertions::encode($items)))[0]);
    }

    /**
     * A comment at the end of a line does not join the words of two lines.
     */
    public function test_sql_comment_inside_a_query(): void {
        [$items, $errors] = assertions::parse('sql_query', "-- Rows\nSELECT a -- the key\nFROM t; -- done");
        $this->assertSame([], $errors);
        $this->assertCount(1, $items);
        $this->assertSame("SELECT a \nFROM t", $items[0]['sql']);
        $this->assertSame('Rows', $items[0]['label']);
    }

    /**
     * Statements that are not queries and unclosed strings are reported.
     *
     * @return void
     */
    public function test_sql_errors(): void {
        [, $errors] = assertions::parse(config::MODE_SQL_DML, "DELETE FROM t;\nSELECT 'open");
        $this->assertCount(2, $errors);
        $this->assertStringContainsString('1 must be a SELECT', $errors[1]);
        $this->assertSame(get_string('assertionunclosedquote', 'qtype_sandbox'), $errors[0]);
        $this->assertSame([[], []], assertions::parse(config::MODE_SQL_DML, "  \n "));
    }

    /**
     * File checks are parsed line by line, quoted paths may contain spaces.
     *
     * @return void
     */
    public function test_cli_checks(): void {
        $text = "# comment\nexists /etc/app.conf\nMODE /home/student/key 600\nowner /srv www-data:www-data\n"
            . "contains \"/home/student/my notes.txt\" hello world\nmatches /var/log/app.log ^ok$\nmissing /tmp/x";
        [$items, $errors] = assertions::parse(config::MODE_CLI_MUTATE, $text);
        $this->assertSame([], $errors);
        $this->assertSame([
            ['type' => 'exists', 'path' => '/etc/app.conf'],
            ['type' => 'mode', 'path' => '/home/student/key', 'value' => '0600'],
            ['type' => 'owner', 'path' => '/srv', 'value' => 'www-data:www-data'],
            ['type' => 'contains', 'path' => '/home/student/my notes.txt', 'value' => 'hello world'],
            ['type' => 'matches', 'path' => '/var/log/app.log', 'value' => '^ok$'],
            ['type' => 'missing', 'path' => '/tmp/x'],
        ], $items);
        $this->assertSame($items, assertions::parse(config::MODE_CLI_MUTATE, assertions::format(assertions::encode($items)))[0]);
    }

    /**
     * Every kind of mistake names its line.
     *
     * @return void
     */
    public function test_cli_errors(): void {
        $lines = [
            'assertionunknowncheck' => 'size /a 10',
            'assertionabsolutepath' => 'exists relative/path',
            'assertionbadmode' => 'mode /a rw-r--r--',
            'assertionbadowner' => 'owner /a 1bad user',
            'assertionmissingvalue' => 'equals /a',
            'assertionbadregex' => 'matches /a (unclosed',
            'assertionextratext' => 'dir /a extra',
        ];
        [$items, $errors] = assertions::parse(config::MODE_CLI_READ, implode("\n", $lines));
        $this->assertSame([], $items);
        $number = 0;
        foreach ($lines as $key => $line) {
            $number++;
            $a = (object)['line' => $number, 'text' => $line];
            $this->assertSame(get_string($key, 'qtype_sandbox', $a), $errors[$number - 1]);
        }
    }

    /**
     * Stored JSON with broken items is cleaned when it is read.
     *
     * @return void
     */
    public function test_decode(): void {
        $this->assertSame([], assertions::decode(null));
        $this->assertSame([], assertions::decode('{'));
        $this->assertNull(assertions::encode([]));
        $json = json_encode([['type' => 'query'], ['type' => 'exists'], 'x', ['type' => 'exists', 'path' => '/a']]);
        $this->assertSame([['type' => 'exists', 'path' => '/a']], assertions::decode($json));
    }
}
