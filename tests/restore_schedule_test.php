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

use mod_googlemeet\local\calendar_sync;
use mod_googlemeet\local\schedule;
use mod_googlemeet\task\calendar_delete_event;
use mod_googlemeet\task\calendar_update_event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use tool_recyclebin\category_bin;
use tool_recyclebin\course_bin;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/mod/googlemeet/backup/moodle2/restore_googlemeet_stepslib.php');

/**
 * What a restore does with the schedule: the Google event, the dates, the timezone and the sessions already over.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\restore_googlemeet_activity_structure_step::class)]
#[CoversClass(calendar_sync::class)]
#[CoversClass(schedule::class)]
final class restore_schedule_test extends \advanced_testcase {
    /** @var string Event id as stored in the activities. */
    private const EVENT = 'evt0123abc';

    /**
     * An administrator, both recycle bins on, and core's file loggers off.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('Europe/Madrid', 'Europe/Madrid');
        $this->setAdminUser();
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        foreach (['coursebin', 'categorybin'] as $bin) {
            set_config($bin . 'enable', 1, 'tool_recyclebin');
            set_config($bin . 'expiry', WEEKSECS, 'tool_recyclebin');
        }
    }

    /**
     * Midnight in Madrid.
     *
     * @param string $day Date.
     * @return int
     */
    private static function midnight(string $day): int {
        return (new \DateTime($day, new \DateTimeZone('Europe/Madrid')))->getTimestamp();
    }

    /**
     * An activity linked to a Google event, in its own course.
     *
     * @param array $record Settings of the activity.
     * @param int $coursestart Start date of the course.
     * @return array [course, activity record, course module id]
     */
    private function create_linked(array $record = [], int $coursestart = 1700000000): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['startdate' => $coursestart]);
        $created = $this->getDataGenerator()->create_module('googlemeet', $record + [
            'course' => $course->id, 'creatoremail' => 'organiser@example.com', 'eventdate' => self::midnight('2026-03-02'),
        ]);
        $DB->set_field('googlemeet', 'eventid', self::EVENT, ['id' => $created->id]);
        return [$course, $DB->get_record('googlemeet', ['id' => $created->id]), (int)$created->cmid];
    }

    /**
     * Deletions of Google events waiting for cron.
     *
     * @return array[] Custom data.
     */
    private static function deletions(): array {
        return array_values(array_map(
            static fn($task): array => (array)$task->get_custom_data(),
            \core\task\manager::get_adhoc_tasks(calendar_delete_event::class)
        ));
    }

    /**
     * Delete an activity as its course page does, and restore it from the course recycle bin.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Course module id.
     * @param callable|null $between Called with the activity in the bin.
     * @return \stdClass Restored activity.
     */
    private function through_the_bin(\stdClass $course, int $cmid, ?callable $between = null): \stdClass {
        global $DB;
        $others = $DB->get_fieldset('googlemeet', 'id');
        \core_courseformat\formatactions::cm($course)->delete($cmid);
        if ($between) {
            $between();
        }
        $bin = new course_bin($course->id);
        $items = $bin->get_items();
        $this->assertCount(1, $items);
        $bin->restore_item(reset($items));
        $new = array_diff($DB->get_fieldset('googlemeet', 'id', ['course' => $course->id]), $others);
        $this->assertCount(1, $new);
        return $DB->get_record('googlemeet', ['id' => reset($new)], '*', MUST_EXIST);
    }

    /**
     * Back up a course and restore it as a new one with another start date.
     *
     * @param int $courseid Course.
     * @param int|null $startdate Start date of the copy, null for the original's.
     * @param callable|null $edit Called with the directory of the extracted backup.
     * @return \stdClass The activity of the copy.
     */
    private function copy_course(int $courseid, ?int $startdate = null, ?callable $edit = null): \stdClass {
        global $DB, $USER;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $courseid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->execute_plan();
        $dir = 'googlemeet-schedule-' . random_string(6);
        $path = make_backup_temp_directory($dir);
        $bc->get_results()['backup_destination']->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path);
        $bc->destroy();
        if ($edit) {
            $edit($path);
        }
        $newid = \restore_dbops::create_new_course('Copy', 'copy' . random_string(4), 1);
        $rc = new \restore_controller(
            $dir,
            $newid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        if ($startdate !== null) {
            $rc->get_plan()->get_setting('course_startdate')->set_value($startdate);
        }
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();
        return $DB->get_record('googlemeet', ['course' => $newid], '*', MUST_EXIST);
    }

    /**
     * An activity back from the course bin gets its event again and its deletion is cancelled.
     */
    public function test_the_course_bin_gives_the_event_back(): void {
        [$course, $googlemeet, $cmid] = $this->create_linked();

        $restored = $this->through_the_bin($course, $cmid, function () use ($googlemeet): void {
            $this->assertSame([[(int)$googlemeet->id, 0]], array_map(
                static fn(array $data): array => [(int)$data['googlemeetid'], (int)$data['keep']],
                self::deletions()
            ));
        });

        $this->assertSame(self::EVENT, $restored->eventid);
        $this->assertSame([], self::deletions());
    }

    /**
     * It also does when the event was never going to be deleted: a bin that never expires, or a copy in the same room. The
     * record of the link never deletes anything.
     */
    public function test_a_link_is_kept_when_nothing_is_deleted(): void {
        global $DB;
        set_config('coursebinexpiry', 0, 'tool_recyclebin');
        [$course, , $cmid] = $this->create_linked();
        $restored = $this->through_the_bin($course, $cmid, function (): void {
            $this->assertSame([1], array_column(self::deletions(), 'keep'));
            ob_start();
            $this->assertSame('skipped', calendar_sync::apply_delete(self::deletions()[0]));
            ob_end_clean();
        });
        $this->assertSame(self::EVENT, $restored->eventid);

        set_config('coursebinexpiry', WEEKSECS, 'tool_recyclebin');
        $copy = \core_courseformat\formatactions::cm($course)->duplicate($this->cmid_of($restored));
        $this->assertNull($DB->get_field('googlemeet', 'eventid', ['id' => $copy->instance]), 'A duplicate has no event.');
        $again = $this->through_the_bin($course, $this->cmid_of($restored));
        $this->assertSame(self::EVENT, $again->eventid);
        $this->assertSame([], self::deletions());
    }

    /**
     * Course module id of an activity.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return int
     */
    private function cmid_of(\stdClass $googlemeet): int {
        return (int)get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST)->id;
    }

    /**
     * Nothing is given back when another activity holds the event by then, nor from the file alone.
     */
    public function test_the_event_is_given_to_one_activity_only(): void {
        global $DB;
        [$course, , $cmid] = $this->create_linked();
        [, $other] = $this->create_linked(['url' => 'https://meet.google.com/zzz-zzzz-zzz']);
        $DB->set_field('googlemeet', 'eventid', 'another', ['id' => $other->id]);
        $restored = $this->through_the_bin($course, $cmid, static function () use ($DB, $other): void {
            $DB->set_field('googlemeet', 'eventid', self::EVENT, ['id' => $other->id]);
        });
        $this->assertNull($restored->eventid);
        $DB->delete_records('googlemeet', ['id' => $other->id]);

        // The backup in the bin names the event, and that is not enough: without the server's record there is none.
        $DB->set_field('googlemeet', 'eventid', self::EVENT, ['id' => $restored->id]);
        $DB->delete_records('task_adhoc', ['classname' => '\\' . calendar_delete_event::class]);
        $unrecorded = $this->through_the_bin($course, $this->cmid_of($restored), static function () use ($DB): void {
            $DB->delete_records('task_adhoc', ['classname' => '\\' . calendar_delete_event::class]);
        });
        $this->assertNull($unrecorded->eventid);
    }

    /**
     * A restore of a backup file gets no event, even while the original's deletion is waiting; the deletion stays.
     */
    public function test_a_restored_file_never_gets_the_event(): void {
        [$course, $googlemeet, $cmid] = $this->create_linked();
        $this->assertNull($this->copy_course((int)$course->id)->eventid, 'Original in place.');

        // The same file restored once the original is gone.
        $copy = $this->copy_course((int)$course->id, null, function () use ($course, $cmid): void {
            \core_courseformat\formatactions::cm($course)->delete($cmid);
            $this->assertCount(1, self::deletions());
        });
        $this->assertNull($copy->eventid);
        $this->assertSame([(int)$googlemeet->id], array_map('intval', array_column(self::deletions(), 'googlemeetid')));
    }

    /**
     * A teacher's own backup of a deleted activity, restored into the very course it was deleted from, gets no event: only
     * the recycle bin gives it back.
     */
    public function test_a_file_restored_in_the_same_course_never_gets_the_event(): void {
        global $DB, $USER;
        [$course, $googlemeet, $cmid] = $this->create_linked();
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->execute_plan();
        $dir = 'googlemeet-schedule-' . random_string(6);
        $bc->get_results()['backup_destination']->extract_to_pathname(
            get_file_packer('application/vnd.moodle.backup'),
            make_backup_temp_directory($dir)
        );
        $bc->destroy();
        \core_courseformat\formatactions::cm($course)->delete($cmid);
        $this->assertCount(1, self::deletions());

        $rc = new \restore_controller(
            $dir,
            $course->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        $restored = $DB->get_record('googlemeet', ['course' => $course->id], '*', MUST_EXIST);
        $this->assertNotEquals($googlemeet->id, $restored->id);
        $this->assertNull($restored->eventid);
        $this->assertCount(1, self::deletions());
    }

    /**
     * Who empties the bin.
     *
     * @return array
     */
    public static function restorer_provider(): array {
        return ['a co-teacher' => [false], 'an administrator' => [true]];
    }

    /**
     * The event comes back with the organiser the server recorded, whoever restores and whatever the file holds.
     *
     * The file is made poorer than the record: without users it cannot map the organiser, whose e-mail two people share.
     *
     * @param bool $admin Whether an administrator restores, or a co-teacher.
     */
    #[DataProvider('restorer_provider')]
    public function test_the_event_comes_back_with_its_organiser(bool $admin): void {
        global $DB;
        set_config('backup_auto_users', 0, 'backup');
        set_config('allowaccountssameemail', 1);
        [$course, $googlemeet, $cmid] = $this->create_linked();
        $organiser = $this->getDataGenerator()->create_user(['email' => 'organiser@example.com']);
        $this->getDataGenerator()->create_user(['email' => 'organiser@example.com']);
        $coteacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $DB->update_record('googlemeet', (object)['id' => $googlemeet->id, 'creatoruserid' => $organiser->id,
            'autosynchours' => 4]);
        $this->setUser($admin ? get_admin() : $coteacher);

        $restored = $this->through_the_bin($course, $cmid);
        $this->assertSame(
            [self::EVENT, (int)$organiser->id, 'organiser@example.com', 4],
            [$restored->eventid, (int)$restored->creatoruserid, $restored->creatoremail, (int)$restored->autosynchours]
        );

        // Core restores its bins as an administrator. The organiser does not depend on that.
        $again = $this->restore_as_a_bin($course, $this->cmid_of($restored), $admin ? get_admin() : $coteacher);
        $this->assertSame(
            [self::EVENT, (int)$organiser->id, 'organiser@example.com', 4],
            [$again->eventid, (int)$again->creatoruserid, $again->creatoremail, (int)$again->autosynchours]
        );
    }

    /**
     * Without a record to claim, a co-teacher names nobody but themselves; an administrator may.
     */
    public function test_without_a_record_the_organiser_needs_a_right(): void {
        global $DB;
        [$course, $googlemeet, $cmid] = $this->create_linked();
        $organiser = $this->getDataGenerator()->create_user(['email' => 'organiser@example.com']);
        $DB->update_record('googlemeet', (object)['id' => $googlemeet->id, 'creatoruserid' => $organiser->id, 'eventid' => null]);
        $coteacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $byadmin = $this->restore_as_a_bin($course, $cmid, get_admin());
        $this->assertSame((int)$organiser->id, (int)$byadmin->creatoruserid);
        $byteacher = $this->restore_as_a_bin($course, $this->cmid_of($byadmin), $coteacher);
        $this->assertSame([null, 0, ''], [$byteacher->eventid, (int)$byteacher->creatoruserid, $byteacher->creatoremail]);
    }

    /**
     * Back up an activity, delete it and restore it into its course in the recycle bin's mode, as a given user.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Course module id.
     * @param \stdClass $user User the restore runs as.
     * @return \stdClass Restored activity.
     */
    private function restore_as_a_bin(\stdClass $course, int $cmid, \stdClass $user): \stdClass {
        global $DB;
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            get_admin()->id
        );
        $bc->execute_plan();
        $dir = 'googlemeet-schedule-' . random_string(6);
        $bc->get_results()['backup_destination']->extract_to_pathname(
            get_file_packer('application/vnd.moodle.backup'),
            make_backup_temp_directory($dir)
        );
        $bc->destroy();
        \core_courseformat\formatactions::cm($course)->delete($cmid);
        $rc = new \restore_controller(
            $dir,
            $course->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_AUTOMATED,
            $user->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();
        return $DB->get_record('googlemeet', ['course' => $course->id], '*', MUST_EXIST);
    }

    /**
     * A course back from the category bin brings its events; deleting it touches none.
     */
    public function test_the_category_bin_gives_the_events_back(): void {
        global $DB;
        [$course, $googlemeet] = $this->create_linked();
        delete_course($course, false);
        $this->assertSame([1], array_column(self::deletions(), 'keep'));

        $bin = new category_bin($course->category);
        $items = $bin->get_items();
        $bin->restore_item(reset($items));

        $restored = $DB->get_record('googlemeet', [], '*', MUST_EXIST);
        $this->assertNotEquals($googlemeet->id, $restored->id);
        $this->assertSame(self::EVENT, $restored->eventid);
        $this->assertSame([], self::deletions());
    }

    /**
     * A copy moved over a clock change keeps the days and times of its classes and holidays, and the recorded span
     * stays beside its session. A course reset does the same, and moves the course calendar too.
     */
    public function test_moved_dates_keep_their_local_time(): void {
        global $DB;
        [$course, $googlemeet, $cmid] = $this->create_linked([
            'eventdate' => self::midnight('2025-06-02'), 'eventenddate' => self::midnight('2025-06-16'),
            'starthour' => 10, 'endhour' => 11, 'addmultiply' => 1, 'days' => ['Mon' => '1'], 'period' => 1,
            'holiday_repeats' => 1, 'holidayname' => ['Off'],
            'holidaystartdate' => [self::midnight('2025-06-09')], 'holidayenddate' => [self::midnight('2025-06-09')],
            'cancelled_repeats' => 1, 'cancelleddate' => [self::midnight('2025-06-16')], 'cancelledreason' => [''],
        ], self::midnight('2025-06-01'));
        $session = $DB->get_records('googlemeet_events', ['googlemeetid' => $googlemeet->id], 'eventdate', '*', 0, 1);
        $session = reset($session);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $generator->create_recording(['googlemeetid' => $googlemeet->id, 'sessionid' => $session->id,
            'recordingstart' => $session->eventdate + 120, 'recordingend' => $session->eventdate + 3000]);
        $generator->create_recording(['googlemeetid' => $googlemeet->id, 'recordingstart' => 1000, 'recordingend' => 2000]);

        // From summer time to winter time, 182 days later: the shift in seconds has one hour more.
        $newstart = self::midnight('2025-11-30');
        $this->assertSame(182 * DAYSECS + HOURSECS, $newstart - self::midnight('2025-06-01'));
        $copy = $this->copy_course((int)$course->id, $newstart);
        $this->assert_moved_to_winter($copy);

        reset_course_userdata((object)['id' => $course->id, 'reset_start_date' => $newstart,
            'reset_start_date_old' => self::midnight('2025-06-01'), 'reset_end_date' => 0, 'reset_end_date_old' => 0]);
        $this->assert_moved_to_winter($DB->get_record('googlemeet', ['id' => $googlemeet->id]));
        $mirrors = $DB->get_fieldset('event', 'timestart', ['modulename' => 'googlemeet', 'instance' => $googlemeet->id]);
        $this->assertEquals([(new \DateTime('2025-12-01 10:00', new \DateTimeZone('Europe/Madrid')))->getTimestamp()], $mirrors);
    }

    /**
     * Assert the dates of {@see self::test_moved_dates_keep_their_local_time()} 182 days later.
     *
     * @param \stdClass $googlemeet Activity.
     * @return void
     */
    private function assert_moved_to_winter(\stdClass $googlemeet): void {
        global $DB;
        $id = $googlemeet->id;
        $local = static fn($time): string => userdate((int)$time, '%Y-%m-%d %H:%M', 'Europe/Madrid', false, false);
        $this->assertSame('2025-12-01 00:00', $local($googlemeet->eventdate));
        $this->assertSame('2025-12-15 00:00', $local($googlemeet->eventenddate));
        $starts = $DB->get_fieldset_select('googlemeet_events', 'eventdate', 'googlemeetid = ? ORDER BY eventdate', [$id]);
        $this->assertSame(['2025-12-01 10:00', '2025-12-15 10:00'], array_map($local, $starts));
        $holiday = $DB->get_record('googlemeet_holidays', ['googlemeetid' => $id]);
        $this->assertSame(['2025-12-08 00:00', '2025-12-08 00:00'], [$local($holiday->startdate), $local($holiday->enddate)]);
        $cancelled = $DB->get_field('googlemeet_cancelled', 'cancelleddate', ['googlemeetid' => $id]);
        $this->assertSame('2025-12-15 00:00', $local($cancelled));
        $spans = $DB->get_records('googlemeet_recordings', ['googlemeetid' => $id], 'recordingstart DESC');
        $spans = array_values(array_map(static fn($r): array => [(int)$r->recordingstart, (int)$r->recordingend], $spans));
        $this->assertSame([[(int)$starts[0] + 120, (int)$starts[0] + 3000], [1000, 2000]], $spans);
    }

    /**
     * A backup's timezone is kept when this site can compute in it, and is no timezone otherwise.
     */
    public function test_the_timezone_of_a_backup_is_validated(): void {
        [$course, $googlemeet] = $this->create_linked();
        $this->assertSame('Europe/Madrid', $googlemeet->timezone);
        $write = static fn(string $zone): callable => static function (string $path) use ($zone): void {
            foreach (glob($path . '/activities/googlemeet_*/googlemeet.xml') as $file) {
                $xml = str_replace('<timezone>Europe/Madrid<', "<timezone>$zone<", file_get_contents($file), $count);
                self::assertSame(1, $count);
                file_put_contents($file, $xml);
            }
        };
        $this->assertSame('Asia/Tokyo', $this->copy_course((int)$course->id, null, $write('Asia/Tokyo'))->timezone);
        foreach (['Mars/Olympus', '+02:00', '../../etc', '5'] as $bad) {
            $copy = $this->copy_course((int)$course->id, null, $write($bad));
            $this->assertNull($copy->timezone);
            $this->assertSame($googlemeet->eventdate, $copy->eventdate);
        }
    }

    /**
     * A session over and never synced is closed in a copy; back from the recycle bin it goes on being looked for.
     */
    public function test_sessions_already_over_enter_a_copy_closed(): void {
        global $DB;
        [$course, $googlemeet, $cmid] = $this->create_linked();
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $googlemeet->id]);
        foreach ([-DAYSECS, DAYSECS] as $offset) {
            $DB->insert_record('googlemeet_events', (object)['googlemeetid' => $googlemeet->id, 'eventdate' => time() + $offset,
                'duration' => HOURSECS, 'timemodified' => time()]);
        }
        $synced = static fn(int $id): array => array_map(
            static fn($value): bool => $value > 0,
            $DB->get_fieldset_select('googlemeet_events', 'autosynced', 'googlemeetid = ? ORDER BY eventdate', [$id])
        );
        $this->assertSame([true, false], $synced((int)$this->copy_course((int)$course->id)->id));
        $this->assertSame([false, false], $synced((int)$this->through_the_bin($course, $cmid)->id));
    }

    /**
     * Restoring sends nothing to Google.
     */
    public function test_a_restore_queues_no_patch(): void {
        [$course, , $cmid] = $this->create_linked();
        $this->copy_course((int)$course->id, self::midnight('2027-01-01'));
        $this->through_the_bin($course, $cmid);
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(calendar_update_event::class));
    }
}
