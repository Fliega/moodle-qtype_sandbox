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

use qtype_sandbox\runtime\shell\format;
use qtype_sandbox\runtime\shell\shell_error;

#[\PHPUnit\Framework\Attributes\CoversClass(format::class)]
/**
 * Tests for number and printf formatting.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\shell\format
 */
final class shell_format_test extends \basic_testcase {
    /**
     * Numbers and the text awk prints for them.
     *
     * @return array
     */
    public static function number_provider(): array {
        return [[0.0, '0'], [-0.0, '0'], [3.0, '3'], [0.1 + 0.2, '0.3'], [1 / 3, '0.333333'], [1e20, '100000000000000000000'],
            [1234567.89, '1.23457e+06'], [0.00001, '1e-05'], [INF, '+inf'], [-INF, '-inf'], [NAN, '+nan']];
    }

    /**
     * Whole numbers are printed in full, others with six significant digits.
     *
     * @dataProvider number_provider
     * @param float $value
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('number_provider')]
    public function test_number(float $value, string $expected): void {
        $this->assertSame($expected, format::number($value));
    }

    /**
     * The printf command repeats its format and reports arguments that are not numbers.
     */
    public function test_sprintf(): void {
        $invalid = [];
        $this->assertSame("1-a\n0-\n", format::sprintf("%d-%s\n", ['1', 'a', 'x'], true, $invalid));
        $this->assertSame(['x'], $invalid);
        $this->assertSame('31 8 65', format::sprintf('%d %d %d', ['0x1f', '010', "'A"], true));
    }

    /**
     * In awk a missing argument is an error.
     */
    public function test_sprintf_missing_argument(): void {
        $this->expectException(shell_error::class);
        format::sprintf('%s %s', ['a']);
    }
}
