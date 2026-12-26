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

namespace mod_googlemeet;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/backup_restore_testable_client.php');

/**
 * The Drive name search takes an activity's recordings, not those of an activity whose name extends it.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(client::class)]
final class name_search_test extends \advanced_testcase {
    /**
     * File names and whether they belong to the activity "Bate-papo Moodle".
     *
     * @return array
     */
    public static function names_provider(): array {
        return [
            'meet recording' => ['Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Recording', true],
            'meet notes' => ['Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Anotações do Gemini', true],
            'legacy parenthesis' => ['Bate-papo Moodle (2024-01-15 10:00).mp4', true],
            'name and extension only' => ['Bate-papo Moodle.mp4', true],
            'name only' => ['Bate-papo Moodle', true],
            'prefix before the name' => ['Turma A Bate-papo Moodle - 2026/10/20 - Recording', true],
            'longer activity name' => ['Bate-papo Moodle 2 - 2026/10/20 17:06 GMT-03:00 - Recording', false],
            'name inside a word' => ['XBate-papo Moodle - 2026/10/20 - Recording', false],
            'other activity' => ['Plantão de dúvidas - 2026/10/20 - Recording', false],
        ];
    }

    /**
     * The activity name must stand whole in the file name.
     *
     * @param string $filename Drive file name.
     * @param bool $expected Whether it belongs to the activity.
     */
    #[DataProvider('names_provider')]
    public function test_name_marks_activity(string $filename, bool $expected): void {
        $this->assertSame(
            $expected,
            client::name_marks_activity(\core_text::strtolower($filename), \core_text::strtolower('Bate-papo Moodle'))
        );
    }

    /**
     * One teacher has activities for everybody and for groups, whose recordings are in one Drive: each file goes to the
     * activity with the longest name in it, and one that two of them could have goes to none.
     */
    public function test_a_name_does_not_take_the_recording_of_a_group(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $groups = [];
        foreach ([1, 10] as $number) {
            $groups[$number] = (int)$this->getDataGenerator()->create_group(['courseid' => $course->id])->id;
        }
        $add = function (string $name, int $groupid, string $email = 'teacher@example.com') use ($course): int {
            global $DB;
            $fields = ['course' => $course->id, 'name' => $name, 'url' => ''];
            $id = (int)$this->getDataGenerator()->create_module('googlemeet', $fields)->id;
            $DB->update_record('googlemeet', (object)['id' => $id, 'groupid' => $groupid, 'creatoremail' => $email,
                'originalname' => $name]);
            return $id;
        };
        $all = $add('Class', 0);
        $one = $add('Class - Group 1', $groups[1]);
        $ten = $add('Class - Group 10', $groups[10]);
        $drive = [];
        foreach (['Class', 'Class - Group 1', 'Class - Group 10', 'abc-defg-hij Class - Group 1'] as $name) {
            $drive[] = (object)['id' => "id of $name", 'name' => "$name - 2026/10/20 17:06 GMT-03:00 - Recording"];
        }
        $client = (new \ReflectionClass(backup_restore_testable_client::class))->newInstanceWithoutConstructor();
        $taken = static fn(int $id, string $name, string $filter = '', string $code = ''): array => array_map(
            static fn(\stdClass $file): string => substr($file->id, 6),
            $client->filter_for_test($drive, $code, $name, $id, $filter)
        );
        $this->assertSame(['Class'], $taken($all, 'Class'));
        $this->assertSame(['Class - Group 1', 'abc-defg-hij Class - Group 1'], $taken($one, 'Class - Group 1'));
        $this->assertSame(['Class - Group 10'], $taken($ten, 'Class - Group 10'));
        // The code of the room says whose it is, whatever the name; a filter is only as good as what it says.
        $this->assertSame(['Class', 'abc-defg-hij Class - Group 1'], $taken($all, 'Class', '', 'abc-defg-hij'));
        $this->assertSame(['Class - Group 1', 'abc-defg-hij Class - Group 1'], $taken($one, 'Class - Group 1', 'Group 1'));

        // The same name for two groups says nothing.
        $DB->set_field('googlemeet', 'name', 'Class', ['id' => $ten]);
        $this->assertSame([], $taken($all, 'Class'));
        // The files stay in this Drive when an activity of the course goes to another organiser.
        $DB->set_field('googlemeet', 'name', 'Class - Group 10', ['id' => $ten]);
        foreach ([$one, $ten] as $id) {
            $DB->set_field('googlemeet', 'creatoremail', 'other@example.com', ['id' => $id]);
        }
        $this->assertSame(['Class'], $taken($all, 'Class'));
        // Another course of another organiser has nothing to do with it.
        $elsewhere = $this->getDataGenerator()->create_course()->id;
        foreach ([$one, $ten] as $id) {
            $DB->set_field('googlemeet', 'course', $elsewhere, ['id' => $id]);
        }
        $this->assertCount(4, $taken($all, 'Class'));
        $DB->set_field('googlemeet', 'creatoremail', 'TEACHER@example.com', ['id' => $one]);
        $this->assertSame(['Class', 'Class - Group 10'], $taken($all, 'Class'));
        // And activities for the same people share a Drive as before.
        $DB->set_field('googlemeet', 'groupid', 0, ['id' => $one]);
        $this->assertCount(4, $taken($all, 'Class'));
    }

    /**
     * A filter somebody chose counts for as much as it says: one longer than the names of the others wins.
     */
    public function test_a_filter_is_as_good_as_a_name(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $group = (int)$this->getDataGenerator()->create_group(['courseid' => $course->id])->id;
        $ids = [];
        foreach (['Class' => 0, 'Class - Group 1' => $group] as $name => $groupid) {
            $ids[$name] = (int)$this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id, 'name' => $name,
                'url' => ''])->id;
            $DB->update_record('googlemeet', (object)['id' => $ids[$name], 'groupid' => $groupid,
                'creatoremail' => 'teacher@example.com', 'originalname' => $name]);
        }
        $client = (new \ReflectionClass(backup_restore_testable_client::class))->newInstanceWithoutConstructor();
        $drive = [(object)['id' => 'one', 'name' => 'Class - Group 1 - 2026/10/20 17:06 GMT-03:00 - Recording']];
        $taken = static fn(string $filter): int => count($client->filter_for_test($drive, '', 'Class', $ids['Class'], $filter));
        $this->assertSame(0, $taken('Group 1'));
        $this->assertSame(1, $taken('Class - Group 1 - 2026/10/20'));

        // The one of the group counts for the group: named "Morning" and searched as "Class", it keeps "Class" from the others.
        $DB->update_record('googlemeet', (object)['id' => $ids['Class - Group 1'], 'name' => 'Morning', 'searchname' => 'Morning',
            'originalname' => 'Morning']);
        $drive = [(object)['id' => 'one', 'name' => 'Class - 2026/10/20 17:06 GMT-03:00 - Recording']];
        $this->assertCount(1, $client->filter_for_test($drive, '', 'Class', $ids['Class']));
        $DB->set_field('googlemeet', 'recordingfilter', 'Class', ['id' => $ids['Class - Group 1']]);
        $this->assertCount(0, $client->filter_for_test($drive, '', 'Class', $ids['Class']));
    }

    /**
     * Through the filter: "Bate-papo Moodle" leaves "Bate-papo Moodle 2"'s recording alone, which the
     * activity "Bate-papo Moodle 2" takes (the control).
     */
    public function test_filter_leaves_the_longer_name_to_its_activity(): void {
        $this->resetAfterTest();
        $reflection = new \ReflectionClass(backup_restore_testable_client::class);
        /** @var backup_restore_testable_client $client */
        $client = $reflection->newInstanceWithoutConstructor();
        $drive = [
            (object)['id' => 'one', 'name' => 'Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Recording'],
            (object)['id' => 'two', 'name' => 'Bate-papo Moodle 2 - 2026/10/20 18:06 GMT-03:00 - Recording'],
        ];

        $ids = array_map(static fn($r) => $r->id, $client->filter_for_test($drive, '', 'Bate-papo Moodle', 1001));
        $this->assertSame(['one'], $ids);
        $ids = array_map(static fn($r) => $r->id, $client->filter_for_test($drive, '', 'Bate-papo Moodle 2', 1002));
        $this->assertSame(['two'], $ids);
    }
}
