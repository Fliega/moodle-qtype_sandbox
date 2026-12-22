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

use qtype_sandbox\runtime\sql\statement_splitter;

#[\PHPUnit\Framework\Attributes\CoversClass(statement_splitter::class)]
/**
 * Tests for splitting SQL scripts.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\sql\statement_splitter
 */
final class sql_statement_splitter_test extends \basic_testcase {
    /**
     * Scripts and the statements they contain.
     *
     * @return array
     */
    public static function split_provider(): array {
        $trigger = "CREATE TEMP TRIGGER t AFTER INSERT ON a BEGIN UPDATE a SET x = CASE WHEN 1 THEN 2 END; DELETE FROM b; END";
        return [
            'nothing' => ['', []],
            'only comments and semicolons' => [" ; -- a;\n;/* b; */ ;", []],
            'last semicolon is optional' => ['SELECT 1; SELECT 2', ['SELECT 1', 'SELECT 2']],
            'semicolon in strings and names' => [
                "SELECT 'a;''b', \"c;\", \x60d;\x60, [e;]; SELECT 2;",
                ["SELECT 'a;''b', \"c;\", \x60d;\x60, [e;]", 'SELECT 2'],
            ],
            'semicolon in comments' => ["SELECT 1 -- x; y\n+ 2 /* ; */; SELECT 3", ["SELECT 1 -- x; y\n+ 2 /* ; */", 'SELECT 3']],
            'trigger body' => [$trigger . '; SELECT 1;', [$trigger, 'SELECT 1']],
            'transaction end' => ['BEGIN; END; SELECT 1', ['BEGIN', 'END', 'SELECT 1']],
            'unclosed string' => ["SELECT 'a; SELECT 2;", ["SELECT 'a; SELECT 2;"]],
            'unclosed comment' => ['SELECT 1; /* SELECT 2;', ['SELECT 1']],
            'other scripts' => ["INSERT INTO t VALUES ('é;ß');SELECT 'ü'", ["INSERT INTO t VALUES ('é;ß')", "SELECT 'ü'"]],
        ];
    }

    /**
     * Statements end where SQLite ends them.
     *
     * @dataProvider split_provider
     * @param string $sql
     * @param string[] $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('split_provider')]
    public function test_split(string $sql, array $expected): void {
        $this->assertSame($expected, array_column(iterator_to_array(statement_splitter::split($sql), false), 'sql'));
    }

    /**
     * The leading words identify the kind of statement, also behind a comment.
     */
    public function test_leading_words(): void {
        $statement = statement_splitter::split("/* x */ explain query plan\nselect 'a' from b")->current();
        $this->assertSame(['EXPLAIN', 'QUERY', 'PLAN', 'SELECT'], $statement['words']);
        $this->assertSame(['SELECT'], statement_splitter::without_explain($statement['words']));
        $this->assertSame(['VACUUM'], statement_splitter::without_explain(['EXPLAIN', 'VACUUM']));
    }

    /**
     * Tokens leave out white space and comments and keep strings whole.
     */
    public function test_tokens(): void {
        $this->assertSame([
            ['word', 'a'], ['operator', '>='], ['number', '1.5e-3'], ['operator', '||'], ['string', "'it''s'"],
            ['quoted', '"b c"'], ['number', '0x1F'], ['number', '.5'],
        ], statement_splitter::tokens("a>=1.5e-3 || 'it''s' /* no */ \"b c\" 0x1F .5 -- end"));
    }

    /**
     * Large seeds are split without holding all tokens in memory.
     */
    public function test_large_script(): void {
        $sql = str_repeat("INSERT INTO t VALUES (1, 'some text; with a semicolon');\n", 20000);
        $before = memory_get_peak_usage();
        $count = 0;
        foreach (statement_splitter::split($sql) as $statement) {
            $count++;
        }
        $this->assertSame(20000, $count);
        $this->assertLessThan(4000000, memory_get_peak_usage() - $before);
    }
}
