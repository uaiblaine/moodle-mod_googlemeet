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

use core_courseformat\formatactions;
use mod_googlemeet\local\attendance\meeting_rules_fake_source;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\meeting_guests;
use mod_googlemeet\local\meeting_guests_observer;
use mod_googlemeet\local\meeting_people;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\ops_status;
use mod_googlemeet\local\organiser_client;
use mod_googlemeet\task\apply_meeting_rules;
use mod_googlemeet\task\sync_guest_list;
use mod_googlemeet\task\sync_guest_lists;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/meeting_rules_fake_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/meeting_calendar_fake.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/meeting_access_testable_client.php');

/**
 * Who is invited to the meeting of an activity, when its room is closed over them, and how both are taken back.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_guests::class)]
#[CoversClass(meeting_guests_observer::class)]
#[CoversClass(meeting_rules::class)]
#[CoversClass(organiser_client::class)]
#[CoversClass(helper::class)]
#[CoversClass(sync_guest_list::class)]
#[CoversClass(sync_guest_lists::class)]
#[CoversClass(ops_status::class)]
#[CoversClass(\mod_googlemeet\privacy\provider::class)]
#[CoversClass(\mod_googlemeet\output\hero::class)]
#[CoversClass(\mod_googlemeet_mod_form::class)]
#[CoversFunction('googlemeet_update_instance')]
#[CoversFunction('googlemeet_delete_instance')]
final class meeting_guests_test extends \advanced_testcase {
    /** @var string Path of the access level of a room. */
    private const ACCESS = meeting_rules::RULES[meeting_rules::ACCESS];

    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Organiser, an editing teacher. */
    private $organiser;

    /** @var \stdClass Another editing teacher. */
    private $teacher;

    /** @var \stdClass Student. */
    private $ana;

    /** @var \stdClass Student. */
    private $bia;

    /** @var \stdClass Activity. */
    private $googlemeet;

    /** @var \stdClass Its course module. */
    private $cm;

    /** @var meeting_calendar_fake The organiser's calendar. */
    private $calendar;

    /** @var meeting_rules_fake_source The organiser's room. */
    private $room;

    /** @var meeting_access_testable_client The organiser's Google client. */
    private $client;

    /** @var string[] Every call to Google that changes something, in order. */
    private array $journal = [];

    /**
     * An activity with a class tomorrow, two teachers and two students, on a site that offers the choice.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('meetingaccess', 1, 'googlemeet');
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->organiser = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'organiser@example.com']);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'teacher@example.com']);
        $this->ana = $gen->create_and_enrol($this->course, 'student', ['email' => 'ana@example.com', 'lastname' => 'A']);
        $this->bia = $gen->create_and_enrol($this->course, 'student', ['email' => 'bia@example.com', 'lastname' => 'B']);
        $gm = $gen->create_module('googlemeet', ['course' => $this->course->id, 'name' => 'Room',
            'url' => 'https://meet.google.com/abc-defg-hij', 'creatoremail' => 'organiser@example.com']);
        $DB->set_field('googlemeet', 'eventid', 'ZXZlbnQ', ['id' => $gm->id]);
        $DB->set_field('googlemeet', 'creatoruserid', $this->organiser->id, ['id' => $gm->id]);
        $this->session_at(time() + DAYSECS, (int)$gm->id);
        $this->googlemeet = $this->activity((int)$gm->id);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $this->course->id, false, MUST_EXIST);
        set_user_preference(scope::PREF_SETTINGS, time(), $this->organiser->id);

        $this->room = new meeting_rules_fake_source([self::ACCESS => 'TRUSTED']);
        $this->room->meanwhile = function (string $entry): void {
            if (str_starts_with($entry, 'patch')) {
                $this->journal[] = substr($entry, 6);
            }
        };
        $this->calendar = new meeting_calendar_fake('abc-defg-hij');
        $this->calendar->journal = function (string $entry): void {
            if (str_starts_with($entry, 'write')) {
                $this->journal[] = $entry;
            }
        };
        $this->client = meeting_access_testable_client::make($this->calendar, $this->room);
        organiser_client::set_factory(fn() => $this->client);
        $this->setUser($this->organiser);
    }

    /**
     * Restore the real client (static state shared by every test).
     */
    protected function tearDown(): void {
        organiser_client::set_factory(null);
        parent::tearDown();
    }

    /**
     * An activity record.
     *
     * @param int $id Id.
     * @return \stdClass
     */
    private function activity(int $id): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Leave an activity with one session.
     *
     * @param int $start Its start.
     * @param int $id Activity.
     * @return void
     */
    private function session_at(int $start, int $id): void {
        global $DB;
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $id]);
        $DB->insert_record('googlemeet_events', (object)['googlemeetid' => $id, 'eventdate' => $start, 'duration' => HOURSECS]);
    }

    /**
     * Save the activity through the callback core calls. Its sessions stay as the test left them.
     *
     * @param array $changes Fields that differ from the stored record.
     * @return void
     */
    private function save(array $changes): void {
        global $DB;
        $sessions = $DB->get_records('googlemeet_events', ['googlemeetid' => $this->googlemeet->id]);
        $data = (object)($changes + (array)$this->activity((int)$this->googlemeet->id));
        $data->instance = $this->googlemeet->id;
        $data->coursemodule = $this->cm->id;
        googlemeet_update_instance($data);
        $this->session_at((int)reset($sessions)->eventdate, (int)$this->googlemeet->id);
    }

    /**
     * Run what was queued until nothing is left, as cron does.
     *
     * @return void
     */
    private function run_tasks(): void {
        global $DB, $USER;
        $user = $USER;
        $this->setAdminUser();
        $notyet = [];
        ob_start();
        try {
            for ($i = 0; $i < 8 && $this->queued(); $i++) {
                $notyet += $DB->get_records_select('task_adhoc', 'nextruntime > ?', [time()]);
                $DB->delete_records_list('task_adhoc', 'id', array_keys($notyet));
                $this->runAdhocTasks(sync_guest_list::class);
                $this->runAdhocTasks(apply_meeting_rules::class);
            }
        } finally {
            ob_end_clean();
            $this->setUser($user);
        }
        $DB->insert_records('task_adhoc', $notyet);
        $this->assertSame(0, $this->queued(), 'The tasks do not call each other for ever.');
    }

    /**
     * How many tasks may run now.
     *
     * @return int
     */
    private function queued(): int {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(['\\' . apply_meeting_rules::class, '\\' . sync_guest_list::class]);
        return $DB->count_records_select('task_adhoc', "classname {$insql} AND nextruntime <= ?", [...$params, time()]);
    }

    /**
     * Run the scheduled task, and what it queues, as if some time had passed.
     *
     * @param int $seconds How much.
     * @return int How many lists were synced.
     */
    private function later(int $seconds = 5 * MINSECS): int {
        global $DB, $USER;
        $this->let_pass($seconds);
        $DB->execute('UPDATE {task_adhoc} SET nextruntime = nextruntime - ?', [$seconds]);
        $user = $USER;
        $this->setAdminUser();
        ob_start();
        $done = meeting_guests::sync_due();
        ob_end_clean();
        $this->setUser($user);
        $this->run_tasks();
        return $done;
    }

    /**
     * Choose that only the people of the activity join, and let the tasks run.
     *
     * @return void
     */
    private function close_room(): void {
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());
        $this->journal = [];
        // A list changed in the second its sync began is compared once more: here that second is over.
        $this->let_pass(1, ['timechanged']);
    }

    /**
     * Move the times of the lists into the past.
     *
     * @param int $seconds How much.
     * @param string[] $fields Times.
     * @return void
     */
    private function let_pass(int $seconds, array $fields = ['timechanged', 'timesynced', 'nextrun']): void {
        global $DB;
        foreach ($fields as $field) {
            $DB->execute("UPDATE {googlemeet_guestlists} SET {$field} = {$field} - ? WHERE {$field} > 0", [$seconds]);
        }
    }

    /**
     * The access level of the room.
     *
     * @return string
     */
    private function level(): string {
        return $this->room->settings[self::ACCESS];
    }

    /**
     * Status of the choice.
     *
     * @return string|null Null when there is no choice.
     */
    private function rule_status(): ?string {
        return meeting_rules::rows((int)$this->googlemeet->id)[meeting_rules::ACCESS]->status ?? null;
    }

    /**
     * What the form says of the choice.
     *
     * @return string
     */
    private function state(): string {
        $row = meeting_rules::rows((int)$this->googlemeet->id)[meeting_rules::ACCESS];
        return meeting_guests::state($this->googlemeet, $row);
    }

    /**
     * End, or give back, an enrolment.
     *
     * @param \stdClass $user User.
     * @param int $status ENROL_USER_SUSPENDED or ENROL_USER_ACTIVE.
     * @return void
     */
    private function enrolment(\stdClass $user, int $status): void {
        global $DB;
        $enrol = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($enrol, $user->id, $status);
        meeting_guests::changed((int)$this->googlemeet->id);
    }

    /**
     * People first, then the room; the other way round when it is taken back; and a guest a person invited stays as they were.
     */
    public function test_the_room_is_closed_over_its_people_and_opened_before_they_go(): void {
        $guest = ['email' => 'speaker@example.org', 'responseStatus' => 'accepted', 'comment' => 'I bring slides'];
        $this->calendar->by_hand([$guest]);
        $this->save(['meetingrule_access' => 'on']);
        $this->assertSame([], $this->calendar->log, 'Nothing is asked of Google while saving.');
        $this->run_tasks();
        $this->assertSame(['write +3 -0', 'accessType=RESTRICTED'], $this->journal);
        $everybody = ['ana@example.com', 'bia@example.com', 'speaker@example.org', 'teacher@example.com'];
        $this->assertSame($everybody, $this->calendar->guests());
        $this->assertEquals((object)$guest, $this->calendar->event->attendees[0]);
        $this->assertFalse($this->calendar->event->guestsCanSeeOtherGuests);
        $this->assertFalse($this->calendar->event->guestsCanInviteOthers);
        $this->assertSame('applied', $this->rule_status());
        $this->assertStringContainsString('Invited: 3. Left out: 0.', $this->state());

        // The same choice again, and a day later: nothing to write.
        $this->journal = [];
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame(1, $this->later(DAYSECS + 1));
        $this->assertSame([], $this->journal);

        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->assertSame(['accessType=TRUSTED', 'write +0 -3'], $this->journal);
        $this->assertEquals([(object)$guest], $this->calendar->event->attendees);
        $this->assertNull($this->rule_status());
        $this->assertNull(meeting_guests::of_activity($this->googlemeet));
    }

    /**
     * Only the organiser or an administrator closes the room, and only with the choice the form has.
     */
    public function test_who_may_close_the_room(): void {
        $this->setUser($this->teacher);
        try {
            $this->save(['meetingrule_access' => 'on']);
            $this->fail('Another teacher closed the room.');
        } catch (\moodle_exception $e) {
            $this->assertSame('meetingrules_changedenied', $e->errorcode);
        }
        $this->setUser($this->organiser);
        foreach (['off', 'RESTRICTED', '1'] as $value) {
            try {
                $this->save(['meetingrule_access' => $value]);
                $this->fail('Accepted: ' . $value);
            } catch (\moodle_exception $e) {
                $this->assertSame('meetingrules_changedenied', $e->errorcode);
            }
        }
        $this->assertNull($this->rule_status());
        $this->assertSame(0, $this->queued());

        // Without the site switch the choice is not there, whatever is posted; the other rules have a switch of their own.
        set_config('meetingaccess', 0, 'googlemeet');
        set_config('meetingrules', 1, 'googlemeet');
        $this->save(['meetingrule_access' => 'on', 'meetingrule_notes' => 'on']);
        $this->assertSame(['notes'], array_keys(meeting_rules::rows((int)$this->googlemeet->id)));
        set_config('meetingaccess', 1, 'googlemeet');
        $this->setAdminUser();
        $this->save(['meetingrule_access' => 'on']);
        $this->assertSame('waiting', $this->rule_status());
    }

    /**
     * The list follows the course, by the events of core and not one by one.
     */
    public function test_the_list_follows_the_course(): void {
        global $DB;
        $this->preventResetByRollback();
        $this->close_room();
        $this->assertSame(0, $this->later(), 'Nothing changed.');

        $gen = $this->getDataGenerator();
        $new = $gen->create_and_enrol($this->course, 'student', ['email' => 'caio@example.com', 'lastname' => 'C']);
        $gen->create_and_enrol($this->course, 'student', ['email' => 'davi@example.com', 'lastname' => 'D']);
        $this->assertSame(0, $this->queued(), 'An enrolment only marks the list.');
        $this->assertSame(1, $this->later());
        $this->assertSame(['write +2 -0'], $this->journal);

        $enrol = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($enrol, $new->id);
        $this->assertSame(1, $this->later());
        $DB->set_field('user', 'suspended', 1, ['id' => $this->bia->id]);
        \core\event\user_updated::create_from_userid($this->bia->id)->trigger();
        $this->assertSame(1, $this->later());
        $this->assertSame(['ana@example.com', 'davi@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->assertSame('RESTRICTED', $this->level());

        // With the switch off nothing is marked.
        set_config('meetingaccess', 0, 'googlemeet');
        $DB->set_field(meeting_guests::LISTS, 'timechanged', 5, []);
        $gen->create_and_enrol($this->course, 'student');
        $this->assertEquals(5, $DB->get_field(meeting_guests::LISTS, 'timechanged', []));
    }

    /**
     * Showing or hiding the activity is served at once; a group, a role, a section and the course by the next run.
     */
    public function test_what_marks_a_list(): void {
        global $DB;
        $this->preventResetByRollback();
        $this->close_room();
        $cm = fn(): \stdClass => get_coursemodule_from_id('googlemeet', $this->cm->id, 0, false, MUST_EXIST);
        set_coursemodule_visible($this->cm->id, 0);
        \core\event\course_module_updated::create_from_cm($cm())->trigger();
        $this->assertSame(1, $this->queued());
        $this->run_tasks();
        $this->assertSame('TRUSTED', $this->level());
        set_coursemodule_visible($this->cm->id, 1);
        \core\event\course_module_updated::create_from_cm($cm())->trigger();
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());

        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $context = \context_course::instance($this->course->id);
        $section = get_fast_modinfo($this->course)->get_section_info(1);
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $acts = [
            'group member' => fn() => groups_add_member($group->id, $this->ana->id),
            'group in a grouping' => fn() => groups_assign_grouping($grouping->id, $group->id),
            'group member gone' => fn() => groups_remove_member($group->id, $this->ana->id),
            'group gone' => fn() => groups_delete_group($group->id),
            'role' => fn() => role_assign($roleid, $this->bia->id, $context),
            'section' => fn() => formatactions::section($this->course)->update($section, ['name' => 'Another']),
            'course' => fn() => update_course((object)['id' => $this->course->id, 'visible' => 1]),
        ];
        foreach ($acts as $what => $act) {
            $this->later();
            $this->assertSame(0, $this->later(), "Control before: {$what}");
            $act();
            $this->assertSame(1, $this->later(), $what);
        }
    }

    /**
     * What opens the room again, or never lets it close, while the choice stays.
     *
     * @param string $case What happens.
     * @param string $reason Reason on the list.
     * @param string[] $guests Who is on the event then.
     */
    #[DataProvider('causes')]
    public function test_a_room_is_not_closed_over_a_list_that_does_not_hold(string $case, string $reason, array $guests): void {
        $this->close_room();
        $this->cause($case, true);
        $this->run_tasks();
        $this->assertSame('TRUSTED', $this->level());
        // The room opens before anybody goes; who left the course goes at once.
        $first = $case === 'empty' ? ['write +0 -2', 'accessType=TRUSTED'] : ['accessType=TRUSTED'];
        $this->assertSame($first, array_slice($this->journal, 0, count($first)));
        $this->assertSame($guests, $this->calendar->guests());
        $this->assertSame('held', $this->rule_status());
        $this->assertSame('on', meeting_rules::choices((int)$this->googlemeet->id)[meeting_rules::ACCESS]);
        $this->assertSame($reason, meeting_guests::of_activity($this->googlemeet)->reason);
        $why = meeting_guests::held_because(meeting_guests::of_activity($this->googlemeet), false);
        $this->assertStringContainsString($why, $this->state());
        $this->journal = [];

        // A day later it is the same, and once the cause is gone the people come before the door.
        $this->later(DAYSECS + 1);
        $this->assertSame([], $this->journal);
        $this->cause($case, false);
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertSame(['ana@example.com', 'bia@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->assertSame('accessType=RESTRICTED', end($this->journal));
        $this->assertSame('applied', $this->rule_status());
    }

    /**
     * The same causes before the room was ever closed: it never is.
     *
     * @param string $case What happens.
     * @param string $reason Reason on the list.
     * @param string[] $guests Unused.
     */
    #[DataProvider('causes')]
    public function test_a_room_is_never_closed_too_soon(string $case, string $reason, array $guests): void {
        $this->cause($case, true);
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame([], $this->room->patches());
        $this->assertSame('held', $this->rule_status());
        $this->assertSame($reason, meeting_guests::of_activity($this->googlemeet)->reason);
        $this->cause($case, false);
        $this->run_tasks();
        $this->assertSame(['patch accessType=RESTRICTED'], $this->room->patches());
        $this->assertSame('accessType=RESTRICTED', end($this->journal));
    }

    /**
     * Causes, with who is left on the event.
     *
     * @return array
     */
    public static function causes(): array {
        $all = ['ana@example.com', 'bia@example.com', 'teacher@example.com'];
        return [
            'hidden' => ['hidden', meeting_people::REASON_HIDDEN, ['teacher@example.com']],
            'a restriction that is no list' => ['restriction', meeting_people::REASON_RESTRICTION, []],
            'no student' => ['empty', meeting_people::REASON_EMPTY, ['teacher@example.com']],
            'the organiser left' => ['organiser', meeting_guests::REASON_ORGANISER, $all],
            'the last class is over' => ['ended', meeting_guests::REASON_ENDED, $all],
            'the event is of another room' => ['otherroom', meeting_guests::REASON_EVENT, []],
        ];
    }

    /**
     * Make a cause happen, or undo it.
     *
     * @param string $case Which.
     * @param bool $on Whether it happens.
     * @return void
     */
    private function cause(string $case, bool $on): void {
        global $DB;
        $status = $on ? ENROL_USER_SUSPENDED : ENROL_USER_ACTIVE;
        switch ($case) {
            case 'hidden':
                set_coursemodule_visible($this->cm->id, $on ? 0 : 1);
                break;
            case 'restriction':
                $either = '{"op":"|","show":true,"c":[{"type":"date","d":">=","t":1},{"type":"date","d":">=","t":2}]}';
                $DB->set_field('course_modules', 'availability', $on ? $either : null, ['id' => $this->cm->id]);
                rebuild_course_cache($this->course->id, true);
                break;
            case 'empty':
                $this->enrolment($this->ana, $status);
                $this->enrolment($this->bia, $status);
                break;
            case 'organiser':
                $this->enrolment($this->organiser, $status);
                break;
            case 'ended':
                $this->session_at($on ? time() - 8 * DAYSECS : time() + DAYSECS, (int)$this->googlemeet->id);
                break;
            case 'otherroom':
                $this->calendar->event->hangoutLink = 'https://meet.google.com/' . ($on ? 'xyz-abcd-efg' : 'abc-defg-hij');
                break;
        }
        meeting_guests::changed((int)$this->googlemeet->id);
    }

    /**
     * When the group of an activity is gone its guests go out and the room stays closed, the organiser having left with it.
     */
    public function test_a_group_that_is_gone_leaves_its_room_closed(): void {
        global $DB;
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        foreach ([$this->ana, $this->organiser] as $member) {
            groups_add_member($group->id, $member->id);
        }
        // The organiser edits nothing in the course: they hold the room of their group.
        $context = \context_course::instance($this->course->id);
        $role = static fn(string $name): int => (int)$DB->get_field('role', 'id', ['shortname' => $name], MUST_EXIST);
        role_assign($role('teacher'), $this->organiser->id, $context->id);
        role_unassign($role('editingteacher'), $this->organiser->id, $context->id);
        $DB->set_field('googlemeet', 'groupid', $group->id, ['id' => $this->googlemeet->id]);
        $this->googlemeet = $this->activity((int)$this->googlemeet->id);
        $this->setUser($this->organiser);
        $this->close_room();
        $this->assertSame(['ana@example.com'], $this->calendar->guests());

        // Control: one who leaves the group organises nothing for it, and the room opens.
        groups_remove_member($group->id, $this->organiser->id);
        meeting_guests::changed((int)$this->googlemeet->id);
        $this->later();
        $this->assertSame(['held', 'TRUSTED'], [$this->rule_status(), $this->level()]);
        groups_add_member($group->id, $this->organiser->id);
        meeting_guests::changed((int)$this->googlemeet->id);
        $this->later();
        $this->assertSame(['applied', 'RESTRICTED'], [$this->rule_status(), $this->level()]);

        groups_delete_group($group);
        meeting_guests::changed((int)$this->googlemeet->id);
        $this->journal = [];
        $this->later();
        $this->later(DAYSECS);
        $this->assertSame([], $this->calendar->guests());
        $this->assertSame(['applied', 'RESTRICTED'], [$this->rule_status(), $this->level()]);
        $this->assertSame(['write +0 -1'], $this->journal);

        // Somebody who may still takes the choice back, and the room opens.
        $this->setAdminUser();
        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->assertSame('TRUSTED', $this->level());
    }

    /**
     * Switching the choice off for the site opens every room and takes the guests out.
     */
    public function test_the_site_switch_opens_the_rooms(): void {
        $this->close_room();
        set_config('meetingaccess', 0, 'googlemeet');
        meeting_guests::changed_everywhere();
        $this->assertStringContainsString(scope::SETTINGS_SCOPE, client::get_scopes(), 'Needed to open the room.');
        $this->later();
        $this->assertSame(['accessType=TRUSTED', 'write +0 -3'], $this->journal);
        $this->assertSame([], $this->calendar->guests());
        $this->assertStringNotContainsString(scope::SETTINGS_SCOPE, client::get_scopes());

        // On again: the choice was not lost, and nobody has to save the activity.
        set_config('meetingaccess', 1, 'googlemeet');
        $this->later();
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertCount(3, $this->calendar->guests());
    }

    /**
     * A choice made before the site stopped offering it is kept with another address, and lost with another organiser.
     */
    public function test_the_choice_is_kept_while_the_site_does_not_offer_it(): void {
        $this->close_room();
        set_config('meetingaccess', 0, 'googlemeet');
        $this->save(['url' => 'https://meet.google.com/xyz-abcd-efg']);
        $this->run_tasks();
        $this->assertTrue(meeting_rules::access_chosen((int)$this->googlemeet->id));
        $this->assertSame('TRUSTED', $this->level());
        $this->calendar->event->hangoutLink = 'https://meet.google.com/xyz-abcd-efg';
        set_config('meetingaccess', 1, 'googlemeet');
        $this->later();
        $this->assertSame('RESTRICTED', $this->level());

        set_config('meetingaccess', 0, 'googlemeet');
        $this->setAdminUser();
        $this->save(['creatoremail' => 'teacher@example.com']);
        $this->assertFalse(meeting_rules::access_chosen((int)$this->googlemeet->id));
    }

    /**
     * Another room of the same event is not closed over what was compared for the first one, whatever Google answers.
     */
    public function test_another_room_waits_for_a_list_of_its_own(): void {
        $this->close_room();
        $this->calendar->readerror = '401: Invalid Credentials (authError)';
        $this->save(['meetingrule_access' => 'on', 'url' => 'https://meet.google.com/xyz-abcd-efg']);
        $this->run_tasks();
        $this->assertSame(['patch accessType=RESTRICTED', 'patch accessType=TRUSTED'], $this->room->patches());
        $this->assertSame('held', $this->rule_status());

        // Control: a plain save of the same room does not open it, even while Google does not answer.
        $this->calendar->readerror = '';
        $this->save(['meetingrule_access' => 'on', 'url' => 'https://meet.google.com/abc-defg-hij']);
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());
        $this->calendar->readerror = '401: Invalid Credentials (authError)';
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertSame('applied', $this->rule_status());
    }

    /**
     * What changes while the room is being closed, or while it is held, is not lost.
     */
    public function test_a_reason_that_comes_while_the_room_is_closed(): void {
        $this->room->meanwhile = function (string $entry): void {
            if (str_starts_with($entry, 'patch')) {
                $this->room->meanwhile = null;
                $this->setAdminUser();
                set_coursemodule_visible($this->cm->id, 0);
                ob_start();
                meeting_guests::sync((int)meeting_guests::of_activity($this->googlemeet)->id);
                ob_end_clean();
                $this->setUser($this->organiser);
            }
        };
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame('TRUSTED', $this->level());
        $this->assertSame('held', $this->rule_status());
    }

    /**
     * A closing whose task gave up is asked for again, once.
     */
    public function test_a_closing_that_was_given_up(): void {
        global $DB;
        $this->save(['meetingrule_access' => 'on']);
        $this->setAdminUser();
        ob_start();
        meeting_guests::sync((int)meeting_guests::of_activity($this->googlemeet)->id);
        ob_end_clean();
        $this->assertSame('waiting', $this->rule_status());
        $class = '\\' . apply_meeting_rules::class;
        $before = $DB->count_records('task_adhoc', ['classname' => $class]);
        $this->assertGreaterThan(0, $before);
        ob_start();
        meeting_guests::sync((int)meeting_guests::of_activity($this->googlemeet)->id);
        $this->assertSame($before, $DB->count_records('task_adhoc', ['classname' => $class]), 'One is waiting already.');
        $DB->set_field('task_adhoc', 'attemptsavailable', 0, ['classname' => $class]);
        meeting_guests::sync((int)meeting_guests::of_activity($this->googlemeet)->id);
        ob_end_clean();
        $this->assertSame($before + 1, $DB->count_records('task_adhoc', ['classname' => $class]));
    }

    /**
     * A room Google does not close leaves the people invited; one it does not open keeps them.
     */
    public function test_a_room_google_does_not_change(): void {
        $this->room->errors = [self::ACCESS => '403: The caller does not have permission'];
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame('refused', $this->rule_status());
        $this->assertCount(3, $this->calendar->guests());
        $this->assertStringContainsString(get_string('meetingaccess_state_refused', 'googlemeet'), $this->state());
        $this->assertFalse(meeting_rules::closed_room((int)$this->googlemeet->id));
        $context = \context_module::instance($this->cm->id);
        $notice = get_string('meetingaccess_state_refused', 'googlemeet');
        $this->assertStringContainsString($notice, meeting_rules::notice($this->googlemeet, $context));

        $this->room->errors = [];
        $this->close_room();
        $this->room->errors = [self::ACCESS => '403: The caller does not have permission'];
        $this->save(['meetingrule_access' => '']);
        $this->assertSame(get_string('meetingaccess_state_opening', 'googlemeet'), $this->state());
        $this->run_tasks();
        $this->later(DAYSECS + 1);
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertCount(3, $this->calendar->guests(), 'Nobody is shut out of a room that is still closed.');
        $this->assertSame(get_string('meetingaccess_state_notopened', 'googlemeet'), $this->state());
        $notice = get_string('meetingaccess_state_notopened', 'googlemeet');
        $this->assertStringContainsString($notice, meeting_rules::notice($this->googlemeet, $context));

        // Who comes to the course has to get in, and who is erased goes.
        $new = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'caio@example.com']);
        meeting_guests::erase([(int)$this->googlemeet->id], [(int)$this->ana->id]);
        $this->run_tasks();
        $guests = ['bia@example.com', 'caio@example.com', 'teacher@example.com'];
        $this->assertSame($guests, $this->calendar->guests());

        // Deleting the activity does not wait for the room.
        $this->setAdminUser();
        formatactions::cm((int)$this->course->id)->delete((int)$this->cm->id);
        $this->run_tasks();
        $this->assertSame([], $this->calendar->guests());
        $messages = array_column(ops_status::calendar_failures(), 'message');
        $this->assertStringContainsString('abc-defg-hij', implode(' ', $messages));
    }

    /**
     * A room held for a reason and still closed is said to be closed, with the reason and the way out.
     */
    public function test_a_room_that_cannot_be_opened_is_not_said_to_be_open(): void {
        $this->close_room();
        $this->cause('hidden', true);
        $this->room->errors = [self::ACCESS => 'scope'];
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());
        set_config('issuerid', 7, 'googlemeet');
        $GLOBALS['DB']->insert_record('oauth2_refresh_token', (object)['timecreated' => 1, 'timemodified' => 1, 'issuerid' => 7,
            'userid' => $this->organiser->id, 'token' => 'x', 'scopehash' => 'x']);
        $why = get_string('meetingaccess_held_hidden', 'googlemeet');
        $notice = meeting_rules::notice($this->googlemeet, \context_module::instance($this->cm->id));
        $this->assertStringContainsString(get_string('meetingaccess_stillclosed', 'googlemeet', $why), $notice);
        $this->assertStringNotContainsString(get_string('meetingaccess_held', 'googlemeet', $why), $notice);
        $this->assertStringContainsString('action=relink', $notice);

        // Nobody is shut out of it, and who is erased goes all the same.
        $this->assertCount(3, $this->calendar->guests());
        meeting_guests::erase([(int)$this->googlemeet->id], [(int)$this->ana->id]);
        $this->run_tasks();
        $this->assertSame(['bia@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->assertSame('RESTRICTED', $this->level());
    }

    /**
     * An opening that did not happen is asked for again, while the choice was taken back and after the activity.
     */
    public function test_an_opening_is_tried_until_it_happens(): void {
        global $DB;
        set_config('meetingrules', 1, 'googlemeet');
        $this->room->settings[meeting_rules::RULES['notes']] = 'OFF';
        $this->save(['meetingrule_notes' => 'on']);
        $this->close_room();
        $this->room->errors = [self::ACCESS => '403: The caller does not have permission'];
        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->room->errors = [];
        $this->later();
        $this->assertSame('RESTRICTED', $this->level(), 'Not more than once a day.');
        $DB->set_field(meeting_rules::TABLE, 'timechecked', time() - DAYSECS - 1, ['rule' => meeting_rules::ACCESS]);
        $this->later(DAYSECS + 1);
        $this->assertSame('TRUSTED', $this->level());
        $this->assertNull($this->rule_status());

        // Google is out of reach when the activity goes, for longer than core tries a task.
        $this->close_room();
        $reported = count(ops_status::calendar_failures());
        $this->room->geterror = '503: The service is currently unavailable';
        meeting_rules::release($this->googlemeet);
        $this->run_tasks();
        for ($day = 0; $day < 15; $day++) {
            $this->later(DAYSECS + 1);
        }
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertCount($reported + 1, ops_status::calendar_failures(), 'Reported once.');
        $this->room->geterror = '';
        $this->later(DAYSECS + 1);
        $this->assertSame('TRUSTED', $this->level());
        $this->assertSame('OFF', $this->room->settings[meeting_rules::RULES['notes']]);
    }

    /**
     * The same after the activity when Google refuses to open the room, and when no guest of the event is the plugin's.
     */
    public function test_a_refused_opening_is_not_the_last(): void {
        global $DB;
        $everybody = array_map(static fn(string $name): array => ['email' => "{$name}@example.com"], ['ana', 'bia', 'teacher']);
        $this->calendar->by_hand($everybody);
        $this->close_room();
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS));
        $this->room->errors = [self::ACCESS => '403: The caller does not have permission'];
        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->room->errors = [];
        $DB->set_field(meeting_rules::TABLE, 'timechecked', 0, []);
        $this->later(DAYSECS + 1);
        $this->assertSame('TRUSTED', $this->level());
        $this->assertSame(0, $DB->count_records(meeting_guests::LISTS));

        $this->close_room();
        $reported = count(ops_status::calendar_failures());
        $this->room->errors = [self::ACCESS => '403: The caller does not have permission'];
        meeting_rules::release($this->googlemeet);
        $this->run_tasks();
        $this->later(DAYSECS + 1);
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertCount($reported + 1, ops_status::calendar_failures(), 'Reported once.');
        $this->room->errors = [];
        $this->later(DAYSECS + 1);
        $this->assertSame('TRUSTED', $this->level());
        $this->assertCount(3, $this->calendar->guests());
    }

    /**
     * A room is not closed over a class of which nobody could be invited.
     */
    public function test_no_student_could_be_invited(): void {
        $this->calendar->unusable = ['ana@example.com', 'bia@example.com'];
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame([], $this->room->patches());
        $this->assertSame(meeting_people::REASON_EMPTY, meeting_guests::of_activity($this->googlemeet)->reason);
        $this->assertStringContainsString('Invited: 1. Left out: 2.', $this->state());

        // The guests of a person can take every place too.
        $this->calendar->unusable = [];
        set_config('meetingguestlimit', 2, 'googlemeet');
        $this->calendar->by_hand([['email' => 'speaker@example.org']]);
        $GLOBALS['DB']->delete_records(meeting_guests::GUESTS, ['status' => 'unusable']);
        $this->later(DAYSECS + 1);
        $this->assertSame([], $this->room->patches());
        set_config('meetingguestlimit', 3, 'googlemeet');
        $this->later(DAYSECS + 1);
        $this->assertSame('RESTRICTED', $this->level(), 'One student is in.');
    }

    /**
     * An opening that failed and is not wanted any more is not told for ever.
     */
    public function test_a_failed_opening_that_is_not_wanted_any_more(): void {
        global $DB;
        $this->close_room();
        $DB->set_field('user', 'suspended', 1, ['id' => $this->organiser->id]);
        $this->later(DAYSECS + 1);
        $this->assertSame('failed', $this->rule_status());
        $DB->set_field('user', 'suspended', 0, ['id' => $this->organiser->id]);
        $this->later(DAYSECS + 1);
        $this->later(DAYSECS + 1);
        $this->assertSame('applied', $this->rule_status());
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertSame('', meeting_rules::notice($this->googlemeet, \context_module::instance($this->cm->id)));
    }

    /**
     * A room that has to open does not queue a task for each change of the course.
     */
    public function test_one_task_at_a_time(): void {
        global $DB;
        $this->close_room();
        $this->cause('hidden', true);
        $this->setAdminUser();
        $class = '\\' . apply_meeting_rules::class;
        ob_start();
        for ($i = 0; $i < 3; $i++) {
            meeting_guests::sync((int)meeting_guests::of_activity($this->googlemeet)->id);
        }
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => $class]));

        // One that waits for hours after an outage is not waited for.
        $DB->set_field('task_adhoc', 'nextruntime', time() + HOURSECS, ['classname' => $class]);
        meeting_guests::sync((int)meeting_guests::of_activity($this->googlemeet)->id);
        ob_end_clean();
        $this->assertSame(2, $DB->count_records('task_adhoc', ['classname' => $class]));
    }

    /**
     * Without a level to put back, or when a person closed the room, the plugin does not write it.
     */
    public function test_the_level_found_is_respected(): void {
        $this->room->settings = [];
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame('refused', $this->rule_status());
        $this->assertSame([], $this->room->patches());

        $this->room->settings = [self::ACCESS => 'RESTRICTED'];
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame('applied', $this->rule_status());
        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->assertSame([], $this->room->patches());
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertSame([], $this->calendar->guests());
    }

    /**
     * The guests need no new permission; the room does, and is closed when the organiser grants it.
     */
    public function test_the_permission_of_the_room(): void {
        unset_user_preference(scope::PREF_SETTINGS, $this->organiser->id);
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame('nopermission', $this->rule_status());
        $this->assertCount(3, $this->calendar->guests());
        scope::after_login((int)$this->organiser->id);
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());
    }

    /**
     * Whoever a person invited is not the plugin's, before or after they are on the list.
     */
    public function test_a_guest_of_a_person_is_never_taken_out(): void {
        $this->calendar->by_hand([['email' => 'Ana@Example.com', 'responseStatus' => 'accepted']]);
        $this->close_room();
        $this->assertSame(['Ana@Example.com', 'bia@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->assertStringContainsString('Invited: 3. Left out: 0.', $this->state());
        $this->enrolment($this->ana, ENROL_USER_SUSPENDED);
        $this->enrolment($this->bia, ENROL_USER_SUSPENDED);
        $this->run_tasks();
        $this->assertSame(['Ana@Example.com', 'teacher@example.com'], $this->calendar->guests());
    }

    /**
     * Nor is somebody a person invites while Google refuses the plugin's own invitation.
     *
     * @param string $error What Google answers to it, '' for the conflict their change makes.
     */
    #[DataProvider('refused_invitations')]
    public function test_a_guest_a_person_invites_in_the_meantime(string $error): void {
        $this->calendar->errors = $error !== '' ? [$error] : [];
        $this->calendar->journal = function (string $entry): void {
            if (str_starts_with($entry, 'write')) {
                $this->calendar->journal = null;
                $this->calendar->by_hand([['email' => 'ana@example.com']]);
            }
        };
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->later(DAYSECS + 1);
        $this->assertSame('RESTRICTED', $this->level());
        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->assertSame(['ana@example.com'], $this->calendar->guests());
    }

    /**
     * Refusals after which nothing was written.
     *
     * @return array
     */
    public static function refused_invitations(): array {
        return ['a conflict' => [''], 'a quota' => ['403: Calendar usage limits exceeded. (quotaExceeded)'],
            'a session that ended' => ['401: Invalid Credentials (authError)']];
    }

    /**
     * Whoever a person takes out of the event comes back while they are in the course: the list follows the course.
     */
    public function test_a_guest_taken_out_by_hand_comes_back(): void {
        $this->close_room();
        $this->calendar->by_hand([], ['ana@example.com']);
        $this->calendar->event->guestsCanSeeOtherGuests = true;
        $this->later(DAYSECS + 1);
        $this->assertContains('ana@example.com', $this->calendar->guests());
        $this->assertFalse($this->calendar->event->guestsCanSeeOtherGuests);

        // The switch alone is a difference too.
        $this->calendar->event->guestsCanInviteOthers = true;
        $this->calendar->version++;
        $this->later(DAYSECS + 1);
        $this->assertFalse($this->calendar->event->guestsCanInviteOthers);
    }

    /**
     * A change somebody makes in Google under a write is not lost.
     */
    public function test_a_change_under_the_write_is_kept(): void {
        $this->calendar->journal = function (string $entry): void {
            if (str_starts_with($entry, 'write')) {
                $this->calendar->journal = null;
                $this->calendar->by_hand([['email' => 'speaker@example.org']]);
            }
        };
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $guests = ['ana@example.com', 'bia@example.com', 'speaker@example.org', 'teacher@example.com'];
        $this->assertSame($guests, $this->calendar->guests());

        // Under every write: the sync leaves it for later, and the room open.
        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->room->log = $this->calendar->log = [];
        $this->calendar->journal = function (string $entry): void {
            $this->calendar->version += (int)str_starts_with($entry, 'write');
        };
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertCount(5, $this->calendar->writes());
        $this->assertSame([], $this->room->patches());
        $this->assertSame('waiting', meeting_guests::of_activity($this->googlemeet)->status);
        $this->calendar->journal = null;
        $this->later(5 * MINSECS + 1);
        $this->assertSame('RESTRICTED', $this->level());
    }

    /**
     * A write whose answer was lost leaves guests the plugin still knows as its own.
     */
    public function test_a_write_whose_answer_was_lost(): void {
        global $DB;
        $this->calendar->lost = 1;
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertCount(3, $this->calendar->guests());
        $this->assertSame([], $this->room->patches(), 'Not closed before a read shows them.');
        $this->assertSame(3, $DB->count_records(meeting_guests::GUESTS, ['status' => 'sending']));
        $this->assertSame(0, $this->later(MINSECS), 'It waits before trying again.');
        $this->later();
        $this->assertSame('RESTRICTED', $this->level());
        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->assertSame([], $this->calendar->guests());
    }

    /**
     * One address Google does not take leaves out one person, and not the class.
     */
    public function test_one_bad_address_does_not_block_the_class(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        for ($i = 0; $i < 20; $i++) {
            $gen->create_and_enrol($this->course, 'student', ['email' => "s{$i}@example.com"]);
        }
        $this->calendar->unusable = ['s7@example.com', 's8@example.com', 's9@example.com', 'bia@example.com'];
        $this->close_room();
        $this->assertCount(19, $this->calendar->guests());
        $this->assertStringContainsString('Invited: 19. Left out: 4.', $this->state());

        // It is not tried again until the person has another address.
        $this->calendar->log = [];
        $this->later(DAYSECS + 1);
        $this->assertSame([], $this->calendar->writes());
        $DB->set_field('user', 'email', 'bia2@example.com', ['id' => $this->bia->id]);
        $this->later(DAYSECS + 1);
        $this->assertContains('bia2@example.com', $this->calendar->guests());
        $this->assertSame(3, $DB->count_records(meeting_guests::GUESTS, ['status' => 'unusable']));

        // Nor do they open the room of a class that is in: only they are new here.
        for ($i = 0; $i < 4; $i++) {
            $gen->create_and_enrol($this->course, 'student', ['email' => "bad{$i}@example.com"]);
            $this->calendar->unusable[] = "bad{$i}@example.com";
        }
        meeting_guests::changed((int)$this->googlemeet->id);
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertNull(meeting_guests::of_activity($this->googlemeet)->reason);
        $this->assertSame(7, $DB->count_records(meeting_guests::GUESTS, ['status' => 'unusable']));
    }

    /**
     * A refusal that was not about the addresses leaves nobody out for good, whatever comes after it.
     *
     * @param int $students How many come to the course.
     * @param string[] $answers What Google answers to the writes.
     */
    #[DataProvider('misleading_refusals')]
    public function test_nobody_is_blamed_for_the_event(int $students, array $answers): void {
        global $DB;
        $this->close_room();
        for ($i = 0; $i < $students; $i++) {
            $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => "new{$i}@example.com"]);
        }
        $this->calendar->errors = $answers;
        meeting_guests::changed((int)$this->googlemeet->id);
        $this->run_tasks();
        $this->later(DAYSECS + 1);
        $this->assertCount(3 + $students, $this->calendar->guests());
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS, ['status' => 'unusable']));
        $this->assertSame('RESTRICTED', $this->level());
    }

    /**
     * Answers, each to one write: the one without anybody new comes last.
     *
     * @return array
     */
    public static function misleading_refusals(): array {
        $no = '400: Bad Request (badRequest)';
        return [
            'one person' => [1, [$no, $no]],
            'three, and a change by somebody' => [3, [$no, $no, $no, $no, '412: Precondition Failed (conditionNotMet)']],
            'three, and an outage' => [3, [$no, $no, $no, $no, '503: Backend Error (backendError)']],
        ];
    }

    /**
     * An answer that leaves guests out is no base for a write, which would take them out.
     */
    public function test_a_partial_answer_is_not_written_back(): void {
        $this->calendar->event->attendeesOmitted = true;
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame([], $this->calendar->writes());
        $this->assertSame('waiting', meeting_guests::of_activity($this->googlemeet)->status);
        $this->assertSame([], $this->room->patches());
    }

    /**
     * When Google refuses the guests altogether, nobody is blamed and the room stays open.
     *
     * @param string $error Google's answer to every write.
     */
    #[DataProvider('refusals')]
    public function test_guests_google_refuses(string $error): void {
        global $DB;
        $gen = $this->getDataGenerator();
        for ($i = 0; $i < 5; $i++) {
            $gen->create_and_enrol($this->course, 'student');
        }
        $this->calendar->errors = array_fill(0, 60, $error);
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $list = meeting_guests::of_activity($this->googlemeet);
        $this->assertSame(['refused', 'refused'], [$list->status, $list->reason]);
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS));
        $this->assertSame('held', $this->rule_status());
        $this->assertSame([], $this->room->patches());
        $this->assertCount(1, ops_status::calendar_failures());

        // Tried once a day, and reported once.
        $this->assertSame(0, $this->later(HOURSECS));
        $this->assertSame(1, $this->later(DAYSECS));
        $this->assertCount(1, ops_status::calendar_failures());
        $this->calendar->errors = [];
        $this->later(DAYSECS + 1);
        $this->assertSame('RESTRICTED', $this->level());
    }

    /**
     * Refusals that are about no address.
     *
     * @return array
     */
    public static function refusals(): array {
        return ['of the event' => ['403: Forbidden (forbidden)'], 'of every address' => ['400: Bad Request (badRequest)']];
    }

    /**
     * A quota is no refusal: the list waits, longer each time, and nobody is told that Google said no.
     */
    public function test_a_quota_is_waited_for(): void {
        $this->calendar->errors = array_fill(0, 2, '403: Calendar usage limits exceeded. (quotaExceeded)');
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $list = meeting_guests::of_activity($this->googlemeet);
        $this->assertSame(['waiting', 1], [$list->status, (int)$list->attempts]);
        $this->assertSame(1, $this->later(5 * MINSECS + 1));
        $this->assertSame(2, (int)meeting_guests::of_activity($this->googlemeet)->attempts);
        $this->assertSame(0, $this->later(5 * MINSECS + 1));
        $this->assertSame(1, $this->later(5 * MINSECS + 1));
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertSame([], ops_status::calendar_failures());
        $this->assertSame(0, (int)meeting_guests::of_activity($this->googlemeet)->attempts);
    }

    /**
     * Above the limit: staff, then who is in, then the alphabet; the guests of a person take places too.
     */
    public function test_the_limit(): void {
        set_config('meetingguestlimit', 3, 'googlemeet');
        $this->calendar->by_hand([['email' => 'speaker@example.org']]);
        $this->close_room();
        $this->assertSame(['ana@example.com', 'speaker@example.org', 'teacher@example.com'], $this->calendar->guests());
        $this->assertStringContainsString('Invited: 2. Left out: 1.', $this->state());

        // Somebody before Ana in the alphabet does not take her place; another teacher does.
        $gen = $this->getDataGenerator();
        $gen->create_and_enrol($this->course, 'student', ['email' => 'zero@example.com', 'lastname' => '0']);
        meeting_guests::changed((int)$this->googlemeet->id);
        $this->run_tasks();
        $this->assertContains('ana@example.com', $this->calendar->guests());
        $gen->create_and_enrol($this->course, 'teacher', ['email' => 'tutor@example.com']);
        meeting_guests::changed((int)$this->googlemeet->id);
        $this->run_tasks();
        $this->assertSame(['speaker@example.org', 'teacher@example.com', 'tutor@example.com'], $this->calendar->guests());
    }

    /**
     * An address two people share stays while either of them is in the course.
     */
    public function test_a_shared_address(): void {
        global $DB;
        $DB->set_field('user', 'email', 'ANA@example.com', ['id' => $this->bia->id]);
        $this->close_room();
        $this->assertSame(['ana@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->assertSame(3, $DB->count_records(meeting_guests::GUESTS));
        $this->enrolment($this->ana, ENROL_USER_SUSPENDED);
        $this->run_tasks();
        $this->assertContains('ana@example.com', $this->calendar->guests());
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS, ['userid' => $this->ana->id]));
        $this->enrolment($this->bia, ENROL_USER_SUSPENDED);
        $this->run_tasks();
        $this->assertSame(['teacher@example.com'], $this->calendar->guests());
    }

    /**
     * Another room, another organiser, or no activity: everybody goes, by the account that invited them.
     *
     * @param string $what What happens.
     */
    #[DataProvider('departures')]
    public function test_the_guests_go_with_the_activity(string $what): void {
        global $DB;
        $this->close_room();
        switch ($what) {
            case 'deleted':
                $this->setAdminUser();
                formatactions::cm((int)$this->course->id)->delete((int)$this->cm->id);
                break;
            case 'course':
                $this->setAdminUser();
                delete_course($this->course->id, false);
                break;
            case 'organiser':
                $this->setUser($this->teacher);
                $this->save(['creatoremail' => 'teacher@example.com']);
                break;
        }
        $this->assertSame(['0'], $DB->get_fieldset(meeting_guests::LISTS, 'googlemeetid', []));
        $this->assertSame(0, $DB->count_records_select(meeting_guests::GUESTS, 'userid > 0'), 'No data request finds them now.');
        foreach ($DB->get_fieldset('task_adhoc', 'customdata', []) as $customdata) {
            $this->assertStringNotContainsString('ana@example.com', $customdata);
        }

        // The account cannot be used now: it is tried again, and nothing is forgotten.
        $this->client->loggedin = false;
        $this->run_tasks();
        $this->assertCount(3, $this->calendar->guests());
        $this->assertSame(3, $DB->count_records(meeting_guests::GUESTS));
        $this->client->loggedin = true;
        $this->later(DAYSECS + 1);
        $this->assertSame([], $this->calendar->guests());
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS));
        $this->assertSame(0, $DB->count_records(meeting_guests::LISTS));
    }

    /**
     * Ways an activity lets go of its event.
     *
     * @return array
     */
    public static function departures(): array {
        return ['the activity is deleted' => ['deleted'], 'the course is deleted' => ['course'],
            'another organiser' => ['organiser']];
    }

    /**
     * An event deleted in Google has no guests to take out, and one that never answers is given up in the end.
     */
    public function test_an_event_that_is_gone(): void {
        global $DB;
        $this->close_room();
        $event = $this->calendar->event;
        $this->calendar->event = null;
        $this->later(DAYSECS + 1);
        $this->assertSame(meeting_guests::REASON_EVENT, meeting_guests::of_activity($this->googlemeet)->reason);
        $this->assertSame('TRUSTED', $this->level());

        $this->calendar->event = $event;
        $event->attendees = [];
        $this->later(DAYSECS + 1);
        $this->assertSame('RESTRICTED', $this->level());

        // Google may also answer that it was cancelled, and the organiser may take it out of the bin with its guests.
        $event->status = 'cancelled';
        $this->later(DAYSECS + 1);
        $this->assertSame('TRUSTED', $this->level());
        $event->status = 'confirmed';
        $this->later(DAYSECS + 1);
        $this->assertSame('RESTRICTED', $this->level());
        meeting_rules::release($this->googlemeet);
        $this->client->loggedin = false;
        $this->run_tasks();
        $this->later(179 * DAYSECS);
        $this->assertSame(1, $DB->count_records(meeting_guests::LISTS));
        $this->later(2 * DAYSECS);
        $this->assertSame(0, $DB->count_records(meeting_guests::LISTS));
        $message = get_string('meetingguests_log_givenup', 'googlemeet', 'abc-defg-hij');
        $this->assertContains($message, array_column(ops_status::calendar_failures(), 'message'));
    }

    /**
     * An activity back from the recycle bin takes over the people who are still on the event.
     */
    public function test_back_from_the_recycle_bin(): void {
        global $DB;
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('coursebinexpiry', WEEKSECS, 'tool_recyclebin');
        $this->close_room();
        $this->setAdminUser();
        formatactions::cm((int)$this->course->id)->delete((int)$this->cm->id);
        $bin = new \tool_recyclebin\course_bin($this->course->id);
        $items = $bin->get_items();
        $bin->restore_item(reset($items));
        $back = $DB->get_record('googlemeet', ['course' => $this->course->id], '*', MUST_EXIST);
        $this->session_at(time() + DAYSECS, (int)$back->id);
        $this->run_tasks();
        $this->assertSame('RESTRICTED', $this->level());
        $this->assertCount(3, $this->calendar->guests());
        $this->assertSame(3, $DB->count_records(meeting_guests::GUESTS));

        // They are still the plugin's: deleted again, for good, they go.
        $cm = get_coursemodule_from_instance('googlemeet', $back->id);
        formatactions::cm((int)$this->course->id)->delete((int)$cm->id);
        $this->run_tasks();
        $this->assertSame([], $this->calendar->guests());
        $this->assertSame('TRUSTED', $this->level());
    }

    /**
     * The same way back when the room could not be opened: what it was before is not lost, and is not taken for a choice.
     */
    public function test_back_from_the_recycle_bin_with_the_room_still_closed(): void {
        global $DB;
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('coursebinexpiry', WEEKSECS, 'tool_recyclebin');
        $this->close_room();
        $this->client->loggedin = false;
        $this->setAdminUser();
        formatactions::cm((int)$this->course->id)->delete((int)$this->cm->id);
        ob_start();
        $this->runAdhocTasks(apply_meeting_rules::class);
        ob_end_clean();
        $waiting = array_values(\core\task\manager::get_adhoc_tasks(apply_meeting_rules::class));
        $this->assertCount(1, $waiting, 'The room is tried again.');
        $this->assertGreaterThan(time() + DAYSECS - MINSECS, $waiting[0]->get_next_run_time());
        $record = $DB->get_record('task_adhoc', ['id' => $waiting[0]->get_id()]);
        $DB->delete_records('task_adhoc', ['id' => $record->id]);

        $this->client->loggedin = true;
        $bin = new \tool_recyclebin\course_bin($this->course->id);
        $items = $bin->get_items();
        $bin->restore_item(reset($items));
        $back = $DB->get_record('googlemeet', ['course' => $this->course->id], '*', MUST_EXIST);
        $this->session_at(time() + DAYSECS, (int)$back->id);
        $this->run_tasks();
        $DB->insert_record('task_adhoc', $record);
        $this->later(DAYSECS + 1);
        $this->assertSame('RESTRICTED', $this->level());
        meeting_rules::save((int)$back->id, ['meetingrule_access' => '']);
        $this->run_tasks();
        $this->assertSame('TRUSTED', $this->level());
        $this->assertSame([], $this->calendar->guests());
    }

    /**
     * An activity that takes the event while the old list is being emptied keeps the list.
     */
    public function test_an_event_taken_over_during_the_sync(): void {
        $this->close_room();
        meeting_guests::detach((int)$this->googlemeet->id);
        $this->calendar->journal = function (string $entry): void {
            if (str_starts_with($entry, 'write')) {
                $this->calendar->journal = null;
                meeting_guests::attach($this->googlemeet);
            }
        };
        $this->run_tasks();
        $this->assertNotNull(meeting_guests::of_activity($this->googlemeet));
        $this->later();
        $this->assertCount(3, $this->calendar->guests());
    }

    /**
     * What happens to the activity during a sync is not undone by what the sync found.
     */
    public function test_a_change_during_the_sync(): void {
        global $DB;
        $during = function (callable $act): void {
            $this->calendar->journal = function () use ($act): void {
                $this->calendar->journal = null;
                $act();
            };
            $id = (int)meeting_guests::of_activity($this->googlemeet)->id;
            ob_start();
            meeting_guests::sync($id);
            ob_end_clean();
        };
        $this->close_room();

        // Another room: it is not closed over what was found of the first.
        $during(fn() => $this->save(['meetingrule_access' => 'on', 'url' => 'https://meet.google.com/xyz-abcd-efg']));
        $this->room->log = [];
        $this->setAdminUser();
        ob_start();
        $this->runAdhocTasks(apply_meeting_rules::class);
        ob_end_clean();
        $this->setUser($this->organiser);
        $this->assertNotContains('patch accessType=RESTRICTED', $this->room->patches());
        $this->assertFalse(meeting_guests::may_close($this->googlemeet));

        // Somebody new, and then the activity goes: no row names anybody where no data request looks.
        $this->calendar->event->hangoutLink = 'https://meet.google.com/xyz-abcd-efg';
        $this->run_tasks();
        $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->googlemeet = $this->activity((int)$this->googlemeet->id);
        $during(fn() => meeting_rules::release($this->googlemeet));
        $this->assertGreaterThan(0, $DB->count_records(meeting_guests::GUESTS));
        $this->assertSame(0, $DB->count_records_select(meeting_guests::GUESTS, 'userid > 0'));
    }

    /**
     * Whoever is erased while they are being invited is not.
     */
    public function test_an_erasure_during_the_sync(): void {
        global $DB;
        $this->calendar->journal = function (): void {
            $this->calendar->journal = null;
            meeting_guests::erase([(int)$this->googlemeet->id], [(int)$this->ana->id]);
        };
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        $this->assertSame(['write +2 -0'], $this->calendar->writes());
        $this->assertSame(['bia@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS, ['userid' => $this->ana->id]));
    }

    /**
     * A list without an activity is given up also when Google never answers, and no setting starts the time again.
     */
    public function test_a_list_google_never_answers_for(): void {
        global $DB;
        $this->close_room();
        $this->calendar->readerror = '401: Invalid Credentials (authError)';
        meeting_rules::release($this->googlemeet);
        $this->run_tasks();
        $this->later(100 * DAYSECS);
        meeting_guests::changed_everywhere();
        meeting_guests::retry_for((int)$this->organiser->id);
        $this->later(79 * DAYSECS);
        $this->assertSame(1, $DB->count_records(meeting_guests::LISTS));
        $this->later(2 * DAYSECS);
        $this->assertSame(0, $DB->count_records(meeting_guests::LISTS));
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS));
    }

    /**
     * What somebody asks for while a sync fails is not put off with it.
     */
    public function test_a_retry_asked_for_during_a_failing_sync(): void {
        $this->save(['meetingrule_access' => 'on']);
        organiser_client::set_factory(function () {
            scope::after_login((int)$this->organiser->id);
            $this->client->loggedin = false;
            return $this->client;
        });
        $this->run_tasks();
        $list = meeting_guests::of_activity($this->googlemeet);
        $this->assertSame(['nopermission', 0], [$list->status, (int)$list->nextrun]);

        // Control: without it the list waits for a day, or for the login.
        $this->client->loggedin = false;
        organiser_client::set_factory(fn() => $this->client);
        $this->later();
        $this->assertGreaterThan(time(), (int)meeting_guests::of_activity($this->googlemeet)->nextrun);
        $this->client->loggedin = true;
        $this->assertSame(0, $this->later());
        scope::after_login((int)$this->organiser->id);
        $this->assertSame(1, $this->later());
        $this->assertCount(3, $this->calendar->guests());
    }

    /**
     * An address typed for another room leaves the event without guests and the new room open.
     */
    public function test_an_address_of_another_room(): void {
        $this->close_room();
        $this->save(['meetingrule_access' => 'on', 'url' => 'https://meet.google.com/xyz-abcd-efg']);
        $this->run_tasks();
        $this->assertSame([], $this->calendar->guests());
        $this->assertSame('TRUSTED', $this->level());
        $this->assertSame(meeting_guests::REASON_EVENT, meeting_guests::of_activity($this->googlemeet)->reason);
        $this->assertSame(['patch accessType=RESTRICTED', 'patch accessType=TRUSTED'], $this->room->patches());
    }

    /**
     * An erasure reaches Google, also later, and is not undone by the next sync.
     */
    public function test_an_erasure_is_final(): void {
        global $DB;
        $this->close_room();
        $context = \context_module::instance($this->cm->id);
        $this->assertSame([(int)$context->id], $this->contexts_of($this->ana));
        $this->client->loggedin = false;
        $list = new \core_privacy\local\request\approved_contextlist($this->ana, 'mod_googlemeet', [$context->id]);
        \mod_googlemeet\privacy\provider::delete_data_for_user($list);
        $this->assertSame([], $this->contexts_of($this->ana));
        $this->run_tasks();
        $this->assertContains('ana@example.com', $this->calendar->guests());

        $this->client->loggedin = true;
        $this->later(DAYSECS + 1);
        $this->assertSame(['bia@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->later(DAYSECS + 1);
        $this->assertSame(['bia@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->assertSame('RESTRICTED', $this->level(), 'Who is erased goes without opening the room.');
        $this->assertSame([], $this->contexts_of($this->ana));

        // Whoever a person invites after that is not taken out.
        $this->calendar->by_hand([['email' => 'ana@example.com']]);
        $this->later(DAYSECS + 1);
        $this->assertContains('ana@example.com', $this->calendar->guests());

        // Another address does not bring them back, nor a change of mind of the organiser.
        $DB->set_field('user', 'email', 'ana2@example.com', ['id' => $this->ana->id]);
        $this->save(['meetingrule_access' => '']);
        $this->run_tasks();
        $this->save(['meetingrule_access' => 'on']);
        $this->assertSame(meeting_guests::REASON_OFF, meeting_guests::of_activity($this->googlemeet)->reason);
        $this->assertStringContainsString(get_string('meetingaccess_state_waiting', 'googlemeet'), $this->state());
        $this->run_tasks();
        $this->assertSame(['ana@example.com', 'bia@example.com', 'teacher@example.com'], $this->calendar->guests());

        // Everybody: the room does not stay closed over nobody.
        \mod_googlemeet\privacy\provider::delete_data_for_all_users_in_context($context);
        $this->run_tasks();
        $this->assertSame(['ana@example.com'], $this->calendar->guests());
        $this->assertSame(0, $DB->count_records_select(meeting_guests::GUESTS, 'userid > 0'));
    }

    /**
     * An erasure reaches who has no answer yet, who has no usable address, and a list nobody is added to any more.
     *
     * @param string $case State of the list.
     */
    #[DataProvider('unsettled')]
    public function test_an_erasure_of_an_unsettled_guest(string $case): void {
        global $DB;
        $this->calendar->lost = (int)($case === 'sending');
        $this->calendar->unusable = $case === 'unusable' ? ['ana@example.com'] : [];
        $this->save(['meetingrule_access' => 'on']);
        $this->run_tasks();
        if ($case === 'ended') {
            $this->cause('ended', true);
            $this->run_tasks();
        }
        $ids = [(int)$this->ana->id];
        $this->assertSame(1, $DB->count_records(meeting_guests::GUESTS, ['userid' => $ids[0]]), 'Control: she has a row.');
        meeting_guests::erase([(int)$this->googlemeet->id], $ids);
        $this->calendar->unusable = [];
        $this->run_tasks();
        $this->later();
        $this->assertSame(['bia@example.com', 'teacher@example.com'], $this->calendar->guests());
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS, ['userid' => $ids[0]]));
    }

    /**
     * States of a list in which somebody is erased.
     *
     * @return array
     */
    public static function unsettled(): array {
        return ['no answer yet' => ['sending'], 'an address Google does not take' => ['unusable'],
            'after the last class' => ['ended']];
    }

    /**
     * The mark of an erasure outlives the activity, for the recycle bin, and not for ever.
     */
    public function test_the_mark_of_an_erasure_after_the_activity(): void {
        global $DB;
        $this->close_room();
        meeting_guests::erase([(int)$this->googlemeet->id], [(int)$this->ana->id]);
        $this->run_tasks();
        meeting_guests::detach((int)$this->googlemeet->id);
        $this->run_tasks();
        $this->assertSame([], $this->calendar->guests());
        meeting_guests::attach($this->googlemeet);
        $this->run_tasks();
        $this->assertSame(['bia@example.com', 'teacher@example.com'], $this->calendar->guests());
        meeting_rules::release($this->googlemeet);
        $this->run_tasks();
        $this->later(181 * DAYSECS);
        $this->assertSame(0, $DB->count_records(meeting_guests::LISTS));
        $this->assertSame(0, $DB->count_records(meeting_guests::GUESTS));
        $this->assertSame([], ops_status::calendar_failures());
    }

    /**
     * The contexts the provider finds for somebody.
     *
     * @param \stdClass $user User.
     * @return int[]
     */
    private function contexts_of(\stdClass $user): array {
        $contexts = \mod_googlemeet\privacy\provider::get_contexts_for_userid((int)$user->id)->get_contextids();
        return array_map('intval', array_values($contexts));
    }

    /**
     * The other doors of the provider: who is in a context, the export, and an erasure by a list of users.
     */
    public function test_the_privacy_provider(): void {
        $this->close_room();
        $context = \context_module::instance($this->cm->id);
        $userlist = new \core_privacy\local\request\userlist($context, 'mod_googlemeet');
        \mod_googlemeet\privacy\provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$this->teacher->id, $this->ana->id, $this->bia->id], $userlist->get_userids());

        // Who acts is not the subject.
        $this->setAdminUser();
        $list = new \core_privacy\local\request\approved_contextlist($this->ana, 'mod_googlemeet', [$context->id]);
        \mod_googlemeet\privacy\provider::export_user_data($list);
        $data = \core_privacy\local\request\writer::with_context($context)->get_data([get_string('meetingguests', 'googlemeet')]);
        $this->assertNotEmpty($data->timecreated);

        $ids = [(int)$this->ana->id, (int)$this->teacher->id];
        $approved = new \core_privacy\local\request\approved_userlist($context, 'mod_googlemeet', $ids);
        \mod_googlemeet\privacy\provider::delete_data_for_users($approved);
        $this->run_tasks();
        $this->assertSame(['bia@example.com'], $this->calendar->guests());
    }

    /**
     * No address is kept, in the tables or in the log.
     */
    public function test_no_address_is_stored(): void {
        global $DB;
        $this->close_room();
        $rows = json_encode([$DB->get_records(meeting_guests::GUESTS), $DB->get_records(meeting_guests::LISTS)]);
        $this->assertStringNotContainsString('ana@example.com', $rows);
        $this->assertStringContainsString('organiser@example.com', $rows, 'Control: what is read has the organiser.');

        $this->calendar->errors = ['403: Forbidden for ana@example.com (forbidden)'];
        $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setAdminUser();
        ob_start();
        meeting_guests::sync((int)meeting_guests::of_activity($this->googlemeet)->id);
        $trace = ob_get_clean();
        $this->assertStringContainsString('Forbidden', $trace);
        $this->assertStringNotContainsString('ana@example.com', $trace);
        $this->calendar->errors = ['503: Backend Error for ana@example.com (backendError)'];
        ob_start();
        meeting_guests::sync((int)meeting_guests::of_activity($this->googlemeet)->id);
        $trace = ob_get_clean();
        $this->assertStringContainsString('Backend Error', $trace);
        $this->assertStringNotContainsString('ana@example.com', $trace);
    }

    /**
     * Under the join button everybody reads about themselves, and nobody about somebody else.
     */
    public function test_the_line_under_the_button(): void {
        global $DB;
        $invited = static fn(string $address): string => get_string('meetingaccess_you_invited', 'googlemeet', $address);
        $notinvited = get_string('meetingaccess_you_notinvited', 'googlemeet');
        $line = function (?\stdClass $user, ?\stdClass $googlemeet = null): string {
            $this->setUser($user);
            return meeting_guests::line($googlemeet ?? $this->googlemeet)['text'];
        };
        $this->assertSame('', $line($this->ana), 'Without the choice there is nothing to say.');
        $this->setUser($this->organiser);
        $this->close_room();
        $this->assertSame($invited('ana@example.com'), $line($this->ana));
        $this->assertSame($invited('teacher@example.com'), $line($this->teacher));
        $this->assertSame('', $line($this->organiser));
        $this->setGuestUser();
        $this->assertSame('', meeting_guests::line($this->googlemeet)['text']);

        // Enrolled after the last sync, or with an address Google does not have yet.
        $late = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assertSame($notinvited, $line($late));
        $DB->set_field('user', 'email', 'other@example.com', ['id' => $this->bia->id]);
        $this->assertSame($notinvited, $line(\core_user::get_user($this->bia->id)));

        // The class of a copy, which has the room and not the event.
        $this->setAdminUser();
        $copy = formatactions::cm((int)$this->course->id)->duplicate((int)$this->cm->id);
        $copied = $this->activity((int)$copy->instance);
        $this->assertSame($notinvited, $line($this->ana, $copied));
        $this->setUser($this->teacher);
        $notice = meeting_rules::notice($copied, \context_module::instance($copy->id));
        $this->assertStringContainsString(get_string('meetingaccess_closedelsewhere', 'googlemeet'), $notice);

        // Somebody who looks through the eyes of a student is not told their address.
        $this->setAdminUser();
        \core\session\manager::loginas($this->ana->id, \context_system::instance());
        $this->assertSame('', meeting_guests::line($this->googlemeet)['text']);
    }

    /**
     * The link to another Google account is offered only to who can use it.
     */
    public function test_the_link_to_another_account(): void {
        global $CFG, $DB;
        $this->close_room();
        $this->setUser($this->ana);
        $url = static fn(): string => meeting_guests::line($GLOBALS['DB']->get_record('googlemeet', []))['linkurl'];
        $this->assertSame('', $url());
        $issuer = new \core\oauth2\issuer(0, (object)['name' => 'Google', 'baseurl' => 'https://accounts.google.com',
            'clientid' => 'x', 'clientsecret' => 'x', 'image' => '', 'enabled' => 1,
            'showonloginpage' => \core\oauth2\issuer::LOGINONLY, 'servicetype' => 'google', 'loginscopes' => 'openid',
            'loginscopesoffline' => 'openid']);
        $issuer->create();
        $DB->insert_record('oauth2_endpoint', (object)['timecreated' => 1, 'timemodified' => 1, 'usermodified' => 2,
            'name' => 'userinfo_endpoint', 'url' => 'https://example.com/userinfo', 'issuerid' => $issuer->get('id')]);
        set_config('issuerid', $issuer->get('id'), 'googlemeet');
        $this->assertSame('', $url(), 'The login with Google is off.');
        $CFG->auth = 'manual,oauth2';
        \core\session\manager::gc();
        get_enabled_auth_plugins(true);
        $this->assertStringContainsString('/auth/oauth2/linkedlogins.php', $url());
        $DB->insert_record('auth_oauth2_linked_login', (object)['timecreated' => 1, 'timemodified' => 1, 'usermodified' => 2,
            'userid' => $this->ana->id, 'issuerid' => $issuer->get('id'), 'username' => 'ana@example.com',
            'email' => 'ana@example.com', 'confirmtoken' => '']);
        $this->assertSame('', $url(), 'It is linked already.');
    }

    /**
     * The form offers the choice with its help, says how it stands, and warns of the others who use the room.
     */
    public function test_the_form(): void {
        global $PAGE;
        $form = function (): \MoodleQuickForm {
            global $PAGE;
            $PAGE = new \moodle_page();
            $PAGE->set_course($this->course);
            $current = (object)((array)$this->activity((int)$this->googlemeet->id) + ['instance' => $this->googlemeet->id,
                'coursemodule' => $this->cm->id, 'section' => 0, 'modulename' => 'googlemeet', 'update' => $this->cm->id]);
            $form = new \mod_googlemeet_mod_form($current, 0, $this->cm, $this->course);
            return (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
        };
        $mform = $form();
        $this->assertFalse($mform->elementExists('meetingrule_recording'), 'The other rules have a switch of their own.');
        $this->assertFalse($mform->elementExists('meetingaccess_others'));
        foreach (array_column($mform->getElement('meetingrule_access')->_options, 'text') as $label) {
            $this->assertStringContainsString("* **{$label}**", get_string('meetingrule_access_help', 'googlemeet'));
        }
        $this->close_room();
        $this->setAdminUser();
        formatactions::cm((int)$this->course->id)->duplicate((int)$this->cm->id);
        $this->setUser($this->organiser);
        $mform = $form();
        $this->assertSame(['on'], (array)$mform->getElement('meetingrule_access')->getSelected());
        $this->assertStringContainsString('Invited: 3.', $mform->getElement('meetingrules_state_access')->_text);
        $this->assertStringContainsString('1', $mform->getElement('meetingaccess_others')->_text);

        $this->setUser($this->teacher);
        $text = $form()->getElement('meetingrules_access')->_text;
        $this->assertSame(get_string('meetingrule_access_on', 'googlemeet'), $text);
        $this->setUser($this->organiser);
        set_config('meetingaccess', 0, 'googlemeet');
        $this->assertFalse($form()->elementExists('headermeetingrules'));
    }

    /**
     * When a list is due: after a change, before a class and once a day; and a site without lists asks two questions.
     */
    public function test_when_a_list_is_due(): void {
        global $DB;
        $reads = $DB->perf_get_reads();
        meeting_guests::sync_due();
        $this->assertSame(2, $DB->perf_get_reads() - $reads);

        $this->close_room();
        $this->assertSame(0, $this->later(2 * HOURSECS));
        $this->session_at(time() + 30 * MINSECS, (int)$this->googlemeet->id);
        $this->assertSame(1, $this->later(MINSECS));
        $this->assertSame(0, $this->later(MINSECS), 'Once before a class.');
        $this->session_at(time() + 3 * DAYSECS, (int)$this->googlemeet->id);
        $this->assertSame(0, $this->later(22 * HOURSECS));
        $this->assertSame(1, $this->later(2 * HOURSECS));
    }

    /**
     * A list that breaks does not keep the others waiting.
     */
    public function test_a_broken_list_is_put_aside(): void {
        global $DB;
        $this->close_room();
        $now = time();
        $DB->insert_record(meeting_guests::LISTS, (object)['googlemeetid' => 0, 'eventid' => 'YnJva2Vu', 'url' => '',
            'creatoruserid' => $this->organiser->id, 'creatoremail' => 'organiser@example.com', 'timechanged' => $now - DAYSECS]);
        $listid = (int)$DB->get_field(meeting_guests::LISTS, 'id', ['eventid' => 'YnJva2Vu']);
        $DB->insert_record(meeting_guests::GUESTS, (object)['listid' => $listid, 'userid' => $this->ana->id,
            'addresshash' => 'x', 'status' => 'in']);
        organiser_client::set_factory(static function (): void {
            throw new \Error('A bug.');
        });
        $this->assertSame(1, $this->later(MINSECS));
        $this->assertGreaterThan($now, (int)$DB->get_field(meeting_guests::LISTS, 'nextrun', ['id' => $listid]));
        organiser_client::set_factory(fn() => $this->client);
        $this->assertSame(1, $this->later(DAYSECS + 1) - 1, 'Both lists are served.');
    }
}
