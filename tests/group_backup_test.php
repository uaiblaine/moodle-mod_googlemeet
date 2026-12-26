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
     * @return \stdClass Record of the restored activity, the only one.
     */
    private function copy_into(bool $wholecourse, bool $groups, int $courseid, ?callable $between = null): \stdClass {
        $new = $this->copy_all_into($wholecourse, $groups, $courseid, $between);
        $this->assertCount(1, $new);
        return reset($new);
    }

    /**
     * Back up the course or the activity, and restore it.
     *
     * @param bool $wholecourse The course, or the activity only.
     * @param bool $groups Whether groups are included.
     * @param int $courseid Target course.
     * @param callable|null $between Called between the backup and the restore.
     * @param int $target Whether what the course has is deleted first.
     * @return \stdClass[] Records of the restored activities.
     */
    private function copy_all_into(
        bool $wholecourse,
        bool $groups,
        int $courseid,
        ?callable $between = null,
        int $target = \backup::TARGET_CURRENT_ADDING
    ): array {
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
            $target
        );
        $restore->get_plan()->get_setting('groups')->set_value($groups);
        $this->assertTrue($restore->execute_precheck());
        if ($target === \backup::TARGET_CURRENT_DELETING) {
            \restore_dbops::delete_course_content($courseid);
        }
        $restore->execute_plan();
        $restore->destroy();
        $new = array_diff($DB->get_fieldset_select('googlemeet', 'id', '1 = 1'), $before);
        return $DB->get_records_list('googlemeet', 'id', $new, 'id');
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
     * The activities that come together are a set of their own, and each time another one.
     */
    public function test_a_set_that_is_copied(): void {
        $key = group_set::new_key();
        $this->store(['groupset' => $key]);
        $this->add_activity(['groupid' => $this->groups['evening']->id, 'name' => 'Class · Evening', 'groupset' => $key]);
        $this->add_activity(['name' => 'In no set']);
        $together = function (array $copies) use ($key): string {
            $this->assertCount(3, $copies);
            $keys = array_column($copies, 'groupset', 'name');
            $this->assertNull($keys['In no set']);
            $this->assertTrue(group_set::is_key($keys['Class · Morning']));
            $this->assertSame($keys['Class · Morning'], $keys['Class · Evening']);
            $this->assertNotSame($key, $keys['Class · Morning']);
            return $keys['Class · Morning'];
        };
        // The same course twice into another one: each group has one activity in each set.
        $target = (int)$this->getDataGenerator()->create_course()->id;
        $once = $this->copy_all_into(true, true, $target);
        $twice = $this->copy_all_into(true, true, $target);
        $this->assertNotSame($together($once), $together($twice));
        $this->assertCount(2, group_set::members(reset($once)));
        // In the place of what their own course had they are still one, and beside it a second one.
        $courseid = (int)$this->course->id;
        $inplace = $this->copy_all_into(true, true, $courseid, null, \backup::TARGET_CURRENT_DELETING);
        $beside = $this->copy_all_into(true, true, $courseid);
        $this->assertNotSame($together($inplace), $together($beside));
        $this->assertCount(2, group_set::members(reset($inplace)));
    }

    /**
     * A copy of one activity alone is in no set, wherever it goes, and text that is no key makes none.
     */
    public function test_the_set_of_an_activity(): void {
        global $DB;
        $key = group_set::new_key();
        $this->store(['groupset' => $key]);
        $target = (int)$this->getDataGenerator()->create_course()->id;
        $this->assertNull($this->copy_into(false, true, $target)->groupset);
        $this->assertNull($this->copy_into(false, false, (int)$this->course->id)->groupset);
        foreach (['', 'short', str_repeat('a', 31) . "'", $key . "\n"] as $wrong) {
            $this->assertNull(group_set::restored_key($wrong, true, false, 'x'));
            $this->assertNull(group_set::restored_key($wrong, false, false, 'x'));
        }
        $this->assertSame($key, group_set::restored_key($key, true, true, 'x'));

        // Two activities with one key in two courses are not one set.
        $elsewhere = $this->copy_into(false, true, $target);
        $DB->set_field('googlemeet', 'groupset', $key, ['id' => $elsewhere->id]);
        $this->assertSame([(int)$this->cm->id], array_keys(array_filter(
            group_set::members($this->stored()),
            fn(\stdClass $member): bool => (int)$member->id === (int)$this->googlemeet->id
        )));
        $this->assertNotContains((string)$target, array_column(group_set::members($this->stored()), 'course'));
    }

    /**
     * The meeting rules of an activity whose room stays with the original wait for the new room, as those that waited already.
     */
    public function test_rules_that_wait_for_a_room(): void {
        global $DB;
        foreach (['meetingrules', 'meetingaccess'] as $setting) {
            set_config($setting, 1, 'googlemeet');
        }
        $target = (int)$this->getDataGenerator()->create_course()->id;
        $waiting = [['on', 'on'], ['waiting', 'waiting']];
        $rules = function (\stdClass $copy): array {
            $rows = meeting_rules::rows((int)$copy->id);
            return [array_column($rows, 'choice'), array_column($rows, 'status')];
        };
        meeting_rules::wait((int)$this->googlemeet->id, ['recording' => 'on', 'access' => 'on']);
        $DB->set_field(meeting_rules::TABLE, 'status', meeting_rules::APPLIED, ['googlemeetid' => $this->googlemeet->id]);
        $this->assertSame($waiting, $rules($this->copy_into(true, true, $target)));
        $room = array_intersect_key((array)$this->googlemeet, group_choice::NO_ROOM + ['eventid' => null]);
        $this->store(['eventid' => null] + group_choice::NO_ROOM);
        $this->assertSame($waiting, $rules($this->copy_into(true, true, $target)));

        // One that keeps the address of the room decides nothing about it.
        $this->store($room);
        $copy = $this->copy_into(false, true, (int)$this->course->id);
        $this->assertSame([$room['url'], [[], []]], [$copy->url, $rules($copy)]);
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
