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

namespace qtype_sandbox\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\provider as metadata_provider;
use core_privacy\local\request\transform;
use core_privacy\local\request\user_preference_provider;
use core_privacy\local\request\writer;
use qtype_sandbox\local\config;

/**
 * Privacy provider. The question engine stores and exports the answers; this plugin only remembers the defaults of authors.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements metadata_provider, user_preference_provider {
    /** @var string[] Values remembered for the next new question. */
    private const PREFERENCES = ['defaultmark', 'penalty', 'sandboxmode', 'gradingmethod'];

    /**
     * Describe the stored data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        foreach (self::PREFERENCES as $name) {
            $collection->add_user_preference('qtype_sandbox_' . $name, 'privacy:preference:' . $name);
        }
        return $collection;
    }

    /**
     * Export the preferences of a user.
     *
     * @param int $userid
     * @return void
     */
    public static function export_user_preferences(int $userid): void {
        foreach (self::PREFERENCES as $name) {
            $value = get_user_preferences('qtype_sandbox_' . $name, null, $userid);
            if ($value === null) {
                continue;
            }
            writer::export_user_preference(
                'qtype_sandbox',
                $name,
                self::describe($name, (string)$value),
                get_string('privacy:preference:' . $name, 'qtype_sandbox')
            );
        }
    }

    /**
     * Value of a preference as the author saw it.
     *
     * @param string $name
     * @param string $value
     * @return string
     */
    private static function describe(string $name, string $value): string {
        if ($name === 'penalty' && is_numeric($value)) {
            return transform::percentage((float)$value);
        }
        if ($name === 'sandboxmode' && in_array($value, config::MODES, true)) {
            return get_string('mode_' . $value, 'qtype_sandbox');
        }
        if ($name === 'gradingmethod' && in_array($value, config::GRADING_METHODS, true)) {
            return get_string('grading_' . $value, 'qtype_sandbox');
        }
        return $value;
    }
}
