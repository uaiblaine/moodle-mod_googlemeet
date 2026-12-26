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

use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use mod_googlemeet\local\group_activities;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\group_set;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\room_creation;
use mod_googlemeet\local\view_page;
use mod_googlemeet\output\group_panel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/group_activity.php');
require_once(__DIR__ . '/fixtures/group_series.php');
require_once(__DIR__ . '/fixtures/impatient_file_lock_factory.php');
require_once(__DIR__ . '/fixtures/meeting_access_testable_client.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');
require_once(__DIR__ . '/fixtures/recording_locator_fake_meet_source.php');
require_once(__DIR__ . '/fixtures/room_calendar_fake.php');

/**
 * The page with the activities of the groups side by side: who sees it, what it says, and the rooms created from it.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(group_panel::class)]
#[CoversClass(group_set::class)]
#[CoversClass(group_activities::class)]
#[CoversClass(room_creation::class)]
#[CoversClass(meeting_rules::class)]
#[CoversClass(view_page::class)]
#[CoversClass(\mod_googlemeet\form\group_activities::class)]
#[CoversFunction('googlemeet_extend_settings_navigation')]
final class group_panel_test extends \advanced_testcase {
    use group_activity;
    use group_series;
    use offline_issuer;

    /**
     * The activities of the groups Morning, which has its room, and Evening, which has none; Saturday has no activity.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->configure_offline_issuer();
        foreach (['meetingrules', 'meetingaccess'] as $setting) {
            set_config($setting, 1, 'googlemeet');
        }
        $this->build_group_series();
        $this->add_class((int)$this->googlemeet->id, $this->day('2030-03-20') + 8 * HOURSECS);
        $this->add_class((int)$this->googlemeet->id, $this->day('2030-03-25') + 8 * HOURSECS);
        $this->setUser($this->people['editing']);
        group_activities::add($this->googlemeet, $this->rows(['evening']));
        $this->googlemeet = $this->stored();
    }

    /**
     * The Google account of the current user.
     *
     * @param room_calendar_fake $calendar Its calendar.
     * @return client
     */
    private function client(room_calendar_fake $calendar): client {
        $client = meeting_access_testable_client::make($calendar, new recording_locator_fake_meet_source([], []));
        $client->email = $calendar->email;
        return $client;
    }

    /**
     * The panel as the current user gets it, logged in to Google.
     *
     * @param string $result How the last attempt ended.
     * @param int $cmid The activity it was for.
     * @return array Context of the template, with the rows by group.
     */
    private function panel(string $result = '', int $cmid = 0): array {
        get_fast_modinfo(0, 0, true);
        $client = $this->client(new room_calendar_fake('editing@example.com'));
        $panel = group_panel::context($this->stored(), $this->context, $result, $cmid, $client);
        $panel['rows'] = array_column($panel['rows'], null, 'group');
        return $panel;
    }

    /**
     * Course module of the activity of a group.
     *
     * @param string $group Key of a group.
     * @return \stdClass
     */
    private function cm_of(string $group): \stdClass {
        return get_coursemodule_from_instance('googlemeet', $this->of_group($group)->id, $this->course->id, false, MUST_EXIST);
    }

    /**
     * Press the button that creates a room from the panel.
     *
     * @param array $post What is sent.
     * @param string $method Request method.
     * @param client|null $client Google client.
     * @return string Error code, '' when nothing was asked.
     */
    private function press(array $post, string $method = 'POST', ?client $client = null): string {
        [$_POST, $_SERVER['REQUEST_METHOD']] = [$post, $method];
        try {
            view_page::handle_set_room_action($this->stored(), $this->cm, $client);
            return '';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        } finally {
            $_POST = [];
            unset($_SERVER['REQUEST_METHOD']);
        }
    }

    /**
     * What each row says, and the groups that have no row.
     */
    public function test_what_it_says(): void {
        $panel = $this->panel();
        $this->assertSame(['Morning', 'Evening'], array_keys($panel['rows']));
        ['Morning' => $morning, 'Evening' => $evening] = $panel['rows'];
        $this->assertSame(['Class · Morning', 'Class · Evening'], [$morning['activity'], $evening['activity']]);
        // The class of 20 March is cancelled in the first activity only.
        $this->assertStringContainsString('25 Mar. 2030', $morning['nextclass']);
        $this->assertStringContainsString('4 Mar. 2030', $evening['nextclass']);
        $this->assertSame([true, false], [$morning['isready'], $morning['isroomless']]);
        $this->assertStringContainsString(fullname($this->people['teacher']), $morning['organiser']);
        $this->assertNotSame('', $morning['lastrecording']);
        $this->assertSame([false, true, '', ''], [$evening['isready'], $evening['isroomless'], $evening['organiser'],
            $evening['lastrecording']]);
        $this->assertSame([false, true], [$morning['cancreate'], $evening['cancreate']]);
        $this->assertStringContainsString('editing@example.com', $panel['account']);
        $this->assertSame([['group' => 'Saturday', 'elsewhere' => '']], $panel['missing']);
        $this->assertStringContainsString("groups_add.php?id={$this->cm->id}", $panel['addurl']);

        // The same set, seen from the other activity.
        $evening = $this->of_group('evening');
        $other = group_panel::context($evening, \context_module::instance($this->cm_of('evening')->id));
        $this->assertSame(['Morning', 'Evening'], array_column($other['rows'], 'group'));
    }

    /**
     * A recording students cannot see, and a class that is over, are not told.
     */
    public function test_what_it_leaves_out(): void {
        global $DB;
        $DB->set_field('googlemeet_recordings', 'visible', 0, ['googlemeetid' => $this->googlemeet->id]);
        $DB->delete_records_select('googlemeet_events', 'googlemeetid = ? AND eventdate > ?', [$this->googlemeet->id, time()]);
        $row = $this->panel()['rows']['Morning'];
        $this->assertSame(['', get_string('groupset_noclass', 'googlemeet')], [$row['lastrecording'], $row['nextclass']]);
        // Without a class to come there is no room to create.
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $this->of_group('evening')->id]);
        $panel = $this->panel();
        $this->assertFalse($panel['rows']['Evening']['cancreate']);
        $this->assertSame(['', ''], [$panel['account'], $panel['loginpopup']]);
    }

    /**
     * An activity in no set is alone on its page, whoever it is for.
     */
    public function test_an_activity_alone(): void {
        $this->store(['groupset' => null, 'groupid' => 0]);
        $panel = $this->panel();
        $this->assertSame([get_string('group_everybody', 'googlemeet')], array_keys($panel['rows']));
        $this->assertSame(['Evening', 'Morning', 'Saturday'], array_column($panel['missing'], 'group'));
        $this->assertStringContainsString('Class · Evening', $panel['missing'][0]['elsewhere']);
        $this->assertSame('', $panel['missing'][1]['elsewhere']);
    }

    /**
     * A group that is gone, or one whose members the viewer may not know, has no name; nor a hidden activity a row.
     */
    public function test_what_the_viewer_may_not_know(): void {
        global $DB;
        $this->set_permission('teacher', 'moodle/site:accessallgroups', CAP_ALLOW);
        $this->set_permission('teacher', 'moodle/course:viewhiddengroups', CAP_PROHIBIT);
        $this->setUser($this->people['teacher']);
        $DB->set_field('groups', 'visibility', GROUPS_VISIBILITY_NONE);
        $panel = $this->panel();
        $this->assertSame([get_string('groupset_hidden', 'googlemeet')], array_keys($panel['rows']));
        $this->assertSame([[], false, ''], [$panel['missing'], $panel['hasmissing'], $panel['addurl']]);
        $this->set_permission('teacher', 'moodle/course:viewhiddengroups', CAP_ALLOW);
        $this->assertSame(['Morning', 'Evening'], array_keys($this->panel()['rows']));

        $this->set_permission('teacher', 'moodle/course:viewhiddenactivities', CAP_PROHIBIT);
        set_coursemodule_visible($this->cm_of('evening')->id, 0);
        $this->assertSame(['Morning'], array_keys($this->panel()['rows']));
        $this->assertSame(['Saturday'], array_column($this->panel()['missing'], 'group'));

        groups_delete_group($this->groups['morning']);
        $this->assertSame([get_string('group_gone', 'googlemeet')], array_keys($this->panel()['rows']));
    }

    /**
     * An activity whose group is not in the course is told apart, with the way to its settings for who may change them.
     */
    public function test_a_closed_activity(): void {
        global $DB, $OUTPUT;
        $closed = get_string('group_gone', 'googlemeet');
        $panel = $this->panel();
        $this->assertFalse($panel['hasclosed']);
        $this->assertSame(['', ''], array_values(array_column($panel['rows'], 'chooseurl')));
        $evening = $this->of_group('evening');
        $cmid = (int)$this->cm_of('evening')->id;
        $DB->set_field('googlemeet', 'groupid', group_fence::LOST, ['id' => $evening->id]);
        $panel = $this->panel();
        $this->assertTrue($panel['hasclosed']);
        $this->assertSame('', $panel['rows']['Morning']['chooseurl']);
        $this->assertStringContainsString("/course/modedit.php?update=$cmid", $panel['rows'][$closed]['chooseurl']);
        // Its group looks like one without an activity: whoever may add one is told of the closed one first.
        $this->assertSame(['Evening', 'Saturday'], array_column($panel['missing'], 'group'));
        $html = fn(): string => $OUTPUT->render_from_template('mod_googlemeet/group_panel', $this->panel());
        $this->assertStringContainsString(get_string('groupset_closed_note', 'googlemeet'), $html());

        $this->set_permission('editingteacher', 'moodle/course:manageactivities', CAP_PROHIBIT);
        $this->assertSame('', $this->panel()['rows'][$closed]['chooseurl']);
        $this->assertStringNotContainsString(get_string('groupset_closed_note', 'googlemeet'), $html());

        // An activity for everybody is not closed.
        $this->set_permission('editingteacher', 'moodle/course:manageactivities', CAP_ALLOW);
        $DB->set_field('googlemeet', 'groupid', group_fence::EVERYBODY, ['id' => $evening->id]);
        $panel = $this->panel();
        $this->assertFalse($panel['hasclosed']);
        $this->assertSame(['', ''], array_values(array_column($panel['rows'], 'chooseurl')));
    }

    /**
     * The page of an activity says how many groups have none, to who may add them.
     */
    public function test_groups_that_have_none(): void {
        global $DB;
        $line = fn(): string => view_page::group_line($this->stored(), $this->context);
        $says = static fn(int $count): string => '(' . get_string('groupset_all_missing', 'googlemeet', $count) . ')';
        $this->assertStringContainsString($says(1), $line());
        $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => 'Sunday']);
        $this->assertStringContainsString($says(2), $line());

        $nothing = get_string('groupset_all_missing', 'googlemeet', '');
        $this->set_permission('editingteacher', 'moodle/course:manageactivities', CAP_PROHIBIT);
        $this->assertStringContainsString('groups.php', $line());
        $this->assertStringNotContainsString($nothing, $line());
        $this->set_permission('editingteacher', 'moodle/course:manageactivities', CAP_ALLOW);
        $this->assertStringContainsString($says(2), $line());

        // One alone was not made for the groups; and with an activity for each there is nothing to say.
        $key = $this->stored()->groupset;
        $this->store(['groupset' => group_set::new_key()]);
        $this->assertStringContainsString('groups.php', $line());
        $this->assertStringNotContainsString($nothing, $line());
        $this->store(['groupset' => $key]);
        $DB->set_field_select('groups', 'participation', 0, "name <> 'Morning' AND name <> 'Evening'");
        $this->assertStringContainsString('groups.php', $line());
        $this->assertStringNotContainsString($nothing, $line());
    }

    /**
     * The entry in the menu and the link beside the group are for who sees all groups.
     */
    public function test_the_way_to_it(): void {
        global $DB;
        $navigation = function (): array {
            global $PAGE;
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
            $PAGE->set_cm(get_fast_modinfo($this->course->id)->get_cm($this->cm->id), $this->course, $this->stored());
            $node = new \navigation_node('Google Meet');
            googlemeet_extend_settings_navigation(new \settings_navigation($PAGE), $node);
            return $node->get_children_key_list();
        };
        $line = fn(): string => view_page::group_line($this->stored(), $this->context);
        $this->assertContains('mod_googlemeet_groups', $navigation());
        $this->assertStringContainsString("/mod/googlemeet/groups.php?id={$this->cm->id}", $line());
        // An activity of everybody shows no group, and the way to the others when there are any.
        $this->store(['groupid' => 0]);
        $this->assertStringContainsString('groups.php', $line());
        $this->store(['groupset' => null]);
        $this->assertSame('', $line());
        $this->assertContains('mod_googlemeet_groups', $navigation());
        $DB->set_field('groups', 'participation', 0);
        $this->assertNotContains('mod_googlemeet_groups', $navigation());

        $this->store(['groupid' => $this->groups['morning']->id, 'groupset' => group_set::new_key()]);
        $this->assertContains('mod_googlemeet_groups', $navigation());
        $this->setUser($this->people['teacher']);
        $this->assertNotContains('mod_googlemeet_groups', $navigation());
        $this->assertStringContainsString('Morning', $line());
        $this->assertStringNotContainsString('groups.php', $line());
    }

    /**
     * The button creates the room of an activity of this set, by a POST with the session key, and of no other.
     */
    public function test_the_button(): void {
        global $DB;
        $evening = (int)$this->cm_of('evening')->id;
        $calendar = new room_calendar_fake('editing@example.com');
        $post = ['createroom' => 1, 'sesskey' => sesskey(), 'activity' => $evening];
        $press = fn(array $changed, string $method = 'POST'): string
            => $this->press(array_diff_key($changed + $post, array_filter($changed, 'is_null')), $method, $this->client($calendar));
        $this->assertSame('', $press(['createroom' => 0]));
        $this->assertSame('missingparam', $press(['sesskey' => null]));
        $this->assertSame('invalidrequest', $press([], 'GET'));
        $this->assertSame('missingparam', $press(['activity' => null]));

        // Of the same course and another set, and of another course with the same key.
        $elsewhere = $this->add_activity(['name' => 'Elsewhere', 'roomlater' => 1]);
        $elsewherecm = (int)get_coursemodule_from_instance('googlemeet', $elsewhere->id)->id;
        $this->assertSame('invalidrequest', $press(['activity' => $elsewherecm]));
        $DB->set_field('googlemeet', 'groupset', $this->stored()->groupset, ['id' => $elsewhere->id]);
        $other = $this->getDataGenerator()->create_course()->id;
        $DB->set_field('googlemeet', 'course', $other, ['id' => $elsewhere->id]);
        $DB->set_field('course_modules', 'course', $other, ['id' => $elsewherecm]);
        $this->assertSame('invalidrequest', $press(['activity' => $elsewherecm]));
        // One whose groups the viewer does not see all.
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $context = \context_module::instance($evening);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id);
        $this->assertSame('invalidrequest', $press([]));
        unassign_capability('moodle/site:accessallgroups', $roleid, $context->id);
        // One that is hidden from them.
        assign_capability('moodle/course:viewhiddenactivities', CAP_PROHIBIT, $roleid, $context->id);
        set_coursemodule_visible($evening, 0);
        $this->assertTrue(group_set::may_open($context));
        $this->assertSame('invalidrequest', $press([]));
        set_coursemodule_visible($evening, 1);
        $this->assertSame([], $calendar->asked);
        $this->assertSame('', $this->of_group('evening')->url);

        // Under PHPUnit a redirect is an exception.
        $this->assertSame('redirecterrordetected', $press([]));
        $created = $this->of_group('evening');
        $this->assertSame(['editing@example.com', $this->people['editing']->id], [$created->creatoremail, $created->creatoruserid]);
        $this->assertCount(1, $calendar->alive());
        // The first activity has its room, which nobody takes from it.
        $this->assertSame('redirecterrordetected', $press(['activity' => (int)$this->cm->id]));
        $this->assertCount(1, $calendar->alive());
    }

    /**
     * How the last attempt ended is told on the row it was for, and only while there is no room.
     */
    public function test_how_an_attempt_ended(): void {
        $evening = (int)$this->cm_of('evening')->id;
        $errors = fn(string $result, int $cmid): array => array_column($this->panel($result, $cmid)['rows'], 'error', 'group');
        $failed = get_string('room_create_failed', 'googlemeet');
        $this->assertSame(['Morning' => '', 'Evening' => $failed], $errors(room_creation::FAILED, $evening));
        $this->assertSame(['Morning' => '', 'Evening' => ''], $errors(room_creation::FAILED, (int)$this->cm->id));
        $this->assertSame(['Morning' => '', 'Evening' => ''], $errors('anything', $evening));

        // Whoever created it is told so, and that the recordings do not come by themselves when they do not.
        $calendar = new room_calendar_fake('editing@example.com');
        room_creation::create((int)$this->of_group('evening')->id, $this->client($calendar));
        $told = fn(string $result, int $cmid): array => array_column($this->panel($result, $cmid)['rows'], 'created', 'group');
        $created = get_string('room_created', 'googlemeet');
        $this->assertSame(['Morning' => '', 'Evening' => $created], $told(room_creation::CREATED, $evening));
        $this->assertSame(['Morning' => '', 'Evening' => ''], $told(room_creation::REFUSED, $evening));
        $this->assertSame(['Morning' => '', 'Evening' => ''], $told(room_creation::CREATED, (int)$this->cm->id));
        global $DB;
        $DB->set_field('googlemeet', 'autosynchours', 0, ['id' => $this->of_group('evening')->id]);
        $syncoff = get_string('room_created_syncoff', 'googlemeet');
        $this->assertSame("$created $syncoff", $told(room_creation::CREATED, $evening)['Evening']);
        // And the page prints it, from its address.
        $html = (string)$this->open('groups.php', [], ['activity' => $evening, 'room' => room_creation::CREATED]);
        $this->assertStringContainsString($created, $html);
        $this->assertStringNotContainsString($created, (string)$this->open('groups.php'));
    }

    /**
     * Open a page of the plugin as a request would.
     *
     * @param string $script Page.
     * @param array $posted What is sent, empty to open it.
     * @param array $address What the address says besides the activity.
     * @return string|null Its HTML, null when it sent the person elsewhere.
     */
    private function open(string $script, array $posted = [], array $address = []): ?string {
        // The page runs in this method's scope and reads these as its globals.
        global $CFG, $DB, $OUTPUT, $PAGE, $SESSION, $SITE, $USER, $COURSE;
        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        [$_GET, $_POST] = [['id' => $this->cm->id] + $address, $posted];
        $_SERVER['REQUEST_METHOD'] = $posted ? 'POST' : 'GET';
        ob_start();
        try {
            require($CFG->dirroot . "/mod/googlemeet/$script");
            return ob_get_contents();
        } catch (\moodle_exception $e) {
            // Under PHPUnit, redirect() throws instead of sending a Location header.
            if ($e->errorcode !== 'redirecterrordetected') {
                throw $e;
            }
            return null;
        } finally {
            ob_end_clean();
            [$_GET, $_POST] = [[], []];
            unset($_SERVER['REQUEST_METHOD']);
        }
    }

    /**
     * Both pages send away whoever may not be there, whatever they typed as the address.
     */
    public function test_the_pages_at_their_address(): void {
        global $DB;
        $this->assertStringContainsString('googlemeet-group-', (string)$this->open('groups.php'));
        $this->assertStringContainsString('add_' . $this->groups['saturday']->id, (string)$this->open('groups_add.php'));

        // Who sees all groups and adds nothing.
        $this->set_permission('editingteacher', 'mod/googlemeet:addinstance', CAP_PROHIBIT);
        $this->assertStringContainsString('googlemeet-group-', (string)$this->open('groups.php'));
        $this->assertNull($this->open('groups_add.php'));
        // Who has one group.
        $this->setUser($this->people['teacher']);
        $this->assertNull($this->open('groups.php'));
        $this->assertNull($this->open('groups_add.php'));

        // Restrictions that cannot be given to anybody are told before anything is typed.
        $this->setAdminUser();
        $this->assertNotNull($this->open('groups_add.php'));
        $tree = json_encode(['op' => '&', 'showc' => [true], 'c' => [['type' => 'nothing']]]);
        $DB->set_field('course_modules', 'availability', $tree, ['id' => $this->cm->id]);
        rebuild_course_cache($this->course->id, true);
        $this->assertNull($this->open('groups_add.php'));
    }

    /**
     * A table that is sent without the session key writes nothing, and one refused at the last moment is shown again.
     */
    public function test_the_page_of_the_table(): void {
        global $CFG, $DB;
        $activities = static fn(): int => $DB->count_records('googlemeet');
        $before = $activities();
        $this->store(['timezone' => null]);
        $posted = $this->sent('saturday') + ['_qf__mod_googlemeet_form_group_activities' => 1, 'submitbutton' => 1];
        try {
            $this->open('groups_add.php', $posted);
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('sesskey', $e->errorcode . $e->getMessage());
        }
        $this->assertNull($this->stored()->timezone);
        $this->assertSame($before, $activities());

        $posted['sesskey'] = sesskey();
        $CFG->lock_factory = tests\impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('groupset_' . $this->course->id, 0);
        $html = (string)$this->open('groups_add.php', ["name_{$this->groups['saturday']->id}" => 'Typed by hand'] + $posted);
        $lock->release();
        $this->assertStringContainsString('Typed by hand', $html);
        $said = array_map(static fn($said): string => $said->get_message(), \core\notification::fetch());
        $this->assertSame([get_string('groupset_busy', 'googlemeet')], $said);
        $this->assertSame($before, $activities());

        $this->assertNull($this->open('groups_add.php', $posted));
        $this->assertSame($before + 1, $activities());
        // The same table once more: it says whose activity was there already.
        \core\notification::fetch();
        $this->assertNull($this->open('groups_add.php', $posted));
        $this->assertSame($before + 1, $activities());
        $said = array_map(static fn($said): string => $said->get_message(), \core\notification::fetch());
        $this->assertSame([get_string('groupset_skipped', 'googlemeet', 'Saturday')], $said);
    }

    /**
     * Rows that have their room cost the same however many they are.
     */
    public function test_the_cost_of_a_row(): void {
        global $DB;
        $reads = function (int $activities): int {
            global $DB;
            for ($n = count(group_set::members($this->stored())); $n < $activities; $n++) {
                $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
                $activity = $this->add_activity(['name' => "Class $n", 'groupid' => $group->id]);
                $DB->update_record('googlemeet', (object)['id' => $activity->id, 'groupset' => $this->stored()->groupset,
                    'eventid' => "event$n", 'creatoruserid' => $this->people['editing']->id]);
                $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
                    'googlemeetid' => $activity->id,
                ]);
            }
            $this->panel();
            $before = $DB->perf_get_reads();
            $this->assertCount($activities, $this->panel()['rows']);
            return $DB->perf_get_reads() - $before;
        };
        $DB->set_field('googlemeet', 'eventid', 'event', ['id' => $this->of_group('evening')->id]);
        $few = $reads(3);
        $this->assertSame($few, $reads(12));
    }

    /**
     * The rules that wait are told before the room is created, and sent once it is, the guests first.
     */
    public function test_the_rules_start_with_the_room(): void {
        global $DB;
        $evening = $this->of_group('evening');
        meeting_rules::wait((int)$evening->id, ['recording' => 'on', 'notes' => '', 'access' => 'on', 'transcription' => 'x']);
        $this->assertCount(2, meeting_rules::rows((int)$evening->id));
        $told = get_string('meetingrule_recording', 'googlemeet') . ': ' . get_string('meetingrule_on', 'googlemeet') . '; '
            . get_string('meetingrule_access', 'googlemeet') . ': ' . get_string('meetingrule_access_on', 'googlemeet');
        $this->assertSame($told, $this->panel()['rows']['Evening']['rules']);
        $context = \context_module::instance($this->cm_of('evening')->id);
        $calendar = new room_calendar_fake('editing@example.com');
        $notice = fn(): string => room_creation::notice($this->of_group('evening'), $context, '', $this->client($calendar));
        $this->assertStringContainsString($told, $notice());
        // One the site does not offer waits in silence.
        set_config('meetingrules', 0, 'googlemeet');
        $this->assertStringNotContainsString(get_string('meetingrule_recording', 'googlemeet'), $notice());
        set_config('meetingrules', 1, 'googlemeet');

        // The settings form stores none for an activity without a room, whatever is sent.
        meeting_rules::save((int)$evening->id, ['meetingrule_notes' => 'on', 'meetingrule_recording' => 'off']);
        $this->assertSame(['on', ''], array_values(array_intersect_key(meeting_rules::choices((int)$evening->id), [
            'recording' => 1, 'notes' => 1])));

        $tasks = static fn(): array => \core\task\manager::get_adhoc_tasks(\mod_googlemeet\task\apply_meeting_rules::class);
        $this->assertSame([], $tasks());
        $this->assertSame(room_creation::CREATED, room_creation::create((int)$evening->id, $this->client($calendar)));
        $this->assertSame([(int)$evening->id], array_values(array_map(
            static fn($task): int => $task->get_custom_data()->googlemeetid,
            $tasks()
        )));
        $this->assertTrue($DB->record_exists('googlemeet_guestlists', ['googlemeetid' => $evening->id]));
        $this->assertSame(['waiting', 'waiting'], array_values(array_column(meeting_rules::rows((int)$evening->id), 'status')));
    }

    /**
     * A room without rules that wait queues nothing, and one without the access rule keeps no guests.
     */
    public function test_no_rule_waits(): void {
        global $DB;
        $evening = $this->of_group('evening');
        $calendar = new room_calendar_fake('editing@example.com');
        $this->assertSame(room_creation::CREATED, room_creation::create((int)$evening->id, $this->client($calendar)));
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(\mod_googlemeet\task\apply_meeting_rules::class));
        meeting_rules::wait((int)$evening->id, ['recording' => 'on']);
        meeting_rules::room_created($this->of_group('evening'));
        $this->assertFalse($DB->record_exists('googlemeet_guestlists', []));
    }

    /**
     * The table as the current user gets it.
     *
     * @param array|null $posted What is sent, null to open it.
     * @return \mod_googlemeet\form\group_activities
     */
    private function table(?array $posted = null): \mod_googlemeet\form\group_activities {
        global $PAGE;
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/googlemeet/groups_add.php', ['id' => $this->cm->id]);
        $PAGE->set_context($this->context);
        if ($posted !== null) {
            \mod_googlemeet\form\group_activities::mock_submit($posted);
        }
        return new \mod_googlemeet\form\group_activities(null, [
            'googlemeet' => $this->stored(),
            'cmid' => (int)$this->cm->id,
            'availability' => $this->cm->availability,
            'groups' => group_set::missing($this->stored()),
        ]);
    }

    /**
     * What the table sends for a group as a browser does, with what was suggested.
     *
     * @param string $group Key of a group.
     * @param array $changed Fields that were written.
     * @return array
     */
    private function sent(string $group, array $changed = []): array {
        $id = $this->groups[$group]->id;
        $row = $this->rows([$group])[$id];
        foreach (['eventdate', 'eventenddate'] as $field) {
            [$year, $month, $day] = explode('-', local\schedule_zone::day($row[$field], 'America/Sao_Paulo'));
            $row[$field] = ['day' => (int)$day, 'month' => (int)$month, 'year' => (int)$year];
        }
        $posted = ['id' => $this->cm->id];
        foreach ($changed + $row + ['add' => 1] as $field => $value) {
            $posted["{$field}_$id"] = $value;
        }
        return $posted;
    }

    /**
     * What the table offers is what it sends back, and only the ticked groups are sent.
     */
    public function test_the_table(): void {
        $extra = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => 'A <b>& B</b>']);
        $this->groups['extra'] = $extra;
        $html = $this->table()->render();
        $this->assertStringContainsString('A &#38; B', str_replace('&amp;', '&#38;', $html));
        $this->assertStringNotContainsString('<b>& B', $html);
        $this->assertStringContainsString('name="add_' . $this->groups['saturday']->id . '"', $html);
        $this->assertStringNotContainsString('name="add_' . $this->groups['evening']->id . '"', $html);

        $form = $this->table($this->sent('saturday') + $this->sent('extra', ['add' => 0]));
        $data = $form->get_data();
        $this->assertNotNull($data);
        $rows = $form->rows((array)$data);
        $expected = $this->rows(['saturday']);
        $this->assertEquals($expected, $rows);
        $added = group_activities::add($this->stored(), $rows);
        $this->assertSame(['Saturday'], $added->added);
    }

    /**
     * An error is shown on the row and the field it is of, and nothing is sent without a group.
     */
    public function test_the_errors_of_the_table(): void {
        $saturday = $this->groups['saturday']->id;
        $wrong = function (array $changed): array {
            $form = $this->table($this->sent('saturday', $changed));
            $this->assertNull($form->get_data());
            $errors = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form)->_errors;
            foreach ($errors as $field => $why) {
                // An error of an element inside a group is not shown.
                $this->assertStringContainsString($why, $form->render(), $field);
            }
            return array_keys($errors);
        };
        $this->assertSame(["add_$saturday"], $wrong(['add' => 0]));
        $this->assertSame(["name_$saturday"], $wrong(['name' => 'Class · Morning']));
        $this->assertSame(["eventtime_$saturday"], $wrong(['starthour' => 23]));
        $this->assertSame(["days_$saturday"], $wrong(['days' => []]));
        $until = ['day' => 1, 'month' => 6, 'year' => 2031];
        $this->assertSame(["eventenddategroup_$saturday"], $wrong(['eventenddate' => $until]));
    }

    /**
     * What to look at before is said only where it applies.
     */
    public function test_the_notes_of_the_table(): void {
        global $DB;
        $says = fn(string $string): bool => str_contains($this->table()->render(), get_string($string, 'googlemeet'));
        $everybody = get_string('groupset_foreverybody', 'googlemeet', 'Class · Morning');
        $this->assertFalse($says('groupset_restricted'));
        $this->assertStringNotContainsString($everybody, $this->table()->render());
        $this->cm->availability = json_encode(['op' => '&', 'showc' => [true], 'c' => [['type' => 'grouping', 'id' => 1]]]);
        $this->assertTrue($says('groupset_restricted'));

        $DB->set_field('course_modules', 'completion', COMPLETION_TRACKING_MANUAL, ['id' => $this->cm->id]);
        $next = ['op' => '&', 'showc' => [true], 'c' => [['type' => 'completion', 'cm' => -1, 'e' => COMPLETION_COMPLETE]]];
        $this->getDataGenerator()->create_module('page', ['name' => 'The next lesson', 'course' => $this->course->id,
            'section' => 3, 'availability' => json_encode($next)]);
        $followers = get_string('groupset_followers', 'googlemeet', 'The next lesson');
        $this->assertStringContainsString($followers, $this->table()->render());

        $this->store(['groupid' => 0]);
        $html = $this->table()->render();
        $this->assertStringContainsString($everybody, $html);
        // It has recordings, so it can no longer be given a group.
        $this->assertStringNotContainsString("modedit.php?update={$this->cm->id}", $html);
        foreach (['googlemeet_recordings', 'googlemeet_attendance', 'googlemeet_events'] as $table) {
            $DB->delete_records($table, ['googlemeetid' => $this->googlemeet->id]);
        }
        $this->assertStringContainsString("modedit.php?update={$this->cm->id}", $this->table()->render());
    }

    /**
     * Sent twice, the table says which groups had their activity already.
     */
    public function test_a_table_sent_twice(): void {
        $posted = $this->sent('evening') + $this->sent('saturday', ['add' => 0]) + ['add_99' => 1];
        $missing = group_set::missing($this->stored());
        $this->assertSame(['Evening'], group_activities::gone($this->stored(), $posted, $missing));
        group_activities::tell((object)['added' => ['A & B'], 'skipped' => ['Evening'], 'failed' => 'Saturday']);
        $this->assertSame(
            [
                ['success', get_string('groupset_added', 'googlemeet', 'A &amp; B')],
                ['info', get_string('groupset_skipped', 'googlemeet', 'Evening')],
                ['error', get_string('groupset_failed', 'googlemeet', 'Saturday')],
            ],
            array_map(
                static fn($said): array => [$said->get_message_type(), $said->get_message()],
                \core\notification::fetch()
            )
        );
        group_activities::tell((object)['added' => [], 'skipped' => [], 'failed' => '']);
        $this->assertSame([], \core\notification::fetch());
    }
}
