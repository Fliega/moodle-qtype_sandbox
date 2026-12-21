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

namespace qtype_sandbox\output;

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use qtype_sandbox\local\config;
use qtype_sandbox\local\explorer;

/**
 * The part of a question in which students work: checklist, dataset overview and answer.
 *
 * It is complete without JavaScript. The browser runtimes read their configuration and the visible dataset from it. Hidden
 * datasets, rules and the reference solution are never part of the page.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class workbench implements renderable, templatable {
    /** @var int Rows of the field for a single value. */
    private const VALUE_ROWS = 2;

    /**
     * Create a workbench.
     *
     * @param \qtype_sandbox_question $question
     * @param string $inputname Name of the answer field.
     * @param string $answer
     * @param bool $readonly
     */
    public function __construct(
        /** @var \qtype_sandbox_question Question in the variant of the student. */
        private readonly \qtype_sandbox_question $question,
        /** @var string Name of the answer field. */
        private readonly string $inputname,
        /** @var string Current answer. */
        private readonly string $answer,
        /** @var bool Whether the answer can no longer be changed. */
        private readonly bool $readonly
    ) {
    }

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $question = $this->question;
        $id = 'qsb-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->inputname);
        $issql = config::is_sql($question->sandboxmode);
        $requirements = $question->get_requirements();
        $visible = $question->ui[$issql ? 'showschema' : 'showfiletree'];
        $description = $visible ? explorer::describe_seed($question->sandboxmode, $question->get_datasets()[0]) : null;
        $label = $question->expects_value() ? 'answervalue' : 'answer_' . $question->sandboxmode;
        return [
            'id' => $id,
            'inputname' => $this->inputname,
            'answer' => $this->answer,
            'readonly' => $this->readonly,
            'rows' => $question->expects_value() ? self::VALUE_ROWS : $question->ui['editorlines'],
            'label' => get_string($label, 'qtype_sandbox'),
            'mode' => $question->sandboxmode,
            'theme' => $question->ui['editortheme'],
            'hasrequirements' => (bool)$requirements,
            'requirements' => $requirements,
            'explorerlabel' => get_string($issql ? 'explorertables' : 'explorerfiles', 'qtype_sandbox'),
            'explorer' => $description ? result_view::explorer($description, $id) : false,
            'config' => $this->readonly ? '' : $this->export_config(),
        ];
    }

    /**
     * Configuration for the browser runtimes.
     *
     * @return string JSON that is safe inside a script element.
     */
    private function export_config(): string {
        $question = $this->question;
        return json_encode([
            'mode' => $question->sandboxmode,
            'value' => $question->expects_value(),
            'seed' => $question->get_datasets()[0]->seedpayload,
            'recursive' => $question->comparison['allowrecursive'],
            'sudo' => $question->comparison['allowsudo'],
            'queryplan' => $question->ui['allowqueryplan'],
            'explorer' => $question->ui[config::is_sql($question->sandboxmode) ? 'showschema' : 'showfiletree'],
            'rows' => config::site_int('maxpreviewrows', 500, 1, 100000),
            'timelimit' => config::site_int('timelimit', 5, 1, 60),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
