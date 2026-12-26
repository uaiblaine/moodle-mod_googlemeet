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

use core_courseformat\formatactions;
use mod_googlemeet\local\group_choice;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\group_set;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\room_creation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once(__DIR__ . '/fixtures/group_activity.php');

/**
 * The group of an activity in a backup: found again, or the activity is closed, and never opened to everybody.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\backup_googlemeet_activity_structure_step::class)]
#[CoversClass(\restore_googlemeet_activity_structure_step::class)]
#[CoversClass(group_choice::class)]
final class group_backup_test extends \advanced_testcase {
    use group_activity;

    /**
     * The activity of the group Morning, organised by an editing teacher, with a room and its event.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->build_group_activity(['name' => 'Class · Morning', 'guestallgroups' => 1]);
        $this->store(['eventid' => 'ZXZlbnQ', 'creatoruserid' => $this->people['editing']->id,
            'creatoremail' => 'editing@example.com', 'recordingfilter' => 'Morning']);
    }

    /**
     * Back up the course or the activity, and restore it.
     *
     * @param bool $wholecourse The course, or the activity only.
     * @param bool $groups Whether groups are included.
     * @param int $courseid Target course.
     * @param callable|null $between Called between the backup and the restore.
     * @return \stdClass Record of the restored activity.
     */
    private function copy_into(bool $wholecourse, bool $groups, int $courseid, ?callable $between = null): \stdClass {
        global $DB;
        $admin = (int)get_admin()->id;
        $backup = new \backup_controller(
            $wholecourse ? \backup::TYPE_1COURSE : \backup::TYPE_1ACTIVITY,
            $wholecourse ? $this->course->id : $this->cm->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $admin
        );
        $backup->get_plan()->get_setting('groups')->set_status(\backup_setting::NOT_LOCKED);
        $backup->get_plan()->get_setting('groups')->set_value($groups);
        $backup->execute_plan();
        $backupid = $backup->get_backupid();
        $backup->destroy();
        if ($between) {
            $between();
        }
        $before = $DB->get_fieldset_select('googlemeet', 'id', '1 = 1');
        $restore = new \restore_controller(
            $backupid,
            $courseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $admin,
            \backup::TARGET_CURRENT_ADDING
        );
        $restore->get_plan()->get_setting('groups')->set_value($groups);
        $this->assertTrue($restore->execute_precheck());
        $restore->execute_plan();
        $restore->destroy();
        $new = array_diff($DB->get_fieldset_select('googlemeet', 'id', '1 = 1'), $before);
        $this->assertCount(1, $new);
        return $DB->get_record('googlemeet', ['id' => reset($new)], '*', MUST_EXIST);
    }

    /**
     * In another course the activity is for the group with the same name there, whose people had no meeting yet.
     *
     * @param bool $wholecourse The course, or the activity only.
     */
    #[DataProvider('whats')]
    public function test_in_another_course(bool $wholecourse): void {
        global $DB;
        $target = (int)$this->getDataGenerator()->create_course()->id;
        $copy = $this->copy_into($wholecourse, true, $target);
        $this->assertGreaterThan(0, $copy->groupid);
        $this->assertNotEquals($this->groups['morning']->id, $copy->groupid);
        $this->assertSame('Morning', $DB->get_field('groups', 'name', ['id' => $copy->groupid, 'courseid' => $target]));
        $this->assertEquals(1, $copy->guestallgroups);
        // The room is of the people of the original.
        $this->assertSame(['', '', '0'], [$copy->url, $copy->creatoremail, $copy->creatoruserid]);
        $this->assertSame('', (string)$copy->recordingfilter);
        $this->assertNull($copy->searchname);
        $this->assertSame(room_creation::NEED_NONE, room_creation::need($copy));
        $this->assertEquals($this->googlemeet, $this->stored());
    }

    /**
     * Cases of {@see self::test_in_another_course()}.
     *
     * @return array[]
     */
    public static function whats(): array {
        return ['the course' => [true], 'the activity alone' => [false]];
    }

    /**
     * A restore that brings no group closes the activity, in another course or when the group is of another site.
     */
    public function test_a_group_that_does_not_come(): void {
        $target = (int)$this->getDataGenerator()->create_course()->id;
        $this->assertEquals(group_fence::LOST, $this->copy_into(true, false, $target)->groupid);

        // In the same course the group is the same one.
        $copy = $this->copy_into(false, false, (int)$this->course->id);
        $this->assertEquals([$this->groups['morning']->id, $this->googlemeet->url], [$copy->groupid, $copy->url]);
        // A file from another site may name any id.
        $copy = $this->copy_into(false, false, (int)$this->course->id, static fn() => set_config('siteidentifier', 'another'));
        $this->assertEquals(group_fence::LOST, $copy->groupid);
        $this->assertSame('', $copy->url);
    }

    /**
     * A group deleted since the backup is not everybody.
     */
    public function test_a_group_deleted_since(): void {
        $copy = $this->copy_into(
            false,
            false,
            (int)$this->course->id,
            fn() => groups_delete_group($this->groups['morning'])
        );
        $this->assertEquals(group_fence::LOST, $copy->groupid);
    }

    /**
     * An activity back from the recycle bin has its room and its event, unless the room was given to another group meanwhile.
     */
    public function test_back_from_the_recycle_bin(): void {
        global $DB;
        set_config('coursebinenable', 1, 'tool_recyclebin');
        $other = $this->add_activity(['groupid' => $this->groups['evening']->id, 'name' => 'Class · Evening']);
        $through = function (?string $url) use ($other): \stdClass {
            global $DB;
            formatactions::cm((int)$this->course->id)->delete($this->cm->id);
            if ($url !== null) {
                $DB->set_field('googlemeet', 'url', $url, ['id' => $other->id]);
            }
            $bin = new \tool_recyclebin\course_bin($this->course->id);
            $items = $bin->get_items();
            $bin->restore_item(reset($items));
            $back = 'course = ? AND id <> ?';
            $record = $DB->get_record_select('googlemeet', $back, [$this->course->id, $other->id], '*', MUST_EXIST);
            $this->cm = get_coursemodule_from_instance('googlemeet', $record->id, $this->course->id, false, MUST_EXIST);
            return $record;
        };
        $this->store(['groupset' => $key = group_set::new_key()]);
        $back = $through(null);
        $this->assertSame(['ZXZlbnQ', $this->googlemeet->url, $key], [$back->eventid, $back->url, $back->groupset]);
        $this->assertEquals([$this->groups['morning']->id, $this->people['editing']->id], [$back->groupid, $back->creatoruserid]);

        $back = $through($this->googlemeet->url);
        $this->assertSame(['', '', ''], [(string)$back->eventid, $back->url, $back->creatoremail]);
        $this->assertEquals($this->groups['morning']->id, $back->groupid);
        $this->assertSame(room_creation::NEED_NONE, room_creation::need($back));
    }

    /**
     * The key of a set goes to another course and comes back from the recycle bin; a copy in the same course has none.
     */
    public function test_the_set_of_an_activity(): void {
        global $DB;
        $key = group_set::new_key();
        $this->store(['groupset' => $key]);
        $target = (int)$this->getDataGenerator()->create_course()->id;
        $this->assertSame($key, $this->copy_into(true, true, $target)->groupset);
        $this->assertNull($this->copy_into(false, false, (int)$this->course->id)->groupset);
        // The same course of another site is another course.
        $away = $this->copy_into(false, false, (int)$this->course->id, static fn() => set_config('siteidentifier', 'another'));
        $this->assertSame($key, $away->groupset);
        foreach (['', 'short', str_repeat('a', 31) . "'", $key . "\n"] as $wrong) {
            $this->assertNull(group_set::restored_key($wrong, true, false));
        }
        $this->assertSame($key, group_set::restored_key($key, true, true));

        // Two activities with one key in two courses are not one set.
        $this->assertSame([(int)$this->cm->id], array_keys(array_filter(
            group_set::members($this->stored()),
            fn(\stdClass $member): bool => (int)$member->id === (int)$this->googlemeet->id
        )));
        $this->assertNotContains((string)$target, array_column(group_set::members($this->stored()), 'course'));
    }

    /**
     * Meeting rules that waited for a room go on waiting in a copy, and those of an activity with a room do not go with it.
     */
    public function test_rules_that_wait_for_a_room(): void {
        foreach (['meetingrules', 'meetingaccess'] as $setting) {
            set_config($setting, 1, 'googlemeet');
        }
        $target = (int)$this->getDataGenerator()->create_course()->id;
        meeting_rules::wait((int)$this->googlemeet->id, ['recording' => 'on', 'access' => 'on']);
        $this->assertSame([], meeting_rules::rows((int)$this->copy_into(true, true, $target)->id));
        $this->store(['eventid' => null] + group_choice::NO_ROOM);
        $rows = meeting_rules::rows((int)$this->copy_into(true, true, $target)->id);
        $this->assertSame([['on', 'on'], ['waiting', 'waiting']], [array_column($rows, 'choice'), array_column($rows, 'status')]);
    }

    /**
     * An activity that was closed stays closed, and one for everybody keeps its room, as before there were groups.
     */
    public function test_the_other_activities(): void {
        $target = (int)$this->getDataGenerator()->create_course()->id;
        $this->store(['groupid' => 0]);
        $copy = $this->copy_into(true, true, $target);
        $this->assertEquals([0, $this->googlemeet->url], [$copy->groupid, $copy->url]);
        $this->assertSame('editing@example.com', $copy->creatoremail);
        $this->store(['groupid' => group_fence::LOST]);
        $this->assertEquals(group_fence::LOST, $this->copy_into(true, true, $target)->groupid);
    }
}
