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

namespace qtype_sandbox\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/webservice/tests/helpers.php');

#[\PHPUnit\Framework\Attributes\CoversClass(run_reference::class)]
/**
 * Tests for the web service that tries out questions.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \run_reference
 */
final class run_reference_test extends \externallib_advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('isolation', 'inprocess', 'qtype_sandbox');
    }

    /**
     * Call the service.
     *
     * @param int $contextid
     * @param string $solution
     * @return array
     */
    private static function call(int $contextid, string $solution): array {
        $result = run_reference::execute(
            $contextid,
            'sql_query',
            $solution,
            '',
            '{"strictroworder": true}',
            [
                ['seed' => 'CREATE TABLE t (a INT); INSERT INTO t VALUES (1), (2)'],
                ['name' => 'Empty, n<1', 'seed' => 'DELETE FROM t'],
            ],
            [['type' => 'forbid', 'pattern' => 'ORDER BY']]
        );
        return \core_external\external_api::clean_returnvalue(run_reference::execute_returns(), $result);
    }

    /**
     * Authors get the results and the expected output of every dataset.
     */
    public function test_results(): void {
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $context = \context_course::instance($course->id);

        $result = self::call($context->id, 'SELECT a FROM t');
        $this->assertSame([], $result['problems']);
        $this->assertStringContainsString('Empty, n&lt;1', $result['html']);
        $this->assertSame('{"columns":["a"],"rows":[[1],[2]]}', $result['expected'][0]['text']);
        $this->assertSame('{"columns":["a"],"rows":[]}', $result['expected'][1]['text']);

        $result = self::call($context->id, 'SELECT a FROM t ORDER BY a');
        $problem = ['field' => 'rulepattern[0]', 'message' => 'The reference solution breaks this rule.'];
        $this->assertSame([$problem], $result['problems']);

        $result = self::call($context->id, 'SELECT b FROM t');
        $this->assertSame('referencesolution', $result['problems'][0]['field']);
        $this->assertStringContainsString('no such column: b', $result['html']);
    }

    /**
     * Students cannot run code with the rights of an author.
     */
    public function test_students(): void {
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->expectException(\required_capability_exception::class);
        self::call(\context_course::instance($course->id)->id, 'SELECT 1');
    }
}
