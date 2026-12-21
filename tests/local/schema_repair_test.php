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

#[\PHPUnit\Framework\Attributes\CoversClass(schema_repair::class)]
/**
 * Tests for keeping the data of tables from earlier builds.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\local\schema_repair
 */
final class schema_repair_test extends \advanced_testcase {
    /**
     * Matching tables are left alone.
     *
     * @return void
     */
    public function test_current_schema_is_kept(): void {
        $this->resetAfterTest();
        $this->assertFileExists(schema_repair::install_xml_path());
        $this->assertSame([], schema_repair::run());
        $this->assertSame([], schema_repair::legacy_tables());
    }

    /**
     * A table with other columns is renamed with its rows and created again; the copy is dropped on request.
     *
     * @return void
     */
    public function test_mismatched_table_is_renamed(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $name = 'qtype_sandbox_rules';
        $dbman->drop_table(new \xmldb_table($name));
        $legacy = new \xmldb_table($name);
        $legacy->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $legacy->add_field('oldpattern', XMLDB_TYPE_CHAR, '100', null, null);
        $legacy->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $dbman->create_table($legacy);
        $DB->insert_record($name, (object)['oldpattern' => 'JOIN']);

        $renamed = schema_repair::run();
        $this->assertSame(['qtype_sandbox_old_rules'], $renamed);
        $this->assertSame($renamed, schema_repair::legacy_tables());
        $this->assertSame('JOIN', $DB->get_field('qtype_sandbox_old_rules', 'oldpattern', []));
        $this->assertArrayHasKey('ruletype', $DB->get_columns($name, false));

        schema_repair::drop_legacy_tables();
        $this->assertSame([], schema_repair::legacy_tables());
        $this->assertTrue($dbman->table_exists($name));
    }
}
