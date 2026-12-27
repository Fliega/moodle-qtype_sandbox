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

    /**
     * End the session of the person, as a timeout does, while the page stays open.
     *
     * @When the session behind the sandbox form ends
     * @return void
     */
    public function the_session_behind_the_sandbox_form_ends(): void {
        global $CFG;
        $this->getSession()->setCookie('MoodleSession' . $CFG->sessioncookie, null);
    }

    /**
     * Wait until the quiz has saved an answer without a click of the student.
     *
     * @Then the quiz should save the sandbox answer :text by itself
     * @param string $text
     * @return void
     */
    public function the_quiz_should_save_the_sandbox_answer_by_itself(string $text): void {
        $this->spin(function () use ($text): bool {
            global $DB;
            $answers = $DB->get_fieldset('question_attempt_step_data', 'value', ['name' => 'answer']);
            if (!in_array($text, array_map('trim', $answers), true)) {
                throw new \Behat\Mink\Exception\ExpectationException('The answer was not saved.', $this->getSession());
            }
            return true;
        }, [], 10);
    }
}
