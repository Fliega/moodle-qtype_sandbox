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

namespace qtype_sandbox\event;

use qtype_sandbox\grading\grading_result;

/**
 * An answer could not be graded because of a problem of the server or the question. It needs manual grading or a regrade.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @property-read array $other {
 *      - string problem: server, reference, seed or expected.
 *      - string reason: why the run failed, may be empty.
 *      - bool automatic: whether a scheduled task or script submitted the attempt.
 * }
 */
class grading_failed extends \core\event\base {
    /**
     * Set the basic properties of the event.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'question';
    }

    /**
     * Create the event.
     *
     * @param int $questionid
     * @param int $contextid Context of the question.
     * @param grading_result $result
     * @return self
     */
    public static function create_from_result(int $questionid, int $contextid, grading_result $result): self {
        global $USER;

        $automatic = CLI_SCRIPT && !PHPUNIT_TEST;
        return self::create([
            'objectid' => $questionid,
            'contextid' => $contextid,
            'userid' => $automatic ? 0 : (int)$USER->id,
            'other' => [
                'problem' => $result->problem,
                'reason' => $result->problemrun['reason'] ?? '',
                'automatic' => $automatic,
            ],
        ]);
    }

    /**
     * Name of the event.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('eventgradingfailed', 'qtype_sandbox');
    }

    /**
     * Description for the logs.
     *
     * @return string
     */
    public function get_description(): string {
        return "An answer of the user with id '$this->userid' to the question with id '$this->objectid' could not be graded. "
            . "Problem: '{$this->other['problem']}', reason: '{$this->other['reason']}'.";
    }

    /**
     * Page with the question.
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/question/bank/previewquestion/preview.php', ['id' => $this->objectid]);
    }

    /**
     * Check the data of the event.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data(): void {
        parent::validate_data();
        if (!isset($this->other['problem'])) {
            throw new \coding_exception('The \'problem\' value must be set in other.');
        }
    }

    /**
     * How the question id is mapped when logs are restored.
     *
     * @return array
     */
    public static function get_objectid_mapping(): array {
        return ['db' => 'question', 'restore' => 'question'];
    }

    /**
     * The other values contain no ids.
     *
     * @return bool
     */
    public static function get_other_mapping(): bool {
        return false;
    }
}
