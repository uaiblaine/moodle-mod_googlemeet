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

namespace mod_googlemeet\local;

use core_availability\tree;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/availability/tests/fixtures/mock_condition.php');

/**
 * Who is invited to the room of an activity, with which address, and when Moodle cannot say.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_people::class)]
final class meeting_people_test extends \advanced_testcase {
    /** @var int The plugin's OAuth 2 issuer. */
    private const ISSUER = 77;

    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Organiser, an editing teacher. */
    private $organiser;

    /** @var \stdClass Another editing teacher. */
    private $teacher;

    /** @var \stdClass Student in the group. */
    private $ana;

    /** @var \stdClass Student in no group. */
    private $bia;

    /** @var \stdClass Group. */
    private $group;

    /** @var \stdClass Activity record. */
    private $googlemeet;

    /**
     * A course with an organiser, a teacher, a student in a group and a student in none.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableavailability', 1);
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['numsections' => 2]);
        $this->organiser = $this->person('organiser', 'Aaa', 'editingteacher');
        $this->teacher = $this->person('teacher', 'Zuse', 'editingteacher');
        $this->bia = $this->person('bia', 'Barros');
        $this->ana = $this->person('ana', 'Alves');
        $this->group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $this->group->id, 'userid' => $this->ana->id]);
        $this->googlemeet = $this->activity(1);
    }

    /**
     * Somebody enrolled in the course.
     *
     * @param string $name Local part of the e-mail, at example.com.
     * @param string $lastname Last name, which orders the list.
     * @param string $role Role in the course.
     * @param array $record More user fields.
     * @return \stdClass User.
     */
    private function person(string $name, string $lastname, string $role = 'student', array $record = []): \stdClass {
        return $this->getDataGenerator()->create_and_enrol(
            $this->course,
            $role,
            $record + ['email' => $name . '@example.com', 'firstname' => 'X', 'lastname' => $lastname]
        );
    }

    /**
     * An activity of the organiser.
     *
     * @param int $section Section number.
     * @param int|null $courseid Course, the one of the test by default.
     * @return \stdClass Activity record, with its course module id as cmid.
     */
    private function activity(int $section, ?int $courseid = null): \stdClass {
        global $DB;
        // The issuer is a bare id here, which the client that creates the Google event could not load.
        unset_config('issuerid', 'googlemeet');
        $module = $this->getDataGenerator()->create_module('googlemeet', [
            'course' => $courseid ?? $this->course->id,
            'section' => $section,
        ]);
        set_config('issuerid', self::ISSUER, 'googlemeet');
        $DB->update_record('googlemeet', (object)['id' => $module->id, 'creatoruserid' => $this->organiser->id,
            'creatoremail' => 'organiser@example.com']);
        $record = $DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST);
        $record->cmid = (int)$module->cmid;
        return $record;
    }

    /**
     * An activity inside a subsection of section 1.
     *
     * @return array [activity record, course module id of the subsection].
     */
    private function activity_in_subsection(): array {
        $subsection = $this->getDataGenerator()->create_module('subsection', ['course' => $this->course->id, 'section' => 1]);
        $section = get_fast_modinfo($this->course->id)
            ->get_section_info_by_component('mod_subsection', (int)$subsection->id, MUST_EXIST);
        return [$this->activity((int)$section->sectionnum), (int)$subsection->cmid];
    }

    /**
     * Write a field of a course module or section as stored, past core's own propagation.
     *
     * @param string $table course_modules or course_sections.
     * @param int $id Row id.
     * @param string $field Field.
     * @param string|int|null $value Value.
     */
    private function store(string $table, int $id, string $field, string|int|null $value): void {
        global $DB;
        $DB->set_field($table, $field, $value, ['id' => $id]);
        rebuild_course_cache($this->course->id, true);
    }

    /**
     * The restriction "in the group of the test", as JSON.
     *
     * @param string $op Operator of the root set.
     * @return string
     */
    private function in_group(string $op = tree::OP_AND): string {
        return json_encode(tree::get_root_json([(object)['type' => 'group', 'id' => (int)$this->group->id]], $op));
    }

    /**
     * Link a Google account to somebody.
     *
     * @param \stdClass $user User.
     * @param string $email Google account.
     * @param int $timecreated When.
     * @param int $issuerid Issuer.
     * @param string $token Confirmation token, '' once confirmed.
     */
    private function link(
        \stdClass $user,
        string $email,
        int $timecreated = 100,
        int $issuerid = self::ISSUER,
        string $token = ''
    ): void {
        global $DB;
        $DB->insert_record('auth_oauth2_linked_login', (object)['userid' => $user->id, 'issuerid' => $issuerid,
            'username' => $email, 'email' => $email, 'confirmtoken' => $token, 'timecreated' => $timecreated,
            'timemodified' => $timecreated, 'usermodified' => $user->id]);
    }

    /**
     * Assert the reason and the addresses, in order.
     *
     * @param string $reason Expected reason.
     * @param string[] $names Expected addresses, without example.com.
     * @param string $message Message.
     */
    private function assert_people(string $reason, array $names, string $message = ''): void {
        $result = meeting_people::of($this->googlemeet);
        $this->assertSame($reason, $result->reason, $message);
        $this->assertSame(
            array_map(static fn(string $name): string => $name . '@example.com', $names),
            array_column($result->people, 'address'),
            $message
        );
    }

    /**
     * The shape of the answer: staff first, then the name order, and never the organiser.
     */
    public function test_staff_first_then_name_order(): void {
        $grader = $this->person('grader', 'Yates', 'teacher');

        $this->assertEquals((object)['reason' => '', 'unusable' => 0, 'people' => [
            (object)['userid' => (int)$grader->id, 'address' => 'grader@example.com', 'staff' => true],
            (object)['userid' => (int)$this->teacher->id, 'address' => 'teacher@example.com', 'staff' => true],
            (object)['userid' => (int)$this->ana->id, 'address' => 'ana@example.com', 'staff' => false],
            (object)['userid' => (int)$this->bia->id, 'address' => 'bia@example.com', 'staff' => false],
        ]], meeting_people::of($this->googlemeet));
    }

    /**
     * Whoever may not see the activity is not invited.
     */
    public function test_view_capability_is_needed(): void {
        global $DB;
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'student']);
        $context = \context_module::instance($this->googlemeet->cmid);
        assign_capability('mod/googlemeet:view', CAP_PROHIBIT, $roleid, $context->id);
        $this->assert_people(meeting_people::REASON_EMPTY, ['teacher']);

        unassign_capability('mod/googlemeet:view', $roleid, $context->id);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * Account fields that keep somebody from logging in.
     *
     * @return array[]
     */
    public static function closed_accounts(): array {
        return [
            'suspended' => ['suspended', 1, 0],
            'nologin' => ['auth', 'nologin', 'manual'],
            'unconfirmed' => ['confirmed', 0, 1],
        ];
    }

    /**
     * Whoever cannot log in is not invited, and is once they can.
     *
     * @param string $field User field.
     * @param string|int $closed Value that closes the account.
     * @param string|int $open Value that opens it.
     */
    #[DataProvider('closed_accounts')]
    public function test_account_that_cannot_log_in(string $field, string|int $closed, string|int $open): void {
        global $DB;
        $DB->set_field('user', $field, $closed, ['id' => $this->ana->id]);
        $this->assert_people('', ['teacher', 'bia']);

        $DB->set_field('user', $field, $open, ['id' => $this->ana->id]);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * The guest account is not a person, even when somebody enrolled it.
     */
    public function test_guest_account(): void {
        global $CFG, $DB;
        $guestid = (int)$CFG->siteguest;
        $DB->set_field('user', 'email', 'guest@example.com', ['id' => $guestid]);
        $this->getDataGenerator()->enrol_user($guestid, $this->course->id, 'student');
        // Core's list has it, though is_enrolled() refuses it.
        $context = \context_course::instance($this->course->id);
        $this->assertArrayHasKey($guestid, get_enrolled_users($context, '', 0, 'u.id', null, 0, 0, true));
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * An active enrolment is needed, one is enough, and two do not invite twice.
     */
    public function test_enrolments(): void {
        global $DB;
        $manual = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $self = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'self'], '*', MUST_EXIST);
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['id' => $self->id]);

        enrol_get_plugin('manual')->update_user_enrol($manual, $this->ana->id, ENROL_USER_SUSPENDED);
        $this->assert_people('', ['teacher', 'bia']);

        enrol_get_plugin('self')->enrol_user($self, $this->ana->id);
        $this->assert_people('', ['teacher', 'ana', 'bia'], 'One active enrolment of two');

        enrol_get_plugin('manual')->update_user_enrol($manual, $this->ana->id, ENROL_USER_ACTIVE);
        $this->assert_people('', ['teacher', 'ana', 'bia'], 'Two active enrolments');
    }

    /**
     * The organiser is known by id, by e-mail and by any Google account they linked.
     */
    public function test_organiser_is_left_out(): void {
        $this->googlemeet->creatoremail = '';
        $this->assert_people('', ['teacher', 'ana', 'bia'], 'By id');

        $this->googlemeet->creatoruserid = 0;
        $this->assert_people('', ['organiser', 'teacher', 'ana', 'bia'], 'Nobody is named');

        $this->googlemeet->creatoremail = ' Organiser@Example.com ';
        $this->assert_people('', ['teacher', 'ana', 'bia'], 'By e-mail');

        // Not the account Ana would be invited with, which is the newer one.
        $this->link($this->ana, 'Old@example.com', 100);
        $this->link($this->ana, 'new@example.com', 200);
        $this->googlemeet->creatoremail = 'other@example.com';
        $this->assert_people('', ['organiser', 'teacher', 'new', 'bia']);
        $this->googlemeet->creatoremail = 'old@example.com';
        $this->assert_people('', ['organiser', 'teacher', 'bia'], 'By a linked account');
    }

    /**
     * Places a restriction on an activity of a subsection may come from.
     *
     * @return array[]
     */
    public static function restricted_places(): array {
        return [
            'the activity' => ['activity'],
            'its section' => ['section'],
            'the module of the subsection' => ['delegate'],
            'the section the subsection is in' => ['parent'],
        ];
    }

    /**
     * A group restriction is applied wherever it is, and teachers pass it.
     *
     * @param string $place Where the restriction is.
     */
    #[DataProvider('restricted_places')]
    public function test_restriction_in_a_subsection(string $place): void {
        [$this->googlemeet, $delegateid] = $this->activity_in_subsection();
        $modinfo = get_fast_modinfo($this->course->id);
        [$table, $id] = match ($place) {
            'activity' => ['course_modules', $this->googlemeet->cmid],
            'section' => ['course_sections', (int)$modinfo->get_cm($this->googlemeet->cmid)->section],
            'delegate' => ['course_modules', $delegateid],
            'parent' => ['course_sections', (int)$modinfo->get_cm($delegateid)->section],
        };

        $this->store($table, $id, 'availability', $this->in_group());
        $this->assert_people('', ['teacher', 'ana']);

        // One that cannot be listed is refused from there too.
        $this->store($table, $id, 'availability', self::json([self::condition('date')], tree::OP_OR));
        $this->assert_people(meeting_people::REASON_RESTRICTION, []);

        $this->store($table, $id, 'availability', null);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * A restriction on an ordinary section reaches its activities.
     */
    public function test_restriction_on_the_section(): void {
        $sectionid = (int)get_fast_modinfo($this->course->id)->get_cm($this->googlemeet->cmid)->section;
        $this->store('course_sections', $sectionid, 'availability', $this->in_group());
        $this->assert_people('', ['teacher', 'ana']);

        $this->store('course_sections', $sectionid, 'availability', null);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * What a subsection restricts is not known while its plugin is disabled.
     */
    public function test_subsection_that_cannot_be_read(): void {
        [$this->googlemeet] = $this->activity_in_subsection();
        \core\plugininfo\mod::enable_plugin('subsection', 0);
        rebuild_course_cache($this->course->id, true);
        $this->assert_people(meeting_people::REASON_RESTRICTION, []);

        \core\plugininfo\mod::enable_plugin('subsection', 1);
        rebuild_course_cache($this->course->id, true);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * A condition of a type.
     *
     * @param string $type Type.
     * @return \stdClass
     */
    private static function condition(string $type): \stdClass {
        return (object)(['type' => $type] + match ($type) {
            'date' => ['d' => '>=', 't' => 1],
            'completion' => ['cm' => 1, 'e' => 1],
            'grade' => ['id' => 1, 'min' => 50],
            'role' => ['id' => 5],
            default => [],
        });
    }

    /**
     * The JSON of a root set.
     *
     * @param \stdClass[] $children Conditions and sets.
     * @param string $op Operator.
     * @return string
     */
    private static function json(array $children, string $op = tree::OP_AND): string {
        return json_encode(tree::get_root_json($children, $op));
    }

    /**
     * Restrictions, and the students core's list may be trusted to let in (null: it may not).
     *
     * @return array[]
     */
    public static function restrictions(): array {
        [$date, $group] = [self::condition('date'), self::condition('group')];
        $set = static fn(array $children, string $op): \stdClass => tree::get_nested_json($children, $op);
        return [
            'date' => [self::json([$date]), ['ana', 'bia']],
            'completion and grade' => [self::json([self::condition('completion'), self::condition('grade')]), ['ana', 'bia']],
            'group and date' => [self::json([$group, $date]), ['ana']],
            'date in an inner set of all' => [self::json([$group, $set([$date], tree::OP_AND)]), ['ana']],
            'date beside a set of any' => [self::json([$set([$group, $group], tree::OP_OR), $date]), ['ana']],
            'not in a group' => [self::json([$group], tree::OP_NOT_OR), ['bia']],
            'not in a group, inside' => [self::json([$set([$group], tree::OP_NOT_AND), $date]), ['bia']],
            'group or date' => [self::json([$group, $date], tree::OP_OR), null],
            'group or date, inside' => [self::json([$set([$group, $date], tree::OP_OR)]), null],
            'set of all under any' => [self::json([$group, $set([$date], tree::OP_AND)], tree::OP_OR), null],
            'not all of group and date' => [self::json([$group, $date], tree::OP_NOT_AND), null],
            'none of group and date' => [self::json([$group, $date], tree::OP_NOT_OR), null],
            'set of all under none' => [self::json([$set([$date], tree::OP_AND)], tree::OP_NOT_OR), null],
            'type core drops because it is not installed' => [self::json([$group, self::condition('role')]), null],
            'installed type that no list applies' => [self::json([$group, self::condition('mock')]), null],
            'not JSON' => ['{', null],
            'unknown operator' => ['{"op":"x","c":[],"show":true}', null],
            'show options that do not match' => ['{"op":"&","c":[{"type":"group"}],"showc":[]}', null],
            'malformed condition' => ['{"op":"&","c":[{"type":"group","id":"x"}],"showc":[true]}', null],
        ];
    }

    /**
     * Core's list is used only when it says who may enter; without the restriction everybody is back.
     *
     * @param string $availability Restriction.
     * @param string[]|null $students Students expected, null when it is refused.
     */
    #[DataProvider('restrictions')]
    public function test_restrictions(string $availability, ?array $students): void {
        $this->store('course_modules', $this->googlemeet->cmid, 'availability', $availability);
        if ($students === null) {
            $this->assert_people(meeting_people::REASON_RESTRICTION, []);
        } else {
            $this->assert_people('', array_merge(['teacher'], $students));
        }

        // The site does not apply restrictions at all.
        set_config('enableavailability', 0);
        $this->assert_people('', ['teacher', 'ana', 'bia']);

        set_config('enableavailability', 1);
        $this->store('course_modules', $this->googlemeet->cmid, 'availability', null);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * A group whose members the current user may not see would be read as if they were not in it.
     */
    public function test_group_with_hidden_members(): void {
        global $DB;
        $this->store('course_modules', $this->googlemeet->cmid, 'availability', $this->in_group(tree::OP_NOT_OR));
        $this->setUser($this->bia);
        $this->assert_people('', ['teacher', 'bia'], 'Members anybody may see');

        groups_update_group((object)['id' => $this->group->id, 'courseid' => $this->course->id,
            'name' => $this->group->name, 'visibility' => GROUPS_VISIBILITY_NONE, 'participation' => 0]);
        $this->assertEquals(GROUPS_VISIBILITY_NONE, $DB->get_field('groups', 'visibility', ['id' => $this->group->id]));
        $this->assert_people(meeting_people::REASON_RESTRICTION, []);

        $this->setUser($this->teacher);
        $this->assert_people('', ['teacher', 'bia'], 'Members a teacher may see');
    }

    /**
     * A hidden activity is for whoever may see hidden activities.
     */
    public function test_hidden_activity(): void {
        global $DB;
        set_coursemodule_visible($this->googlemeet->cmid, 0);
        $this->assert_people(meeting_people::REASON_HIDDEN, ['teacher']);

        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $contextid = \context_module::instance($this->googlemeet->cmid)->id;
        assign_capability('moodle/course:viewhiddenactivities', CAP_PROHIBIT, $roleid, $contextid);
        $this->assert_people(meeting_people::REASON_HIDDEN, []);

        set_coursemodule_visible($this->googlemeet->cmid, 1);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * Core hides the activities of a section it hides.
     */
    public function test_hidden_section(): void {
        $section = get_fast_modinfo($this->course->id)->get_section_info(1);
        \core_courseformat\formatactions::section($this->course)->update($section, ['visible' => 0]);
        $this->assert_people(meeting_people::REASON_HIDDEN, ['teacher']);

        $section = get_fast_modinfo($this->course->id)->get_section_info(1);
        \core_courseformat\formatactions::section($this->course)->update($section, ['visible' => 1]);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * A hidden course is for whoever may see hidden courses.
     */
    public function test_hidden_course(): void {
        global $DB;
        course_change_visibility($this->course->id, false);
        $this->assert_people(meeting_people::REASON_HIDDEN, ['teacher']);

        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $contextid = \context_course::instance($this->course->id)->id;
        assign_capability('moodle/course:viewhiddencourses', CAP_PROHIBIT, $roleid, $contextid);
        $this->assert_people(meeting_people::REASON_HIDDEN, []);

        course_change_visibility($this->course->id, true);
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * A hidden subsection hides its activity, also when the activity alone was shown again.
     */
    public function test_hidden_subsection(): void {
        [$this->googlemeet, $delegateid] = $this->activity_in_subsection();
        set_coursemodule_visible($delegateid, 0);
        $this->assertEquals(0, get_fast_modinfo($this->course->id)->get_cm($this->googlemeet->cmid)->visible);
        $this->assert_people(meeting_people::REASON_HIDDEN, ['teacher']);

        $this->store('course_modules', $this->googlemeet->cmid, 'visible', 1);
        $this->assert_people(meeting_people::REASON_HIDDEN, ['teacher']);

        set_coursemodule_visible($delegateid, 1);
        $this->assert_people('', ['teacher', 'ana', 'bia']);

        $this->store('course_modules', $delegateid, 'deletioninprogress', 1);
        $this->assert_people(meeting_people::REASON_HIDDEN, ['teacher'], 'The subsection is being deleted');
    }

    /**
     * A stealth activity is open to whoever has its link.
     */
    public function test_stealth_activity_is_not_hidden(): void {
        set_config('allowstealth', 1);
        set_coursemodule_visible($this->googlemeet->cmid, 1, 0);
        $this->assertTrue(get_fast_modinfo($this->course->id)->get_cm($this->googlemeet->cmid)->is_stealth());
        $this->assert_people('', ['teacher', 'ana', 'bia']);

        // The other kind: shown again inside a section that stays hidden.
        set_coursemodule_visible($this->googlemeet->cmid, 1);
        $section = get_fast_modinfo($this->course->id)->get_section_info(1);
        \core_courseformat\formatactions::section($this->course)->update($section, ['visible' => 0]);
        $this->assert_people(meeting_people::REASON_HIDDEN, ['teacher']);
        set_coursemodule_visible($this->googlemeet->cmid, 1);
        $this->assertTrue(get_fast_modinfo($this->course->id)->get_cm($this->googlemeet->cmid)->is_stealth());
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * On the site home everybody would be invited, so nobody is.
     */
    public function test_site_home(): void {
        $incourse = $this->googlemeet;
        $this->googlemeet = $this->activity(1, (int)SITEID);
        $context = \context_module::instance($this->googlemeet->cmid);
        $this->assertArrayHasKey($this->ana->id, get_enrolled_users($context, '', 0, 'u.id', null, 0, 0, true));
        $this->assert_people(meeting_people::REASON_SITE, []);

        $this->googlemeet = $incourse;
        $this->assert_people('', ['teacher', 'ana', 'bia']);
    }

    /**
     * An activity being deleted, or without a course module, has no people.
     */
    public function test_activity_that_is_gone(): void {
        $this->store('course_modules', $this->googlemeet->cmid, 'deletioninprogress', 1);
        $this->assert_people(meeting_people::REASON_HIDDEN, []);

        $this->store('course_modules', $this->googlemeet->cmid, 'deletioninprogress', 0);
        $this->assert_people('', ['teacher', 'ana', 'bia']);

        $this->googlemeet->id = -1;
        $this->assert_people(meeting_people::REASON_HIDDEN, []);
    }

    /**
     * A list with nobody but staff is no list to close a room over.
     */
    public function test_staff_only(): void {
        global $DB;
        $emails = [$this->ana->id => $this->ana->email, $this->bia->id => $this->bia->email];
        foreach (array_keys($emails) as $userid) {
            $DB->set_field('user', 'email', 'x' . $userid . '@example.invalid', ['id' => $userid]);
        }
        $this->assert_people(meeting_people::REASON_EMPTY, ['teacher']);
        $this->assertSame(2, meeting_people::of($this->googlemeet)->unusable);

        $DB->set_field('user', 'email', $emails[$this->ana->id], ['id' => $this->ana->id]);
        $this->assert_people('', ['teacher', 'ana']);
    }

    /**
     * Which of somebody's addresses is used, alone and in the list.
     */
    public function test_linked_accounts(): void {
        $expect = function (string $address, array $all): void {
            $this->assertSame($address, meeting_people::address((int)$this->ana->id, 'Ana@example.com'));
            $this->assertSame($all, meeting_people::addresses((int)$this->ana->id, 'Ana@example.com'));
            $people = array_column(meeting_people::of($this->googlemeet)->people, 'address', 'userid');
            $this->assertSame($address, $people[(int)$this->ana->id]);
        };
        $this->link($this->ana, 'issuer@example.com', 900, self::ISSUER + 1);
        $this->link($this->ana, 'pending@example.com', 900, self::ISSUER, 'token');
        $this->link($this->bia, 'somebody@example.com', 900);
        $expect('ana@example.com', ['ana@example.com']);

        $this->link($this->ana, 'Newer@Example.net', 200);
        $this->link($this->ana, 'older@example.net', 100);
        $expect('newer@example.net', ['newer@example.net', 'older@example.net', 'ana@example.com']);

        $this->link($this->ana, 'tie@example.net', 200);
        $expect('tie@example.net', ['tie@example.net', 'newer@example.net', 'older@example.net', 'ana@example.com']);

        $this->link($this->ana, 'ANA@example.com', 50);
        $expect('ana@example.com', ['tie@example.net', 'newer@example.net', 'older@example.net', 'ana@example.com']);

        unset_config('issuerid', 'googlemeet');
        $expect('ana@example.com', ['ana@example.com']);
    }

    /**
     * Addresses nobody can be invited with.
     *
     * @return array[]
     */
    public static function unusable_addresses(): array {
        return [
            'reserved domain' => ['ana@example.invalid'],
            'reserved domain, another case' => ['ana@EXAMPLE.Invalid'],
            'malformed' => ['ana at example.com'],
            'empty' => [''],
        ];
    }

    /**
     * Somebody without an address that can be invited is counted, not listed.
     *
     * @param string $email Moodle e-mail.
     */
    #[DataProvider('unusable_addresses')]
    public function test_unusable_address(string $email): void {
        global $DB;
        $DB->set_field('user', 'email', $email, ['id' => $this->ana->id]);
        $this->assert_people('', ['teacher', 'bia']);
        $this->assertSame(1, meeting_people::of($this->googlemeet)->unusable);

        $DB->set_field('user', 'email', 'ana@invalid.example.com', ['id' => $this->ana->id]);
        $this->assertSame(0, meeting_people::of($this->googlemeet)->unusable);
        $this->assertContains('ana@invalid.example.com', array_column(meeting_people::of($this->googlemeet)->people, 'address'));
    }

    /**
     * Two people with one address are two people.
     */
    public function test_shared_address(): void {
        global $DB;
        $DB->set_field('user', 'email', 'ANA@example.com', ['id' => $this->bia->id]);
        $this->assert_people('', ['teacher', 'ana', 'ana']);
        $this->assertSame(
            [(int)$this->teacher->id, (int)$this->ana->id, (int)$this->bia->id],
            array_column(meeting_people::of($this->googlemeet)->people, 'userid')
        );
    }

    /**
     * The spelling is the one creator::same_email() compares in.
     */
    public function test_normalise(): void {
        $this->assertSame('josé@example.com', meeting_people::normalise(" JOSÉ@Example.com\n"));
        $this->assertTrue(creator::same_email(' JOSÉ@Example.com', meeting_people::normalise(' JOSÉ@Example.com')));
    }

    /**
     * Twenty more people cost no query more, with every bulk filter in use.
     */
    public function test_cost_does_not_follow_the_people(): void {
        global $DB;
        $this->store('course_modules', $this->googlemeet->cmid, 'availability', $this->in_group());
        $enrol = function (int $from, int $to): void {
            for ($i = $from; $i <= $to; $i++) {
                $user = $this->person('s' . $i, 'S' . $i);
                $this->link($user, 'g' . $i . '@example.net');
                groups_add_member($this->group->id, $user->id);
            }
        };
        $measure = function (int $students) use ($DB): int {
            meeting_people::of($this->googlemeet);
            $reads = $DB->perf_get_reads();
            $people = meeting_people::of($this->googlemeet)->people;
            $reads = $DB->perf_get_reads() - $reads;
            $this->assertCount($students, array_filter($people, static fn(\stdClass $person): bool => !$person->staff));
            return $reads;
        };

        // Ana is in the group too.
        $enrol(1, 4);
        $few = $measure(5);
        $enrol(5, 24);
        $this->assertSame($few, $measure(25));
        $this->assertGreaterThan(0, $few);
    }
}
