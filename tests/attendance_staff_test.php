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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\output\attendance_page;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Staff attendance: the staff section of a session, lateness, the per-staff summary and the export.
 *
 * Staff are the enrolled users holding mod/googlemeet:viewreports or moodle/grade:edit in the module;
 * absent staff and the summary need mod/googlemeet:viewstaffattendance (editing teachers and managers by
 * default). The non-editing teacher does not hold it, so they are the viewer without the capability.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(report::class)]
#[CoversClass(attendance_page::class)]
final class attendance_staff_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass */
    private $googlemeet;
    /** @var \stdClass */
    private $cm;
    /** @var \stdClass Editing teacher, organiser of the room; sorts last by name. */
    private $organiser;
    /** @var \stdClass Non-editing teacher. */
    private $tutor;
    /** @var \stdClass Manager enrolled in the course (holds viewstaffattendance). */
    private $manager;
    /** @var \stdClass[] Students ana and bruno. */
    private $students = [];
    /** @var int Scheduled start of the session. */
    private $start;
    /** @var int Session id. */
    private $eventid;

    /**
     * Course in $groupmode with the organiser, a non-editing teacher, an enrolled manager, two students
     * and one session that started three hours ago.
     *
     * @param int $groupmode Course group mode.
     * @return void
     */
    private function build(int $groupmode = NOGROUPS): void {
        global $DB;
        $this->resetAfterTest();
        set_config('attendanceenabled', 1, 'googlemeet');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['groupmode' => $groupmode]);
        $enrol = function (string $role, string $first, string $last) use ($gen): \stdClass {
            return $gen->create_and_enrol($this->course, $role, ['firstname' => $first, 'lastname' => $last]);
        };
        $this->organiser = $enrol('editingteacher', 'Zelia', 'Organizadora');
        $this->tutor = $enrol('teacher', 'Tiago', 'Tutor');
        $this->manager = $enrol('manager', 'Maria', 'Gestora');
        $this->students['ana'] = $enrol('student', 'Ana', 'Aluna');
        $this->students['bruno'] = $enrol('student', 'Bruno', 'Aluno');

        $gm = $gen->create_module('googlemeet', ['course' => $this->course->id, 'url' => 'https://meet.google.com/abc-defg-hij']);
        $DB->update_record('googlemeet', (object)['id' => $gm->id, 'attendanceenabled' => 1,
            'creatoremail' => 'organiser@example.com', 'creatoruserid' => $this->organiser->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id]);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $this->course->id, false, MUST_EXIST);

        $this->start = time() - 3 * HOURSECS;
        $this->eventid = $this->create_session($this->start);
    }

    /**
     * Insert a one-hour session.
     *
     * @param int $start Scheduled start.
     * @param bool $read Mark its attendance as read (fetch status done).
     * @return int
     */
    private function create_session(int $start, bool $read = false): int {
        global $DB;
        $eventid = (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => $this->googlemeet->id, 'eventdate' => $start, 'duration' => HOURSECS, 'timemodified' => time(),
        ]);
        if ($read) {
            $DB->insert_record('googlemeet_attendance_sync', (object)[
                'googlemeetid' => $this->googlemeet->id, 'eventid' => $eventid, 'status' => service::STATUS_DONE,
                'timemodified' => time(),
            ]);
        }
        return $eventid;
    }

    /**
     * Insert one matched attendance row.
     *
     * @param int $eventid Session id.
     * @param \stdClass $user Matched user.
     * @param int $joined First join.
     * @param int $seconds Time in the session.
     * @return int
     */
    private function attend(int $eventid, \stdClass $user, int $joined, int $seconds): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_attendance', (object)[
            'googlemeetid' => $this->googlemeet->id,
            'eventid' => $eventid,
            'userid' => $user->id,
            'displayname' => $user->firstname,
            'googleuserid' => 'users/' . $user->id,
            'participanttype' => 'signedin',
            'matchedby' => 'name',
            'timejoined' => $joined,
            'timeleft' => $joined + $seconds,
            'durationseconds' => $seconds,
            'sessions' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Run attendance.php as a GET request would.
     *
     * @param array $params Request parameters.
     * @return string The page HTML.
     */
    private function run_page(array $params): string {
        // The page runs in this method's scope and reads these as its globals.
        global $CFG, $DB, $OUTPUT, $PAGE, $SESSION, $SITE, $USER, $COURSE;

        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        $_GET = ['id' => $this->cm->id] + $params;
        ob_start();
        try {
            require($CFG->dirroot . '/mod/googlemeet/attendance.php');
            return ob_get_contents();
        } finally {
            ob_end_clean();
            $_GET = [];
        }
    }

    /**
     * Staff leave the student list for a section of their own: present staff for every viewer, absent
     * staff only with viewstaffattendance, the organiser first, never a student.
     */
    public function test_staff_section_split(): void {
        global $DB;
        $this->build();
        $organiserrow = $this->attend($this->eventid, $this->organiser, $this->start + 450, 3000);
        $this->attend($this->eventid, $this->students['ana'], $this->start, 3600);
        $staffids = [(int)$this->organiser->id, (int)$this->tutor->id, (int)$this->manager->id];

        $rows = report::session_rows($this->googlemeet, $this->eventid, null, (int)$this->organiser->id);
        $this->assertEqualsCanonicalizing(
            [(int)$this->students['ana']->id, (int)$this->students['bruno']->id],
            array_column($rows, 'userid')
        );
        $this->assertEmpty(array_intersect($staffids, array_column($rows, 'userid')));

        // The tutor (a non-editing teacher) does not hold viewstaffattendance: present staff only.
        $staff = report::staff_rows($this->googlemeet, $this->eventid, (int)$this->tutor->id);
        $this->assertSame([(int)$this->organiser->id], array_column($staff, 'userid'));
        $this->assertSame(7, $staff[0]['minuteslate']);
        $this->assertTrue($staff[0]['organiser']);
        $this->assertSame(get_string('defaultcourseteacher'), $staff[0]['roles']);
        // A staff row is a shown row: a wrong match to a teacher can be undone.
        $this->assertTrue(report::can_link($this->googlemeet, $this->eventid, $organiserrow, 0, (int)$this->organiser->id));

        // An editing teacher also sees the absent staff; the organiser leads although her name sorts last.
        $staff = report::staff_rows($this->googlemeet, $this->eventid, (int)$this->organiser->id);
        $staffids = [(int)$this->organiser->id, (int)$this->manager->id, (int)$this->tutor->id];
        $this->assertSame($staffids, array_column($staff, 'userid'));
        $this->assertSame([report::ROW_PRESENT, report::ROW_ABSENT, report::ROW_ABSENT], array_column($staff, 'kind'));
        $this->assertSame([7, null, null], array_column($staff, 'minuteslate'));
        $this->assertSame(get_string('noneditingteacher'), $staff[2]['roles']);
        $this->assertEmpty(array_intersect(
            [(int)$this->students['ana']->id, (int)$this->students['bruno']->id],
            array_column($staff, 'userid')
        ));

        // Control: the capability, not the role, opens the absent staff to the tutor.
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability(
            'mod/googlemeet:viewstaffattendance',
            CAP_ALLOW,
            $roleid,
            \context_course::instance($this->course->id)->id,
            true
        );
        $staff = report::staff_rows($this->googlemeet, $this->eventid, (int)$this->tutor->id);
        $this->assertCount(3, $staff);
    }

    /**
     * A role that grades without reading the reports is staff, enrolled or assigned above the course: out
     * of the student list, present or absent. The same role without the grading capability is a student.
     */
    public function test_whoever_grades_is_staff(): void {
        $this->build();
        $gen = $this->getDataGenerator();
        $roleid = $gen->create_role(['shortname' => 'moderator', 'name' => 'Moderator']);
        $system = \context_system::instance();
        assign_capability('mod/googlemeet:view', CAP_ALLOW, $roleid, $system);
        assign_capability('mod/googlemeet:viewreports', CAP_PROHIBIT, $roleid, $system);
        $present = $gen->create_and_enrol($this->course, 'moderator', ['firstname' => 'Marta', 'lastname' => 'Mediadora']);
        $absent = $gen->create_and_enrol($this->course, 'moderator', ['firstname' => 'Nuno', 'lastname' => 'Mediador']);
        $above = $gen->create_user(['firstname' => 'Paula', 'lastname' => 'Polo']);
        role_assign($roleid, $above->id, \context_coursecat::instance($this->course->category));
        $this->attend($this->eventid, $present, $this->start, 600);
        $this->attend($this->eventid, $above, $this->start, 600);
        $moderators = [(int)$present->id, (int)$absent->id, (int)$above->id];
        $viewerid = (int)$this->manager->id;
        $listed = fn(array $rows): array => array_values(array_intersect($moderators, array_column($rows, 'userid')));

        // Control: without the grading capability they attend the class like a student.
        $students = report::session_rows($this->googlemeet, $this->eventid, null, $viewerid);
        $this->assertSame($moderators, $listed($students));
        $this->assertSame([], $listed(report::staff_rows($this->googlemeet, $this->eventid, $viewerid)));

        assign_capability('moodle/grade:edit', CAP_ALLOW, $roleid, $system);
        $context = \context_module::instance($this->cm->id);
        $this->assertFalse(has_capability('mod/googlemeet:viewreports', $context, $present), 'They read the reports.');
        $students = report::session_rows($this->googlemeet, $this->eventid, null, $viewerid);
        $this->assertSame([], $listed($students));
        $staff = report::staff_rows($this->googlemeet, $this->eventid, $viewerid);
        $this->assertSame($moderators, $listed($staff));
        $kinds = array_column($staff, 'kind', 'userid');
        $this->assertSame(report::ROW_PRESENT, $kinds[$present->id]);
        $this->assertSame(report::ROW_ABSENT, $kinds[$absent->id]);
        $summary = array_column(report::staff_summary($this->googlemeet, time(), $viewerid), 'userid');
        $this->assertContains((int)$absent->id, $summary);
    }

    /**
     * Whoever the restrictions of the activity keep out is not absent from it, student or staff. Whoever came
     * is present all the same, and any student can still be linked to a participant.
     */
    public function test_nobody_kept_out_is_absent(): void {
        global $DB;
        $this->build();
        $gen = $this->getDataGenerator();
        $roleid = $gen->create_role(['shortname' => 'moderator', 'name' => 'Moderator']);
        assign_capability('mod/googlemeet:view', CAP_ALLOW, $roleid, \context_system::instance());
        assign_capability('moodle/grade:edit', CAP_ALLOW, $roleid, \context_system::instance());
        $moderator = $gen->create_and_enrol($this->course, 'moderator', ['firstname' => 'Marta', 'lastname' => 'Mediadora']);
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->students['ana']->id]);
        $carla = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Carla', 'lastname' => 'Colega']);
        $this->attend($this->eventid, $carla, $this->start, 600);
        [$ana, $bruno] = [(int)$this->students['ana']->id, (int)$this->students['bruno']->id];
        $viewerid = (int)$this->organiser->id;
        $this->setUser($this->organiser);
        $kinds = fn(array $rows): array => array_column($rows, 'kind', 'userid');
        $students = fn(): array => $kinds(report::session_rows($this->googlemeet, $this->eventid, null, $viewerid));
        $staff = fn(): array => $kinds(report::staff_rows($this->googlemeet, $this->eventid, $viewerid));
        $summary = fn(): array => array_column(report::staff_summary($this->googlemeet, time(), $viewerid), 'userid');

        $this->assertEquals(
            [$carla->id => report::ROW_PRESENT, $ana => report::ROW_ABSENT, $bruno => report::ROW_ABSENT],
            $students()
        );
        $this->assertSame(report::ROW_ABSENT, $staff()[$moderator->id]);
        $this->assertContains((int)$moderator->id, $summary());

        $condition = (object)['type' => 'group', 'id' => (int)$group->id];
        $availability = json_encode(\core_availability\tree::get_root_json([$condition]));
        $DB->set_field('course_modules', 'availability', $availability, ['id' => $this->cm->id]);
        rebuild_course_cache($this->course->id, true);
        $this->assertEquals([$carla->id => report::ROW_PRESENT, $ana => report::ROW_ABSENT], $students());
        $this->assertArrayNotHasKey($moderator->id, $staff());
        $this->assertNotContains((int)$moderator->id, $summary());
        // The teachers are let in by core.
        $this->assertSame(report::ROW_ABSENT, $staff()[$this->tutor->id]);
        $this->assertArrayHasKey($bruno, report::link_candidates($this->googlemeet, $viewerid));

        $html = $this->run_page(['session' => $this->eventid]);
        $this->assertStringContainsString(fullname($this->students['ana']), $html);
        $this->assertStringContainsString(fullname($carla), $html);
        $this->assertStringNotContainsString(fullname($moderator), $html);

        // A moderator who came is staff who was present, and is in the summary for it.
        $this->attend($this->eventid, $moderator, $this->start, 600);
        $this->attend($this->create_session($this->start - DAYSECS, true), $moderator, $this->start - DAYSECS, 600);
        $this->assertSame(report::ROW_PRESENT, $staff()[$moderator->id]);
        $this->assertContains((int)$moderator->id, $summary());
    }

    /**
     * Lateness is whole minutes after the scheduled start, 0 when on time or early.
     */
    public function test_minutes_late(): void {
        $this->assertSame(0, report::minutes_late(1000, 1000));
        $this->assertSame(0, report::minutes_late(940, 1000));
        $this->assertSame(0, report::minutes_late(1059, 1000));
        $this->assertSame(1, report::minutes_late(1060, 1000));
        $this->assertSame(7, report::minutes_late(1450, 1000));
    }

    /**
     * The summary counts the read sessions only: attended out of held, total minutes and the average
     * lateness over the attended ones; a viewer without viewstaffattendance gets nothing.
     */
    public function test_staff_summary_arithmetic(): void {
        $this->build();
        $start1 = time() - 2 * DAYSECS;
        $start2 = time() - DAYSECS;
        $read1 = $this->create_session($start1, true);
        $read2 = $this->create_session($start2, true);
        $this->attend($read1, $this->organiser, $start1, 3000);
        $this->attend($read2, $this->organiser, $start2 + 600, 1800);
        $this->attend($read2, $this->tutor, $start2 + 125, 600);
        // The setUp() session was never read: its row counts in no total.
        $this->attend($this->eventid, $this->organiser, $this->start + 1200, 999);
        $this->attend($this->eventid, $this->tutor, $this->start, 3600);

        $this->assertSame([], report::staff_summary($this->googlemeet, time(), (int)$this->tutor->id));

        $summary = report::staff_summary($this->googlemeet, time(), (int)$this->organiser->id);
        $staffids = [(int)$this->organiser->id, (int)$this->manager->id, (int)$this->tutor->id];
        $this->assertSame($staffids, array_column($summary, 'userid'));
        $this->assertSame([2, 0, 1], array_column($summary, 'attended'));
        $this->assertSame([2, 2, 2], array_column($summary, 'held'));
        $this->assertSame([80, 0, 10], array_column($summary, 'minutes'));
        $this->assertSame([5.0, null, 2.0], array_column($summary, 'avglate'));

        // A session after $now is not held yet.
        $summary = report::staff_summary($this->googlemeet, $start2 - 1, (int)$this->manager->id);
        $this->assertSame([1, 0, 0], array_column($summary, 'attended'));
        $this->assertSame([1, 1, 1], array_column($summary, 'held'));
    }

    /**
     * The export carries the staff rows with a role column; absent staff only for a viewer holding
     * viewstaffattendance.
     */
    public function test_export_columns_by_capability(): void {
        $this->build();
        $this->attend($this->eventid, $this->organiser, $this->start, 3000);
        $context = \context_module::instance($this->cm->id);

        $export = function (int $viewerid) use ($context): array {
            return report::export_table(array_merge(
                report::staff_rows($this->googlemeet, $this->eventid, $viewerid),
                report::session_rows($this->googlemeet, $this->eventid, null, $viewerid)
            ), $context);
        };

        $table = $export((int)$this->tutor->id);
        $this->assertSame(get_string('attendance_col_name', 'googlemeet'), $table['columns']['name']);
        $this->assertSame(get_string('attendance_col_role', 'googlemeet'), $table['columns']['role']);
        $roleindex = array_search('role', array_keys($table['columns']), true);
        $names = array_column($table['rows'], 0);
        $this->assertSame(['Zelia Organizadora', 'Ana Aluna', 'Bruno Aluno'], $names);
        $this->assertSame([get_string('defaultcourseteacher'), '', ''], array_column($table['rows'], $roleindex));

        $table = $export((int)$this->manager->id);
        $this->assertSame(
            ['Zelia Organizadora', 'Maria Gestora', 'Tiago Tutor', 'Ana Aluna', 'Bruno Aluno'],
            array_column($table['rows'], 0)
        );
        $this->assertSame(get_string('attendance_kind_absent', 'googlemeet'), $table['rows'][2][$roleindex + 1]);
    }

    /**
     * In separate groups the staff rows ignore the viewer's groups: a teacher fenced to group A sees the
     * organiser (in no group) in the staff section and in the session counts, while a student of group
     * B stays hidden.
     */
    public function test_staff_rows_are_not_fenced(): void {
        global $DB;
        $this->build(SEPARATEGROUPS);
        $gen = $this->getDataGenerator();
        $groupa = $gen->create_group(['courseid' => $this->course->id]);
        $groupb = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $this->tutor->id]);
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $this->students['ana']->id]);
        $gen->create_group_member(['groupid' => $groupb->id, 'userid' => $this->students['bruno']->id]);
        $this->attend($this->eventid, $this->organiser, $this->start, 3000);
        $this->attend($this->eventid, $this->students['ana'], $this->start, 3000);
        $this->attend($this->eventid, $this->students['bruno'], $this->start, 3000);
        $DB->insert_record('googlemeet_attendance_sync', (object)['googlemeetid' => $this->googlemeet->id,
            'eventid' => $this->eventid, 'status' => service::STATUS_DONE, 'participants' => 3, 'matched' => 3,
            'timemodified' => time()]);
        $tutorid = (int)$this->tutor->id;

        $this->assertNotNull(report::fenced_userids($this->googlemeet, $tutorid), 'The tutor is not fenced.');
        $this->assertSame(
            [(int)$this->students['ana']->id],
            array_column(report::session_rows($this->googlemeet, $this->eventid, null, $tutorid), 'userid')
        );
        $this->assertSame(
            [(int)$this->organiser->id],
            array_column(report::staff_rows($this->googlemeet, $this->eventid, $tutorid), 'userid')
        );
        $session = report::sessions($this->googlemeet, time(), $tutorid)[$this->eventid];
        $this->assertSame([2, 2], [$session->matched, $session->participants]);
    }

    /**
     * The page shows the staff section to every viewer of the report, the absent staff and the summary
     * only to a holder of viewstaffattendance.
     */
    public function test_page_follows_viewstaffattendance(): void {
        global $DB;
        $this->build();
        $this->attend($this->eventid, $this->organiser, $this->start, 3000);
        $DB->insert_record('googlemeet_attendance_sync', (object)['googlemeetid' => $this->googlemeet->id,
            'eventid' => $this->eventid, 'status' => service::STATUS_DONE, 'timemodified' => time()]);

        $this->setUser($this->tutor);
        $html = $this->run_page(['session' => $this->eventid]);
        $this->assertStringContainsString('googlemeet-attendance-staff', $html);
        $this->assertStringContainsString('Zelia Organizadora', $html);
        $this->assertStringNotContainsString('Maria Gestora', $html);
        $html = $this->run_page([]);
        $this->assertStringNotContainsString('googlemeet-attendance-staffsummary', $html);

        // Control: the manager is shown the absent staff and the summary.
        $this->setUser($this->manager);
        $html = $this->run_page(['session' => $this->eventid]);
        $this->assertStringContainsString('Maria Gestora', $html);
        $this->assertStringContainsString('Tiago Tutor', $html);
        $html = $this->run_page([]);
        $this->assertStringContainsString('googlemeet-attendance-staffsummary', $html);
        $this->assertStringContainsString(
            get_string('attendance_staff_attended', 'googlemeet', (object)['attended' => 1, 'held' => 1]),
            $html
        );
    }

    /**
     * The capability is a module read for editing teachers and managers, with the personal-data risk and a name.
     */
    public function test_viewstaffattendance_definition(): void {
        global $CFG;
        $capabilities = [];
        include($CFG->dirroot . '/mod/googlemeet/db/access.php');
        $cap = $capabilities['mod/googlemeet:viewstaffattendance'] ?? null;
        $this->assertNotNull($cap, 'mod/googlemeet:viewstaffattendance is not declared.');
        $this->assertSame('read', $cap['captype']);
        $this->assertSame(CONTEXT_MODULE, $cap['contextlevel']);
        $this->assertSame(RISK_PERSONAL, $cap['riskbitmask']);
        $this->assertSame(['editingteacher' => CAP_ALLOW, 'manager' => CAP_ALLOW], $cap['archetypes']);
        $this->assertTrue(get_string_manager()->string_exists('googlemeet:viewstaffattendance', 'mod_googlemeet'));
    }

    /**
     * A staff member's attendance is their personal data: the privacy provider exports it for them.
     */
    public function test_privacy_exports_staff_attendance(): void {
        $this->build();
        $this->attend($this->eventid, $this->organiser, $this->start, 3000);
        $context = \context_module::instance($this->cm->id);

        $contextlist = \mod_googlemeet\privacy\provider::get_contexts_for_userid((int)$this->organiser->id);
        $this->assertContains((int)$context->id, array_map('intval', $contextlist->get_contextids()));
        $approved = new approved_contextlist($this->organiser, 'mod_googlemeet', [$context->id]);
        \mod_googlemeet\privacy\provider::export_user_data($approved);
        $data = writer::with_context($context)->get_data([get_string('privacy:attendance', 'googlemeet')]);
        $this->assertCount(1, $data->sessions);
    }
}
