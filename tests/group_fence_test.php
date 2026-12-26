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

use core_external\external_api;
use mod_googlemeet\local\group_fence;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/group_activity.php');

/**
 * Who the group of an activity lets in, and what the others see of it.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(group_fence::class)]
#[CoversClass(hook_callbacks::class)]
#[CoversFunction('googlemeet_cm_info_dynamic')]
#[CoversFunction('googlemeet_get_coursemodule_info')]
final class group_fence_test extends \advanced_testcase {
    use group_activity;

    /**
     * The activity of the group Morning.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->build_group_activity(['intro' => 'Bring the notes of Ana', 'introformat' => FORMAT_HTML, 'showdescription' => 1]);
    }

    /**
     * Whether the site has access restrictions or not, only the group enters, and who sees all groups.
     *
     * @param int $restrictions Site setting.
     */
    #[DataProvider('restrictions')]
    public function test_only_the_group_enters(int $restrictions): void {
        set_config('enableavailability', $restrictions);
        // Core lets this teacher past every restriction: what keeps them out is the plugin.
        foreach (['moodle/course:ignoreavailabilityrestrictions', 'mod/googlemeet:view'] as $capability) {
            $this->assertTrue(has_capability($capability, $this->context, $this->people['otherteacher']));
        }
        $this->assertSame(['editing', 'student', 'teacher'], $this->who_enters());

        // Control: for everybody, everybody enters.
        $this->store(['groupid' => 0]);
        $this->assertSame(['editing', 'otherstudent', 'otherteacher', 'student', 'teacher'], $this->who_enters());
    }

    /**
     * Values of enableavailability.
     *
     * @return array[]
     */
    public static function restrictions(): array {
        return ['on' => [1], 'off' => [0]];
    }

    /**
     * Pages and services stop whoever the group leaves out, at their first line.
     */
    public function test_the_doors_are_closed(): void {
        $call = function (string $key): array {
            get_fast_modinfo(0, 0, true);
            $this->setUser($this->people[$key]);
            $_POST['sesskey'] = sesskey();
            return external_api::call_external_function('mod_googlemeet_log_room_entered', ['coursemoduleid' => $this->cm->id]);
        };
        foreach (['otherstudent', 'otherteacher'] as $key) {
            $result = $call($key);
            $this->assertTrue($result['error'], $key);
            $this->assertSame('requireloginerror', $result['exception']->errorcode, $key);
            try {
                require_login($this->course, false, get_coursemodule_from_id('googlemeet', $this->cm->id), false, true);
                $this->fail("The page let $key in.");
            } catch (\require_login_exception $e) {
                $this->assertStringNotContainsString('Bring the notes', $e->getMessage());
            }
        }
        $this->assertFalse($call('student')['error']);
        $this->assertFalse($call('teacher')['error']);
    }

    /**
     * The course page keeps the activity from the students of other groups; their teachers read its name and no more.
     */
    public function test_what_the_course_page_shows(): void {
        $student = $this->cm_for('otherstudent');
        $this->assertFalse($student->is_visible_on_course_page());
        $teacher = $this->cm_for('otherteacher');
        $this->assertFalse($teacher->uservisible);
        $this->assertSame('', $teacher->content);
        // Control: the group reads the description there.
        $this->assertTrue($this->cm_for('student')->is_visible_on_course_page());
        $this->assertStringContainsString('Bring the notes', $this->cm_for('student')->content);
    }

    /**
     * The page core draws for a refusal shows the description of any activity: to who is of another group it says why.
     */
    public function test_the_page_of_a_refusal(): void {
        $described = function (string $key, string $pagetype = 'mod-googlemeet-restricted'): string {
            global $PAGE;
            $cm = $this->cm_for($key);
            $this->setUser($this->people[$key]);
            $PAGE = new \moodle_page();
            $PAGE->set_url('/');
            $PAGE->set_context($this->context);
            $PAGE->set_pagetype($pagetype);
            $PAGE->set_cm($cm);
            $renderer = $PAGE->get_renderer('core');
            \core\di::get(\core\hook\manager::class)->dispatch(new \core\hook\output\before_http_headers($renderer));
            $description = new \ReflectionProperty(\core\output\activity_header::class, 'description');
            return (string)$description->getValue($PAGE->activityheader);
        };
        $this->assertSame(get_string('group_other', 'googlemeet'), $described('otherteacher'));
        // Controls: core's own page for who is in the group and waits for something else, and any other page.
        $this->assertStringContainsString('Bring the notes', $described('student'));
        $this->assertStringContainsString('Bring the notes', $described('otherteacher', 'mod-googlemeet-view'));
        groups_delete_group($this->groups['morning']);
        $this->assertSame(get_string('group_other', 'googlemeet'), $described('teacher'));
        $this->store(['groupid' => 0]);
        $this->assertStringContainsString('Bring the notes', $described('otherteacher'));
    }

    /**
     * It never opens what core closed.
     */
    public function test_a_hidden_activity_stays_hidden(): void {
        set_coursemodule_visible($this->cm->id, 0);
        $this->assertSame(['editing', 'teacher'], $this->who_enters());
    }

    /**
     * A row in the group is no way in for somebody whose place in the course is suspended, in a course guests may visit.
     */
    public function test_a_suspended_member(): void {
        global $DB;
        $student = $this->people['student'];
        $guest = enrol_get_plugin('guest');
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        $guest->update_status($instance, ENROL_INSTANCE_ENABLED);
        $manual = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($manual, $student->id, ENROL_USER_SUSPENDED);

        $this->assertTrue(groups_is_member($this->groups['morning']->id, $student->id));
        $this->assertTrue(has_capability('mod/googlemeet:view', $this->context, $student));
        // Core tells who may visit only for the current user.
        $this->setUser($student);
        $this->assertTrue(can_access_course($this->course, null, '', true));
        $this->assertFalse($this->cm_for('student')->uservisible);
        $this->assertFalse(group_fence::allows((int)$this->groups['morning']->id, $this->context, (int)$student->id));

        enrol_get_plugin('manual')->update_user_enrol($manual, $student->id, ENROL_USER_ACTIVE);
        $this->assertTrue($this->cm_for('student')->uservisible);
        $this->assertTrue(group_fence::allows((int)$this->groups['morning']->id, $this->context, (int)$student->id));
    }

    /**
     * The access follows the group: who joins comes in, who leaves is out.
     */
    public function test_the_group_changes(): void {
        $this->leave('student');
        groups_add_member($this->groups['morning']->id, $this->people['otherstudent']->id);
        $this->assertSame(['editing', 'otherstudent', 'teacher'], $this->who_enters());
    }

    /**
     * Once the group is gone, or was lost in a restore, only who sees all groups enters.
     */
    public function test_a_group_that_is_gone(): void {
        global $DB;
        $this->assertFalse(group_fence::is_closed($this->googlemeet));
        groups_delete_group($this->groups['morning']);
        $this->assertTrue(group_fence::is_closed($this->googlemeet));
        $this->assertSame(['editing'], $this->who_enters());

        $this->store(['groupid' => group_fence::LOST]);
        $this->assertTrue(group_fence::is_closed($this->googlemeet));
        $this->assertSame(['editing'], $this->who_enters());

        // The group of another course is none of this one, whoever is in it.
        $elsewhere = $this->getDataGenerator()->create_group(['courseid' => $this->getDataGenerator()->create_course()->id]);
        $DB->insert_record('groups_members', (object)['groupid' => $elsewhere->id,
            'userid' => $this->people['student']->id, 'timeadded' => time()]);
        $this->store(['groupid' => $elsewhere->id]);
        $this->assertTrue(group_fence::is_closed($this->googlemeet));
        $this->assertSame(['editing'], $this->who_enters());
        $this->assertSame([], group_fence::only_members($this->googlemeet, $this->people_by_id()));

        $this->store(['groupid' => 0]);
        $this->assertFalse(group_fence::is_closed($this->googlemeet));
    }

    /**
     * The people of the test as a list of users.
     *
     * @return \stdClass[]
     */
    private function people_by_id(): array {
        return array_column($this->people, null, 'id');
    }

    /**
     * A member of a group whose members nobody sees enters, although core keeps a list of their groups without it. Its name
     * is told only to who may see such groups.
     */
    public function test_a_group_with_hidden_members(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $DB->set_field('groups', 'visibility', GROUPS_VISIBILITY_NONE, ['id' => $this->groups['morning']->id]);
        \core_group\visibility::update_hiddengroups_cache($this->course->id);
        $this->setUser($this->people['student']);
        $this->assertArrayNotHasKey(
            $this->groups['morning']->id,
            array_flip(groups_get_user_groups($this->course->id, $this->people['student']->id)[0])
        );
        $this->assertTrue($this->cm_for('student')->uservisible);
        $this->assertSame('', group_fence::name($this->googlemeet, $this->context));
        $this->setUser($this->people['editing']);
        $this->assertSame('Morning', group_fence::name($this->googlemeet, $this->context));

        $this->setUser($this->people['student']);
        $DB->set_field('groups', 'visibility', GROUPS_VISIBILITY_OWN, ['id' => $this->groups['morning']->id]);
        $this->assertSame('Morning', group_fence::name($this->googlemeet, $this->context));
        $this->setUser($gen->create_and_enrol($this->course, 'student'));
        $this->assertSame('', group_fence::name($this->googlemeet, $this->context));
        $this->setUser($this->people['editing']);
        $this->store(['groupid' => 0]);
        $this->assertSame('', group_fence::name($this->googlemeet, $this->context));
    }

    /**
     * The page says for which group it is, or that the group is gone.
     */
    public function test_the_page_names_the_group(): void {
        $this->setUser($this->people['editing']);
        $line = fn(): string => local\view_page::group_line($this->stored(), $this->context);
        $this->assertStringContainsString('For the group Morning', $line());
        $this->store(['groupid' => 0]);
        $this->assertSame('', $line());
        $this->store(['groupid' => group_fence::LOST]);
        $this->assertStringContainsString(get_string('group_closed', 'googlemeet'), $line());
    }

    /**
     * Nobody is nobody: neither the guest, nor a missing user, taken for whoever is logged in.
     */
    public function test_nobody_is_not_the_current_user(): void {
        $groupid = (int)$this->groups['morning']->id;
        $this->setUser($this->people['student']);
        $this->assertTrue(group_fence::allows($groupid, $this->context, (int)$this->people['student']->id));
        $this->assertFalse(group_fence::allows($groupid, $this->context, 0));
        $this->assertFalse(group_fence::allows($groupid, $this->context, (int)guest_user()->id));
        $this->assertTrue(group_fence::allows(0, $this->context, 0));
    }

    /**
     * Who takes part is another question: the members and the organiser, not everybody who may enter.
     */
    public function test_who_takes_part(): void {
        $people = $this->people_by_id();
        $keys = fn(array $users): array => array_values(array_map(static fn(\stdClass $user): string => $user->firstname, $users));
        $this->assertSame(['student', 'teacher'], $keys(group_fence::only_members($this->googlemeet, $people)));
        $this->store(['creatoruserid' => $this->people['editing']->id]);
        $this->assertSame(['student', 'teacher', 'editing'], $keys(group_fence::only_members($this->googlemeet, $people)));
        // An organiser who may not enter is expected no more than anybody else.
        $this->store(['creatoruserid' => $this->people['otherteacher']->id]);
        $this->assertSame(['student', 'teacher'], $keys(group_fence::only_members($this->googlemeet, $people)));
        $this->store(['groupid' => 0]);
        $this->assertSame($people, group_fence::only_members($this->googlemeet, $people));
    }

    /**
     * A course page asks once for the groups of its reader, however many activities have one.
     */
    public function test_a_course_page_reads_the_groups_once(): void {
        global $DB;
        $read = function (): int {
            global $DB;
            get_fast_modinfo(0, 0, true);
            $modinfo = get_fast_modinfo($this->course->id, $this->people['student']->id);
            // What core reads for the first activity of a page is read by this one.
            $modinfo->get_cm($this->cm->id)->uservisible;
            $before = $DB->perf_get_reads();
            foreach ($modinfo->get_instances_of('googlemeet') as $cm) {
                $this->assertTrue($cm->uservisible);
            }
            return $DB->perf_get_reads() - $before;
        };
        $this->setUser($this->people['student']);
        $before = $read();
        $this->setAdminUser();
        for ($i = 0; $i < 4; $i++) {
            $this->add_activity(['groupid' => $this->groups['morning']->id]);
        }
        $this->setUser($this->people['student']);
        $this->assertSame($before, $read());
    }

    /**
     * A course cache made before the activity had a group does not open it.
     */
    public function test_a_cache_without_the_group(): void {
        $property = new \ReflectionProperty(\cm_info::class, 'customdata');
        $state = new \ReflectionProperty(\cm_info::class, 'state');
        $basic = (new \ReflectionClassConstant(\cm_info::class, 'STATE_BASIC'))->getValue();
        foreach (['otherteacher' => false, 'teacher' => true] as $key => $enters) {
            $cm = $this->cm_for($key);
            $property->setValue($cm, []);
            $state->setValue($cm, $basic);
            $this->assertSame($enters, $cm->uservisible, $key);
        }
    }
}
