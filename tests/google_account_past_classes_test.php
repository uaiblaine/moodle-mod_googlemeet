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

use mod_googlemeet\local\attendance\passes;
use mod_googlemeet\local\attendance\privacy;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\google_accounts;
use mod_googlemeet\task\recognise_account;
use mod_googlemeet\tests\impatient_file_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/offline_issuer.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/google_people.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/impatient_file_lock_factory.php');

/**
 * What a new Google account changes in the classes already read, and all it leaves alone.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recognise_account::class)]
#[CoversClass(service::class)]
final class google_account_past_classes_test extends \advanced_testcase {
    use google_people;

    /** @var int Start of the first class: long before Google still has it. */
    private const START = 1700000000;

    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;
    /** @var \stdClass Student. */
    private \stdClass $pat;
    /** @var int The account of the student. */
    private int $account;

    /**
     * An activity with attendance and a student whose account was just connected.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_attendance_site();
        $this->course = $this->getDataGenerator()->create_course();
        $this->pat = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->googlemeet = $this->activity();
        $this->account = $this->give_account((int)$this->pat->id, '501');
    }

    /**
     * An activity of the course that takes attendance.
     *
     * @param int $attendance Whether it does.
     * @return \stdClass Record.
     */
    private function activity(int $attendance = 1): \stdClass {
        global $DB;
        $id = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id])->id;
        $DB->set_field('googlemeet', 'attendanceenabled', $attendance, ['id' => $id]);
        return $DB->get_record('googlemeet', ['id' => $id]);
    }

    /**
     * Somebody in a class that was read.
     *
     * @param int $eventid Session, 0 for a new one.
     * @param array $fields Columns; the account of the student, matched to nobody, unless they say otherwise.
     * @param array $intervals Minutes in the room, [[from, to], ...]; empty for passes that are not known.
     * @param \stdClass|null $googlemeet Activity.
     * @return \stdClass Row.
     */
    private function attended(
        int $eventid = 0,
        array $fields = [],
        array $intervals = [[0, 10]],
        ?\stdClass $googlemeet = null
    ): \stdClass {
        global $DB;
        $googlemeetid = (int)($googlemeet ?? $this->googlemeet)->id;
        if (!$eventid) {
            $eventid = (int)$DB->insert_record('googlemeet_events', (object)['googlemeetid' => $googlemeetid,
                'eventdate' => self::START, 'duration' => HOURSECS, 'timemodified' => self::START]);
            $DB->insert_record('googlemeet_attendance_sync', (object)['googlemeetid' => $googlemeetid, 'eventid' => $eventid,
                'status' => 'done', 'timemodified' => self::START]);
        }
        $times = array_map(static fn(array $pass): array =>
            [self::START + $pass[0] * MINSECS, self::START + $pass[1] * MINSECS], $intervals ?: [[0, 10]]);
        $id = $DB->insert_record('googlemeet_attendance', (object)($fields + ['googlemeetid' => $googlemeetid,
            'eventid' => $eventid, 'userid' => 0, 'displayname' => 'Phone of home', 'googleuserid' => 'users/501',
            'participanttype' => 'signedin', 'matchedby' => '', 'timejoined' => $times[0][0],
            'timeleft' => end($times)[1], 'durationseconds' => service::union_seconds($times), 'sessions' => count($times),
            'spans' => $intervals ? passes::encode($times) : null, 'timecreated' => self::START,
            'timemodified' => self::START]));
        return $DB->get_record('googlemeet_attendance', ['id' => $id]);
    }

    /**
     * Run the task of the student's account.
     *
     * @return void
     */
    private function run_queued(): void {
        recognise_account::queue((int)$this->pat->id, $this->account);
        $task = \core\task\manager::get_adhoc_tasks(recognise_account::class);
        $this->assertCount(1, $task);
        try {
            reset($task)->execute();
        } finally {
            $GLOBALS['DB']->delete_records('task_adhoc');
        }
    }

    /**
     * Whose a row is now.
     *
     * @param \stdClass $row Row.
     * @return array User id, how they were told and seconds in the class.
     */
    private function now(\stdClass $row): array {
        $row = $GLOBALS['DB']->get_record('googlemeet_attendance', ['id' => $row->id]);
        return [(int)$row->userid, $row->matchedby, (int)$row->durationseconds];
    }

    /**
     * A class nobody recognised the person in is theirs, in each activity they take part in, and stays so.
     */
    public function test_the_classes_become_theirs(): void {
        global $DB;
        $pat = (int)$this->pat->id;
        $first = $this->attended();
        $second = $this->attended();
        $other = $this->attended(0, [], [[0, 10]], $this->activity());
        $stranger = $this->attended((int)$first->eventid, ['googleuserid' => 'users/777']);
        $this->run_queued();
        $mine = [$pat, service::MATCH_ACCOUNT, 600];
        $this->assertSame([$mine, $mine, $mine], array_map($this->now(...), [$first, $second, $other]));
        $this->assertSame([0, '', 600], $this->now($stranger));
        // As a read stores it: who ran the class, and the counts of the session.
        $this->assertSame('0', $DB->get_field('googlemeet_attendance', 'isstaff', ['id' => $first->id]));
        $sync = $DB->get_record('googlemeet_attendance_sync', ['eventid' => $first->eventid]);
        $this->assertSame([2, 1], [(int)$sync->participants, (int)$sync->matched]);
        // Google is not asked again: a new read would match everybody anew.
        $this->assertSame([service::STATUS_DONE, 0], [$sync->status, (int)$sync->nextattempt]);

        $before = $DB->get_records('googlemeet_attendance');
        $this->run_queued();
        $this->assertEquals($before, $DB->get_records('googlemeet_attendance'));
    }

    /**
     * A teacher who told themselves by it is recorded as one who ran the class.
     */
    public function test_a_teacher_ran_the_class(): void {
        global $DB;
        $row = $this->attended();
        $this->getDataGenerator()->enrol_user($this->pat->id, $this->course->id, 'editingteacher');
        $this->run_queued();
        $this->assertSame('1', $DB->get_field('googlemeet_attendance', 'isstaff', ['id' => $row->id]));
    }

    /**
     * What a teacher decided about the account in one class holds for all of the activity, and for that activity only.
     */
    public function test_not_this_student_holds_for_every_class(): void {
        $decided = $this->attended(0, ['matchedby' => service::MATCH_UNLINKED]);
        $row = $this->attended();
        $elsewhere = $this->attended(0, [], [[0, 10]], $this->activity());
        $this->run_queued();
        $this->assertSame([0, service::MATCH_UNLINKED, 600], $this->now($decided));
        $this->assertSame([0, '', 600], $this->now($row));
        $this->assertSame((int)$this->pat->id, $this->now($elsewhere)[0]);

        // The account was somebody else's, said a teacher: the other classes are not the student's either.
        $ana = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $GLOBALS['DB']->update_record('googlemeet_attendance', (object)['id' => $decided->id, 'userid' => $ana,
            'matchedby' => service::MATCH_MANUAL]);
        $this->run_queued();
        $this->assertSame([$ana, service::MATCH_MANUAL, 600], $this->now($decided));
        $this->assertSame([0, '', 600], $this->now($row));
    }

    /**
     * A row matched to somebody, whoever it is and however, is not touched, and neither is an erased one.
     */
    public function test_rows_that_are_somebodys_or_erased(): void {
        $ana = (int)$this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $erased = $this->attended(0, ['userid' => $ana, 'matchedby' => 'name', 'googleuserid' => 'users/600']);
        privacy::delete((int)$this->googlemeet->id, [$ana]);
        $byname = $this->attended(0, ['userid' => $ana, 'matchedby' => 'name']);
        $free = $this->attended((int)$erased->eventid);
        // Whoever is erased has no id in the row; one that kept it is still not to be written.
        $kept = $this->attended(0, ['matchedby' => service::MATCH_ERASED]);
        $this->run_queued();
        $this->assertSame([$ana, 'name', 600], $this->now($byname));
        $this->assertSame([0, service::MATCH_ERASED, 0], $this->now($erased));
        $this->assertSame([0, service::MATCH_ERASED, 600], $this->now($kept));
        $this->assertSame((int)$this->pat->id, $this->now($free)[0]);
    }

    /**
     * With another account of the person in the class, only the time the other was out of the room is added; where that
     * cannot be told the row stays for the teacher.
     */
    public function test_a_second_account_in_the_class(): void {
        $pat = (int)$this->pat->id;
        $other = ['userid' => $pat, 'matchedby' => 'name', 'googleuserid' => 'users/900'];
        $first = $this->attended(0, $other, [[0, 10], [20, 30]]);
        $second = $this->attended((int)$first->eventid, [], [[5, 25]]);
        $this->run_queued();
        $this->assertSame([$pat, 'name', 20 * MINSECS], $this->now($first), 'What was stored of the person stays.');
        $this->assertSame([$pat, service::MATCH_ACCOUNT, 10 * MINSECS], $this->now($second));

        $unknown = $this->attended(0, $other, []);
        $row = $this->attended((int)$unknown->eventid);
        $known = $this->attended(0, $other);
        $rowunknown = $this->attended((int)$known->eventid, [], []);
        $this->run_queued();
        $this->assertSame([[0, '', 600], [0, '', 600]], [$this->now($row), $this->now($rowunknown)]);
        // Control: alone in the class, its total is enough.
        $alone = $this->attended(0, [], []);
        $this->run_queued();
        $this->assertSame([$pat, service::MATCH_ACCOUNT, 600], $this->now($alone));
    }

    /**
     * Nobody is named in a class they do not take part in, by an account two people claim, or one they took away.
     */
    public function test_who_is_not_told(): void {
        global $DB;
        // Under the person's own name, which was asked when the class was read.
        $row = $this->attended(0, ['displayname' => fullname($this->pat)]);
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual']);
        $status = fn(int $value) => enrol_get_plugin('manual')->update_user_enrol($instance, (int)$this->pat->id, $value);
        $doubts = [
            'not in the course' => [fn() => $status(ENROL_USER_SUSPENDED), fn() => $status(ENROL_USER_ACTIVE)],
            'two people' => [
                fn() => $this->give_account(2, '501'),
                fn() => $DB->delete_records(google_accounts::TABLE, ['userid' => 2]),
            ],
            'removed' => [fn() => $DB->set_field(google_accounts::TABLE, 'timeremoved', 1, ['id' => $this->account]),
                fn() => $DB->set_field(google_accounts::TABLE, 'timeremoved', 0, ['id' => $this->account])],
            'no attendance in the site' => [fn() => set_config('attendanceenabled', 0, 'googlemeet'),
                fn() => set_config('attendanceenabled', 1, 'googlemeet')],
            'no attendance in the activity' => [
                fn() => $DB->set_field('googlemeet', 'attendanceenabled', 0, ['id' => $this->googlemeet->id]),
                fn() => $DB->set_field('googlemeet', 'attendanceenabled', 1, ['id' => $this->googlemeet->id])],
            'an activity being deleted' => [
                fn() => $DB->set_field('course_modules', 'deletioninprogress', 1, ['instance' => $this->googlemeet->id]),
                fn() => $DB->set_field('course_modules', 'deletioninprogress', 0, ['instance' => $this->googlemeet->id])],
        ];
        foreach ($doubts as $doubt => [$raise, $settle]) {
            $raise();
            $this->run_queued();
            $this->assertSame([0, '', 600], $this->now($row), $doubt);
            $settle();
            $this->run_queued();
            $this->assertSame([(int)$this->pat->id, service::MATCH_ACCOUNT, 600], $this->now($row), "$doubt: the control");
            $DB->update_record('googlemeet_attendance', (object)['id' => $row->id, 'userid' => 0, 'matchedby' => '']);
        }
    }

    /**
     * An activity somebody is writing waits for the next try, and the others do not wait for it.
     */
    public function test_a_busy_activity(): void {
        global $CFG;
        $row = $this->attended();
        $other = $this->attended(0, [], [[0, 10]], $this->activity());
        $CFG->lock_factory = impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_attendance')
            ->get_lock('activity_' . $this->googlemeet->id, 0);
        try {
            $this->run_queued();
            $this->fail('The task has to be tried again.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attendance_busy', $e->errorcode);
        } finally {
            $lock->release();
        }
        $this->assertSame([0, (int)$this->pat->id], [$this->now($row)[0], $this->now($other)[0]]);
        $this->run_queued();
        $this->assertSame((int)$this->pat->id, $this->now($row)[0]);
    }
}
