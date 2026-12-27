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

use mod_googlemeet\event\attendance_participant_linked;
use mod_googlemeet\event\attendance_participant_unlinked;
use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\output\attendance_page;
use mod_googlemeet\tests\attendance_source_double;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/attendance_source_double.php');

/**
 * Pairing Meet participants with students: one student per Google account in the activity, undo,
 * per-session anonymous pairs, the events, and the page's pairing view and link action.
 *
 * Participants are read through the attendance source double, so every later session is a real fetch
 * (match + store) of the same Google account.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(service::class)]
#[CoversClass(report::class)]
#[CoversClass(attendance_page::class)]
#[CoversClass(attendance_participant_linked::class)]
#[CoversClass(attendance_participant_unlinked::class)]
final class attendance_pairing_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass */
    private $googlemeet;
    /** @var \stdClass */
    private $cm;
    /** @var \stdClass Editing teacher (manages attendance), organiser of the room. */
    private $teacher;
    /** @var \stdClass Non-editing teacher (reads the report only). */
    private $tutor;
    /** @var \stdClass[] Students ana, bruno and carla. */
    private $students = [];

    /**
     * Activity with attendance on, its organiser, a non-editing teacher and three students whose names
     * match no Meet display name used here.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('attendanceenabled', 1, 'googlemeet');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Olga', 'lastname' => 'Docente']);
        $this->tutor = $gen->create_and_enrol($this->course, 'teacher', ['firstname' => 'Tiago', 'lastname' => 'Tutor']);
        foreach (['ana' => ['Ana', 'Pereira'], 'bruno' => ['Bruno', 'Costa'], 'carla' => ['Carla', 'Dias']] as $key => $name) {
            $this->students[$key] = $gen->create_and_enrol(
                $this->course,
                'student',
                ['firstname' => $name[0], 'lastname' => $name[1]]
            );
        }
        $this->googlemeet = $this->create_activity();
        $this->cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, $this->course->id, false, MUST_EXIST);
    }

    /**
     * A Google Meet activity of the course with attendance on.
     *
     * @return \stdClass The activity record.
     */
    private function create_activity(): \stdClass {
        global $DB;
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id,
            'url' => 'https://meet.google.com/abc-defg-hij']);
        $DB->update_record('googlemeet', (object)['id' => $gm->id, 'attendanceenabled' => 1,
            'creatoremail' => 'organiser@example.com', 'creatoruserid' => $this->teacher->id]);
        return $DB->get_record('googlemeet', ['id' => $gm->id]);
    }

    /**
     * Insert a one-hour session that started $daysago days (plus three hours) ago.
     *
     * @param int $daysago Days before today.
     * @param \stdClass|null $googlemeet Activity (defaults to the one of setUp()).
     * @return int
     */
    private function session(int $daysago, ?\stdClass $googlemeet = null): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => ($googlemeet ?? $this->googlemeet)->id,
            'eventdate' => time() - $daysago * DAYSECS - 3 * HOURSECS,
            'duration' => HOURSECS,
            'timemodified' => time(),
        ]);
    }

    /**
     * Fetch a session through the source double: a signed-in participant users/x and an anonymous one.
     *
     * @param int $eventid Session id.
     * @param \stdClass|null $googlemeet Activity (defaults to the one of setUp()).
     * @param string $signedin Name of the signed-in participant.
     * @return void
     */
    private function fetch(int $eventid, ?\stdClass $googlemeet = null, string $signedin = 'Visitante X'): void {
        global $DB;
        $googlemeet = $googlemeet ?? $this->googlemeet;
        $start = (int)$DB->get_field('googlemeet_events', 'eventdate', ['id' => $eventid]);
        $source = new attendance_source_double();
        $source->conferences = [['name' => 'conferenceRecords/c', 'start' => $start, 'end' => $start + 3600]];
        $source->participants['conferenceRecords/c'] = [
            ['type' => 'signedin', 'displayname' => $signedin, 'googleuserid' => 'users/x', 'email' => '',
                'sessions' => [[$start + 60, $start + 3000]]],
            ['type' => 'anonymous', 'displayname' => 'Convidado Anonimo', 'googleuserid' => '', 'email' => '',
                'sessions' => [[$start + 120, $start + 2000]]],
        ];
        service::request_refetch((int)$googlemeet->id, $eventid);
        $sync = $DB->get_record_sql('SELECT s.*, ge.eventdate, ge.duration FROM {googlemeet_attendance_sync} s
            JOIN {googlemeet_events} ge ON ge.id = s.eventid WHERE s.eventid = ?', [$eventid], MUST_EXIST);
        $this->assertSame(service::STATUS_DONE, service::process($googlemeet, $sync, $source, time()));
    }

    /**
     * The attendance row of a participant in a session.
     *
     * @param int $eventid Session id.
     * @param string $displayname Meet display name.
     * @return \stdClass
     */
    private function row(int $eventid, string $displayname): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet_attendance', ['eventid' => $eventid, 'displayname' => $displayname], '*', MUST_EXIST);
    }

    /**
     * Set when a decision on a row was taken.
     *
     * @param int $attendanceid Row id.
     * @param int $time Time of the decision.
     * @return void
     */
    private function decided_at(int $attendanceid, int $time): void {
        global $DB;
        $DB->set_field('googlemeet_attendance', 'timemodified', $time, ['id' => $attendanceid]);
    }

    /**
     * Run attendance.php as a request would.
     *
     * @param array $params Request parameters.
     * @param bool $post Send them as POST (with the sesskey) rather than GET.
     * @return string|null The page HTML, or null when it ended in a redirect.
     */
    private function run_page(array $params, bool $post): ?string {
        // The page runs in this method's scope and reads these as its globals.
        global $CFG, $DB, $OUTPUT, $PAGE, $SESSION, $SITE, $USER, $COURSE;

        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        $params = ['id' => $this->cm->id] + $params;
        if ($post) {
            $_POST = $params + ['sesskey' => sesskey()];
        } else {
            $_GET = $params;
        }
        ob_start();
        try {
            require($CFG->dirroot . '/mod/googlemeet/attendance.php');
            return ob_get_contents();
        } catch (\moodle_exception $e) {
            // Under PHPUnit, redirect() throws instead of sending a Location header.
            if ($e->errorcode !== 'redirecterrordetected') {
                throw $e;
            }
            return null;
        } finally {
            ob_end_clean();
            $_POST = [];
            $_GET = [];
        }
    }

    /**
     * A Google account linked by hand to one student cannot be paired with another student of the
     * activity: refused with that student's name and the session that ties them; a free account pairs.
     */
    public function test_pairing_refused_for_google_id_tied_to_another_student(): void {
        global $DB;
        $s1 = $this->session(2);
        $s2 = $this->session(1);
        $ana = $this->students['ana'];
        $bruno = $this->students['bruno'];
        $this->fetch($s1);
        service::link_manually($this->googlemeet, (int)$this->row($s1, 'Visitante X')->id, (int)$ana->id);
        $this->fetch($s2);
        $x2 = $this->row($s2, 'Visitante X');
        $this->assertEquals($ana->id, $x2->userid, 'The remembered account was not matched.');
        service::link_manually($this->googlemeet, (int)$x2->id, 0);

        try {
            service::link_manually($this->googlemeet, (int)$x2->id, (int)$bruno->id);
            $this->fail('A Google account tied to Ana was paired with Bruno.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attendance_link_taken', $e->errorcode);
            $this->assertStringContainsString(fullname($ana), $e->getMessage());
            $start = (int)$DB->get_field('googlemeet_events', 'eventdate', ['id' => $s1]);
            $this->assertStringContainsString(
                userdate($start, get_string('strftimedatetimeshort', 'langconfig')),
                $e->getMessage()
            );
        }
        $this->assertEquals(0, $this->row($s2, 'Visitante X')->userid);

        // Control: the anonymous participant has no Google account to be tied and pairs with Bruno.
        service::link_manually($this->googlemeet, (int)$this->row($s2, 'Convidado Anonimo')->id, (int)$bruno->id);
        $this->assertEquals($bruno->id, $this->row($s2, 'Convidado Anonimo')->userid);
        // Control: once the first link is undone, the account is free for Bruno.
        service::link_manually($this->googlemeet, (int)$this->row($s1, 'Visitante X')->id, 0);
        service::link_manually($this->googlemeet, (int)$x2->id, (int)$this->students['carla']->id);
        $this->assertEquals($this->students['carla']->id, $this->row($s2, 'Visitante X')->userid);

        // A session that is gone ties nobody: there would be no place to undo it.
        service::link_manually($this->googlemeet, (int)$x2->id, 0);
        service::link_manually($this->googlemeet, (int)$this->row($s1, 'Visitante X')->id, (int)$ana->id);
        $DB->delete_records('googlemeet_events', ['id' => $s1]);
        service::link_manually($this->googlemeet, (int)$x2->id, (int)$this->students['carla']->id);
        $this->assertEquals($this->students['carla']->id, $this->row($s2, 'Visitante X')->userid);
    }

    /**
     * A teacher fenced to a group is refused without the name of a student outside their groups; an
     * unfenced teacher, in the same state, is told the name.
     */
    public function test_refusal_does_not_name_a_student_outside_the_fence(): void {
        global $DB;
        $s1 = $this->session(2);
        $s2 = $this->session(1);
        $ana = $this->students['ana'];
        $bruno = $this->students['bruno'];
        $DB->update_record('course', (object)['id' => $this->course->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        rebuild_course_cache($this->course->id, true);
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $bruno->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->tutor->id]);
        // Pairing is manageattendance, which the service asks nobody for but the row a fenced teacher is shown needs.
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $coursecontext = \context_course::instance($this->course->id);
        assign_capability('mod/googlemeet:manageattendance', CAP_ALLOW, $roleid, $coursecontext);
        // The precondition: Ana is outside the tutor's fence, Bruno inside it.
        $fence = report::link_candidates($this->googlemeet, (int)$this->tutor->id);
        $this->assertArrayHasKey($bruno->id, $fence);
        $this->assertArrayNotHasKey($ana->id, $fence);

        $this->fetch($s1);
        service::link_manually($this->googlemeet, (int)$this->row($s1, 'Visitante X')->id, (int)$ana->id);
        $this->fetch($s2);
        $x2 = $this->row($s2, 'Visitante X');
        service::link_manually($this->googlemeet, (int)$x2->id, 0);

        try {
            service::link_manually($this->googlemeet, (int)$x2->id, (int)$bruno->id, (int)$this->tutor->id);
            $this->fail('The tied account was paired by the fenced teacher.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attendance_link_taken_other', $e->errorcode);
            $this->assertStringNotContainsString(fullname($ana), $e->getMessage());
        }
        // Control: the organiser sees every group and is told who holds the account.
        try {
            service::link_manually($this->googlemeet, (int)$x2->id, (int)$bruno->id, (int)$this->teacher->id);
            $this->fail('The tied account was paired by the organiser.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attendance_link_taken', $e->errorcode);
            $this->assertStringContainsString(fullname($ana), $e->getMessage());
        }
    }

    /**
     * A Google account tied to a student who has left the activity is free again, as the matcher
     * already treats it.
     */
    public function test_account_of_a_student_who_left_is_free(): void {
        $s1 = $this->session(2);
        $s2 = $this->session(1);
        $ana = $this->students['ana'];
        $bruno = $this->students['bruno'];
        $this->fetch($s1);
        service::link_manually($this->googlemeet, (int)$this->row($s1, 'Visitante X')->id, (int)$ana->id);
        $this->fetch($s2);
        $x2 = $this->row($s2, 'Visitante X');
        service::link_manually($this->googlemeet, (int)$x2->id, 0);

        $manual = enrol_get_plugin('manual');
        $instance = \core\di::get(\moodle_database::class)->get_record(
            'enrol',
            ['courseid' => $this->course->id, 'enrol' => 'manual'],
            '*',
            MUST_EXIST
        );
        $manual->unenrol_user($instance, (int)$ana->id);

        service::link_manually($this->googlemeet, (int)$x2->id, (int)$bruno->id);
        $this->assertEquals($bruno->id, $this->row($s2, 'Visitante X')->userid);
    }

    /**
     * Unpairing the automatic match of a later session stops later fetches from matching the account,
     * although the older manual link is still there: the latest decision wins.
     */
    public function test_undo_stops_the_automatic_match_in_a_later_fetch(): void {
        $s1 = $this->session(3);
        $s2 = $this->session(2);
        $s3 = $this->session(1);
        $ana = $this->students['ana'];
        $this->fetch($s1);
        $x1 = (int)$this->row($s1, 'Visitante X')->id;
        service::link_manually($this->googlemeet, $x1, (int)$ana->id);
        $this->decided_at($x1, time() - 1000);
        $this->fetch($s2);
        $x2 = $this->row($s2, 'Visitante X');
        $this->assertEquals($ana->id, $x2->userid, 'The remembered account was not matched.');
        $this->assertSame('googleuser', $x2->matchedby);

        service::link_manually($this->googlemeet, (int)$x2->id, 0);
        $this->fetch($s3);
        $this->assertEquals(0, $this->row($s3, 'Visitante X')->userid);
        $this->assertEquals($ana->id, $this->row($s1, 'Visitante X')->userid, 'The older link was rewritten.');
    }

    /**
     * Re-reading an older session keeps the time of its decision, so it does not become the latest one.
     */
    public function test_refetch_of_an_older_session_keeps_the_latest_decision(): void {
        $s1 = $this->session(4);
        $s2 = $this->session(3);
        $s3 = $this->session(2);
        $s4 = $this->session(1);
        $bruno = $this->students['bruno'];
        $this->fetch($s1);
        $this->fetch($s2);
        $x1 = (int)$this->row($s1, 'Visitante X')->id;
        service::link_manually($this->googlemeet, $x1, 0);
        $this->decided_at($x1, time() - 1000);
        $x2 = (int)$this->row($s2, 'Visitante X')->id;
        service::link_manually($this->googlemeet, $x2, (int)$bruno->id);
        $this->decided_at($x2, time() - 500);
        $this->fetch($s3);
        $this->assertEquals($bruno->id, $this->row($s3, 'Visitante X')->userid, 'The latest link was not followed.');

        $this->fetch($s1);
        $this->assertEqualsWithDelta(time() - 1000, (int)$this->row($s1, 'Visitante X')->timemodified, 2);
        $this->fetch($s4);
        $this->assertEquals($bruno->id, $this->row($s4, 'Visitante X')->userid);
    }

    /**
     * An anonymous participant has no stable id: its pairing stays in its session, which keeps it on
     * a re-fetch, and the next session lists it unmatched.
     */
    public function test_anonymous_pairing_stays_in_its_session(): void {
        $s1 = $this->session(2);
        $s2 = $this->session(1);
        $carla = $this->students['carla'];
        $this->fetch($s1);
        service::link_manually($this->googlemeet, (int)$this->row($s1, 'Convidado Anonimo')->id, (int)$carla->id);

        $this->fetch($s1);
        $this->assertEquals($carla->id, $this->row($s1, 'Convidado Anonimo')->userid, 'The pairing was not stored.');
        $this->fetch($s2);
        $this->assertEquals(0, $this->row($s2, 'Convidado Anonimo')->userid);
    }

    /**
     * The memory is per activity: a link in another activity of the course matches nothing here.
     */
    public function test_remembered_account_is_per_activity(): void {
        $other = $this->create_activity();
        $elsewhere = $this->session(2, $other);
        $this->fetch($elsewhere, $other);
        service::link_manually($other, (int)$this->row($elsewhere, 'Visitante X')->id, (int)$this->students['ana']->id);

        $here = $this->session(1);
        $this->fetch($here);
        $this->assertEquals(0, $this->row($here, 'Visitante X')->userid);

        // Control: a later session of the other activity follows its own link.
        $later = $this->session(0, $other);
        $this->fetch($later, $other);
        $this->assertEquals($this->students['ana']->id, $this->row($later, 'Visitante X')->userid);
    }

    /**
     * Every pair and unpair logs its event with the attendance row, the session and the student; a
     * refused pairing logs nothing.
     */
    public function test_link_and_unlink_events(): void {
        $s1 = $this->session(2);
        $s2 = $this->session(1);
        $ana = $this->students['ana'];
        $this->fetch($s1);
        $this->fetch($s2);
        $x1 = (int)$this->row($s1, 'Visitante X')->id;
        $anon = (int)$this->row($s1, 'Convidado Anonimo')->id;
        $context = \context_module::instance($this->cm->id);

        $sink = $this->redirectEvents();
        service::link_manually($this->googlemeet, $x1, (int)$ana->id);
        service::link_manually($this->googlemeet, $x1, 0);
        service::link_manually($this->googlemeet, $anon, 0);
        $events = $sink->get_events();
        $sink->clear();

        $this->assertCount(3, $events);
        $this->assertInstanceOf(attendance_participant_linked::class, $events[0]);
        $this->assertInstanceOf(attendance_participant_unlinked::class, $events[1]);
        $this->assertInstanceOf(attendance_participant_unlinked::class, $events[2]);
        foreach ($events as $event) {
            $this->assertEquals($context, $event->get_context());
            $this->assertSame('googlemeet_attendance', $event->objecttable);
            $this->assertSame($s1, $event->other['sessionid']);
            $this->assertEquals(get_admin()->id, $event->userid);
            $this->assertStringContainsString("'{$this->cm->id}'", $event->get_description());
            $this->assertStringContainsString('/mod/googlemeet/attendance.php', $event->get_url()->out(false));
            $this->assertNotEmpty($event::get_name());
        }
        $this->assertSame([$x1, $x1, $anon], array_map(static fn($e) => (int)$e->objectid, $events));
        $this->assertSame([(int)$ana->id, (int)$ana->id, null], array_map(
            static fn($e) => $e->relateduserid === null ? null : (int)$e->relateduserid,
            $events
        ));

        // A refused pairing (the account is Ana's in session 1) logs nothing.
        service::link_manually($this->googlemeet, $x1, (int)$ana->id);
        $sink->clear();
        $x2 = (int)$this->row($s2, 'Visitante X')->id;
        try {
            service::link_manually($this->googlemeet, $x2, (int)$this->students['bruno']->id);
        } catch (\moodle_exception $e) {
            $this->assertSame('attendance_link_taken', $e->errorcode);
        }
        $this->assertCount(0, $sink->get_events());
        $sink->close();
    }

    /**
     * The event classes validate their data and declare their restore mappings.
     */
    public function test_event_classes(): void {
        $context = \context_module::instance($this->cm->id);
        $this->assertSame(
            ['sessionid' => ['db' => 'googlemeet_events', 'restore' => 'googlemeet_event']],
            attendance_participant_linked::get_other_mapping()
        );
        $this->assertSame('googlemeet_attendance', attendance_participant_unlinked::get_objectid_mapping()['db']);
        $event = attendance_participant_unlinked::create(['context' => $context, 'objectid' => 5, 'other' => ['sessionid' => 7]]);
        $this->assertStringContainsString('session=7', $event->get_url()->out(false));

        try {
            attendance_participant_linked::create(['context' => $context, 'objectid' => 5, 'other' => ['sessionid' => 7]]);
            $this->fail('A link event without the student was accepted.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('relateduserid', $e->getMessage());
        }
        $this->expectException(\coding_exception::class);
        attendance_participant_unlinked::create(['context' => $context, 'objectid' => 5]);
    }

    /**
     * The link action only accepts a row of the session it names: a row of another activity or of
     * another session is refused and left unchanged; the session's own row links.
     */
    public function test_link_action_refuses_rows_of_another_activity_or_session(): void {
        $this->setUser($this->teacher);
        $other = $this->create_activity();
        $elsewhere = $this->session(2, $other);
        $this->fetch($elsewhere, $other);
        $s1 = $this->session(2);
        $s2 = $this->session(1);
        $this->fetch($s1);
        $this->fetch($s2);
        $ana = (int)$this->students['ana']->id;
        $foreign = (int)$this->row($elsewhere, 'Convidado Anonimo')->id;
        $othersession = (int)$this->row($s2, 'Convidado Anonimo')->id;
        $own = (int)$this->row($s1, 'Convidado Anonimo')->id;

        $link = ['session' => $s1, 'action' => 'link', 'userid' => $ana];
        $this->assertNull($this->run_page($link + ['attendanceid' => $foreign], true));
        $this->assertEquals(0, $this->row($elsewhere, 'Convidado Anonimo')->userid);
        $this->assertNull($this->run_page($link + ['attendanceid' => $othersession], true));
        $this->assertEquals(0, $this->row($s2, 'Convidado Anonimo')->userid);

        // Control: the session's own row links.
        $this->assertNull($this->run_page($link + ['attendanceid' => $own], true));
        $this->assertEquals($ana, $this->row($s1, 'Convidado Anonimo')->userid);
    }

    /**
     * The pairing view lists the absent students and the unmatched participants to a manager of
     * attendance only; its form pairs, and a submission missing one side writes nothing.
     */
    public function test_pairing_view_and_form(): void {
        $s1 = $this->session(1);
        $this->fetch($s1);
        $pair = ['session' => $s1, 'pair' => 1];

        $this->setUser($this->tutor);
        $html = $this->run_page($pair, false);
        $this->assertStringContainsString('Visitante X', $html);
        $this->assertStringNotContainsString('googlemeet-attendance-pair', $html);
        $this->assertStringNotContainsString('googlemeet-attendance-pairlink', $this->run_page(['session' => $s1], false));

        // Control: the editing teacher is offered the view and gets both columns as radios of one POST form.
        $this->setUser($this->teacher);
        $this->assertStringContainsString('googlemeet-attendance-pairlink', $this->run_page(['session' => $s1], false));
        $html = $this->run_page($pair, false);
        $x = (int)$this->row($s1, 'Visitante X')->id;
        $ana = (int)$this->students['ana']->id;
        $this->assertMatchesRegularExpression(
            '~<form method="post"[^>]*class="googlemeet-attendance-pair">(?:(?!</form>).)*name="sesskey"'
                . '(?:(?!</form>).)*name="userid" id="googlemeet-pair-user-' . $ana . '"'
                . '(?:(?!</form>).)*name="attendanceid" id="googlemeet-pair-participant-' . $x . '"~s',
            $html
        );
        $this->assertStringContainsString(get_string('attendance_type_anonymous', 'googlemeet'), $html);
        // Staff are not offered as absent students.
        $this->assertStringNotContainsString('id="googlemeet-pair-user-' . $this->tutor->id . '"', $html);

        $this->assertNull($this->run_page($pair + ['action' => 'link', 'attendanceid' => $x], true));
        $this->assertEquals(0, $this->row($s1, 'Visitante X')->userid);
        $this->assertNull($this->run_page($pair + ['action' => 'link', 'attendanceid' => $x, 'userid' => $ana], true));
        $this->assertEquals($ana, $this->row($s1, 'Visitante X')->userid);

        // The pair made by hand is listed with its Unpair form.
        $html = $this->run_page($pair, false);
        $this->assertMatchesRegularExpression(
            '~<form method="post"[^>]*class="d-inline googlemeet-attendance-unpair">(?:(?!</form>).)*name="attendanceid" value="'
                . $x . '"(?:(?!</form>).)*name="userid" value="0"~s',
            $html
        );
    }

    /**
     * A participant matched by name to the wrong student goes to the right one in one step: both events, the
     * counts kept, and the account followed in the next session.
     */
    public function test_move_to_another_student(): void {
        global $DB;
        $s1 = $this->session(2);
        $s2 = $this->session(1);
        $ana = (int)$this->students['ana']->id;
        $bruno = (int)$this->students['bruno']->id;
        $this->fetch($s1, null, 'Ana Pereira');
        $x = $this->row($s1, 'Ana Pereira');
        $this->assertSame([$ana, 'name'], [(int)$x->userid, $x->matchedby], 'The name must match, or nothing is moved.');
        $stored = fn(): array => (array)$DB->get_record(
            'googlemeet_attendance_sync',
            ['eventid' => $s1],
            'matched, participants',
            MUST_EXIST
        );
        $counts = $stored();

        $this->setUser($this->teacher);
        $sink = $this->redirectEvents();
        $post = ['session' => $s1, 'pair' => 1, 'action' => 'link', 'attendanceid' => (int)$x->id, 'from' => $ana];
        $this->assertNull($this->run_page($post + ['userid' => $bruno], true));
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn($e): bool => $e->objecttable === 'googlemeet_attendance'
        ));
        $sink->close();

        $x = $this->row($s1, 'Ana Pereira');
        $this->assertSame([$bruno, service::MATCH_MANUAL], [(int)$x->userid, $x->matchedby]);
        $this->assertCount(2, $events);
        $this->assertInstanceOf(attendance_participant_unlinked::class, $events[0]);
        $this->assertInstanceOf(attendance_participant_linked::class, $events[1]);
        $this->assertSame([$ana, $bruno], array_map(static fn($e): int => (int)$e->relateduserid, $events));
        $this->assertEquals($counts, $stored());

        $this->fetch($s2, null, 'Ana Pereira');
        $this->assertSame([$bruno, 'googleuser'], [
            (int)$this->row($s2, 'Ana Pereira')->userid,
            $this->row($s2, 'Ana Pereira')->matchedby,
        ]);
    }

    /**
     * A decision is taken on the match the page showed: when somebody changed it meanwhile, neither the
     * move, the pairing form nor any form that undoes a match touches what they did.
     */
    public function test_a_match_changed_meanwhile_is_not_undone(): void {
        $s1 = $this->session(1);
        $ana = (int)$this->students['ana']->id;
        $bruno = (int)$this->students['bruno']->id;
        $carla = (int)$this->students['carla']->id;
        $this->fetch($s1, null, 'Ana Pereira');
        $x = (int)$this->row($s1, 'Ana Pereira')->id;
        $anon = (int)$this->row($s1, 'Convidado Anonimo')->id;
        // Another teacher, after both pages were opened.
        service::link_manually($this->googlemeet, $x, $carla);
        service::link_manually($this->googlemeet, $anon, $ana);

        $this->setUser($this->teacher);
        $post = ['session' => $s1, 'pair' => 1, 'action' => 'link', 'userid' => $bruno];
        $this->run_page($post + ['attendanceid' => $x, 'from' => $ana], true);
        $this->assertEquals($carla, $this->row($s1, 'Ana Pereira')->userid);
        $this->run_page($post + ['attendanceid' => $anon], true);
        $this->assertEquals($ana, $this->row($s1, 'Convidado Anonimo')->userid);
        try {
            service::link_manually($this->googlemeet, $x, $bruno, (int)$this->teacher->id, $ana);
            $this->fail('A match somebody changed meanwhile was undone.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attendance_link_changed', $e->errorcode);
        }

        $this->run_page(['userid' => 0] + $post + ['attendanceid' => $x, 'from' => $ana], true);
        $this->assertEquals($carla, $this->row($s1, 'Ana Pereira')->userid, 'A pair nobody showed them was undone.');

        // Control: from the match stored now, it moves, and the forms of both views that undo it carry it.
        $this->run_page($post + ['attendanceid' => $x, 'from' => $carla], true);
        $this->assertEquals($bruno, $this->row($s1, 'Ana Pereira')->userid);
        foreach (['unlink' => [], 'unpair' => ['pair' => 1]] as $class => $view) {
            $this->assertMatchesRegularExpression(
                '~<form method="post"[^>]*googlemeet-attendance-' . $class . '">(?:(?!</form>).)*name="attendanceid" value="' . $x
                    . '"(?:(?!</form>).)*name="from" value="' . $bruno . '"~s',
                $this->run_page(['session' => $s1] + $view, false)
            );
        }
        $this->run_page(['userid' => 0] + $post + ['attendanceid' => $x, 'from' => $bruno], true);
        $this->assertEquals(0, $this->row($s1, 'Ana Pereira')->userid);
    }

    /**
     * Moving is linking: a non-editing teacher moves nobody, and a teacher fenced to their groups neither
     * moves a participant of another group nor sends one of theirs out of it.
     */
    public function test_move_follows_the_link_rules(): void {
        global $DB;
        $s1 = $this->session(1);
        $ana = (int)$this->students['ana']->id;
        $bruno = (int)$this->students['bruno']->id;
        $carla = (int)$this->students['carla']->id;
        $this->fetch($s1, null, 'Ana Pereira');
        $x = (int)$this->row($s1, 'Ana Pereira')->id;
        $move = fn(int $from, int $to): array => ['session' => $s1, 'pair' => 1, 'action' => 'link', 'attendanceid' => $x,
            'from' => $from, 'userid' => $to];
        $this->setUser($this->tutor);
        try {
            $this->run_page($move($ana, $bruno), true);
            $this->fail('A viewreports-only teacher moved a participant.');
        } catch (\required_capability_exception $e) {
            $this->assertEquals($ana, $this->row($s1, 'Ana Pereira')->userid);
        }

        // The tutor may pair now, in a group with Bruno and Carla.
        $DB->update_record('course', (object)['id' => $this->course->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        rebuild_course_cache($this->course->id, true);
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        foreach ([$bruno, $carla, (int)$this->tutor->id] as $userid) {
            groups_add_member($group->id, $userid);
        }
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability(
            'mod/googlemeet:manageattendance',
            CAP_ALLOW,
            $roleid,
            \context_course::instance($this->course->id)
        );
        $page = ['session' => $s1, 'pair' => 1];
        $this->run_page($move($ana, $bruno), true);
        $this->assertEquals($ana, $this->row($s1, 'Ana Pereira')->userid, 'A participant of another group was moved.');
        $this->assertStringNotContainsString('Ana Pereira', $this->run_page($page + ['move' => $x], false));

        service::link_manually($this->googlemeet, $x, $bruno);
        $this->run_page($move($bruno, $ana), true);
        $this->assertEquals($bruno, $this->row($s1, 'Ana Pereira')->userid, 'A participant left the group.');

        // Control: inside the group it moves.
        $this->run_page($move($bruno, $carla), true);
        $this->assertEquals($carla, $this->row($s1, 'Ana Pereira')->userid);
    }

    /**
     * In an activity restricted to a group the pairing view offers apart the students of the others, one of whom
     * may have visited the class: whoever is present already is not offered, and neither is staff.
     */
    public function test_visitors_can_be_paired(): void {
        global $DB;
        $s1 = $this->session(1);
        $this->fetch($s1, null, 'Bruno Costa');
        [$ana, $bruno, $carla] = array_map(static fn(\stdClass $user): int => (int)$user->id, array_values($this->students));
        $x = (int)$this->row($s1, 'Convidado Anonimo')->id;
        $this->setUser($this->teacher);
        $pair = ['session' => $s1, 'pair' => 1];
        $offered = function (array $params) use ($pair): array {
            // The absent students and, under their own heading, the others.
            $parts = explode(get_string('attendance_pair_others', 'googlemeet'), $this->run_page($params + $pair, false));
            return array_map(static function (string $html): array {
                preg_match_all('~id="googlemeet-pair-user-(\d+)"~', $html, $found);
                return array_map('intval', $found[1]);
            }, $parts);
        };
        $this->assertSame([[$ana, $carla]], $offered([]), 'Without a restriction there is one list.');

        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $ana]);
        $condition = (object)['type' => 'group', 'id' => (int)$group->id];
        $availability = json_encode(\core_availability\tree::get_root_json([$condition]));
        $DB->set_field('course_modules', 'availability', $availability, ['id' => $this->cm->id]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame([[$ana], [$carla]], $offered([]));
        $moved = (int)$this->row($s1, 'Bruno Costa')->id;
        $this->assertSame([[$ana], [$carla]], $offered(['move' => $moved]));

        $this->assertNull($this->run_page($pair + ['action' => 'link', 'attendanceid' => $x, 'userid' => $carla], true));
        $this->assertEquals($carla, $this->row($s1, 'Convidado Anonimo')->userid);
        $this->assertSame([[$ana]], $offered([]));
    }

    /**
     * The pairing view lists every matched participant with how they were matched, staff included, and opens
     * the move of one: the absent students, the student they have now, and no other form.
     */
    public function test_matched_list_and_move_view(): void {
        $s1 = $this->session(1);
        $ana = (int)$this->students['ana']->id;
        $bruno = (int)$this->students['bruno']->id;
        $this->fetch($s1, null, 'Ana Pereira');
        $x = (int)$this->row($s1, 'Ana Pereira')->id;
        $anon = (int)$this->row($s1, 'Convidado Anonimo')->id;
        service::link_manually($this->googlemeet, $anon, (int)$this->tutor->id);
        $pair = ['session' => $s1, 'pair' => 1];

        $this->setUser($this->teacher);
        // Everybody is matched: the session still leads to the view, since a match can be wrong.
        $this->assertStringContainsString('googlemeet-attendance-pairlink', $this->run_page(['session' => $s1], false));
        $html = $this->run_page($pair, false);
        $this->assertStringContainsString('googlemeet-attendance-matched', $html);
        foreach ([$x => 'attendance_matchedby_name', $anon => 'attendance_matchedby_manual'] as $id => $how) {
            $this->assertMatchesRegularExpression(
                '~<tr>(?:(?!</tr>).)*' . preg_quote(get_string($how, 'googlemeet'), '~') . '(?:(?!</tr>).)*move=' . $id . '"~s',
                $html
            );
        }

        $html = $this->run_page($pair + ['move' => $x], false);
        $this->assertMatchesRegularExpression(
            '~<form method="post"[^>]*class="googlemeet-attendance-move">(?:(?!</form>).)*name="sesskey"'
                . '(?:(?!</form>).)*name="attendanceid" value="' . $x . '"(?:(?!</form>).)*name="from" value="' . $ana . '"'
                . '(?:(?!</form>).)*name="userid" id="googlemeet-pair-user-' . $bruno . '"~s',
            $html
        );
        $this->assertStringNotContainsString('id="googlemeet-pair-user-' . $ana . '"', $html);
        $this->assertStringNotContainsString('googlemeet-attendance-unpair', $html);

        // Nobody chosen: nothing changes. An id that is no matched participant of the session opens the pairing view.
        $this->assertNull($this->run_page($pair + ['action' => 'link', 'attendanceid' => $x, 'from' => $ana], true));
        $this->assertEquals($ana, $this->row($s1, 'Ana Pereira')->userid);
        $html = $this->run_page($pair + ['move' => $x + $anon + 1000], false);
        $this->assertStringNotContainsString('googlemeet-attendance-move"', $html);
        $this->assertStringContainsString('googlemeet-attendance-matched', $html);
    }

    /**
     * The e-mail of the students, absent and matched, is shown where the site shows it as an identity field and
     * the viewer may see those.
     */
    public function test_pairing_view_shows_emails_as_identity(): void {
        $s1 = $this->session(1);
        $this->fetch($s1, null, 'Ana Pereira');
        $x = (int)$this->row($s1, 'Ana Pereira')->id;
        $emails = [$this->students['ana']->email, $this->students['bruno']->email];
        $this->setUser($this->teacher);
        $pages = fn(): array => [
            $this->run_page(['session' => $s1, 'pair' => 1], false),
            $this->run_page(['session' => $s1, 'pair' => 1, 'move' => $x], false),
        ];

        set_config('showuseridentity', 'email');
        [$pairing, $moving] = $pages();
        $this->assertStringContainsString($emails[0], $pairing);
        $this->assertStringContainsString($emails[1], $pairing);
        $this->assertStringContainsString($emails[1], $moving);
        $this->assertStringContainsString('Ana Pereira (' . $emails[0] . ')', $moving);

        set_config('showuseridentity', 'idnumber');
        foreach ($pages() as $html) {
            $this->assertStringContainsString('Bruno Costa', $html);
            $this->assertStringNotContainsString($emails[0], $html);
            $this->assertStringNotContainsString($emails[1], $html);
        }

        set_config('showuseridentity', 'email');
        $roleid = (int)\core\di::get(\moodle_database::class)->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability(
            'moodle/site:viewuseridentity',
            CAP_PROHIBIT,
            $roleid,
            \context_course::instance($this->course->id),
            true
        );
        foreach ($pages() as $html) {
            $this->assertStringNotContainsString($emails[1], $html);
        }
    }
}
