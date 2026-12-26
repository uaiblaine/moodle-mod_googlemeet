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
use mod_googlemeet\local\group_choice;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\room_creation;
use mod_googlemeet\local\schedule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');
require_once(__DIR__ . '/fixtures/group_activity.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');
require_once(__DIR__ . '/fixtures/settings_form.php');

/**
 * Which group an activity may be given, by the form and by the save, and what comes of its room.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(group_choice::class)]
#[CoversClass(schedule::class)]
#[CoversClass(\mod_googlemeet_mod_form::class)]
#[CoversFunction('googlemeet_add_instance')]
#[CoversFunction('googlemeet_update_instance')]
final class group_choice_test extends \advanced_testcase {
    use group_activity;
    use offline_issuer;
    use settings_form;

    /**
     * The activity of the group Morning, with a class tomorrow. An editing teacher is logged in.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->build_group_activity();
        $this->setUser($this->people['editing']);
    }

    /**
     * Send the settings form as the current user and, when it has nothing to say, save it as core does.
     *
     * The save is asked too when the form refuses: it must refuse the same, and leave the activity as it is.
     *
     * @param array $changes Fields the person changes.
     * @param \stdClass|null $googlemeet Activity record, the one of the test by default.
     * @return string[] Fields the form refuses.
     */
    private function save(array $changes, ?\stdClass $googlemeet = null): array {
        global $DB;
        $stored = $DB->get_record('googlemeet', ['id' => ($googlemeet ?? $this->googlemeet)->id], '*', MUST_EXIST);
        $cmid = (int)get_coursemodule_from_instance('googlemeet', $stored->id)->id;
        $opened = [];
        foreach (['url', 'creatoremail', 'recordingfilter', 'groupid', 'guestallgroups'] as $field) {
            $opened += [$field => (string)$stored->$field, "{$field}shown" => (string)$stored->$field];
        }
        [$errors, $posted] = $this->submit($cmid, $changes + $opened);
        $refused = false;
        try {
            // The day of its class, which a test of the group does not move.
            googlemeet_update_instance((object)(['eventdate' => time() + DAYSECS] + $posted + (array)$stored));
        } catch (\moodle_exception $e) {
            $this->assertContains($e->errorcode, ['group_changedenied', 'drivesource_changedenied', 'creatoremail_notyours']);
            $refused = true;
            $this->assertEquals($stored, $DB->get_record('googlemeet', ['id' => $stored->id]));
        }
        $this->assertSame((bool)$errors, $refused, 'The form and the save say the same.');
        rebuild_course_cache($this->course->id, true);
        return $errors;
    }

    /**
     * The groups the form offers, by name.
     *
     * @return string[]
     */
    private function offered(): array {
        return array_values(group_choice::options($this->context, (int)$this->course->id, $this->stored()));
    }

    /**
     * An activity is given another group, or everybody, while nothing happened in it.
     */
    public function test_the_group_is_changed_before_the_first_class(): void {
        $this->assertSame(['Everybody in the course', 'Evening', 'Morning'], $this->offered());
        $this->assertSame([], $this->save(['groupid' => $this->groups['evening']->id]));
        $this->assertEquals($this->groups['evening']->id, $this->stored()->groupid);
        $this->assertSame(['editing', 'otherstudent', 'otherteacher'], $this->who_enters());
        $this->assertSame([], $this->save(['groupid' => 0]));
        $this->assertEquals(0, $this->stored()->groupid);
    }

    /**
     * Once there is something of its people in it, the group stays.
     *
     * @param string $case What there is.
     * @param bool $frozen Whether it counts.
     */
    #[DataProvider('histories')]
    public function test_the_group_stays_with_its_history(string $case, bool $frozen): void {
        global $DB;
        $id = (int)$this->googlemeet->id;
        $row = ['googlemeetid' => $id, 'eventid' => 1, 'participanttype' => 'signedin', 'timejoined' => 1, 'timeleft' => 2,
            'durationseconds' => 1, 'sessions' => 1, 'timecreated' => 1, 'timemodified' => 1];
        $attended = static fn(string $matchedby, int $userid): int
            => $DB->insert_record('googlemeet_attendance', (object)($row + ['matchedby' => $matchedby, 'userid' => $userid]));
        match ($case) {
            'nothing' => null,
            'recording' => $this->add_recording(),
            'trashed' => $this->add_recording(['deleted' => 1]),
            'attendance' => $attended('email', (int)$this->people['student']->id),
            'erased' => $attended(local\attendance\service::MATCH_ERASED, 0),
            'class' => $this->add_class($id, time() - MINSECS),
            'classwithoutroom' => [$this->store(['url' => '']), $this->add_class($id, time() - MINSECS)],
        };
        $this->assertSame($frozen, group_choice::has_history($this->stored()));
        $this->assertSame($frozen ? ['groupid'] : [], $this->save(['groupid' => $this->groups['evening']->id]));
        $this->assertEquals($this->groups[$frozen ? 'morning' : 'evening']->id, $this->stored()->groupid);
        // The rest of the activity is saved as always.
        $this->assertSame([], $this->save(['name' => 'Other name']));
        $this->assertSame('Other name', $this->stored()->name);
    }

    /**
     * Cases of {@see self::test_the_group_stays_with_its_history()}.
     *
     * @return array[]
     */
    public static function histories(): array {
        return [
            'nothing yet' => ['nothing', false],
            'a recording' => ['recording', true],
            'one in the trash' => ['trashed', true],
            'attendance' => ['attendance', true],
            'attendance erased since' => ['erased', true],
            'a class that began' => ['class', true],
            'a class that had no room' => ['classwithoutroom', false],
        ];
    }

    /**
     * Something that happens between the check of the form and the write is seen by the write.
     */
    public function test_the_history_is_read_again_under_the_lock(): void {
        $before = $this->stored();
        $posted = (object)(['groupid' => (int)$this->groups['evening']->id, 'days' => null] + (array)$before);
        $this->assertSame([], group_choice::denied($before, (array)$posted, (int)$this->course->id));
        $this->add_class((int)$before->id, time() - MINSECS);
        try {
            schedule::save_edited($posted);
            $this->fail('The group was changed after the first class.');
        } catch (\moodle_exception $e) {
            $this->assertSame('group_changedenied', $e->errorcode);
        }
        $this->assertEquals($before, $this->stored());
    }

    /**
     * Who does not see all groups gives an activity only to one of theirs; nobody to the group of another course.
     */
    public function test_which_groups_are_offered(): void {
        global $DB;
        $elsewhere = $this->getDataGenerator()->create_group(['courseid' => $this->getDataGenerator()->create_course()->id]);
        $this->assertSame(['groupid'], $this->save(['groupid' => $elsewhere->id]));
        $this->assertSame(['groupid'], $this->save(['groupid' => group_fence::LOST]));
        $this->assertSame(['groupid'], $this->save(['groupid' => 999999]));

        $this->set_permission('editingteacher', 'moodle/site:accessallgroups', CAP_PROHIBIT);
        groups_add_member($this->groups['morning']->id, $this->people['editing']->id);
        // A group whose members nobody sees is still the group of who is in it.
        $DB->set_field('groups', 'visibility', GROUPS_VISIBILITY_NONE, ['id' => $this->groups['morning']->id]);
        $this->setUser($this->people['editing']);
        $this->assertSame(['Everybody in the course', 'Morning'], $this->offered());
        $this->assertSame(['groupid'], $this->save(['groupid' => $this->groups['evening']->id]));
        $this->assertSame([], $this->save(['groupid' => 0]));
        $this->assertSame([], $this->save(['groupid' => $this->groups['morning']->id]));

        // One that takes no part in activities is offered only where it already is.
        $this->setAdminUser();
        $DB->set_field('groups', 'participation', 0, ['id' => $this->groups['evening']->id]);
        $this->assertSame(['Everybody in the course', 'Morning'], $this->offered());
        $this->store(['groupid' => $this->groups['evening']->id]);
        $this->assertEqualsCanonicalizing(['Everybody in the course', 'Evening', 'Morning'], $this->offered());
    }

    /**
     * A group that is gone closes the activity until who sees all groups chooses again, history or not.
     */
    public function test_a_group_that_is_gone_is_chosen_again(): void {
        global $DB;
        $this->add_recording();
        groups_delete_group($this->groups['morning']);
        foreach ([(int)$this->groups['morning']->id, group_fence::LOST] as $groupid) {
            $this->store(['groupid' => $groupid]);
            $this->assertContains('Closed: its group is not in this course', $this->offered());
            // A save that leaves it alone does not open it.
            $this->assertSame([], $this->save(['name' => 'Still closed']));
            $this->assertEquals($groupid, $this->stored()->groupid);
            $this->assertSame(['editing'], $this->who_enters());
            $this->assertSame([], $this->save(['groupid' => $this->groups['evening']->id]));
            $this->assertEquals($this->groups['evening']->id, $this->stored()->groupid);
        }

        $this->store(['groupid' => group_fence::LOST]);
        $this->set_permission('editingteacher', 'moodle/site:accessallgroups', CAP_PROHIBIT);
        $this->setUser($this->people['editing']);
        foreach ([0, (int)$this->groups['evening']->id] as $groupid) {
            $denied = group_choice::denied($this->stored(), ['groupid' => $groupid], (int)$this->course->id);
            $this->assertSame(['groupid'], array_keys($denied));
        }
    }

    /**
     * The meeting is in the account of its organiser: a group they may not enter waits until another one is named.
     */
    public function test_the_organiser_must_fit_the_group(): void {
        global $DB;
        $this->configure_offline_issuer();
        $this->store(['creatoruserid' => $this->people['teacher']->id, 'creatoremail' => 'teacher@example.com']);
        $evening = ['groupid' => $this->groups['evening']->id];
        $this->assertSame(['groupid'], $this->save($evening));
        $this->assertSame(['groupid'], $this->save(['groupid' => 0]), 'They hold the room of their group only.');
        // The editing teacher takes the room over in the same save.
        $this->assertSame([], $this->save($evening + ['creatoremail' => 'editing@example.com']));
        $this->assertEquals($this->groups['evening']->id, $this->stored()->groupid);
        $this->assertEquals($this->people['editing']->id, $this->stored()->creatoruserid);
        // Their own room goes to any group.
        $this->assertSame([], $this->save(['groupid' => $this->groups['morning']->id]));

        // Neither does it stay with one who may enter none of the groups, nor once their group is gone.
        $this->store(['creatoruserid' => $this->people['teacher']->id, 'creatoremail' => 'teacher@example.com']);
        $this->leave('teacher');
        $this->assertSame(['groupid'], $this->save($evening));
        groups_delete_group($this->groups['morning']);
        $this->assertSame(['groupid'], $this->save($evening));
        // One who left the course keeps nobody from changing it.
        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $manual->unenrol_user($instance, $this->people['teacher']->id);
        $this->assertSame([], $this->save($evening));
    }

    /**
     * The class of a group stays in its history when its activity is given another date, before anything of it arrives.
     */
    public function test_another_date_does_not_forget_the_class(): void {
        global $DB;
        $yesterday = usergetmidnight(time()) - DAYSECS;
        $sessions = [];
        foreach (['morning' => (int)$this->groups['morning']->id, 'everybody' => 0] as $case => $groupid) {
            $activity = (object)['course' => $this->course->id, 'name' => "Class $case", 'groupid' => $groupid,
                'url' => 'https://meet.google.com/one-date-' . substr($case, 0, 3), 'creatoremail' => 'editing@example.com',
                'eventdate' => $yesterday, 'starthour' => 9, 'endhour' => 10];
            $id = (int)$this->getDataGenerator()->create_module('googlemeet', $activity)->id;
            $record = $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
            $this->assertSame(1, $DB->count_records('googlemeet_events', ['googlemeetid' => $id]));
            $this->assertSame([], $this->save(['eventdate' => $yesterday + WEEKSECS, 'starthour' => 9, 'endhour' => 10], $record));
            $sessions[$case] = $DB->count_records('googlemeet_events', ['googlemeetid' => $id]);
            $evening = $this->save(['groupid' => (int)$this->groups['evening']->id], $record);
            $this->assertSame($groupid ? ['groupid'] : [], $evening, $case);
        }
        $this->assertSame(['morning' => 2, 'everybody' => 1], $sessions);
    }

    /**
     * Two activities for different people never have one room, whichever is saved.
     */
    public function test_a_room_is_of_one_group(): void {
        // An activity with a room has an organiser too: the form asks for one.
        $room = $this->googlemeet->url;
        $move = ['url' => $room, 'creatoremail' => 'editing@example.com'];
        $other = $this->add_activity(['groupid' => $this->groups['evening']->id]);
        $this->assertSame(['url'], $this->save($move, $other));
        $open = $this->add_activity();
        $this->assertSame(['url'], $this->save($move, $open));
        // Another activity of the same group may have it, and then neither goes to another group alone.
        $same = $this->add_activity(['groupid' => $this->groups['morning']->id]);
        $this->assertSame([], $this->save($move, $same));
        $this->store(['eventid' => 'ZXZlbnQ']);
        $this->assertSame(['groupid'], $this->save(['groupid' => $this->groups['evening']->id]));

        // Neither does a new activity take the room of another group.
        $new = ['course' => (int)$this->course->id, 'url' => $room];
        $this->assertSame(['url'], array_keys(group_choice::denied(null, $new, (int)$this->course->id)));
        $new['groupid'] = $this->groups['morning']->id;
        $this->assertSame([], group_choice::denied(null, $new, (int)$this->course->id));
        $this->expectExceptionMessage(get_string('group_changedenied', 'googlemeet'));
        $this->add_activity(['url' => $room]);
    }

    /**
     * A save that is refused has told Google nothing: what the room does goes on.
     */
    public function test_a_refused_save_leaves_the_rules(): void {
        global $DB;
        set_config('meetingrules', 1, 'googlemeet');
        $this->store(['eventid' => 'ZXZlbnQ', 'creatoruserid' => $this->people['editing']->id,
            'creatoremail' => 'editing@example.com']);
        $rule = (object)['googlemeetid' => $this->googlemeet->id, 'rule' => 'recording', 'choice' => 'on', 'status' => 'applied',
            'found' => 'OFF', 'written' => 'ON', 'timemodified' => time()];
        $rule->id = $DB->insert_record(meeting_rules::TABLE, $rule);
        $other = $this->add_activity(['groupid' => $this->groups['evening']->id]);
        $this->assertSame(['url'], $this->save(['url' => $other->url]));
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(task\apply_meeting_rules::class));
        $this->assertSame('ON', $DB->get_field(meeting_rules::TABLE, 'written', ['id' => $rule->id]));
        // Control: a room of nobody else is accepted, and the old one goes back to what it was.
        $this->assertSame([], $this->save(['url' => 'https://meet.google.com/zzz-zzzz-zzz']));
        $this->assertNotSame([], \core\task\manager::get_adhoc_tasks(task\apply_meeting_rules::class));
    }

    /**
     * A copy given another group starts over: neither the room nor the organiser of the original comes with it.
     */
    public function test_a_copy_for_another_group_has_no_room(): void {
        global $DB;
        $this->setAdminUser();
        $this->store(['eventid' => 'ZXZlbnQ', 'creatoruserid' => $this->people['editing']->id,
            'creatoremail' => 'editing@example.com', 'recordingfilter' => 'Morning', 'originalname' => 'Class · Morning']);
        $copy = formatactions::cm((int)$this->course->id)->duplicate($this->cm->id);
        $read = fn(): \stdClass => $DB->get_record('googlemeet', ['id' => $copy->instance], '*', MUST_EXIST);
        $before = $read();
        $this->assertEquals([$this->groups['morning']->id, $this->googlemeet->url], [$before->groupid, $before->url]);
        $this->assertSame(room_creation::NEED_COPY, room_creation::need($before));
        $this->assertSame('editing@example.com', $before->creatoremail);

        // With the same group it goes on in the room of its group.
        $this->assertSame([], $this->save(['name' => 'Copy'], $before));
        $this->assertSame($this->googlemeet->url, $read()->url);

        $this->assertSame([], $this->save(['groupid' => $this->groups['evening']->id, 'name' => 'Class · Evening'], $before));
        $after = $read();
        $this->assertEquals($this->groups['evening']->id, $after->groupid);
        $this->assertSame(['', '', '0'], [$after->url, $after->creatoremail, $after->creatoruserid]);
        $this->assertSame('', (string)$after->recordingfilter);
        $this->assertSame('Class · Evening', $after->searchname);
        $this->assertSame(room_creation::NEED_NONE, room_creation::need($after));
        // The teacher of the other group may create its room now.
        $context = \context_module::instance($copy->id);
        $this->setUser($this->people['otherteacher']);
        $this->assertTrue(room_creation::may_create($after, $context));
        // The original is as it was.
        $this->assertEquals($this->googlemeet, $this->stored());
    }

    /**
     * A copy that came with recordings stays with their group.
     */
    public function test_a_copy_with_recordings_stays(): void {
        global $DB;
        $this->setAdminUser();
        $this->add_recording();
        $copy = formatactions::cm((int)$this->course->id)->duplicate($this->cm->id);
        $record = $DB->get_record('googlemeet', ['id' => $copy->instance], '*', MUST_EXIST);
        $this->assertTrue($DB->record_exists('googlemeet_recordings', ['googlemeetid' => $record->id]));
        $this->assertSame(['groupid'], $this->save(['groupid' => $this->groups['evening']->id], $record));
    }

    /**
     * A settings page opened before somebody else changed the group does not take that back.
     */
    public function test_a_form_opened_before_the_change(): void {
        $this->store(['creatoruserid' => $this->people['editing']->id, 'creatoremail' => 'editing@example.com']);
        $old = ['groupid' => (int)$this->groups['morning']->id, 'groupidshown' => (int)$this->groups['morning']->id,
            'guestallgroups' => 0, 'guestallgroupsshown' => 0];
        $this->store(['groupid' => $this->groups['evening']->id, 'guestallgroups' => 1]);
        $this->assertSame([], $this->save(['name' => 'From an old page'] + $old));
        $after = $this->stored();
        $this->assertSame('From an old page', $after->name);
        $this->assertEquals([$this->groups['evening']->id, 1], [$after->groupid, $after->guestallgroups]);
    }

    /**
     * Who is invited besides the group is the organiser's to choose, like the rule it belongs to.
     */
    public function test_who_chooses_the_other_guests(): void {
        $this->store(['creatoruserid' => $this->people['teacher']->id, 'creatoremail' => 'teacher@example.com']);
        $this->assertSame(['guestallgroups'], $this->save(['guestallgroups' => 1]));
        $this->store(['creatoruserid' => $this->people['editing']->id, 'creatoremail' => 'editing@example.com']);
        $this->assertSame([], $this->save(['guestallgroups' => 1]));
        $this->assertEquals(1, $this->stored()->guestallgroups);
    }

    /**
     * What the settings form shows of the group in each state.
     */
    public function test_the_form(): void {
        global $PAGE;
        $element = function (): array {
            [$form, $data] = $this->settings_form((int)$this->cm->id);
            $form->set_data($data);
            $quickform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
            return [$quickform->getElement('groupid')->isFrozen(), (string)$quickform->getElementValue('groupidshown'),
                $quickform->elementExists('group_note') ? $quickform->getElement('group_note')->toHtml() : ''];
        };
        $morning = (string)$this->groups['morning']->id;
        $this->assertSame([false, $morning, ''], $element());
        $this->add_class((int)$this->googlemeet->id, time() - MINSECS);
        $this->assertSame([true, $morning, get_string('group_frozen', 'googlemeet')], $element());
        groups_delete_group($this->groups['morning']);
        $this->assertSame([false, $morning, get_string('group_gone_note', 'googlemeet')], $element());

        // A course without groups has nothing to choose, for a new activity or an old one.
        groups_delete_group($this->groups['evening']);
        $this->store(['groupid' => 0]);
        foreach ([false, true] as $isnew) {
            [$form] = $this->settings_form((int)$this->cm->id, $isnew);
            $quickform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
            $this->assertFalse($quickform->elementExists('groupid'));
        }
    }
}
