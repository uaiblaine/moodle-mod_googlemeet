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

use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\meeting_people;
use mod_googlemeet\local\report_builder;
use mod_googlemeet\local\reminders;
use mod_googlemeet\task\generate_questions;
use mod_googlemeet\task\notify_new_recordings;
use mod_googlemeet\task\process_autosync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProviderExternal;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/group_activity.php');
require_once(__DIR__ . '/group_fence_test.php');

/**
 * Every list of people of the activity of a group: who is invited, expected, counted and written to.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_people::class)]
#[CoversClass(report::class)]
#[CoversClass(report_builder::class)]
#[CoversClass(reminders::class)]
#[CoversClass(notify_new_recordings::class)]
#[CoversClass(process_autosync::class)]
#[CoversClass(generate_questions::class)]
final class group_people_test extends \advanced_testcase {
    use group_activity;

    /**
     * The activity of the group Morning.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->build_group_activity(['notify' => 1, 'minutesbefore' => 10]);
    }

    /**
     * The keys of some users, in alphabetical order.
     *
     * @param int[] $userids User ids.
     * @return string[]
     */
    private function keys(array $userids): array {
        $userids = array_map('intval', $userids);
        $isthere = static fn(\stdClass $user): bool => in_array((int)$user->id, $userids, true);
        $keys = array_keys(array_filter($this->people, $isthere));
        sort($keys);
        return $keys;
    }

    /**
     * The group is invited to its meeting, and who sees all groups only when somebody chose so.
     */
    public function test_who_is_invited(): void {
        $invited = function (): array {
            $people = meeting_people::of($this->stored());
            $this->assertSame('', $people->reason);
            return $this->keys(array_column($people->people, 'userid'));
        };
        $this->assertSame(['student', 'teacher'], $invited());
        $this->store(['guestallgroups' => 1]);
        $this->assertSame(['editing', 'student', 'teacher'], $invited());
        // Control: for everybody the choice says nothing.
        $this->store(['groupid' => 0]);
        $this->assertSame(['editing', 'otherstudent', 'otherteacher', 'student', 'teacher'], $invited());
    }

    /**
     * With the group gone there is nobody to invite, and no reason to open the room.
     */
    public function test_nobody_is_invited_for_a_group_that_is_gone(): void {
        $this->store(['guestallgroups' => 1]);
        groups_delete_group($this->groups['morning']);
        $people = meeting_people::of($this->stored());
        $this->assertSame(['', []], [$people->reason, $people->people]);

        // A group that lost its students is another case: the room opens, as in any activity without students.
        $this->store(['groupid' => $this->groups['evening']->id, 'guestallgroups' => 0]);
        $this->leave('otherstudent', 'evening');
        $this->assertSame(meeting_people::REASON_EMPTY, meeting_people::of($this->stored())->reason);
    }

    /**
     * Reminders go to the students of the group, with access restrictions on for the site or not.
     *
     * @param int $restrictions Site setting.
     */
    #[DataProviderExternal(group_fence_test::class, 'restrictions')]
    public function test_who_is_reminded(int $restrictions): void {
        global $DB;
        set_config('enableavailability', $restrictions);
        $session = (int)$DB->get_field('googlemeet_events', 'id', ['googlemeetid' => $this->googlemeet->id], MUST_EXIST);
        $reminded = fn(): array => $this->keys(array_keys(reminders::get_users_to_notify($session)));
        $this->assertSame(['student'], $reminded());
        $this->store(['groupid' => 0]);
        $this->assertSame(['otherstudent', 'student'], $reminded());
    }

    /**
     * Who subscribed and left the group hears nothing of its new recordings.
     *
     * @param int $restrictions Site setting.
     */
    #[DataProviderExternal(group_fence_test::class, 'restrictions')]
    public function test_who_hears_of_a_recording(int $restrictions): void {
        global $DB;
        set_config('enableavailability', $restrictions);
        foreach (['student', 'teacher', 'otherstudent', 'otherteacher'] as $key) {
            $DB->insert_record('googlemeet_recording_subs', (object)['googlemeetid' => $this->googlemeet->id,
                'userid' => $this->people[$key]->id, 'timecreated' => time()]);
        }
        $recording = $this->add_recording();
        $told = function () use ($recording): array {
            get_fast_modinfo(0, 0, true);
            $sink = $this->redirectMessages();
            $task = new notify_new_recordings();
            $task->set_custom_data(['googlemeetid' => (int)$this->googlemeet->id, 'newcount' => 1,
                'recordingids' => [(int)$recording->id]]);
            ob_start();
            $task->execute();
            ob_end_clean();
            $userids = array_column($sink->get_messages(), 'useridto');
            $sink->close();
            return $this->keys($userids);
        };
        $this->assertSame(['student', 'teacher'], $told());
        $this->store(['groupid' => 0]);
        $this->assertSame(['otherstudent', 'otherteacher', 'student', 'teacher'], $told());
    }

    /**
     * That the sync gave up is told to who can act: the teacher who holds the room, and nobody who may not enter.
     */
    public function test_who_hears_that_the_sync_gave_up(): void {
        global $DB;
        $told = function (): array {
            $sink = $this->redirectMessages();
            process_autosync::notify_no_recording($this->stored(), (object)['id' => 1, 'eventdate' => time()], 3);
            $userids = array_column($sink->get_messages(), 'useridto');
            $sink->close();
            return array_map('intval', $userids);
        };
        $editing = (int)$this->people['editing']->id;
        $teacher = (int)$this->people['teacher']->id;
        $this->assertSame([$editing], $told());
        $this->store(['creatoruserid' => $teacher, 'creatoremail' => 'teacher@example.com']);
        $this->assertEqualsCanonicalizing([$editing, $teacher], $told());

        // An editing teacher who may not enter is not told either.
        $this->set_permission('editingteacher', 'moodle/site:accessallgroups', CAP_PROHIBIT);
        $this->assertSame([$teacher], $told());

        // Nobody in the course is left who can act: the administrators.
        $this->leave('teacher');
        $this->assertSame([(int)get_admin()->id], $told());
    }

    /**
     * Why it gave up is something the reader can put right: nobody can be added to a group that is gone.
     */
    public function test_what_they_read_of_it(): void {
        $read = function (): string {
            $sink = $this->redirectMessages();
            $session = (object)['id' => 1, 'eventdate' => time()];
            process_autosync::notify_no_recording($this->stored(), $session, 3, creator::PROBLEM_GROUP);
            [$message] = $sink->get_messages();
            $sink->close();
            return $message->fullmessage;
        };
        $this->assertStringContainsString(get_string('syncproblem_group', 'googlemeet'), $read());
        groups_delete_group($this->groups['morning']);
        $this->assertStringContainsString(get_string('group_closed', 'googlemeet'), $read());
        $this->assertStringNotContainsString(get_string('syncproblem_group', 'googlemeet'), $read());
    }

    /**
     * Who asked for questions and may not enter any more gets none made in their name.
     */
    public function test_who_gets_questions_made(): void {
        global $DB;
        $recording = $this->add_recording();
        $this->set_permission('teacher', 'mod/googlemeet:generateai', CAP_ALLOW);
        $may = new \ReflectionMethod(generate_questions::class, 'requester_may_generate');
        $asks = function (string $key) use ($may, $recording): bool {
            $task = new generate_questions();
            $task->set_custom_data(['userid' => (int)$this->people[$key]->id]);
            return $may->invoke($task, (int)$this->googlemeet->id, (int)$recording->id);
        };
        $this->assertTrue($asks('teacher'));
        $this->assertFalse($asks('otherteacher'));
        $this->leave('teacher');
        $this->assertFalse($asks('teacher'));
    }

    /**
     * Absent are the people of the group. A teacher of another one who came is present, and none of them is missed.
     */
    public function test_who_is_absent(): void {
        global $DB;
        $session = $this->add_class((int)$this->googlemeet->id, time() - 2 * HOURSECS);
        $rows = function (bool $staff) use ($session): array {
            get_fast_modinfo(0, 0, true);
            $rows = $staff ? report::staff_rows($this->stored(), $session, (int)get_admin()->id)
                : report::session_rows($this->stored(), $session);
            $list = [];
            foreach ($rows as $row) {
                $list[$row['kind']][] = $row['userid'];
            }
            return array_map(fn(array $userids): array => $this->keys($userids), $list);
        };
        $this->assertSame(['absent' => ['student']], $rows(false));
        $this->assertSame(['absent' => ['teacher']], $rows(true));

        // They came, and nothing of that is lost.
        foreach (['otherstudent', 'otherteacher', 'editing'] as $key) {
            $DB->insert_record('googlemeet_attendance', (object)['googlemeetid' => $this->googlemeet->id, 'eventid' => $session,
                'userid' => $this->people[$key]->id, 'displayname' => $key, 'timejoined' => time(), 'timeleft' => time() + 600,
                'durationseconds' => 600, 'sessions' => 1, 'matchedby' => 'email', 'participanttype' => 'signedin',
                'timecreated' => time(), 'timemodified' => time()]);
        }
        $this->assertSame(['present' => ['otherstudent'], 'absent' => ['student']], $rows(false));
        $staff = $rows(true);
        $this->assertSame([['editing', 'otherteacher'], ['teacher']], [$staff['present'], $staff['absent']]);

        // The organiser is expected, in the group or not.
        $DB->delete_records('googlemeet_attendance', ['googlemeetid' => $this->googlemeet->id]);
        $this->store(['creatoruserid' => $this->people['editing']->id, 'creatoremail' => 'editing@example.com']);
        $this->assertSame(['absent' => ['editing', 'teacher']], $rows(true));

        // Control: for everybody, everybody is.
        $this->store(['groupid' => 0]);
        $this->assertSame(['absent' => ['otherstudent', 'student']], $rows(false));
        $this->assertSame(['absent' => ['editing', 'otherteacher', 'teacher']], $rows(true));
    }

    /**
     * A participant is matched to anybody in the course, so that a visitor is known, whatever group they are in.
     */
    public function test_a_visitor_is_still_matched(): void {
        $this->assertSame(
            ['editing', 'otherstudent', 'otherteacher', 'student', 'teacher'],
            $this->keys(array_keys(service::get_candidates($this->stored())))
        );
        $visitors = report::link_visitors($this->stored(), (int)$this->people['editing']->id);
        $this->assertSame(['otherstudent'], $this->keys(array_keys($visitors)));
    }

    /**
     * The report and the counts beside the recordings are of the students of the group, for whoever reads them.
     */
    public function test_who_is_counted(): void {
        $read = function (string $key): array {
            get_fast_modinfo(0, 0, true);
            $this->setUser($this->people[$key]);
            $builder = new report_builder($this->stored(), $this->cm, $this->context);
            $counted = $builder->get_fenced_student_ids();
            return [$this->keys(array_keys($builder->get_students())), $counted === null ? null : $this->keys($counted),
                count($builder->get_allowed_groups($this->course, (int)$this->people[$key]->id))];
        };
        $this->assertSame([['student'], ['student'], 0], $read('editing'));
        $this->assertSame([['student'], ['student'], 0], $read('teacher'));
        $this->store(['groupid' => 0]);
        $this->assertSame([['otherstudent', 'student'], null, 2], $read('editing'));
    }

    /**
     * In a course of separate groups a teacher of two groups reads, in the report of one of them, that one.
     */
    public function test_a_teacher_of_two_groups_reads_one(): void {
        global $DB;
        $DB->set_field('course', 'groupmode', SEPARATEGROUPS, ['id' => $this->course->id]);
        rebuild_course_cache($this->course->id, true);
        groups_add_member($this->groups['evening']->id, $this->people['teacher']->id);
        $this->setUser($this->people['teacher']);
        $builder = new report_builder($this->stored(), $this->cm, $this->context);
        $this->assertSame([], $builder->get_allowed_groups(get_course($this->course->id), (int)$this->people['teacher']->id));
        $this->assertSame(['student'], $this->keys(array_keys($builder->get_students())));
    }
}
