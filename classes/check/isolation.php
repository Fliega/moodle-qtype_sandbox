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

namespace qtype_sandbox\check;

use core\check\check;
use core\check\result;
use qtype_sandbox\local\environment;

/**
 * Shows on the system status page whether SQL answers can be graded in a separate process.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class isolation extends check {
    #[\Override]
    public function get_name(): string {
        return get_string('checkisolationname', 'qtype_sandbox');
    }

    #[\Override]
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/settings.php', ['section' => 'qtypesettingsandbox']),
            get_string('settings')
        );
    }

    #[\Override]
    public function get_result(): result {
        $check = environment::check_isolation();
        $statuses = [environment::OK => result::OK, environment::WARNING => result::WARNING, environment::ERROR => result::ERROR];
        return new result($statuses[$check['status']], $check['detail']);
    }
}
