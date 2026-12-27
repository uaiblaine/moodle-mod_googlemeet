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

use mod_googlemeet\event\participation_downloaded;
use mod_googlemeet\local\participation\access;
use mod_googlemeet\local\participation\column_choice;
use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\page_url;
use mod_googlemeet\output\participation_student_page;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/participation_fixture.php');

/**
 * participation.php as a request opens it: who enters, what they are shown, what is stored, and the old addresses.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(access::class)]
#[CoversClass(column_choice::class)]
#[CoversClass(criteria::class)]
#[CoversClass(page_url::class)]
#[CoversClass(participation_downloaded::class)]
#[CoversClass(participation_student_page::class)]
final class participation_page_test extends \advanced_testcase {
    use participation_fixture;

    /** @var \stdClass Editing teacher. */
    private \stdClass $teacher;

    /** @var \stdClass Student of group A. */
    private \stdClass $ana;

    /** @var \stdClass Student of group B. */
    private \stdClass $bia;

    /** @var \stdClass Non-editing teacher of group A. */
    private \stdClass $tutor;

    /** @var int A class read. */
    private int $session;

    /**
     * An activity in a course of separate groups, with a class read.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->create_activity(['groupmode' => SEPARATEGROUPS]);
        $this->teacher = $this->enrol('Tea Cher', 'editingteacher');
        $this->tutor = $this->enrol('Tito Tutor', 'teacher');
        $this->ana = $this->enrol('Ana Alves');
        $this->bia = $this->enrol('Bia Braga');
        foreach ([[$this->ana, $this->tutor], [$this->bia]] as $members) {
            $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
            foreach ($members as $member) {
                groups_add_member($group->id, $member->id);
            }
        }
        $this->session = $this->session(3);
        $this->attend($this->session, (int)$this->ana->id);
        $this->attend($this->session, (int)$this->teacher->id);
        $this->watch($this->recording($this->session, ['name' => 'Rivers']), (int)$this->bia->id);
    }

    /**
     * Why a script refuses the current user.
     *
     * @param string $script Script.
     * @param array $get Query parameters besides the id.
     * @return string Error code, '' when it answers.
     */
    private function refusal(string $script, array $get = []): string {
        try {
            $this->open($script, $get);
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
        return '';
    }

    /**
     * A student reads nobody's participation, their own included.
     */
    public function test_a_student_is_refused(): void {
        $this->setUser($this->ana);
        foreach ([[], ['student' => $this->ana->id], ['tab' => 'classes'], ['download' => 'csv']] as $get) {
            $this->assertSame('nopermissions', $this->refusal('participation.php', $get), json_encode($get));
        }
        $this->assertSame('nopermissions', $this->refusal('attendance.php', ['session' => $this->session]));
        $this->setUser($this->teacher);
        $this->assertSame('', $this->refusal('participation.php'));
        $this->assertSame('', $this->refusal('attendance.php', ['session' => $this->session]));
    }

    /**
     * A teacher whose enrolment is suspended still holds the role, and a course open to guests lets them past its door.
     */
    public function test_a_teacher_who_left_is_refused(): void {
        global $DB;
        $guest = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        enrol_get_plugin('guest')->update_status($guest, ENROL_INSTANCE_ENABLED);
        $suspend = fn(int $status) => $DB->set_field('user_enrolments', 'status', $status, ['userid' => $this->teacher->id]);
        $scripts = ['participation.php' => [], 'attendance.php' => ['session' => $this->session]];
        $this->setUser($this->teacher);
        $suspend(ENROL_USER_SUSPENDED);
        $this->assertTrue(has_capability('mod/googlemeet:viewreports', $this->context));
        $this->assertTrue(can_access_course($this->course, null, '', true));
        foreach ($scripts as $script => $get) {
            $this->assertSame('requireloginerror', $this->refusal($script, $get), $script);
        }
        $suspend(ENROL_USER_ACTIVE);
        foreach ($scripts as $script => $get) {
            $this->assertSame('', $this->refusal($script, $get), $script);
        }
    }

    /**
     * The staff tab is for whoever may see the attendance of the staff, and is not offered to the others.
     */
    public function test_the_staff_tab(): void {
        $link = 'tab=staff';
        $this->setUser($this->teacher);
        $this->assertStringContainsString($link, $this->open('participation.php'));
        $this->assertStringContainsString('Tito Tutor', $this->open('participation.php', ['tab' => 'staff']));
        $this->setUser($this->tutor);
        $this->assertStringNotContainsString($link, $this->open('participation.php'));
        $this->assertSame('nopermissions', $this->refusal('participation.php', ['tab' => 'staff']));
    }

    /**
     * The page of a student is of one the viewer is listed. Another group, a teacher and nobody are the same answer.
     */
    public function test_the_page_of_a_student(): void {
        $this->setUser($this->tutor);
        $html = $this->open('participation.php', ['student' => $this->ana->id]);
        $this->assertStringContainsString('Ana Alves', $html);
        $this->assertStringContainsString(get_string('attendance_kind_present', 'googlemeet'), $html);
        $this->assertStringContainsString('Rivers', $html);
        foreach ([$this->bia->id, $this->teacher->id, 999999] as $id) {
            $this->assertSame('invaliduser', $this->refusal('participation.php', ['student' => $id]));
        }
        $this->setUser($this->teacher);
        $html = $this->open('participation.php', ['student' => $this->bia->id, 'attention' => 'neverlive']);
        $this->assertStringContainsString(get_string('attendance_kind_absent', 'googlemeet'), $html);
        $this->assertStringContainsString(get_string('recording_progress_completed', 'googlemeet'), $html);
        // The way back keeps the list as it was.
        $this->assertStringContainsString('participation.php?id=' . $this->cm->id . '&amp;attention=neverlive"', $html);
    }

    /**
     * The name of a student is text in the whole page, the trail above it included.
     */
    public function test_the_name_of_a_student_is_text(): void {
        global $DB, $PAGE;
        $DB->set_field('user', 'firstname', 'R&D <b>Ana</b>', ['id' => $this->ana->id]);
        $this->setUser($this->teacher);
        foreach ([['student' => $this->ana->id], []] as $get) {
            $html = $this->open('participation.php', $get);
            $this->assertStringNotContainsString('<b>Ana', $html);
            $this->assertStringNotContainsString('&amp;amp;', $html);
            $this->assertStringContainsString('R&amp;D &lt;b&gt;Ana&lt;/b&gt; Alves', $html);
        }
        // The layout of a test draws no trail. Core's template of it prints the text of its last item as it is.
        $this->open('participation.php', ['student' => $this->ana->id]);
        $trail = $PAGE->navbar->get_items();
        $this->assertSame('R&amp;D &lt;b&gt;Ana&lt;/b&gt; Alves', end($trail)->text);
    }

    /**
     * The columns are stored by a post with the session key, and only the ones the reader has.
     */
    public function test_storing_the_columns(): void {
        $this->setUser($this->teacher);
        $post = ['action' => 'columns', 'tab' => 'students', 'columns' => ['live', 'email', 'unmatched', 'x']];
        // An address stores nothing.
        $this->assertFalse($this->redirects('participation.php', $post));
        $this->assertNull(column_choice::get('students'));
        try {
            $this->open('participation.php', [], $post + ['sesskey' => 'wrong']);
            $this->fail('A post without the session key was taken.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsesskey', $e->errorcode);
        }
        $this->assertNull(column_choice::get('students'));

        $this->assertTrue($this->redirects('participation.php', [], $post));
        $this->assertSame(['live', 'email'], column_choice::get('students'));
        $this->assertTrue($this->redirects('participation.php', [], ['action' => 'columns', 'tab' => 'students']));
        $this->assertSame([], column_choice::get('students'));
        $this->assertTrue($this->redirects('participation.php', [], $post + ['reset' => 1]));
        $this->assertNull(column_choice::get('students'));
    }

    /**
     * Each download is in the log: which table, in which format and how many rows.
     */
    public function test_a_download_is_logged(): void {
        $this->setUser($this->tutor);
        $sink = $this->redirectEvents();
        $this->open('participation.php');
        $logged = static fn(): array => array_values(array_filter(
            $sink->get_events(),
            static fn($event): bool => $event instanceof participation_downloaded
        ));
        $this->assertSame([], $logged());
        try {
            // A format nobody has: the page of a real one ends the process.
            $this->open('participation.php', ['tab' => 'students', 'download' => 'nothing']);
            $this->fail('There is no such format.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('dataformat', $e->getMessage());
        }
        [$event] = $logged();
        $this->assertSame(['tab' => 'students', 'format' => 'nothing', 'rows' => 1], $event->other);
        $this->assertSame((int)$this->tutor->id, (int)$event->userid);
        $this->assertStringContainsString('downloaded 1 rows', $event->get_description());
        $this->assertStringContainsString('tab=students', $event->get_url()->out(false));
        $this->assertEventContextNotUsed($event);
    }

    /**
     * The notices of the attendance are above the classes: here, that this activity does not read it.
     */
    public function test_the_notices_of_the_attendance(): void {
        global $DB;
        $this->setUser($this->teacher);
        $text = 'course/modedit.php?update=' . $this->cm->id;
        $this->assertStringNotContainsString($text . '&amp;return=1', $this->open('participation.php', ['tab' => 'classes']));
        $DB->set_field('googlemeet', 'attendanceenabled', 0, ['id' => $this->googlemeet->id]);
        $this->assertStringContainsString($text . '&amp;return=1', $this->open('participation.php', ['tab' => 'classes']));
        $this->assertStringNotContainsString($text . '&amp;return=1', $this->open('participation.php'));
    }

    /**
     * The two old reports lead here, with what their addresses asked.
     */
    public function test_the_old_addresses(): void {
        $this->setUser($this->teacher);
        $this->assertTrue($this->redirects('report.php', ['group' => 5, 'inactive' => 1]));
        $url = static fn(...$args): string => page_url::of_old_report(...$args)->out(false);
        $page = 'https://www.example.com/moodle/mod/googlemeet/participation.php?id=' . $this->cm->id;
        $this->assertSame($page, $url($this->cm, 0, false, ''));
        $this->assertSame($page . '&group=5&attention=inactive&download=csv', $url($this->cm, 5, true, 'csv'));

        $this->assertTrue($this->redirects('attendance.php'));
        $this->assertTrue($this->redirects('attendance.php', ['session' => 999999]));
        $coming = $this->session(-1);
        $this->assertTrue($this->redirects('attendance.php', ['session' => $coming]), 'Nobody is absent from a class to come.');
        $this->assertFalse($this->redirects('attendance.php', ['session' => $this->session]));
    }

    /**
     * An address says the same whatever the order of its parameters, and any change goes back to the first page.
     */
    public function test_addresses(): void {
        $criteria = new criteria(['tab' => 'classes', 'reading' => 'done', 'q' => ' rivers ', 'order' => 'came-desc', 'page' => 2]);
        $params = $criteria->params();
        $this->assertSame($params, (new criteria($params))->params());
        $this->assertEquals(
            ['tab' => 'classes', 'reading' => 'done', 'q' => 'rivers', 'order' => 'came-desc', 'page' => '2'],
            $params
        );
        $this->assertEquals(
            ['tab' => 'classes', 'q' => 'rivers', 'order' => 'came-desc'],
            $criteria->params(['reading' => ''])
        );
        $odd = new criteria(['tab' => 'other', 'order' => "x'y-asc", 'view' => 'map', 'page' => -4, 'q' => str_repeat('a', 500)]);
        $this->assertSame(['students', '', 0, true], [$odd->tab, $odd->sort, $odd->page, $odd->map]);
        $this->assertSame(criteria::SEARCH_LENGTH, \core_text::strlen($odd->search));
        $this->assertFalse((new criteria(['tab' => 'classes', 'view' => 'map']))->map);
    }
}
