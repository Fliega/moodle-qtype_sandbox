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

/**
 * Brings the plugin tables in line with install.xml when an earlier or different build left another schema behind.
 *
 * A site can hold tables of an older qtype_sandbox build with the same names but other columns. install.xml
 * never runs for such a site, so the first upgrade step compares every table with install.xml. A table that
 * differs is renamed (its data is kept as qtype_sandbox_old_<name>) and created again; missing tables are created.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class schema_repair {
    /** @var string Prefix of renamed legacy tables. */
    public const LEGACY_PREFIX = 'qtype_sandbox_old_';

    /**
     * Compare all plugin tables with install.xml and repair them.
     *
     * @return string[] Names of the tables that were renamed to keep their data.
     */
    public static function run(): array {
        global $DB;

        $dbman = $DB->get_manager();
        $file = self::install_xml_path();
        $xmldbfile = new \xmldb_file($file);
        if (!$xmldbfile->fileExists() || !$xmldbfile->loadXMLStructure()) {
            throw new \coding_exception('Cannot load ' . $file);
        }
        $renamed = [];
        foreach ($xmldbfile->getStructure()->getTables() as $table) {
            $name = $table->getName();
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file($file, $name);
                continue;
            }
            if (self::columns_match($name, $table)) {
                continue;
            }
            $target = self::free_legacy_name($name);
            $dbman->rename_table(new \xmldb_table($name), $target);
            $dbman->install_one_table_from_xmldb_file($file, $name);
            $renamed[] = $target;
        }
        return $renamed;
    }

    /**
     * Full path of the plugin's install.xml (the plugin directory moves into public/ from Moodle 5.1).
     *
     * @return string
     */
    public static function install_xml_path(): string {
        return \core_component::get_plugin_directory('qtype', 'sandbox') . '/db/install.xml';
    }

    /**
     * Whether the installed columns are exactly the columns defined in install.xml.
     *
     * @param string $name
     * @param \xmldb_table $table
     * @return bool
     */
    private static function columns_match(string $name, \xmldb_table $table): bool {
        global $DB;

        $installed = array_map('strtolower', array_keys($DB->get_columns($name, false)));
        $expected = array_map(fn(\xmldb_field $field): string => strtolower($field->getName()), $table->getFields());
        sort($installed);
        sort($expected);
        return $installed === $expected;
    }

    /**
     * Find an unused name for a renamed legacy table, within the 53 character limit.
     *
     * @param string $name Current table name.
     * @return string
     */
    private static function free_legacy_name(string $name): string {
        global $DB;

        $dbman = $DB->get_manager();
        $base = substr(self::LEGACY_PREFIX . substr($name, strlen('qtype_sandbox_')), 0, 50);
        $candidate = $base;
        $suffix = 1;
        while ($dbman->table_exists($candidate)) {
            $suffix++;
            $candidate = substr($base, 0, 50 - strlen((string)$suffix)) . '_' . $suffix;
        }
        return $candidate;
    }

    /**
     * Names of the renamed legacy tables that exist on this site.
     *
     * @return string[]
     */
    public static function legacy_tables(): array {
        global $DB;

        return array_values(array_filter($DB->get_tables(false), fn(string $table): bool =>
            str_starts_with($table, self::LEGACY_PREFIX)));
    }

    /**
     * Drop the renamed legacy tables (called on uninstall).
     *
     * @return void
     */
    public static function drop_legacy_tables(): void {
        global $DB;

        $dbman = $DB->get_manager();
        foreach (self::legacy_tables() as $table) {
            $dbman->drop_table(new \xmldb_table($table));
        }
    }
}
