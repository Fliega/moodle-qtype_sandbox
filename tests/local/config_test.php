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

#[\PHPUnit\Framework\Attributes\CoversClass(config::class)]
/**
 * Tests for the stored comparison and workbench options.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\local\config
 */
final class config_test extends \advanced_testcase {
    /**
     * Missing, broken and foreign JSON gives the defaults.
     *
     * @return void
     */
    public function test_defaults_for_bad_json(): void {
        foreach ([null, '', 'not json', '"text"', '[1, 2]'] as $json) {
            $this->assertSame(config::comparison_defaults(), config::comparison($json));
            $this->assertSame(config::ui_defaults(), config::ui($json));
        }
    }

    /**
     * Values are cast, bounded and checked against the allowed lists.
     *
     * @return void
     */
    public function test_normalise(): void {
        $comparison = config::comparison(json_encode([
            'strictroworder' => '1',
            'partialcredit' => 0,
            'floattolerance' => -5,
            'stdoutmode' => 'fuzzy',
            'cliresponse' => 'value',
            'planprobe' => "  SELECT 1  \n",
            'unknown' => 'x',
        ]));
        $this->assertTrue($comparison['strictroworder']);
        $this->assertFalse($comparison['partialcredit']);
        $this->assertSame(0.0, $comparison['floattolerance']);
        $this->assertSame('trim', $comparison['stdoutmode']);
        $this->assertSame('value', $comparison['cliresponse']);
        $this->assertSame('SELECT 1', $comparison['planprobe']);
        $this->assertArrayNotHasKey('unknown', $comparison);
        $this->assertSame(1000000.0, config::normalise_comparison(['floattolerance' => '1e9'])['floattolerance']);

        $ui = config::ui(json_encode(['revealhidden' => true, 'editortheme' => 'neon', 'editorlines' => 400]));
        $this->assertTrue($ui['revealhidden']);
        $this->assertSame('auto', $ui['editortheme']);
        $this->assertSame(40, $ui['editorlines']);
        $this->assertSame(4, config::normalise_ui(['editorlines' => 1])['editorlines']);
        $this->assertSame('dark', config::normalise_ui(['editortheme' => 'dark'])['editortheme']);
    }

    /**
     * Form data is read by key, and encoding keeps floats as floats.
     *
     * @return void
     */
    public function test_from_object_and_encode(): void {
        $data = (object)['strictcolumnnames' => 1, 'floattolerance' => '0.5', 'showschema' => 0, 'name' => 'ignored'];
        $comparison = config::comparison_from_object($data);
        $this->assertTrue($comparison['strictcolumnnames']);
        $this->assertSame(0.5, $comparison['floattolerance']);
        $this->assertFalse(config::ui_from_object($data)['showschema']);
        $this->assertStringContainsString('"floattolerance":1.0', config::encode(['floattolerance' => 1.0]));
        $this->assertSame($comparison, config::comparison(config::encode($comparison)));
    }

    /**
     * Modes are classified for the engines and the grader.
     *
     * @return void
     */
    public function test_modes(): void {
        $this->assertTrue(config::is_sql(config::MODE_SQL_QUERY));
        $this->assertTrue(config::is_sql(config::MODE_SQL_DML));
        $this->assertFalse(config::is_sql(config::MODE_CLI_READ));
        $this->assertTrue(config::is_state_mode(config::MODE_SQL_DML));
        $this->assertTrue(config::is_state_mode(config::MODE_CLI_MUTATE));
        $this->assertFalse(config::is_state_mode(config::MODE_SQL_QUERY));
        $this->assertFalse(config::is_state_mode(config::MODE_CLI_READ));
    }

    /**
     * Site settings fall back to the default and stay within the limits.
     *
     * @return void
     */
    public function test_site_int(): void {
        $this->resetAfterTest();
        $this->assertSame(7, config::site_int('nosuchsetting', 7, 1, 10));
        set_config('nosuchsetting', 'abc', 'qtype_sandbox');
        $this->assertSame(7, config::site_int('nosuchsetting', 7, 1, 10));
        set_config('nosuchsetting', '50', 'qtype_sandbox');
        $this->assertSame(10, config::site_int('nosuchsetting', 7, 1, 10));
        set_config('nosuchsetting', '-3', 'qtype_sandbox');
        $this->assertSame(1, config::site_int('nosuchsetting', 7, 1, 10));
    }
}
