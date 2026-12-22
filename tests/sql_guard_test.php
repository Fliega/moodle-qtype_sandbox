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

use qtype_sandbox\runtime\sql\sql_error;
use qtype_sandbox\runtime\sql\sql_guard;
use qtype_sandbox\runtime\sql\statement_splitter;

#[\PHPUnit\Framework\Attributes\CoversClass(sql_guard::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(statement_splitter::class)]
/**
 * The static SQL guard agrees with the browser guard on the shared cases in tests/fixtures/sql_guard.json.
 *
 * The same cases run in tests/js/sql_guard.mjs, so the editor refuses what grading refuses.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\sql\sql_guard
 * @covers     \qtype_sandbox\runtime\sql\statement_splitter
 */
final class sql_guard_test extends \basic_testcase {
    /**
     * The shared cases.
     *
     * @return array
     */
    public static function case_provider(): array {
        $fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/sql_guard.json'), true, 16, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($fixture['cases'] as $i => $case) {
            $name = '#' . $i . ' ' . substr($case['sql'], 0, 40);
            $cases[$name] = [$case['sql'], $case['guard'], $case['words'], $case['verdicts']];
        }
        return $cases;
    }

    /**
     * Statements, leading words and verdicts match the browser.
     *
     * Recursion is refused by the SQLite authorizer on the server, not by the static checks, so those cases expect the
     * static checks to let the statement through; sql_runner_test covers the authorizer.
     *
     * @dataProvider case_provider
     * @param string $sql
     * @param string $kind q, d, r or s, as described in the fixture.
     * @param array $words
     * @param array $verdicts
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('case_provider')]
    public function test_shared_case(string $sql, string $kind, array $words, array $verdicts): void {
        $guard = match ($kind) {
            'q' => new sql_guard(true, false, false),
            'd' => new sql_guard(false, false, false),
            'r' => new sql_guard(true, false, true),
            's' => sql_guard::for_seed(),
        };
        $statements = iterator_to_array(statement_splitter::split($sql), false);
        $this->assertSame($words, array_column($statements, 'words'));
        $expected = array_map(fn(string $verdict): string => $verdict === 'recursive:' ? 'ok' : $verdict, $verdicts);
        $actual = array_map(function (array $statement) use ($guard): string {
            try {
                $guard->check($statement);
                $guard->check_names($statement['sql']);
                return 'ok';
            } catch (sql_error $e) {
                return $e->reason . ':' . $e->detail;
            }
        }, $statements);
        $this->assertSame($expected, $actual);
    }
}
