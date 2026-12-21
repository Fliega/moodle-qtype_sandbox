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
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
/**
 * Tests for the privacy provider.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\privacy\provider
 */
final class provider_test extends provider_testcase {
    /**
     * Every preference is described.
     */
    public function test_metadata(): void {
        $items = provider::get_metadata(new collection('qtype_sandbox'))->get_collection();
        $this->assertCount(4, $items);
        foreach ($items as $item) {
            $this->assertTrue(get_string_manager()->string_exists($item->get_summary(), 'qtype_sandbox'));
        }
    }

    /**
     * Preferences are exported as the author saw them.
     */
    public function test_export(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        provider::export_user_preferences((int)$user->id);
        $this->assertFalse(writer::with_context(\context_system::instance())->has_any_data());

        $this->setUser($user);
        \question_bank::get_qtype('sandbox')->save_defaults_for_new_questions((object)['defaultmark' => 2, 'penalty' => 0.25,
            'sandboxmode' => 'cli_read', 'gradingmethod' => 'all_or_nothing']);
        provider::export_user_preferences((int)$user->id);
        $preferences = writer::with_context(\context_system::instance())->get_user_preferences('qtype_sandbox');
        $this->assertEquals('2', $preferences->defaultmark->value);
        $this->assertSame('25%', $preferences->penalty->value);
        $this->assertSame(get_string('mode_cli_read', 'qtype_sandbox'), $preferences->sandboxmode->value);
        $this->assertSame(get_string('grading_all_or_nothing', 'qtype_sandbox'), $preferences->gradingmethod->value);
    }
}
