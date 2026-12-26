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

use mod_googlemeet\local\attendance\conference_shares;
use mod_googlemeet\local\attendance\meet_api_source;
use mod_googlemeet\local\attendance\meet_rest;
use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\attendance\source;
use mod_googlemeet\local\google_accounts;
use mod_googlemeet\task\fetch_attendance;
use mod_googlemeet\tests\attendance_source_double;
use mod_googlemeet\tests\impatient_file_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/attendance_source_double.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/impatient_file_lock_factory.php');

/**
 * Whose minutes a session counts, what a teacher decided, and what a failed or concurrent read may not change.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(service::class)]
#[CoversClass(conference_shares::class)]
#[CoversClass(meet_api_source::class)]
#[CoversClass(report::class)]
#[CoversClass(scope::class)]
#[CoversClass(fetch_attendance::class)]
final class attendance_rules_test extends \advanced_testcase {
    /** @var string Room shared by the activities of these tests. */
    private const ROOM = 'https://meet.google.com/abc-defg-hij';

    /** @var \stdClass */
    private $course;
    /** @var \stdClass Activity record. */
    private $googlemeet;
    /** @var \stdClass Organiser. */
    private $teacher;
    /** @var \stdClass */
    private $ana;
    /** @var \stdClass */
    private $luis;
    /** @var int A round hour, two days ago. */
    private $base;

    /**
     * Activity with attendance on, its organiser and two students with distinct names.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('attendanceenabled', 1, 'googlemeet');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol(
            $this->course,
            'editingteacher',
            ['firstname' => 'Olga', 'lastname' => 'Docente', 'email' => 'organiser@example.com']
        );
        $this->ana = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ana', 'lastname' => 'Costa']);
        $this->luis = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Luis', 'lastname' => 'Prado']);
        $this->googlemeet = $this->create_activity();
        $this->base = intdiv(time() - 2 * DAYSECS, HOURSECS) * HOURSECS;
    }

    /**
     * Ask the login plugin of the site again.
     */
    protected function tearDown(): void {
        google_accounts::set_loginsteps(null);
        parent::tearDown();
    }

    /**
     * An activity in the shared room, of the test's course unless $fields names another.
     *
     * @param array $fields Columns to set.
     * @return \stdClass The activity record.
     */
    private function create_activity(array $fields = []): \stdClass {
        global $DB;
        $courseid = $fields['course'] ?? $this->course->id;
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $courseid, 'url' => self::ROOM]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $DB->update_record('googlemeet', (object)($fields + ['id' => $gm->id, 'attendanceenabled' => 1, 'url' => self::ROOM,
            'creatoremail' => 'organiser@example.com', 'creatoruserid' => $this->teacher->id]));
        return $DB->get_record('googlemeet', ['id' => $gm->id]);
    }

    /**
     * Insert a session.
     *
     * @param int $start Start.
     * @param int $duration Duration in seconds.
     * @param \stdClass|null $googlemeet Activity (defaults to the one of setUp()).
     * @return int
     */
    private function session(int $start, int $duration = HOURSECS, ?\stdClass $googlemeet = null): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => ($googlemeet ?? $this->googlemeet)->id, 'eventdate' => $start, 'duration' => $duration,
            'timemodified' => time(),
        ]);
    }

    /**
     * One participant as a source returns it.
     *
     * @param string $name Display name.
     * @param string $gid Google id, '' for an anonymous participant.
     * @param array $sessions [[start, end], ...].
     * @param string $email E-mail.
     * @return array
     */
    private function person(string $name, string $gid, array $sessions, string $email = ''): array {
        return ['type' => $gid === '' ? 'anonymous' : 'signedin', 'displayname' => $name, 'googleuserid' => $gid,
            'email' => $email, 'sessions' => $sessions];
    }

    /**
     * A source holding these conferences.
     *
     * @param array $conferences List of [start, end, participants].
     * @return attendance_source_double
     */
    private function source(array $conferences): attendance_source_double {
        $source = new attendance_source_double();
        foreach ($conferences as $i => [$start, $end, $people]) {
            $source->conferences[] = ['name' => 'conferenceRecords/' . $i, 'start' => $start, 'end' => $end];
            $source->participants['conferenceRecords/' . $i] = $people;
        }
        return $source;
    }

    /**
     * Ask for a read of a session and run it.
     *
     * @param int $eventid Session.
     * @param source $source Source.
     * @param int|null $now Current time.
     * @return string Resulting status.
     */
    private function read(int $eventid, source $source, ?int $now = null): string {
        global $DB;
        $gmid = (int)$DB->get_field('googlemeet_events', 'googlemeetid', ['id' => $eventid]);
        service::request_refetch($gmid, $eventid);
        return service::process($DB->get_record('googlemeet', ['id' => $gmid]), $this->due($eventid), $source, $now ?? time());
    }

    /**
     * The sync row of a session as the task reads it.
     *
     * @param int $eventid Session.
     * @return \stdClass
     */
    private function due(int $eventid): \stdClass {
        global $DB;
        return $DB->get_record_sql('SELECT s.*, ge.eventdate, ge.duration FROM {googlemeet_attendance_sync} s
            JOIN {googlemeet_events} ge ON ge.id = s.eventid WHERE s.eventid = ?', [$eventid], MUST_EXIST);
    }

    /**
     * Stored seconds of a session per participant name.
     *
     * @param int $eventid Session.
     * @return array Display name => seconds.
     */
    private function seconds(int $eventid): array {
        global $DB;
        return array_map('intval', $DB->get_records_menu(
            'googlemeet_attendance',
            ['eventid' => $eventid],
            'displayname',
            'displayname, durationseconds'
        ));
    }

    /**
     * The attendance row of a Google account in a session.
     *
     * @param int $eventid Session.
     * @param string $gid Google id.
     * @return \stdClass
     */
    private function row(int $eventid, string $gid): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet_attendance', ['eventid' => $eventid, 'googleuserid' => $gid], '*', MUST_EXIST);
    }

    /**
     * "Not this student" about a Google account holds in later sessions although its name, or an
     * e-mail, says otherwise; an account nobody decided about keeps matching by both.
     */
    public function test_an_unlinked_account_is_never_matched_again(): void {
        $s1 = $this->session($this->base);
        $s2 = $this->session($this->base + DAYSECS);
        $people = fn(int $t): array => [
            $this->person('Ana Costa', 'users/1', [[$t, $t + 3000]]),
            $this->person('Luis Prado', 'users/2', [[$t, $t + 3000]]),
        ];
        $this->read($s1, $this->source([[$this->base, $this->base + 3600, $people($this->base)]]));
        $this->assertEquals($this->ana->id, $this->row($s1, 'users/1')->userid, 'The name must match, or nothing is undone.');
        service::link_manually($this->googlemeet, (int)$this->row($s1, 'users/1')->id, 0);

        $next = $this->base + DAYSECS;
        $this->read($s2, $this->source([[$next, $next + 3600, $people($next)]]));
        $this->assertEquals(0, $this->row($s2, 'users/1')->userid, 'The name overrode the teacher.');
        $this->assertEquals($this->luis->id, $this->row($s2, 'users/2')->userid);

        // A source that names an e-mail does not override the teacher either.
        $matched = service::match($this->googlemeet, [
            $this->person('X', 'users/1', [], $this->ana->email),
            $this->person('Y', 'users/9', [], $this->luis->email),
        ]);
        $this->assertSame([0, (int)$this->luis->id], array_column($matched, 'userid'));
    }

    /**
     * A teacher's link outlives an e-mail match read later: only a later teacher decision replaces it.
     */
    public function test_an_email_match_does_not_outdate_a_teachers_decision(): void {
        global $DB;
        $s1 = $this->session($this->base);
        $s2 = $this->session($this->base + DAYSECS);
        foreach ([[$s1, $this->base], [$s2, $this->base + DAYSECS]] as [$sid, $t]) {
            $this->read($sid, $this->source([[$t, $t + 3600, [$this->person('Visitante', 'users/1', [[$t, $t + 60]])]]]));
        }
        service::link_manually($this->googlemeet, (int)$this->row($s1, 'users/1')->id, (int)$this->luis->id);
        $DB->update_record('googlemeet_attendance', (object)['id' => $this->row($s2, 'users/1')->id,
            'userid' => $this->ana->id, 'matchedby' => 'email', 'timemodified' => time() + 100]);

        $matched = service::match($this->googlemeet, [$this->person('Visitante', 'users/1', [])]);
        $this->assertSame((int)$this->luis->id, $matched[0]['userid']);
    }

    /**
     * "Not this student" about an anonymous participant holds in later sessions for that name joining that
     * way: an account with the same name still matches, and pairing the name by hand again lifts it.
     */
    public function test_an_unlinked_anonymous_name_is_not_matched_again(): void {
        $sessions = [];
        foreach ([0, 1, 2, 3] as $day) {
            $sessions[] = [$this->session($this->base - $day * DAYSECS), $this->base - $day * DAYSECS];
        }
        $read = function (int $i, string $name = 'Ana Costa', string $gid = '') use ($sessions): array {
            global $DB;
            [$sid, $t] = $sessions[$i];
            $this->read($sid, $this->source([[$t, $t + 3600, [$this->person($name, $gid, [[$t, $t + 60]])]]]));
            return array_map('intval', $DB->get_records_menu('googlemeet_attendance', ['eventid' => $sid], '', 'id, userid'));
        };
        $anaid = (int)$this->ana->id;
        $first = $read(0);
        $this->assertSame([$anaid], array_values($first), 'The name must match, or nothing is undone.');
        service::link_manually($this->googlemeet, array_key_first($first), 0);

        // Written another way, it is the same name.
        $second = $read(1, 'ana  COSTA');
        $this->assertSame([0], array_values($second));
        $this->assertSame([$anaid], array_values($read(2, 'Ana Costa', 'users/1')), 'An account was taken for the anonymous name.');

        service::link_manually($this->googlemeet, array_key_first($second), $anaid);
        $this->assertSame([$anaid], array_values($read(3)));
    }

    /**
     * A participant without an account moved to another student is not matched to the first one by that
     * name again, nor to the second: a typed name is no proof. The name of somebody else still matches.
     */
    public function test_a_moved_anonymous_name_is_left_to_the_teacher(): void {
        global $DB;
        $ids = [];
        foreach ([0, 1] as $day) {
            $t = $this->base - $day * DAYSECS;
            $sid = $this->session($t);
            $this->read($sid, $this->source([[$t, $t + 3600, [
                $this->person('Ana Costa', '', [[$t, $t + 60]]),
                $this->person(fullname($this->luis), '', [[$t, $t + 60]]),
            ]]]));
            $ids[$day] = $DB->get_records_menu('googlemeet_attendance', ['eventid' => $sid], '', 'displayname, userid');
            if ($day === 0) {
                $this->assertEquals($this->ana->id, $ids[0]['Ana Costa'], 'The name must match, or nothing is moved.');
                // Luis's own row goes first, so that he can take the other participant.
                foreach ([fullname($this->luis) => 0, 'Ana Costa' => (int)$this->luis->id] as $name => $userid) {
                    $id = $DB->get_field('googlemeet_attendance', 'id', ['eventid' => $sid, 'displayname' => $name]);
                    service::link_manually($this->googlemeet, (int)$id, $userid);
                }
                // Control for the second session: undo the refusal of Luis's own name.
                $DB->set_field('googlemeet_attendance', 'displayname', 'x', ['eventid' => $sid, 'userid' => 0]);
            }
        }
        $this->assertEquals(0, $ids[1]['Ana Costa']);
        $this->assertEquals($this->luis->id, $ids[1][fullname($this->luis)]);
    }

    /**
     * Two classes back to back, each with its meeting: every meeting counts for its own class only.
     */
    public function test_back_to_back_sessions_share_no_meeting(): void {
        $t = $this->base;
        $s1 = $this->session($t);
        $s2 = $this->session($t + HOURSECS);
        $source = $this->source([
            [$t, $t + 3500, [$this->person('Ana Costa', 'users/1', [[$t, $t + 3500]])]],
            [$t + 3700, $t + 7200, [$this->person('Ana Costa', 'users/1', [[$t + 3700, $t + 7200]])]],
        ]);
        $this->assertSame(service::STATUS_DONE, $this->read($s1, $source));
        $this->assertSame(service::STATUS_DONE, $this->read($s2, $source));
        $this->assertSame(['Ana Costa' => 3500], $this->seconds($s1));
        $this->assertSame(['Ana Costa' => 3500], $this->seconds($s2));
    }

    /**
     * A meeting of another activity in the same room is that activity's, whether or not it reads attendance.
     */
    public function test_activities_sharing_a_room_share_no_meeting(): void {
        global $DB;
        $t = $this->base;
        $other = $this->create_activity();
        $mine = $this->session($t);
        $theirs = $this->session($t + HOURSECS, HOURSECS, $other);
        $source = $this->source([
            [$t, $t + 3500, [$this->person('Ana Costa', 'users/1', [[$t, $t + 3500]])]],
            [$t + 3700, $t + 7200, [$this->person('Luis Prado', 'users/2', [[$t + 3700, $t + 7200]])]],
        ]);
        $this->read($mine, $source);
        $this->read($theirs, $source);
        $this->assertSame(['Ana Costa' => 3500], $this->seconds($mine));
        $this->assertSame(['Luis Prado' => 3500], $this->seconds($theirs));

        $DB->set_field('googlemeet', 'attendanceenabled', 0, ['id' => $other->id]);
        $this->read($mine, $source);
        $this->assertSame(['Ana Costa' => 3500], $this->seconds($mine));

        // Control: a class cancelled that day has no claim on the meeting.
        $DB->insert_record('googlemeet_cancelled', (object)['googlemeetid' => $other->id,
            'cancelleddate' => $t + HOURSECS, 'reason' => '', 'timemodified' => time()]);
        $this->read($mine, $source);
        $this->assertSame(['Ana Costa' => 3500, 'Luis Prado' => 3500], $this->seconds($mine));
    }

    /**
     * One class held for two courses in one room: each activity reads the whole meeting and matches its
     * own students, whether the two schedules are the same or overlap in part.
     */
    public function test_a_joint_class_is_read_by_both_activities(): void {
        global $DB;
        $t = $this->base;
        $gen = $this->getDataGenerator();
        $twin = $gen->create_course();
        $eva = $gen->create_and_enrol($twin, 'student', ['firstname' => 'Eva', 'lastname' => 'Lima']);
        $gen->enrol_user($this->teacher->id, $twin->id, 'editingteacher');
        $joint = $this->create_activity(['course' => $twin->id]);
        $source = fn(int $at): attendance_source_double => $this->source([[$at, $at + 7200, [
            $this->person('Ana Costa', 'users/1', [[$at, $at + 7200]]),
            $this->person('Eva Lima', 'users/3', [[$at + 60, $at + 7200]]),
        ]]]);
        $cases = [
            'the same schedule' => [$t, $t, HOURSECS],
            // Neither share is cut: the later class started in the same meeting, before the earlier one was over.
            'a partial overlap' => [$t + DAYSECS, $t + DAYSECS + HOURSECS, 90 * MINSECS],
        ];
        foreach ($cases as $case => [$start, $otherstart, $duration]) {
            $mine = $this->session($start, $duration);
            $theirs = $this->session($otherstart, HOURSECS, $joint);
            foreach ([[$mine, 'users/1', $this->ana], [$theirs, 'users/3', $eva]] as [$sid, $gid, $student]) {
                $this->assertSame(service::STATUS_DONE, $this->read($sid, $source($start)), $case);
                $this->assertSame(['Ana Costa' => 7200, 'Eva Lima' => 7140], $this->seconds($sid), $case);
                $matched = $DB->get_fieldset_select('googlemeet_attendance', 'userid', 'eventid = ? AND userid > 0', [$sid]);
                $this->assertEquals([$student->id], $matched, $case);
                $this->assertEquals($student->id, $this->row($sid, $gid)->userid, $case);
            }
        }

        // Control: planned back to back, the two are two classes, and the one meeting is cut between them.
        $start = $t - DAYSECS;
        $mine = $this->session($start);
        $theirs = $this->session($start + HOURSECS, HOURSECS, $joint);
        $this->read($mine, $source($start));
        $this->read($theirs, $source($start));
        $this->assertSame(['Ana Costa' => 3600, 'Eva Lima' => 3540], $this->seconds($mine));
        $this->assertSame(['Ana Costa' => 3600, 'Eva Lima' => 3600], $this->seconds($theirs));
    }

    /**
     * One meeting left running over two classes: each class gets the minutes of its own time, and the
     * two add up to what the person was in the room.
     */
    public function test_one_meeting_over_two_sessions_is_split(): void {
        $t = $this->base;
        $s1 = $this->session($t);
        $s2 = $this->session($t + HOURSECS);
        $source = $this->source([[$t - 300, $t + 7200, [
            $this->person('Ana Costa', 'users/1', [[$t - 300, $t + 7200]]),
            $this->person('Luis Prado', 'users/2', [[$t + 3600, $t + 7200]]),
        ]]]);
        $this->read($s1, $source);
        $this->read($s2, $source);
        $this->assertSame(['Ana Costa' => 3900], $this->seconds($s1));
        $this->assertSame(['Ana Costa' => 3600, 'Luis Prado' => 3600], $this->seconds($s2));
        $this->assertEquals($t + 3600, $this->row($s2, 'users/1')->timejoined);

        // Control: a class that merely ran late keeps its whole meeting, and the next one its own.
        $late = $t + DAYSECS;
        $s3 = $this->session($late);
        $s4 = $this->session($late + HOURSECS);
        $source = $this->source([
            [$late, $late + 4200, [$this->person('Ana Costa', 'users/1', [[$late, $late + 4200]])]],
            [$late + 4300, $late + 7200, [$this->person('Luis Prado', 'users/2', [[$late + 4300, $late + 7200]])]],
        ]);
        $this->read($s3, $source);
        $this->read($s4, $source);
        $this->assertSame(['Ana Costa' => 4200], $this->seconds($s3));
        $this->assertSame(['Luis Prado' => 2900], $this->seconds($s4));
    }

    /**
     * The window of the activity decides how early or late a meeting may start and still be the class's.
     */
    public function test_the_activitys_own_window_decides(): void {
        global $DB;
        $t = $this->base;
        $sid = $this->session($t);
        $early = $t - 5 * HOURSECS;
        $source = $this->source([[$early, $early + 600, [$this->person('Ana Costa', 'users/1', [[$early, $early + 600]])]]]);
        $this->assertSame(service::STATUS_NODATA, $this->read($sid, $source));

        $DB->set_field('googlemeet', 'sessionwindowbefore', 360, ['id' => $this->googlemeet->id]);
        $this->assertSame(service::STATUS_DONE, $this->read($sid, $source));
        $this->assertSame(['Ana Costa' => 600], $this->seconds($sid));

        // Control: the end side, narrowed to nothing.
        $lateson = $t + HOURSECS + 1200;
        $source = $this->source([[$lateson, $lateson + 60, [$this->person('Luis Prado', 'users/2', [[$lateson, $lateson + 60]])]]]);
        $s2source = clone $source;
        $this->assertSame(service::STATUS_DONE, $this->read($sid, $source));
        $DB->set_field('googlemeet', 'sessionwindowafter', 0, ['id' => $this->googlemeet->id]);
        $this->assertSame(service::STATUS_NODATA, $this->read($sid, $s2source));
    }

    /**
     * A meeting still running is read again later, a bounded number of times, instead of counting
     * minutes up to the moment of the read.
     */
    public function test_a_running_meeting_waits_then_counts_what_there_is(): void {
        global $DB;
        $t = $this->base;
        $sid = $this->session($t);
        $now = $t + 5400;
        $source = $this->source([[$t, 0, [$this->person('Ana Costa', 'users/1', [[$t, 0]])]]]);
        $this->assertSame(service::STATUS_PENDING, $this->read($sid, $source, $now));
        $this->assertSame([], $this->seconds($sid));
        $sync = $this->due($sid);
        $this->assertEquals(1, $sync->attempts);
        $this->assertGreaterThan($now, (int)$sync->nextattempt);

        $DB->set_field('googlemeet_attendance_sync', 'attempts', service::MAX_ATTEMPTS - 1, ['id' => $sync->id]);
        $status = service::process($this->googlemeet, $this->due($sid), $source, $now);
        $this->assertSame(service::STATUS_DONE, $status);
        $this->assertSame(['Ana Costa' => 5400], $this->seconds($sid));
    }

    /**
     * A failed call for one participant's joins fails the read, which is tried again a bounded number of
     * times; it never becomes one span from the first join to the last leave.
     */
    public function test_a_failed_call_never_becomes_minutes(): void {
        global $DB;
        $t = $this->base;
        $sid = $this->session($t);
        $iso = fn(int $time): string => gmdate('Y-m-d\TH:i:s\Z', $time);
        $rest = new class extends meet_rest {
            /** @var array Endpoint name => answer, or an exception to throw. */
            public $answers = [];
            /**
             * No OAuth client behind it.
             */
            public function __construct() {
            }
            /**
             * The planned answer.
             *
             * @param string $functionname Endpoint name.
             * @param array $functionargs Arguments.
             * @param string|bool $rawpost Unused.
             * @param string|bool $contenttype Unused.
             * @return mixed
             */
            public function call($functionname, $functionargs, $rawpost = false, $contenttype = false) {
                if ($this->answers[$functionname] instanceof \Throwable) {
                    throw $this->answers[$functionname];
                }
                return $this->answers[$functionname];
            }
        };
        $rest->answers = [
            'conferencerecords' => (object)['conferenceRecords' => [(object)['name' => 'conferenceRecords/1',
                'startTime' => $iso($t), 'endTime' => $iso($t + 3600)]]],
            'participants' => (object)['participants' => [(object)['name' => 'conferenceRecords/1/participants/1',
                'signedinUser' => (object)['user' => 'users/1', 'displayName' => 'Ana Costa'],
                'earliestStartTime' => $iso($t), 'latestEndTime' => $iso($t + 3600)]]],
            'participantsessions' => new \core\oauth2\rest_exception('503: The service is currently unavailable.'),
        ];
        $source = new meet_api_source($rest);
        $this->assertSame(service::STATUS_ERROR, $this->read($sid, $source));
        $this->assertSame([], $this->seconds($sid));
        $this->assertArrayHasKey((int)$this->googlemeet->id, service::get_due(time() + service::RETRY_INTERVAL + 1));
        $DB->set_field('googlemeet_attendance_sync', 'attempts', service::MAX_ATTEMPTS - 1, ['eventid' => $sid]);
        service::process($this->googlemeet, $this->due($sid), $source, time());
        $this->assertSame([], service::get_due(time() + WEEKSECS));

        // An answer that is not JSON (a proxy's error page) is a failed call too, not an empty list.
        $rest->answers['participantsessions'] = null;
        $this->assertSame(service::STATUS_ERROR, $this->read($sid, $source));

        // Control: the joins Google lists are what counts.
        $rest->answers['participantsessions'] = (object)['participantSessions' => [
            (object)['startTime' => $iso($t), 'endTime' => $iso($t + 600)],
            (object)['startTime' => $iso($t + 3000), 'endTime' => $iso($t + 3600)],
        ]];
        $this->assertSame(service::STATUS_DONE, $this->read($sid, $source));
        $this->assertSame(['Ana Costa' => 1200], $this->seconds($sid));
    }

    /**
     * Linking Google again brings back the sessions of the lookback that failed for lack of permission,
     * in every activity the person organises, and the notice goes away; nobody else's come back.
     */
    public function test_linking_again_brings_back_the_failed_sessions(): void {
        global $DB;
        $colleague = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $second = $this->create_activity();
        $foreign = $this->create_activity(['creatoruserid' => $colleague->id, 'creatoremail' => $colleague->email]);
        $fail = function (int $eventid) use ($DB): void {
            $gmid = (int)$DB->get_field('googlemeet_events', 'googlemeetid', ['id' => $eventid]);
            $DB->insert_record('googlemeet_attendance_sync', (object)['googlemeetid' => $gmid, 'eventid' => $eventid,
                'status' => service::STATUS_SCOPE, 'attempts' => service::MAX_ATTEMPTS, 'nextattempt' => time() + DAYSECS,
                'message' => '403', 'timemodified' => time() - 50]);
        };
        $recent = $this->session($this->base);
        $old = $this->session($this->base - 20 * DAYSECS);
        $recent2 = $this->session($this->base, HOURSECS, $second);
        $theirs = $this->session($this->base, HOURSECS, $foreign);
        // No recorded organiser: the e-mail names the colleague.
        $unbound = $this->create_activity(['creatoruserid' => 0, 'creatoremail' => $colleague->email]);
        $theirs2 = $this->session($this->base, HOURSECS, $unbound);
        array_map($fail, [$recent, $old, $recent2, $theirs, $theirs2]);
        $contexts = [];
        foreach ([$this->googlemeet, $second] as $gm) {
            $cm = get_coursemodule_from_instance('googlemeet', $gm->id);
            $contexts[$gm->id] = \context_module::instance($cm->id);
            $this->assertTrue(scope::needs_relink($gm, $contexts[$gm->id], $this->teacher));
            $this->assertTrue(scope::organiser_relink_pending($gm, $contexts[$gm->id], $colleague));
        }

        scope::after_login((int)$this->teacher->id);

        $due = service::get_due(time());
        $this->assertSame([$recent], array_map('intval', array_column($due[$this->googlemeet->id], 'eventid')));
        $this->assertSame([$recent2], array_map('intval', array_column($due[$second->id], 'eventid')));
        $this->assertArrayNotHasKey($foreign->id, $due);
        $this->assertSame(service::STATUS_SCOPE, $this->due($theirs)->status);
        $this->assertSame(service::STATUS_SCOPE, $this->due($theirs2)->status);
        foreach ([$this->googlemeet, $second] as $gm) {
            $this->assertFalse(scope::needs_relink($gm, $contexts[$gm->id], $this->teacher));
            $this->assertFalse(scope::organiser_relink_pending($gm, $contexts[$gm->id], $colleague));
        }
    }

    /**
     * The task reads with the organiser's own Google account only: another linked account reads nothing
     * and the organiser is told which account is missing.
     */
    public function test_the_task_refuses_another_google_account(): void {
        global $DB;
        $sid = $this->session($this->base);
        $t = $this->base;
        $task = new class extends fetch_attendance {
            /** @var client Google client of the organiser. */
            public $client;
            /**
             * The planned client.
             *
             * @return client
             */
            protected function create_client(): client {
                return $this->client;
            }
        };
        $task->client = new class extends client {
            /** @var string Linked account. */
            public $email = 'personal@example.com';
            /** @var meet_api_source|null What the account reads. */
            public $source;
            /**
             * No Google behind it.
             */
            public function __construct() {
            }
            /**
             * Linked.
             *
             * @return bool
             */
            public function check_login() {
                return true;
            }
            /**
             * The linked account.
             *
             * @return string
             */
            public function get_email() {
                return $this->email;
            }
            /**
             * The id of that account.
             *
             * @return string
             */
            public function get_account_id(): string {
                return 'users/900';
            }
            /**
             * The planned source, told the account that reads.
             *
             * @param string $account Google id.
             * @return meet_api_source
             */
            public function get_attendance_source(string $account = ''): meet_api_source {
                $this->source->reader = $account;
                return $this->source;
            }
        };
        $task->client->source = new class ($t) extends meet_api_source {
            /** @var int Meeting start. */
            private $start;
            /** @var string Google id of the account that reads. */
            public $reader = '';
            /**
             * Constructor.
             *
             * @param int $start Meeting start.
             */
            public function __construct(int $start) {
                $this->start = $start;
            }
            /**
             * The account the client named.
             *
             * @return string
             */
            public function account(): string {
                return $this->reader;
            }
            /**
             * One meeting.
             *
             * @param string $meetingcode Meeting code.
             * @param int $from Earliest start.
             * @param int $to Latest start.
             * @return array
             */
            public function list_conferences(string $meetingcode, int $from, int $to): array {
                return [['name' => 'c', 'start' => $this->start, 'end' => $this->start + 3600]];
            }
            /**
             * One participant.
             *
             * @param string $conference Conference.
             * @return array
             */
            public function list_participants(string $conference): array {
                return [['type' => 'signedin', 'displayname' => 'Ana Costa', 'googleuserid' => 'users/1', 'email' => '',
                    'sessions' => [[$this->start, $this->start + 60]]],
                    ['type' => 'signedin', 'displayname' => 'Ollie', 'googleuserid' => 'users/900', 'email' => '',
                    'sessions' => [[$this->start, $this->start + 120]]]];
            }
        };
        scope::after_login((int)$this->teacher->id);
        $run = function () use ($task): void {
            ob_start();
            $task->run(time());
            ob_end_clean();
        };

        $run();
        $this->assertSame(service::STATUS_SCOPE, $this->due($sid)->status);
        $this->assertSame([], $this->seconds($sid));
        $this->setUser($this->teacher);
        $context = \context_module::instance(get_coursemodule_from_instance('googlemeet', $this->googlemeet->id)->id);
        // The other account is linked, so there is something to unlink.
        set_config('issuerid', 5, 'googlemeet');
        $DB->insert_record('oauth2_refresh_token', (object)['userid' => $this->teacher->id, 'issuerid' => 5,
            'token' => 'x', 'scopehash' => 'x', 'timecreated' => time(), 'timemodified' => time()]);
        $this->assertStringContainsString('organiser@example.com', scope::relink_notice($this->googlemeet, $context));

        // Google not saying whose account it is proves nothing about the account: an error to retry.
        $DB->set_field('googlemeet_attendance_sync', 'nextattempt', 0, ['eventid' => $sid]);
        $task->client->email = '';
        $run();
        $this->assertSame(service::STATUS_ERROR, $this->due($sid)->status);
        $this->assertSame([], $this->seconds($sid));

        // Control: the organiser's account, whatever its case.
        $DB->set_field('googlemeet_attendance_sync', 'nextattempt', 0, ['eventid' => $sid]);
        $task->client->email = 'Organiser@Example.com';
        $run();
        $this->assertSame(service::STATUS_DONE, $this->due($sid)->status);
        $this->assertSame(['Ana Costa' => 60, 'Ollie' => 120], $this->seconds($sid));
        // The account that read is the organiser's, whatever it is called in Google.
        $this->assertSame((int)$this->teacher->id, (int)$this->row($sid, 'users/900')->userid);
    }

    /**
     * Whoever joined with the account that read the meeting is its organiser, by neither name nor e-mail.
     */
    public function test_the_organiser_is_told_by_the_account_that_reads(): void {
        global $DB;
        $sid = $this->session($this->base);
        $at = [[$this->base, $this->base + 600]];
        $people = [$this->person('Prof O', 'users/900', $at), $this->person('Somebody', 'users/901', $at),
            $this->person('Phone of a visitor', '', $at)];
        $source = $this->source([[$this->base, $this->base + HOURSECS, $people]]);

        // Not told which account reads: the anonymous participant, who has no id either, is nobody.
        $this->assertSame(service::STATUS_DONE, $this->read($sid, $source));
        $this->assertSame(0, (int)$this->row($sid, 'users/900')->userid);
        $this->assertSame(3, $DB->count_records('googlemeet_attendance', ['eventid' => $sid, 'userid' => 0]));

        $source->account = 'users/900';
        $this->read($sid, $source);
        $row = $this->row($sid, 'users/900');
        $this->assertSame([(int)$this->teacher->id, service::MATCH_ORGANISER], [(int)$row->userid, $row->matchedby]);
        $this->assertSame(2, $DB->count_records('googlemeet_attendance', ['eventid' => $sid, 'userid' => 0]));

        // An organiser who is not enrolled (an administrator who holds the room) is staff who came, not a student.
        $admin = get_admin();
        $DB->set_field('googlemeet', 'creatoruserid', $admin->id, ['id' => $this->googlemeet->id]);
        $this->read($sid, $source);
        $googlemeet = $DB->get_record('googlemeet', ['id' => $this->googlemeet->id]);
        $came = static fn(array $rows): array => array_values(array_map('intval', array_column(array_filter(
            $rows,
            static fn(array $row): bool => $row['kind'] === report::ROW_PRESENT
        ), 'userid')));
        $this->assertSame([(int)$admin->id], $came(report::staff_rows($googlemeet, $sid, (int)$admin->id)));
        $this->assertSame([], $came(report::session_rows($googlemeet, $sid, null, (int)$admin->id)));

        // Unlinked by mistake, they can be linked again, by a teacher too, and the next class keeps it.
        $link = fn(int $eventid, int $userid) => service::link_manually(
            $googlemeet,
            (int)$this->row($eventid, 'users/900')->id,
            $userid,
            (int)$this->teacher->id
        );
        $link($sid, 0);
        $this->assertSame([], $came(report::staff_rows($googlemeet, $sid, (int)$admin->id)));
        $this->assertArrayHasKey((int)$admin->id, report::link_candidates($googlemeet, (int)$this->teacher->id));
        $link($sid, (int)$admin->id);
        $this->assertSame([(int)$admin->id], $came(report::staff_rows($googlemeet, $sid, (int)$admin->id)));
        $next = $this->session($this->base + DAYSECS);
        $later = [[$this->base + DAYSECS, $this->base + DAYSECS + 600]];
        $source = $this->source([[$this->base + DAYSECS, $this->base + DAYSECS + HOURSECS,
            [$this->person('Prof O', 'users/900', $later)]]]);
        $this->read($next, $source);
        $this->assertSame((int)$admin->id, (int)$this->row($next, 'users/900')->userid);
        // Nobody else enters the list of people to choose from.
        $this->assertArrayNotHasKey(
            (int)$this->getDataGenerator()->create_user()->id,
            report::link_candidates($googlemeet, (int)$this->teacher->id)
        );

        // Where a restriction keeps people out, one of them may have visited; the organiser is no visitor.
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $DB->set_field('course_modules', 'availability', json_encode(\core_availability\tree::get_root_json(
            [\availability_group\condition::get_json((int)$group->id)]
        )), ['id' => get_coursemodule_from_instance('googlemeet', $googlemeet->id)->id]);
        rebuild_course_cache($this->course->id, true);
        $visitors = report::link_visitors($googlemeet, (int)$this->teacher->id);
        $this->assertArrayHasKey((int)$this->ana->id, $visitors);
        $this->assertArrayNotHasKey((int)$admin->id, $visitors);
    }

    /**
     * Whoever proved to the site that a Google account is theirs is told by it, with each of their accounts, whatever
     * they are called in Google; a name that is another student's does not take the presence.
     */
    public function test_people_are_told_by_the_accounts_they_proved(): void {
        $sid = $this->session($this->base);
        $at = [[$this->base, $this->base + 600]];
        $source = $this->source([[$this->base, $this->base + HOURSECS, [$this->person('Lulu', 'users/501', $at),
            $this->person('Ana Costa', 'users/502', $at), $this->person('Nobody we know', 'users/503', $at)]]]);
        $matched = fn(): array => array_map(fn(string $gid): array => [
            (int)$this->row($sid, $gid)->userid, $this->row($sid, $gid)->matchedby], ['users/501', 'users/502', 'users/503']);

        // Nobody proved anything: the name is all there is.
        google_accounts::set_loginsteps(static fn(array $subs): array => []);
        $this->read($sid, $source);
        $this->assertSame([[0, ''], [(int)$this->ana->id, 'name'], [0, '']], $matched());

        // Both accounts are Luis's, the second one named after Ana.
        $luis = (int)$this->luis->id;
        google_accounts::set_loginsteps(static fn(array $subs): array => array_intersect_key(
            ['501' => $luis, '502' => $luis, '777' => $luis],
            array_flip($subs)
        ));
        $this->read($sid, $source);
        $this->assertSame([[$luis, service::MATCH_ACCOUNT], [$luis, service::MATCH_ACCOUNT], [0, '']], $matched());
        // Two accounts at once are one person: the time is counted once.
        $this->assertSame(['Ana Costa' => 0, 'Lulu' => 600, 'Nobody we know' => 600], $this->seconds($sid));
    }

    /**
     * An account proved by somebody who does not take part here is nobody's: nobody outside the class is named, and
     * a namesake in the class does not take the presence. The teacher tells who it was.
     */
    public function test_an_account_of_somebody_who_is_not_in_the_class(): void {
        $sid = $this->session($this->base);
        $at = [[$this->base, $this->base + 600]];
        $parent = $this->getDataGenerator()->create_user();
        $old = $this->getDataGenerator()->create_and_enrol($this->course, 'student', [], 'manual', 0, 0, ENROL_USER_SUSPENDED);
        google_accounts::set_loginsteps(static fn(array $subs): array => ['501' => $parent->id, '502' => $old->id]);
        $this->read($sid, $this->source([[$this->base, $this->base + HOURSECS, [
            $this->person('Family laptop', 'users/501', $at), $this->person('Ana Costa', 'users/502', $at)]]]));
        $this->assertSame(0, (int)$this->row($sid, 'users/501')->userid);
        $row = $this->row($sid, 'users/502');
        $this->assertSame([0, ''], [(int)$row->userid, $row->matchedby]);
        service::link_manually($this->googlemeet, (int)$row->id, (int)$this->ana->id);
        $this->assertSame((int)$this->ana->id, (int)$this->row($sid, 'users/502')->userid);
    }

    /**
     * What a teacher decided about an account wins over what its owner proved.
     */
    public function test_a_teachers_decision_wins_over_a_proved_account(): void {
        $first = $this->session($this->base);
        $second = $this->session($this->base + DAYSECS);
        $luis = (int)$this->luis->id;
        google_accounts::set_loginsteps(static fn(array $subs): array => ['501' => $luis]);
        $read = function (int $sid, int $start): array {
            $this->read($sid, $this->source([[$start, $start + HOURSECS,
                [$this->person('Room 3', 'users/501', [[$start, $start + 600]])]]]));
            $row = $this->row($sid, 'users/501');
            return [(int)$row->userid, $row->matchedby];
        };
        $this->assertSame([$luis, service::MATCH_ACCOUNT], $read($first, $this->base));
        service::link_manually($this->googlemeet, (int)$this->row($first, 'users/501')->id, 0);
        $this->assertSame([0, ''], $read($second, $this->base + DAYSECS));

        service::link_manually($this->googlemeet, (int)$this->row($second, 'users/501')->id, (int)$this->ana->id);
        $this->assertSame([(int)$this->ana->id, service::MATCH_MANUAL], $read($second, $this->base + DAYSECS));
    }

    /**
     * What a teacher decided about the organiser's Google account stays, in this session and in later ones.
     */
    public function test_a_teachers_decision_about_the_organisers_account_wins(): void {
        $first = $this->session($this->base);
        $second = $this->session($this->base + DAYSECS);
        $read = function (int $sid, int $start): int {
            $person = $this->person('Shared laptop', 'users/900', [[$start, $start + 600]]);
            $source = $this->source([[$start, $start + HOURSECS, [$person]]]);
            $source->account = 'users/900';
            $this->read($sid, $source);
            return (int)$this->row($sid, 'users/900')->userid;
        };
        $this->assertSame((int)$this->teacher->id, $read($first, $this->base));

        // A student used the teacher's computer in class.
        service::link_manually($this->googlemeet, (int)$this->row($first, 'users/900')->id, (int)$this->ana->id);
        $this->assertSame((int)$this->ana->id, $read($first, $this->base));
        $this->assertSame((int)$this->ana->id, $read($second, $this->base + DAYSECS));

        service::link_manually($this->googlemeet, (int)$this->row($second, 'users/900')->id, 0);
        $this->assertSame(0, $read($second, $this->base + DAYSECS));
    }

    /**
     * Nothing is asked of Google for an organiser who left the course; back in it, the read goes on.
     */
    public function test_the_task_reads_nothing_for_an_organiser_who_left(): void {
        global $DB;
        $sid = $this->session($this->base);
        $task = new class extends fetch_attendance {
            /** @var attendance_source_double Source. */
            public $source;
            /** @var int Times the source was asked for. */
            public int $asked = 0;
            /**
             * The planned source.
             *
             * @param \stdClass $googlemeet Activity record.
             * @return source|null
             */
            protected function get_source(\stdClass $googlemeet): ?source {
                $this->asked++;
                return $this->source;
            }
        };
        $task->source = $this->source([[$this->base, $this->base + 60, [
            $this->person('Ana Costa', 'users/1', [[$this->base, $this->base + 60]])]]]);
        $run = function () use ($task, $DB): void {
            $DB->set_field('googlemeet_attendance_sync', 'nextattempt', 0);
            ob_start();
            $task->run(time());
            ob_end_clean();
        };
        // A suspended enrolment keeps the role, and with it every capability.
        $enrolment = ['userid' => $this->teacher->id];
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, $enrolment);
        $context = \context_module::instance(get_coursemodule_from_instance('googlemeet', $this->googlemeet->id)->id);
        $this->assertTrue(has_capability('mod/googlemeet:syncgoogledrive', $context, $this->teacher));
        $run();
        $this->assertSame(0, $task->asked);
        $sync = $this->due($sid);
        $this->assertSame([service::STATUS_ERROR, '1'], [$sync->status, (string)$sync->attempts]);
        $this->assertSame(get_string('syncproblem_left', 'googlemeet'), $sync->message);

        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, $enrolment);
        $run();
        $this->assertSame(1, $task->asked);
        $this->assertSame(['Ana Costa' => 60], $this->seconds($sid));
    }

    /**
     * Link, unlink and "read again" wait for the activity's lock and change nothing without it; the
     * lock of one activity holds no other.
     */
    public function test_writes_need_the_activitys_lock(): void {
        global $CFG, $DB;
        $t = $this->base;
        $sid = $this->session($t);
        $this->read($sid, $this->source([[$t, $t + 3600, [$this->person('Visitante', 'users/1', [[$t, $t + 60]])]]]));
        $row = $this->row($sid, 'users/1');
        $other = $this->create_activity();
        $othersid = $this->session($t + 5 * HOURSECS, HOURSECS, $other);
        $DB->set_field('googlemeet_attendance_sync', 'attempts', 3, ['eventid' => $sid]);
        $writes = [
            fn() => service::link_manually($this->googlemeet, (int)$row->id, (int)$this->ana->id),
            fn() => service::link_manually($this->googlemeet, (int)$row->id, 0),
            fn() => service::request_refetch((int)$this->googlemeet->id, $sid),
        ];

        $CFG->lock_factory = impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_attendance')
            ->get_lock('activity_' . $this->googlemeet->id, 0);
        try {
            foreach ($writes as $i => $write) {
                try {
                    $write();
                    $this->fail("Write {$i} did not wait for the lock.");
                } catch (\moodle_exception $e) {
                    $this->assertSame('attendance_busy', $e->errorcode);
                }
            }
            $this->assertEquals($row, $this->row($sid, 'users/1'));
            $this->assertEquals(3, $this->due($sid)->attempts);
            service::request_refetch((int)$other->id, $othersid);
            $this->assertSame(service::STATUS_PENDING, $this->due($othersid)->status);
        } finally {
            $lock->release();
        }
        $writes[0]();
        $this->assertEquals($this->ana->id, $this->row($sid, 'users/1')->userid);
    }

    /**
     * A teacher's rules are asked again under the lock: a link the page allowed is refused when the
     * teacher's group no longer holds the student.
     */
    public function test_the_fence_is_asked_again_when_linking(): void {
        global $DB;
        $t = $this->base;
        $sid = $this->session($t);
        $this->read($sid, $this->source([[$t, $t + 3600, [$this->person('Visitante', 'users/1', [[$t, $t + 60]])]]]));
        $gen = $this->getDataGenerator();
        $tutor = $gen->create_and_enrol($this->course, 'teacher');
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('mod/googlemeet:manageattendance', CAP_ALLOW, $roleid, \context_course::instance($this->course->id));
        $DB->set_field('course', 'groupmode', SEPARATEGROUPS, ['id' => $this->course->id]);
        rebuild_course_cache($this->course->id, true);
        $group = $gen->create_group(['courseid' => $this->course->id]);
        groups_add_member($group->id, $tutor->id);
        $id = (int)$this->row($sid, 'users/1')->id;

        try {
            service::link_manually($this->googlemeet, $id, (int)$this->ana->id, (int)$tutor->id);
            $this->fail('A student outside the group was linked.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invaliduser', $e->errorcode);
        }
        $this->assertEquals(0, $this->row($sid, 'users/1')->userid);

        groups_add_member($group->id, $this->ana->id);
        service::link_manually($this->googlemeet, $id, (int)$this->ana->id, (int)$tutor->id);
        $this->assertEquals($this->ana->id, $this->row($sid, 'users/1')->userid);
    }

    /**
     * What a teacher decides while a session is being read again is still there after the read, on the
     * same row.
     */
    public function test_a_decision_during_a_read_survives(): void {
        $t = $this->base;
        $sid = $this->session($t);
        $source = fn() => $this->source([[$t, $t + 3600, [
            $this->person('Visitante', 'users/1', [[$t, $t + 60]]),
            $this->person('Luis Prado', 'users/2', [[$t, $t + 60]]),
        ]]]);
        $this->read($sid, $source());
        $visitor = (int)$this->row($sid, 'users/1')->id;
        $luis = (int)$this->row($sid, 'users/2')->id;

        $again = $source();
        $again->during = function () use ($visitor, $luis): void {
            service::link_manually($this->googlemeet, $visitor, (int)$this->ana->id);
            service::link_manually($this->googlemeet, $luis, 0);
        };
        $this->assertSame(service::STATUS_DONE, $this->read($sid, $again));
        $this->assertEquals([$visitor, $this->ana->id], [$this->row($sid, 'users/1')->id, $this->row($sid, 'users/1')->userid]);
        $this->assertEquals([$luis, 0], [$this->row($sid, 'users/2')->id, $this->row($sid, 'users/2')->userid]);
        $this->assertEquals(1, $this->due($sid)->matched);
    }

    /**
     * "Read again" asked during a read is not overwritten by that read's outcome, and a session emptied
     * during a read stays empty.
     */
    public function test_a_read_does_not_overwrite_what_changed_meanwhile(): void {
        $t = $this->base;
        $sid = $this->session($t);
        $source = $this->source([[$t, $t + 3600, [$this->person('Ana Costa', 'users/1', [[$t, $t + 60]])]]]);
        $source->during = fn() => service::request_refetch((int)$this->googlemeet->id, $sid);
        $this->assertSame(service::STATUS_PENDING, $this->read($sid, $source));
        $this->assertSame(service::STATUS_PENDING, $this->due($sid)->status);
        $this->assertEquals(0, $this->due($sid)->attempts);

        $source->during = fn() => \mod_googlemeet\local\attendance\privacy::delete((int)$this->googlemeet->id);
        $this->read($sid, $source);
        $this->assertSame([], $this->seconds($sid));

        // Control: nothing happens meanwhile.
        $this->assertSame(service::STATUS_DONE, $this->read($sid, $source));
        $this->assertSame(['Ana Costa' => 60], $this->seconds($sid));
    }

    /**
     * A student's two Google accounts keep a row each, so each can be undone; the time both were in
     * the room counts once, and a teacher's link of either is not lost in the other.
     */
    public function test_two_accounts_of_a_student_keep_their_rows(): void {
        $t = $this->base;
        $sid = $this->session($t);
        $source = fn() => $this->source([[$t, $t + 3600, [
            $this->person('Ana Costa', 'users/1', [[$t, $t + 1800]]),
            $this->person('Ana Costa', 'users/2', [[$t + 900, $t + 3600]]),
        ]]]);
        $this->read($sid, $source());
        $rows = [$this->row($sid, 'users/1'), $this->row($sid, 'users/2')];
        $this->assertEquals([$this->ana->id, $this->ana->id], array_column($rows, 'userid'));
        $this->assertSame(3600, (int)$rows[0]->durationseconds + (int)$rows[1]->durationseconds);

        // Undoing one asks for a new read, which gives the other its own minutes back.
        service::link_manually($this->googlemeet, (int)$rows[0]->id, 0);
        $this->assertSame(service::STATUS_PENDING, $this->due($sid)->status);
        $this->read($sid, $source());
        $this->assertEquals([0, 1800], [$this->row($sid, 'users/1')->userid, $this->row($sid, 'users/1')->durationseconds]);
        $this->assertEquals(
            [$this->ana->id, 2700],
            [$this->row($sid, 'users/2')->userid, $this->row($sid, 'users/2')->durationseconds]
        );
    }

    /**
     * Two anonymous people with one name in the room at the same time are two people; one who dropped
     * and came back is one, and a teacher's pairing stays with the right one.
     */
    public function test_anonymous_people_with_one_name_are_told_apart(): void {
        global $DB;
        $t = $this->base;
        $sid = $this->session($t);
        $source = fn() => $this->source([[$t, $t + 3600, [
            $this->person('Guest', '', [[$t, $t + 3000]]),
            $this->person('Guest', '', [[$t + 600, $t + 1800]]),
            $this->person('Guest', '', [[$t + 1900, $t + 2400]]),
        ]]]);
        $this->read($sid, $source());
        $rows = array_values($DB->get_records('googlemeet_attendance', ['eventid' => $sid], 'timejoined'));
        $this->assertEquals([3000, 1700], array_column($rows, 'durationseconds'));
        service::link_manually($this->googlemeet, (int)$rows[1]->id, (int)$this->ana->id);
        $this->read($sid, $source());
        $again = array_values($DB->get_records('googlemeet_attendance', ['eventid' => $sid], 'timejoined'));
        $this->assertEquals([0, $this->ana->id], array_column($again, 'userid'));
        $this->assertEquals(array_column($rows, 'id'), array_column($again, 'id'));
    }

    /**
     * The staff summary counts as held the sessions whose attendance is stored: a failed new read takes
     * nothing away, an emptied session is no longer held.
     */
    public function test_held_sessions_are_the_ones_with_attendance(): void {
        $t = $this->base;
        $s1 = $this->session($t);
        $s2 = $this->session($t + DAYSECS);
        foreach ([[$s1, $t], [$s2, $t + DAYSECS]] as [$sid, $at]) {
            $this->read($sid, $this->source([[$at, $at + 3600, [
                $this->person('Olga Docente', 'users/7', [[$at, $at + 600]]),
                $this->person('Olga Docente', 'users/8', [[$at, $at + 1200]]),
            ]]]));
        }
        $summary = fn(): array => array_values(array_filter(
            report::staff_summary($this->googlemeet, time(), (int)get_admin()->id),
            fn(array $row): bool => $row['userid'] === (int)$this->teacher->id
        ))[0];
        // Two accounts of the organiser in one session are one attendance.
        $this->assertSame([2, 2, 40], [$summary()['attended'], $summary()['held'], $summary()['minutes']]);

        $failing = new attendance_source_double();
        $failing->scopeerror = true;
        $this->assertSame(service::STATUS_SCOPE, $this->read($s1, $failing));
        $this->assertSame([2, 2], [$summary()['attended'], $summary()['held']]);
        $this->assertEquals(2, $this->due($s1)->participants);

        \mod_googlemeet\local\recording_cleanup::delete_user_data([(int)$this->googlemeet->id]);
        $this->assertSame(service::STATUS_DONE, $this->due($s1)->status);
        $this->assertSame([0, 0], [$summary()['attended'], $summary()['held']]);
    }

    /**
     * An organiser who left the course is still listed with the staff, never as a student; a student who
     * left stays a student.
     */
    public function test_an_organiser_who_left_is_not_a_student(): void {
        global $DB;
        $t = $this->base;
        $sid = $this->session($t);
        $this->read($sid, $this->source([[$t, $t + 3600, [
            $this->person('Olga Docente', 'users/7', [[$t, $t + 600]]),
            $this->person('Ana Costa', 'users/1', [[$t, $t + 600]]),
        ]]]));
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        foreach ([$this->teacher, $this->ana] as $user) {
            enrol_get_plugin('manual')->unenrol_user($instance, (int)$user->id);
        }
        $rows = report::session_rows($this->googlemeet, $sid, null, (int)get_admin()->id);
        $present = array_filter($rows, fn(array $row): bool => $row['kind'] === report::ROW_PRESENT);
        $this->assertSame([(int)$this->ana->id], array_column($present, 'userid'));
        $staff = report::staff_rows($this->googlemeet, $sid, (int)get_admin()->id);
        $this->assertContains((int)$this->teacher->id, array_column($staff, 'userid'));
    }

    /**
     * A session is queued once although a teacher asked for it while the task was looking for due ones.
     */
    public function test_queueing_waits_for_the_activitys_lock(): void {
        global $CFG;
        $sid = $this->session(time() - 3 * HOURSECS);
        $CFG->lock_factory = impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_attendance')
            ->get_lock('activity_' . $this->googlemeet->id, 0);
        try {
            $this->assertSame(0, service::queue_due_sessions(time()));
        } finally {
            $lock->release();
        }
        $this->assertSame(1, service::queue_due_sessions(time()));
        $this->assertSame(service::STATUS_PENDING, $this->due($sid)->status);
    }
}
