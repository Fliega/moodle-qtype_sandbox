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

namespace qtype_sandbox;

#[\PHPUnit\Framework\Attributes\CoversClass(\qtype_sandbox::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(local\assertions::class)]
/**
 * Tests for the export and import as Moodle XML.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox
 * @covers     \qtype_sandbox\local\assertions
 */
final class xml_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/question/format/xml/format.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('isolation', 'inprocess', 'qtype_sandbox');
    }

    /**
     * Save a question and export it.
     *
     * @param string $which
     * @param array $changes
     * @return string
     */
    private function export(string $which, array $changes): string {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $question = $generator->create_question('sandbox', $which, ['category' => $category->id] + $changes);
        $data = \question_bank::load_question_data($question->id);
        $data->contextid = $category->contextid;
        return '<quiz>' . (new \qformat_xml())->writequestion($data) . '</quiz>';
    }

    /**
     * Import a file with one question and load the question.
     *
     * @param string $xml
     * @return \qtype_sandbox_question
     */
    private function import(string $xml): \qtype_sandbox_question {
        $forms = (new \qformat_xml())->readquestions([$xml]);
        $this->assertCount(1, $forms);
        $category = $this->getDataGenerator()->get_plugin_generator('core_question')->create_question_category();
        $form = $forms[0];
        $form->category = $category->id;
        $form->context = \context::instance_by_id($category->contextid);
        $form->contextid = $category->contextid;
        $form->stamp = make_unique_id_code();
        $question = \question_bank::get_qtype('sandbox')->save_question((object)['category' => $category->id,
            'qtype' => 'sandbox'], self::form_values($form));
        return \question_bank::load_question($question->id);
    }

    /**
     * An imported question as the form would send it.
     *
     * @param \stdClass $form
     * @return \stdClass
     */
    private static function form_values(\stdClass $form): \stdClass {
        foreach (['questiontext', 'generalfeedback'] as $name) {
            if (is_string($form->$name)) {
                $form->$name = ['text' => $form->$name, 'format' => FORMAT_HTML];
            }
        }
        $form->category = $form->category . ',' . $form->contextid;
        return $form;
    }

    /**
     * With the comparison "exact", the line break at the end of the fixed output counts.
     */
    public function test_exact_output(): void {
        $question = $this->import($this->export('read', [
            'stdoutmode' => 'exact',
            'datasetexpected' => ["  2\n", "  0\n"],
            'referencesolution' => '',
        ]));
        $this->assertSame(["  2\n", "  0\n"], array_column($question->datasets, 'expectedoutput'));
        $this->assertSame(1.0, $question->grade_response(['answer' => 'echo "  $(grep -c error app.log)"'])[0]);
    }

    /**
     * Characters that XML cannot hold are left out. With them nobody could import the file.
     */
    public function test_control_characters(): void {
        $question = $this->import($this->export('change', [
            'referencesolution' => "UPDATE t SET a = 5\x0c WHERE id = 1",
            'datasetname' => ["Bell \x07and p<0.05 & more"],
        ]));
        $this->assertSame('UPDATE t SET a = 5 WHERE id = 1', $question->referencesolution);
        $this->assertSame('Bell and p<0.05 & more', $question->datasets[0]->name);
    }

    /**
     * Values that no form would send.
     *
     * @return array[]
     */
    public static function edited_file_provider(): array {
        return [
            'path is a list' => ['[{"type":"exists","path":["/a"]}]', 0],
            'type is a list' => ['[{"type":["exists"],"path":"/a"}]', 0],
            'value is a list' => ['[{"type":"mode","path":"/a","value":["0600"]},{"type":"exists","path":"/b"}]', 1],
            'unknown check' => ['[{"type":"hack","path":"/a"}]', 0],
            'no list' => ['"exists /a"', 0],
        ];
    }

    /**
     * An edited file gives a question without the broken checks, and no error that stops the import.
     *
     * @param string $checks
     * @param int $left Number of checks that are kept.
     * @dataProvider edited_file_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('edited_file_provider')]
    public function test_edited_file(string $checks, int $left): void {
        $xml = $this->export('repair', ['datasetassertions' => ['exists /home/student/key'], 'datasetweight' => [2]]);
        $stored = '[{"type":"exists","path":"/home/student/key"}]';
        $this->assertStringContainsString($stored, $xml);
        $xml = str_replace([$stored, 'weight="2"'], [$checks, 'weight="1e999"'], $xml);
        $question = $this->import($xml);
        $this->assertCount($left, $question->datasets[0]->assertions);
        $this->assertSame(100.0, $question->datasets[0]->weight);
    }
}
