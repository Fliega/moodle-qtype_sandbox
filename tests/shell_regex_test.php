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

use qtype_sandbox\runtime\shell\regex;
use qtype_sandbox\runtime\shell\shell_error;

#[\PHPUnit\Framework\Attributes\CoversClass(regex::class)]
/**
 * Tests for the translation of POSIX regular expressions.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\shell\regex
 */
final class shell_regex_test extends \basic_testcase {
    /**
     * Invalid patterns.
     *
     * @return array
     */
    public static function invalid_provider(): array {
        return [['(', regex::EXTENDED], ['\\(', 0], ['[a', 0], ['a\\', 0], ['a\\{2', 0], ['(?R)', regex::PERL],
            ['(*FAIL)', regex::PERL], ['a++', regex::PERL], ['(?{ x })', regex::PERL]];
    }

    /**
     * Invalid and unsupported patterns are refused.
     *
     * @dataProvider invalid_provider
     * @param string $pattern
     * @param int $flags
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_provider')]
    public function test_invalid(string $pattern, int $flags): void {
        $this->expectException(shell_error::class);
        new regex($pattern, $flags);
    }

    /**
     * PCRE extensions have no special meaning in POSIX syntax.
     */
    public function test_no_pcre_extensions(): void {
        $this->assertTrue((new regex('\\d', regex::EXTENDED))->test('d'));
        $this->assertFalse((new regex('\\d', regex::EXTENDED))->test('1'));
        $this->assertTrue((new regex('\\d', regex::PERL))->test('1'));
        $this->assertTrue((new regex('/#~', 0))->test('a/#~b'));
        $this->assertTrue((new regex('a.*b', 0))->test("a\nb"));
    }

    /**
     * Byte sequences that are not UTF-8 do not break matching.
     */
    public function test_invalid_utf8(): void {
        $this->assertTrue((new regex('a.b', 0))->test("a\xffb"));
        $this->assertSame(1, preg_match('//u', regex::valid_utf8("\xc3\x28\xff")));
    }

    /**
     * Groups are counted without the ones that do not capture.
     */
    public function test_groups(): void {
        $this->assertSame(0, (new regex('a|b', regex::EXTENDED))->groups());
        $this->assertSame(2, (new regex('(a(b)?)\\w', regex::EXTENDED | regex::WORD))->groups());
    }
}
