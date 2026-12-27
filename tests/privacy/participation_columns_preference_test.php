<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_googlemeet\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\user_preference;
use core_privacy\local\request\writer;
use mod_googlemeet\local\participation\column_choice;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The columns somebody chose in the participation page, under the Privacy API.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class participation_columns_preference_test extends \advanced_testcase {
    /**
     * The metadata names the preference, and the export of each user has their own choice or none.
     */
    public function test_the_choice_is_declared_and_exported(): void {
        $this->resetAfterTest();
        $names = [];
        foreach (provider::get_metadata(new collection('mod_googlemeet'))->get_collection() as $item) {
            if ($item instanceof user_preference) {
                $names[] = $item->get_name();
            }
        }
        $this->assertContains(column_choice::PREFERENCE, $names);

        $chose = $this->getDataGenerator()->create_user();
        $never = $this->getDataGenerator()->create_user();
        $this->setUser($chose);
        column_choice::set('students', ['live', 'last']);
        $exported = static function (\stdClass $user): ?\stdClass {
            writer::reset();
            provider::export_user_preferences((int)$user->id);
            $preferences = writer::with_context(\context_system::instance())->get_user_preferences('mod_googlemeet');
            return $preferences->{column_choice::PREFERENCE} ?? null;
        };
        $this->assertSame('{"students":["live","last"]}', $exported($chose)->value);
        $this->assertSame(
            get_string('privacy:metadata:preference:participationcolumns', 'mod_googlemeet'),
            $exported($chose)->description
        );
        $this->assertNull($exported($never));
    }
}
