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
use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\meeting_rules_form;
use mod_googlemeet\local\organiser_exception;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recordings;
use mod_googlemeet\local\room_creation;
use mod_googlemeet\local\room_settings;
use mod_googlemeet\local\sync_log;
use mod_googlemeet\local\sync_manager;
use mod_googlemeet\local\view_page;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/group_activity.php');
require_once(__DIR__ . '/fixtures/meeting_access_testable_client.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');
require_once(__DIR__ . '/fixtures/recording_locator_fake_meet_source.php');
require_once(__DIR__ . '/fixtures/room_calendar_fake.php');

/**
 * The teacher who edits nothing in the course and holds the room of their own group: what that gives them, and what not.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(creator::class)]
#[CoversClass(sync_manager::class)]
#[CoversClass(room_settings::class)]
#[CoversClass(meeting_rules_form::class)]
#[CoversClass(view_page::class)]
#[CoversClass(\mod_googlemeet\form\room_settings::class)]
#[CoversFunction('googlemeet_extend_settings_navigation')]
final class group_holder_test extends \advanced_testcase {
    use group_activity;
    use offline_issuer;

    /**
     * The activity of the group Morning, on a site that offers every meeting rule.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        foreach (['meetingrules', 'meetingaccess'] as $setting) {
            set_config($setting, 1, 'googlemeet');
        }
        $this->build_group_activity();
    }

    /**
     * Make somebody the organiser of the room, with its event in their calendar.
     *
     * @param string $key Person.
     * @return void
     */
    private function organised_by(string $key): void {
        $this->store(['eventid' => 'ZXZlbnQ', 'creatoruserid' => $this->people[$key]->id,
            'creatoremail' => $this->people[$key]->email]);
    }

    /**
     * Be somebody, in a request of their own.
     *
     * @param string $key Person.
     * @return void
     */
    private function be(string $key): void {
        get_fast_modinfo(0, 0, true);
        $this->setUser($this->people[$key]);
    }

    /**
     * Call a service of the activity as the current user.
     *
     * @param string $function Function, without the component.
     * @param array $args Arguments besides the course module.
     * @return string|null Code of the error, null when it went well.
     */
    private function call(string $function, array $args = []): ?string {
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function("mod_googlemeet_$function", ['coursemoduleid' => $this->cm->id] + $args);
        return $result['error'] ? $result['exception']->errorcode : null;
    }

    /**
     * Whether somebody may sync, in each case that changes the answer.
     *
     * @param string $who Person.
     * @param string $case What changes.
     * @param bool $may Expected answer.
     * @param string $problem Expected problem as an organiser.
     */
    #[DataProvider('holders')]
    public function test_who_may_hold_the_room(string $who, string $case, bool $may, string $problem): void {
        match ($case) {
            '' => null,
            'everybody' => $this->store(['groupid' => 0]),
            'left' => $this->leave($who),
            'gone' => groups_delete_group($this->groups['morning']),
            'nocapability' => $this->set_permission('teacher', 'mod/googlemeet:holdroom', CAP_PROHIBIT),
            'allgroups' => $this->set_permission('teacher', 'moodle/site:accessallgroups', CAP_ALLOW),
        };
        $user = $this->people[$who];
        $this->assertSame($may, creator::may_sync($this->googlemeet, $this->context, (int)$user->id));
        $this->assertSame($may, sync_manager::can_request($this->googlemeet, $this->context, (int)$user->id));
        $asorganiser = (object)(['creatoremail' => $user->email, 'creatoruserid' => $user->id] + (array)$this->googlemeet);
        $this->assertSame($problem, creator::problem($asorganiser, $user));
    }

    /**
     * Cases of {@see self::test_who_may_hold_the_room()}.
     *
     * @return array[]
     */
    public static function holders(): array {
        return [
            'the teacher of the group' => ['teacher', '', true, ''],
            'in an activity for everybody' => ['teacher', 'everybody', false, creator::PROBLEM_CAPABILITY],
            'who left the group' => ['teacher', 'left', false, creator::PROBLEM_GROUP],
            'of a group that is gone' => ['teacher', 'gone', false, creator::PROBLEM_GROUP],
            'without the capability' => ['teacher', 'nocapability', false, creator::PROBLEM_CAPABILITY],
            'a teacher of another group' => ['otherteacher', '', false, creator::PROBLEM_GROUP],
            'one who sees all groups and is in none' => ['otherteacher', 'allgroups', false, creator::PROBLEM_CAPABILITY],
            'a student of the group' => ['student', '', false, creator::PROBLEM_CAPABILITY],
            'an editing teacher' => ['editing', '', true, ''],
            'an editing teacher, for everybody' => ['editing', 'everybody', true, ''],
        ];
    }

    /**
     * An editing teacher who does not see all groups is no exception in the activity of a group they are not in.
     */
    public function test_an_editing_teacher_who_does_not_see_all_groups(): void {
        global $DB;
        $this->set_permission('editingteacher', 'moodle/site:accessallgroups', CAP_PROHIBIT);
        $user = $this->people['editing'];
        $this->assertTrue(has_capability('mod/googlemeet:syncgoogledrive', $this->context, $user));
        $this->assertFalse(creator::may_sync($this->googlemeet, $this->context, (int)$user->id));
        $this->assertSame('left', (new organiser_exception(creator::PROBLEM_LEFT))->problem);
        $this->assertSame(
            get_string('syncproblem_group', 'googlemeet'),
            (new organiser_exception(creator::PROBLEM_GROUP))->getMessage()
        );
        groups_add_member($this->groups['morning']->id, $user->id);
        $this->assertTrue(creator::may_sync($this->googlemeet, $this->context, (int)$user->id));
    }

    /**
     * Who syncs by their role needs to edit recordings too, as before there were groups.
     */
    public function test_the_role_that_syncs_edits_recordings(): void {
        global $DB;
        $user = $this->people['editing'];
        $this->assertTrue(sync_manager::can_request($this->googlemeet, $this->context, (int)$user->id));
        $this->set_permission('editingteacher', 'mod/googlemeet:editrecording', CAP_PROHIBIT);
        $this->assertTrue(creator::may_sync($this->googlemeet, $this->context, (int)$user->id));
        $this->assertFalse(sync_manager::can_request($this->googlemeet, $this->context, (int)$user->id));
        $this->be('editing');
        $this->assertSame('nopermissions', $this->call('request_sync'));
    }

    /**
     * They ask for a sync and follow it, and edit neither recordings nor attendance.
     */
    public function test_they_sync_and_edit_nothing(): void {
        global $DB;
        $this->organised_by('teacher');
        $recording = $this->add_recording();
        $this->assertFalse(has_capability('mod/googlemeet:editrecording', $this->context, $this->people['teacher']));

        $this->be('otherteacher');
        $this->assertSame('requireloginerror', $this->call('request_sync'));
        $this->assertFalse($DB->record_exists(sync_log::TABLE, ['googlemeetid' => $this->googlemeet->id]));
        $this->be('teacher');
        $this->assertNull($this->call('request_sync'));
        $this->assertNull($this->call('get_sync_status'));
        $this->assertTrue($DB->record_exists(sync_log::TABLE, ['googlemeetid' => $this->googlemeet->id]));

        // Nothing else of what an editing teacher does with recordings.
        $this->assertSame('nopermissions', $this->call('showhide_recording', ['recordingid' => $recording->id]));
        $this->assertSame('nopermissions', $this->call('trash_recording', ['recordingid' => $recording->id]));
        $this->assertSame('nopermissions', $this->call('search_drive_videos', ['sessionid' => 1, 'query' => '']));
        $this->assertEquals($recording, $DB->get_record('googlemeet_recordings', ['id' => $recording->id]));
        $this->assertFalse(has_capability('mod/googlemeet:manageattendance', $this->context));

        // In the activity of everybody they ask for nothing.
        $this->store(['groupid' => 0]);
        $this->be('teacher');
        $this->assertSame('nopermissions', $this->call('request_sync'));
        $this->assertSame('nopermissions', $this->call('get_sync_status'));
    }

    /**
     * The sync that runs as them stores what it found, until they leave the group.
     */
    public function test_the_sync_stores_as_them(): void {
        global $DB;
        $this->organised_by('teacher');
        $file = (object)['recordingId' => 'file1', 'name' => 'Class', 'createdTime' => time(), 'duration' => '01:00:00',
            'webViewLink' => 'https://drive.google.com/file/d/file1/view'];
        $this->be('teacher');
        recordings::sync_recordings((int)$this->googlemeet->id, [$file], true);
        $this->assertSame(1, $DB->count_records('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id]));
        $this->leave('teacher');
        $this->expectException(\required_capability_exception::class);
        recordings::sync_recordings((int)$this->googlemeet->id, [$file], true);
    }

    /**
     * The button of the page queues the sync for them, and does nothing for the teachers of other groups.
     */
    public function test_the_button_of_the_page(): void {
        global $DB;
        $this->organised_by('teacher');
        $press = function (string $key): bool {
            global $DB;
            $this->be($key);
            $_POST = ['sync' => 1, 'sesskey' => sesskey()];
            $_SERVER['REQUEST_METHOD'] = 'POST';
            try {
                view_page::handle_view_actions($this->googlemeet, $this->cm, $this->course);
            } catch (\moodle_exception $e) {
                $this->assertSame('redirecterrordetected', $e->errorcode);
            } finally {
                $_POST = [];
                unset($_SERVER['REQUEST_METHOD']);
            }
            return $DB->record_exists(sync_log::TABLE, ['googlemeetid' => $this->googlemeet->id]);
        };
        $this->assertFalse($press('otherteacher'));
        $this->assertFalse($press('student'));
        $this->assertTrue($press('teacher'));
    }

    /**
     * They create the room of their group with their own account, and not the one of another group or of everybody.
     */
    public function test_they_create_the_room_of_their_group(): void {
        global $DB;
        $this->store(['url' => '']);
        $create = function (string $key): string {
            $this->be($key);
            $calendar = new room_calendar_fake("{$key}@example.com");
            $client = meeting_access_testable_client::make($calendar, new recording_locator_fake_meet_source([], []));
            $client->email = $calendar->email;
            return room_creation::create((int)$this->googlemeet->id, $client);
        };
        $this->assertSame(room_creation::REFUSED, $create('otherteacher'));
        $this->store(['groupid' => 0]);
        $this->assertSame(room_creation::REFUSED, $create('teacher'));
        $this->assertSame('', $this->stored()->url);

        $this->store(['groupid' => $this->groups['morning']->id]);
        $this->assertSame(room_creation::CREATED, $create('teacher'));
        $stored = $this->stored();
        $this->assertEquals([$this->people['teacher']->id, 'teacher@example.com'], [$stored->creatoruserid, $stored->creatoremail]);
        $this->assertNotSame('', $stored->url);
    }

    /**
     * While there is no room they read that it is theirs to create, instead of what the students read.
     */
    public function test_the_page_without_a_room(): void {
        $this->store(['url' => '']);
        $next = (object)['islive' => false, 'issoon' => false];
        $notready = fn(): bool => output\hero::get_room_cta_context($this->stored(), $this->context, $next, false)['roomnotready'];
        $this->be('student');
        $this->assertTrue($notready());
        $this->assertSame('', room_creation::notice($this->stored(), $this->context));
        $this->be('teacher');
        $this->assertFalse($notready());
        $this->assertNotSame('', room_creation::notice($this->stored(), $this->context));
    }

    /**
     * The sync panel is for the teacher who holds the room, not for every teacher of the group.
     */
    public function test_the_sync_panel(): void {
        $this->configure_offline_issuer();
        $colleague = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        groups_add_member($this->groups['morning']->id, $colleague->id);
        $this->organised_by('teacher');
        $this->people['colleague'] = $colleague;
        $panel = function (string $key): bool {
            global $PAGE;
            $this->be($key);
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
            $PAGE->set_cm(get_fast_modinfo($this->course->id)->get_cm($this->cm->id));
            ob_start();
            output\recordings_list::print_recordings($this->googlemeet, $this->cm, $this->context);
            $html = ob_get_clean();
            return str_contains($html, 'id_creatoremail') || str_contains($html, 'googlemeet-sync-login');
        };
        $this->assertTrue($panel('teacher'));
        $this->assertFalse($panel('colleague'));
        $this->assertTrue($panel('editing'), 'Control: who edits recordings has it anyway.');
    }

    /**
     * The settings of the room open to its organiser alone, while they belong to the group.
     */
    public function test_who_opens_the_room_settings(): void {
        $open = function (string $key): bool {
            $this->be($key);
            return room_settings::may_open($this->stored());
        };
        $this->assertFalse($open('teacher'), 'Nobody made the room.');
        $this->organised_by('teacher');
        $this->assertTrue($open('teacher'));
        foreach (['otherteacher', 'editing', 'student'] as $key) {
            $this->assertFalse($open($key), $key);
        }
        $this->leave('teacher');
        $this->assertFalse($open('teacher'));

        // Who has the form of the activity finds them there: the page is for who does not.
        $this->organised_by('editing');
        $this->assertTrue($open('editing'));
        $this->assertNull(room_settings::url($this->stored(), $this->context));
        groups_add_member($this->groups['morning']->id, $this->people['teacher']->id);
        $this->organised_by('teacher');
        $this->be('teacher');
        $url = room_settings::url($this->stored(), $this->context);
        $this->assertStringContainsString('/mod/googlemeet/room.php', $url->out(false));
        set_config('meetingrules', 0, 'googlemeet');
        set_config('meetingaccess', 0, 'googlemeet');
        $this->assertFalse($open('teacher'), 'The site offers none.');
    }

    /**
     * The form as somebody gets it, with what it is opened with and what it posts.
     *
     * @param array $posted Fields that are sent, none to open it only.
     * @return \mod_googlemeet\form\room_settings
     */
    private function form(array $posted = []): form\room_settings {
        $_POST = $posted ? $posted + ['id' => $this->cm->id, 'sesskey' => sesskey(),
            '_qf__mod_googlemeet_form_room_settings' => 1, 'submitbutton' => 'Save'] : [];
        $form = new form\room_settings('/mod/googlemeet/room.php', ['googlemeet' => $this->stored(), 'cmid' => (int)$this->cm->id]);
        $_POST = [];
        return $form;
    }

    /**
     * They choose the rules and who is invited, and the page writes nothing else, whatever is sent to it.
     */
    public function test_the_room_settings_are_saved(): void {
        global $DB;
        $this->organised_by('teacher');
        $this->be('teacher');
        $html = $this->form()->render();
        foreach (['meetingrule_recording', 'meetingrule_access', 'guestallgroups'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $html);
        }
        $before = (array)$this->stored();
        $form = $this->form(['meetingrule_recording' => 'on', 'meetingrule_transcription' => '', 'meetingrule_notes' => '',
            'meetingrule_access' => 'on', 'guestallgroups' => 1]);
        $data = $form->get_data();
        $this->assertNotNull($data);
        $sink = $this->redirectEvents();
        room_settings::save($this->stored(), $this->context, ['groupid' => 0, 'url' => 'https://meet.google.com/zzz-zzzz-zzz',
            'creatoremail' => 'other@example.com', 'name' => 'Other', 'recordingfilter' => 'Salary'] + (array)$data);
        $chosen = ['recording' => 'on', 'transcription' => '', 'notes' => '', 'access' => 'on'];
        $this->assertSame($chosen, meeting_rules::choices((int)$this->googlemeet->id));
        $this->assertSame(['guestallgroups' => '1'], array_diff_assoc((array)$this->stored(), $before));
        $updated = array_filter($sink->get_events(), static fn($event) => $event instanceof \core\event\course_module_updated);
        $this->assertCount(1, $updated);
        $this->assertEquals($this->people['teacher']->id, reset($updated)->userid);

        // Taken back in the same way.
        room_settings::save($this->stored(), $this->context, ['guestallgroups' => 0, 'meetingrule_access' => '']);
        $this->assertSame('0', $this->stored()->guestallgroups);
        $this->assertSame('', meeting_rules::choices((int)$this->googlemeet->id)['access']);
    }

    /**
     * Nobody else saves them, and neither does the organiser once they left the group.
     */
    public function test_the_room_settings_are_refused(): void {
        $this->organised_by('teacher');
        $save = function (string $key): bool {
            $this->be($key);
            try {
                room_settings::save($this->stored(), $this->context, ['meetingrule_recording' => 'on', 'guestallgroups' => 1]);
                return true;
            } catch (\moodle_exception $e) {
                $this->assertSame('meetingrules_changedenied', $e->errorcode);
                $this->assertSame('', meeting_rules::choices((int)$this->googlemeet->id)['recording']);
                $this->assertSame('0', $this->stored()->guestallgroups);
                return false;
            }
        };
        $this->assertFalse($save('otherteacher'));
        $this->assertFalse($save('editing'));
        $this->leave('teacher');
        $this->assertFalse($save('teacher'));
        groups_add_member($this->groups['morning']->id, $this->people['teacher']->id);
        $this->assertTrue($save('teacher'));

        // What the form does not offer is no choice.
        $this->be('teacher');
        $this->assertArrayHasKey('meetingrule_access', room_settings::denied($this->stored(), ['meetingrule_access' => 'off']));
        $this->assertSame([], room_settings::denied($this->stored(), ['meetingrule_access' => 'on']));
    }

    /**
     * Inviting the teachers who see all groups is offered only in the activity of a group.
     */
    public function test_the_choice_of_all_groups_needs_a_group(): void {
        $this->organised_by('editing');
        $this->store(['groupid' => 0]);
        $this->be('editing');
        $html = $this->form()->render();
        $this->assertStringContainsString('name="meetingrule_access"', $html);
        $this->assertStringNotContainsString('guestallgroups', $html);
    }

    /**
     * The organiser finds the settings in the menu of the activity and reads there what is not in force.
     */
    public function test_the_menu_and_the_warnings(): void {
        global $DB, $PAGE;
        $this->organised_by('teacher');
        $DB->insert_record(meeting_rules::TABLE, (object)['googlemeetid' => $this->googlemeet->id, 'rule' => 'recording',
            'choice' => 'on', 'status' => meeting_rules::REFUSED, 'timemodified' => time()]);
        $see = function (string $key): array {
            global $PAGE;
            $this->be($key);
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
            $PAGE->set_cm(get_fast_modinfo($this->course->id)->get_cm($this->cm->id));
            $node = \navigation_node::create('Activity', null, \navigation_node::TYPE_SETTING);
            googlemeet_extend_settings_navigation(new \settings_navigation($PAGE), $node);
            return [(bool)$node->find('mod_googlemeet_room', \navigation_node::TYPE_SETTING),
                meeting_rules::notice($this->stored(), $this->context) !== ''];
        };
        $this->assertSame([true, true], $see('teacher'));
        $colleague = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        groups_add_member($this->groups['morning']->id, $colleague->id);
        $this->people['colleague'] = $colleague;
        $this->assertSame([false, false], $see('colleague'));
        $this->assertSame([false, false], $see('student'));
        $this->organised_by('editing');
        $this->assertSame([false, true], $see('editing'), 'They have the form.');
    }

    /**
     * A holder whose Google link lacks the permission to read meetings is asked to link it again.
     */
    public function test_the_permission_is_asked_from_them(): void {
        global $DB;
        $this->assertTrue(recording_locator::source_enabled(recording_locator::SOURCE_MEETAPI));
        $this->organised_by('teacher');
        $asks = fn(): bool => scope::needs_relink($this->stored(), $this->context, $this->people['teacher']);
        $this->assertTrue($asks());
        $this->store(['groupid' => 0]);
        $this->assertFalse($asks());
    }
}
