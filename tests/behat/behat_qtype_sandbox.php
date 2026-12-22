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
 * Behat steps of the sandbox question type.
 *
 * @package    qtype_sandbox
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../lib/behat/behat_base.php');

use Behat\Mink\Exception\ElementNotFoundException;

/**
 * Behat steps of the sandbox question type.
 *
 * @package    qtype_sandbox
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_qtype_sandbox extends behat_base {
    /**
     * Choose a file of the plugin in the file picker behind a button of the seed tools (the first such button).
     *
     * @When I choose :filepath in the :button sandbox file picker
     * @param string $filepath Path inside the plugin, such as tests/fixtures/people.csv.
     * @param string $button Text of the button that opens the picker.
     * @return void
     * @throws ElementNotFoundException When the button has no file picker.
     */
    public function i_choose_in_the_sandbox_file_picker(string $filepath, string $button): void {
        $node = $this->find_button($button);
        $input = $node->getParent()->find('css', 'input[type="file"]');
        if (!$input) {
            throw new ElementNotFoundException($this->getSession(), 'file picker', 'button', $button);
        }
        $input->attachFile(core_component::get_plugin_directory('qtype', 'sandbox') . '/' . $filepath);
    }
}
