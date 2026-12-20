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

/**
 * Upgrade steps for the SQL and terminal sandbox question type.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion The version we are upgrading from.
 * @return bool
 */
function xmldb_qtype_sandbox_upgrade($oldversion) {
    if ($oldversion < 2026122000) {
        // A site may hold tables of an earlier build of this component with another schema.
        // Tables that differ from install.xml are kept as qtype_sandbox_old_* and created again.
        $renamed = \qtype_sandbox\local\schema_repair::run();
        if ($renamed) {
            \core\notification::warning(get_string('legacytablesrenamed', 'qtype_sandbox', implode(', ', $renamed)));
        }
        upgrade_plugin_savepoint(true, 2026122000, 'qtype', 'sandbox');
    }

    return true;
}
