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

#[\PHPUnit\Framework\Attributes\CoversClass(environment::class)]
/**
 * Tests for the readiness checks on the settings page.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\local\environment
 */
final class environment_test extends \advanced_testcase {
    /**
     * The checks report the driver, isolation and the bundled browser engine.
     *
     * @return void
     */
    public function test_checks(): void {
        global $CFG;
        $this->resetAfterTest();
        $driver = environment::sqlite_driver();
        $this->assertContains($driver, ['sqlite3', 'pdo_sqlite', null]);
        if ($driver !== null) {
            $this->assertMatchesRegularExpression('/^3\.\d+\.\d+/', environment::sqlite_version());
        }
        $this->assertTrue(environment::has_browser_sqlite());

        $CFG->pathtophp = '';
        $this->assertFalse(environment::can_isolate());
        $checks = environment::checks();
        $this->assertCount(3, $checks);
        $this->assertSame($driver ? environment::OK : environment::ERROR, $checks[0]['status']);
        $this->assertSame(environment::WARNING, $checks[1]['status']);
        $this->assertSame(get_string('checkisolationmissing', 'qtype_sandbox'), $checks[1]['detail']);
        $this->assertSame(environment::OK, $checks[2]['status']);

        $CFG->pathtophp = PHP_BINARY;
        $expected = function_exists('proc_open') ? environment::OK : environment::WARNING;
        $this->assertSame($expected, environment::checks()[1]['status']);
    }
}
