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

use qtype_sandbox\local\pattern;
use qtype_sandbox\local\variables;

#[\PHPUnit\Framework\Attributes\CoversClass(variables::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(pattern::class)]
/**
 * Tests for the variables of a question and the regular expressions of authors.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\local\variables
 * @covers     \qtype_sandbox\local\pattern
 */
final class variables_test extends \advanced_testcase {
    /**
     * Few combinations are all used, each once.
     */
    public function test_every_variant_is_different(): void {
        [$definitions, $errors] = variables::parse("# comment\nn = -1..1\r\ncity = Berlin | Wien\n\nrate=0.5..0.7");
        $this->assertSame([], $errors);
        $this->assertSame(18, variables::count_variants($definitions));
        $seen = array_map(fn(int $variant): string => json_encode(variables::choose($definitions, $variant)), range(1, 18));
        $this->assertCount(18, array_unique($seen));
        $this->assertSame(['n' => '-1', 'city' => 'Berlin', 'rate' => '0.5'], variables::choose($definitions, 1));
        $this->assertContains('{"n":"1","city":"Wien","rate":"0.7"}', $seen);
    }

    /**
     * Many combinations are limited, spread over the range and always the same for a variant.
     */
    public function test_large_ranges(): void {
        [$definitions] = variables::parse("a = 1..100000\nb = 1..100000");
        $this->assertSame(variables::MAX_VARIANTS, variables::count_variants($definitions));
        $values = array_map(fn(int $variant): array => variables::choose($definitions, $variant), range(1, 100));
        $this->assertGreaterThan(95, count(array_unique(array_column($values, 'a'))));
        $this->assertGreaterThan(50000, max(array_column($values, 'b')));
        $this->assertSame($values[41], variables::choose($definitions, 42));
        $this->assertSame(1, variables::count_variants([]));
        $this->assertSame([], variables::choose([], 1));
    }

    /**
     * Mistakes in definitions are reported with their line.
     */
    public function test_errors(): void {
        [$definitions, $errors] = variables::parse("a = 1\n2b = 3\na = 4\nc = 9..1\nd = 1..99999999\nno definition");
        $this->assertSame(['a'], array_keys($definitions));
        $this->assertCount(5, $errors);
        foreach ([2, 3, 4, 5, 6] as $i => $line) {
            $this->assertStringContainsString("Line $line:", $errors[$i]);
        }
        [$definitions, $errors] = variables::parse(implode("\n", array_map(fn(int $i): string => "v$i = 1", range(1, 60))));
        $this->assertCount(50, $definitions);
        $this->assertCount(1, $errors);
    }

    /**
     * Only known placeholders are replaced.
     */
    public function test_substitute(): void {
        $values = ['a' => 'x"<y>', 'b' => '{{a}}'];
        $this->assertSame('x"<y> x"<y> {{c}} {{a}} {{ 1 }}', variables::substitute('{{a}} {{ a }} {{c}} {{b}} {{ 1 }}', $values));
        $this->assertSame('x&quot;&lt;y&gt;', variables::substitute('{{a}}', $values, s(...)));
        $this->assertSame('{"k":"x\"<y>"}', variables::substitute('{"k":"{{a}}"}', $values, variables::escape_json(...)));
        $this->assertSame('{{a}}', variables::substitute('{{a}}', []));
    }

    /**
     * Regular expressions may contain slashes with and without a backslash.
     */
    public function test_pattern(): void {
        $this->assertTrue(pattern::is_valid('a/b\/c[/]'));
        $this->assertFalse(pattern::is_valid('a('));
        $this->assertTrue(pattern::matches('^a/b\/c\\\\/$', 'a/b/c\\/'));
        $this->assertTrue(pattern::matches('^.$', 'é'));
        $this->assertTrue(pattern::matches('b', "\xff b"));
        $this->assertFalse(pattern::matches('B', 'b'));
        $this->assertTrue(pattern::matches('B', 'b', 'i'));
        $this->assertNull(pattern::matches('a(', 'a'));
    }
}
