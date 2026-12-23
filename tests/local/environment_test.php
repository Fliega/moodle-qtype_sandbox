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

use core\check\manager;
use core\check\result;
use qtype_sandbox\check\isolation;

#[\PHPUnit\Framework\Attributes\CoversClass(environment::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(isolation::class)]
/**
 * Tests for the readiness checks on the settings page.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\local\environment
 * @covers     \qtype_sandbox\check\isolation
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
        $this->assertSame(environment::ERROR, $checks[1]['status']);
        $this->assertSame(get_string('checkisolationmissing', 'qtype_sandbox'), $checks[1]['detail']);
        $this->assertSame(environment::OK, $checks[2]['status']);

        $CFG->pathtophp = PHP_BINARY;
        $expected = function_exists('proc_open') ? environment::OK : environment::ERROR;
        $this->assertSame($expected, environment::checks()[1]['status']);
    }

    /**
     * Administrators see on the system status page when SQL answers are not graded or run without a hard time limit.
     *
     * @return void
     */
    public function test_isolation_check(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->pathtophp = '';
        $check = new isolation();
        $this->assertSame(result::ERROR, $check->get_result()->get_status());
        $this->assertSame(get_string('checkisolationmissing', 'qtype_sandbox'), $check->get_result()->get_summary());
        $this->assertStringNotContainsString('[[', $check->get_name());
        $this->assertStringContainsString('qtypesettingsandbox', $check->get_action_link()->url->out(false));

        set_config('isolation', 'inprocess', 'qtype_sandbox');
        $this->assertSame(result::WARNING, $check->get_result()->get_status());
        $this->assertSame(get_string('checkisolationinprocess', 'qtype_sandbox'), $check->get_result()->get_summary());

        $checks = array_filter(manager::get_status_checks(), fn($item): bool => $item instanceof isolation);
        $this->assertCount(1, $checks);
    }

    /**
     * A program that is not PHP does not count as a working process.
     *
     * @return void
     */
    public function test_process_that_does_not_start(): void {
        global $CFG;
        if (!is_executable('/bin/echo')) {
            $this->markTestSkipped('Needs /bin/echo.');
        }
        $this->resetAfterTest();
        $CFG->pathtophp = '/bin/echo';
        $this->assertSame(environment::ERROR, environment::check_isolation()['status']);
        $this->assertDebuggingCalled();
    }
}
