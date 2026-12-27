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

use mod_googlemeet\local\practice_attempts;
use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\facts;
use mod_googlemeet\local\participation\table;
use mod_googlemeet\local\report_builder;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');

/**
 * Tests for the group fence of the teacher viewing report.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_googlemeet\local\report_builder::class)]
#[CoversClass(practice_attempts::class)]
#[CoversClass(\mod_googlemeet\output\recordings_list::class)]
final class report_group_scope_test extends \advanced_testcase {
    use offline_issuer;

    /**
     * Create a course with an activity, two groups of one student each and one student in no group.
     *
     * The activity does not support group mode, so the mode is set on the course only, as in production.
     *
     * @param int $coursemode Group mode of the course.
     * @param int $force Whether the course forces its group mode.
     * @return array [course, cm, googlemeet, context, groupA, groupB, studentA, studentB, studentNone]
     */
    private function setup_site(int $coursemode, int $force = 0): array {
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['groupmode' => $coursemode, 'groupmodeforce' => $force]);
        $googlemeet = $gen->create_module('googlemeet', [
            'course' => $course->id,
            'url' => 'https://meet.google.com/abc-defg-hij',
        ]);
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $groupa = $gen->create_group(['courseid' => $course->id]);
        $groupb = $gen->create_group(['courseid' => $course->id]);
        $studenta = $gen->create_and_enrol($course, 'student');
        $studentb = $gen->create_and_enrol($course, 'student');
        $studentnone = $gen->create_and_enrol($course, 'student');
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $studenta->id]);
        $gen->create_group_member(['groupid' => $groupb->id, 'userid' => $studentb->id]);
        return [$course, $cm, $googlemeet, $context, $groupa, $groupb, $studenta, $studentb, $studentnone];
    }

    /**
     * A non-editing teacher in no group sees no student in a separate-groups activity.
     */
    public function test_teacher_without_group_sees_nobody(): void {
        $this->resetAfterTest();
        [$course, $cm, $googlemeet, $context, $groupa, $groupb] = $this->setup_site(SEPARATEGROUPS);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);

        $builder = new report_builder($googlemeet, $cm, $context);
        $this->assertSame([], $builder->get_allowed_groups($course, (int)$teacher->id));
        $this->assertSame([], $builder->get_students());
        $this->assertSame([], $builder->get_students((int)$groupa->id));
        $this->assertSame([], $this->table($googlemeet, $cm, $context)->file()['rows']);
    }

    /**
     * A teacher in group A sees only group A; asking for group B widens nothing.
     */
    public function test_teacher_in_group_sees_only_own_group(): void {
        $this->resetAfterTest();
        [$course, $cm, $googlemeet, $context, $groupa, $groupb, $studenta, $studentb] =
            $this->setup_site(SEPARATEGROUPS);
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_and_enrol($course, 'teacher');
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $teacher->id]);
        $this->setUser($teacher);

        $builder = new report_builder($googlemeet, $cm, $context);
        $this->assertSame([(int)$groupa->id], array_keys($builder->get_allowed_groups($course, (int)$teacher->id)));
        $this->assertSame([(int)$studenta->id], array_keys($builder->get_students()));
        $this->assertSame([(int)$studenta->id], array_keys($builder->get_students((int)$groupa->id)));
        $this->assertSame([], $builder->get_students((int)$groupb->id));
        $this->assertSame([(int)$studenta->id], array_keys($this->table($googlemeet, $cm, $context)->rows()));
    }

    /**
     * A course in separate groups (not forced) fences the report although the activity's own mode is 0.
     */
    public function test_unforced_course_mode_fences_activity_without_mode(): void {
        $this->resetAfterTest();
        [$course, $cm, $googlemeet, $context, $groupa, $groupb, $studenta] = $this->setup_site(SEPARATEGROUPS, 0);
        $this->assertEquals(0, $cm->groupmode);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);

        $builder = new report_builder($googlemeet, $cm, $context);
        $this->assertSame([], $builder->get_allowed_groups($course, (int)$teacher->id));
        $this->assertSame([], $builder->get_students());

        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $teacher->id]);
        $this->assertSame([(int)$studenta->id], array_keys($builder->get_students()));
        $this->assertSame([], $builder->get_students((int)$groupb->id));
    }

    /**
     * A forced course group mode is fenced too.
     */
    public function test_forced_course_mode_fences(): void {
        $this->resetAfterTest();
        [$course, $cm, $googlemeet, $context] = $this->setup_site(SEPARATEGROUPS, 1);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);

        $builder = new report_builder($googlemeet, $cm, $context);
        $this->assertSame([], $builder->get_students());
    }

    /**
     * Control: no group mode at all leaves the report unrestricted for a non-editing teacher.
     */
    public function test_no_group_mode_is_unrestricted(): void {
        $this->resetAfterTest();
        [$course, $cm, $googlemeet, $context] = $this->setup_site(NOGROUPS);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);

        $builder = new report_builder($googlemeet, $cm, $context);
        $this->assertCount(3, $builder->get_students());
    }

    /**
     * The report lists the students the restrictions of the activity let in, on the page, in the export and for
     * whoever is fenced to groups. What the others did here is kept, and is back with their access.
     */
    public function test_students_kept_out_by_a_restriction(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $googlemeet, $context, $groupa, $groupb, $studenta, $studentb, $studentnone] =
            $this->setup_site(SEPARATEGROUPS);
        $gen = $this->getDataGenerator();
        $recording = $gen->get_plugin_generator('mod_googlemeet')->create_recording(['googlemeetid' => $googlemeet->id]);
        $DB->insert_record('googlemeet_recording_progress', (object)['recordingid' => $recording->id,
            'userid' => $studentb->id, 'watchedseconds' => 600, 'completed' => 1, 'timecreated' => 1, 'timemodified' => 1]);
        $editing = $gen->create_and_enrol($course, 'editingteacher');
        $both = $gen->create_and_enrol($course, 'teacher');
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $both->id]);
        $gen->create_group_member(['groupid' => $groupb->id, 'userid' => $both->id]);
        $restrict = function (?int $groupid) use ($DB, $cm, $course): void {
            $condition = (object)['type' => 'group', 'id' => $groupid];
            $availability = $groupid ? json_encode(\core_availability\tree::get_root_json([$condition])) : null;
            $DB->set_field('course_modules', 'availability', $availability, ['id' => $cm->id]);
            rebuild_course_cache($course->id, true);
        };
        $listed = function (string $group = '') use ($googlemeet, $cm, $context): array {
            return array_keys($this->table($googlemeet, $cm, $context, ['group' => $group])->matching());
        };
        $watched = fn(): int => array_sum(array_map(
            static fn(\stdClass $row): int => $row->figures->recordings,
            $this->table($googlemeet, $cm, $context)->rows()
        ));

        $this->setUser($editing);
        $this->assertEqualsCanonicalizing([(int)$studenta->id, (int)$studentb->id, (int)$studentnone->id], $listed());

        $restrict((int)$groupa->id);
        $this->assertSame([(int)$studenta->id], $listed());
        $this->assertSame([(int)$studenta->id], $listed((string)$groupb->id), 'A group with nobody left is no filter.');
        $this->assertSame(0, $watched());
        $this->assertCount(1, $this->table($googlemeet, $cm, $context)->file()['rows']);

        // The counts beside each recording, for a teacher of both groups.
        $this->setUser($both);
        $this->assertSame([(int)$studenta->id], (new report_builder($googlemeet, $cm, $context))->get_fenced_student_ids());

        $this->setUser($editing);
        $restrict((int)$groupb->id);
        $this->assertSame([(int)$studentb->id], $listed());
        $this->assertSame(1, $watched());
    }

    /**
     * Question statistics and the counts beside each recording describe the same students as the
     * report's rows: a teacher fenced to group A reads nothing of group B, on any page.
     */
    public function test_question_statistics_follow_the_fence(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->configure_offline_issuer();
        [$course, $cm, $googlemeet, $context, $groupa, $groupb, $studenta, $studentb] = $this->setup_site(SEPARATEGROUPS);
        $gen = $this->getDataGenerator();
        $plugingen = $gen->get_plugin_generator('mod_googlemeet');
        $recording = $plugingen->create_recording(['googlemeetid' => $googlemeet->id]);
        $question = $plugingen->create_practice_question(
            ['recordingid' => $recording->id, 'stem' => 'Q', 'options' => 'A,B,C,D', 'correct' => 1]
        );
        $record = fn($user) => practice_attempts::record($googlemeet->id, $recording->id, $question->id, (int)$user->id, false);
        $record($studenta);
        $record($studentb);
        $record($studentb);
        foreach ([$studenta, $studentb] as $student) {
            $DB->insert_record('googlemeet_recording_progress', (object)['recordingid' => $recording->id,
                'userid' => $student->id, 'watchedseconds' => 600, 'completed' => 1, 'timecreated' => 1, 'timemodified' => 1]);
        }

        $fenced = $gen->create_and_enrol($course, 'teacher');
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $fenced->id]);
        assign_capability('mod/googlemeet:managequestions', CAP_ALLOW, $this->role_id('teacher'), $context);
        assign_capability('mod/googlemeet:editrecording', CAP_ALLOW, $this->role_id('teacher'), $context);
        $groupless = $gen->create_and_enrol($course, 'teacher');
        $editing = $gen->create_and_enrol($course, 'editingteacher');

        // What each question of the page was answered: answers, wrong ones and students.
        $attempts = fn(string $group = ''): array => array_values(array_map(
            static fn(\stdClass $row): array => [$row->answers, $row->wrong, $row->students],
            $this->table($googlemeet, $cm, $context, ['tab' => 'questions', 'group' => $group])->rows()
        ));
        $counts = function () use ($googlemeet, $cm, $context, $recording): array {
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $cm->id]);
            $PAGE->set_cm($cm);
            $GLOBALS['PAGE'] = $PAGE;
            ob_start();
            output\recording_hub::print_recording_hub($googlemeet, $cm, $context, $recording);
            $hub = ob_get_clean();
            ob_start();
            output\recordings_list::print_recordings($googlemeet, $cm, $context);
            $list = ob_get_clean();
            return [$hub, $list];
        };
        $label = fn(int $n, int $users) => s(get_string(
            'question_practice_stats',
            'googlemeet',
            (object)['pct' => 0, 'attempts' => $n, 'users' => $users]
        ));

        $this->setUser($fenced);
        $this->assertSame([[1, 1, 1]], $attempts());
        $this->assertSame([[1, 1, 1]], $attempts((string)$groupb->id), 'Asking for the other group widens nothing.');
        [$hub, $list] = $counts();
        $this->assertStringContainsString($label(1, 1), $hub);
        $this->assertStringContainsString(get_string('list_teacherstats_opened_one', 'googlemeet', 1), $list);

        $this->setUser($groupless);
        $this->assertSame([], $attempts());
        [$hub, $list] = $counts();
        $this->assertStringNotContainsString($label(3, 2), $hub);
        $this->assertStringContainsString(get_string('list_teacherstats_none', 'googlemeet'), $list);

        // Control: a teacher with every group reads them all, or one group's when it is chosen.
        $this->setUser($editing);
        $this->assertSame([[3, 3, 2]], $attempts());
        $this->assertSame([[2, 2, 1]], $attempts((string)$groupb->id));
        [$hub, $list] = $counts();
        $this->assertStringContainsString($label(3, 2), $hub);
        $this->assertStringContainsString(get_string('list_teacherstats_opened', 'googlemeet', 2), $list);
    }

    /**
     * A table of the participation page, as the current user reads it.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $cm Course-module.
     * @param \context_module $context Context of the activity.
     * @param array $params Request parameters.
     * @return table
     */
    private function table(\stdClass $googlemeet, \stdClass $cm, \context_module $context, array $params = []): table {
        return table::of(new facts($googlemeet, $cm, $context), new criteria($params));
    }

    /**
     * Id of a role.
     *
     * @param string $shortname Role short name.
     * @return int
     */
    private function role_id(string $shortname): int {
        global $DB;
        return (int)$DB->get_field('role', 'id', ['shortname' => $shortname], MUST_EXIST);
    }
}
