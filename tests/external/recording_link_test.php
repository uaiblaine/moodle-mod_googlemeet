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

namespace mod_googlemeet\external;

use core_external\external_api;
use mod_googlemeet\event\recording_linked;
use mod_googlemeet\event\recording_unlinked;
use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use mod_googlemeet\local\drive_videos;
use mod_googlemeet\local\recording_cleanup;
use mod_googlemeet\local\recording_link;
use mod_googlemeet\recording_locator_fake_drive_service;
use mod_googlemeet\recording_locator_testable_client;
use mod_googlemeet\task\process_recording_enrichment;
use mod_googlemeet\task\update_recording_sharing;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_drive_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');

/**
 * The web services behind "Link a recording from Drive": who may use them, what they accept and what they write.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(search_drive_videos::class)]
#[CoversClass(link_recording::class)]
#[CoversClass(unlink_recording::class)]
#[CoversClass(recording_link::class)]
#[CoversClass(drive_videos::class)]
#[CoversClass(recording_linked::class)]
#[CoversClass(recording_unlinked::class)]
final class recording_link_test extends \advanced_testcase {
    /** @var string The organiser's Google account. */
    private const ORGANISER = 'organiser@example.com';

    /** @var \stdClass Course, open to guests without a password. */
    private $course;

    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var \context_module Module context. */
    private $context;

    /** @var \stdClass Organiser, an editing teacher, who acts. */
    private $organiser;

    /** @var array Session name => googlemeet_events id. */
    private array $sessions;

    /** @var int Start of the past session. */
    private int $t0;

    /** @var recording_locator_fake_drive_service The Drive of the linked account. */
    private $drive;

    /** @var recording_locator_testable_client The Google client of whoever acts. */
    private $client;

    /**
     * An activity with a past and a future session, a second activity, and the organiser's Drive.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('recordingsources', 'drivesearch', 'googlemeet');
        set_config('makerecordingspublic', 0, 'googlemeet');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['courseid' => $this->course->id, 'enrol' => 'guest']);
        $this->organiser = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => self::ORGANISER]);
        $this->googlemeet = $this->activity('Room');
        $other = $this->activity('Another room');
        $this->context = \context_module::instance($this->cmid($this->googlemeet));
        $this->t0 = intdiv(time() - 5 * DAYSECS, HOURSECS) * HOURSECS;
        $DB->delete_records('googlemeet_events');
        $this->sessions = [
            'past' => $this->session($this->googlemeet, $this->t0),
            'future' => $this->session($this->googlemeet, time() + DAYSECS),
            'elsewhere' => $this->session($other, $this->t0),
            'none' => 0,
            'missing' => 999999,
        ];
        $this->plan_drive([
            'class' => ['name' => 'Physics & <chemistry> 1 < 2.mp4'],
            'foreign' => ['owners' => [['me' => false]]],
            'document' => ['mimeType' => 'application/vnd.google-apps.document', 'videoMediaMetadata' => null],
            'processing' => ['videoMediaMetadata' => null],
            'binned' => ['trashed' => true],
            'stored' => [],
            'intrash' => [],
        ]);
        $this->recording('stored');
        $this->recording('intrash', ['deleted' => 1, 'timedeleted' => time(), 'trashreason' => 'manual']);
        recording_link::set_client_factory(fn() => $this->client);
        $this->setUser($this->organiser);
    }

    /**
     * Restore the real client (static state shared by every test).
     */
    protected function tearDown(): void {
        recording_link::set_client_factory(null);
        parent::tearDown();
    }

    /**
     * An activity of the organiser.
     *
     * @param string $name Name.
     * @return \stdClass
     */
    private function activity(string $name): \stdClass {
        global $DB;
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id, 'name' => $name,
            'creatoremail' => self::ORGANISER]);
        return $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
    }

    /**
     * Course module id of an activity.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return int
     */
    private function cmid(\stdClass $googlemeet): int {
        return (int)get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST)->id;
    }

    /**
     * Store an hour-long session.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $start Start.
     * @return int
     */
    private function session(\stdClass $googlemeet, int $start): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => $googlemeet->id, 'eventdate' => $start, 'duration' => HOURSECS, 'timemodified' => $start]);
    }

    /**
     * Fill the Drive of the linked account.
     *
     * @param array $files Drive id => metadata that differs from an own video saved an hour after the past class.
     * @return void
     */
    private function plan_drive(array $files): void {
        foreach ($files as $id => $file) {
            $files[$id] = $file + ['id' => $id, 'name' => "{$id}.mp4", 'mimeType' => 'video/mp4', 'permissionIds' => ['owner'],
                'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $this->t0 + 2 * HOURSECS), 'trashed' => false,
                'videoMediaMetadata' => ['durationMillis' => '3000000'],
                'webViewLink' => "https://drive.google.com/file/d/{$id}/view", 'owners' => [['me' => true]]];
        }
        $this->drive = new recording_locator_fake_drive_service(['ownvideos' => array_values($files)], $files);
        $this->client = recording_locator_testable_client::make($this->drive, new recording_locator_fake_meet_source([], []));
    }

    /**
     * Store a recording of the activity.
     *
     * @param string $driveid Drive id.
     * @param array $fields Other fields.
     * @return int Row id.
     */
    private function recording(string $driveid, array $fields = []): int {
        return (int)$this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording($fields + [
            'googlemeetid' => $this->googlemeet->id, 'recordingid' => $driveid, 'name' => $driveid, 'trashreason' => ''])->id;
    }

    /**
     * Call a web service the way the AJAX layer does.
     *
     * @param string $function Function name without the plugin prefix.
     * @param array $args Arguments besides the course module.
     * @return array call_external_function() result.
     */
    private function ws(string $function, array $args): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function(
            "mod_googlemeet_{$function}",
            $args + ['coursemoduleid' => (int)$this->context->instanceid]
        );
    }

    /**
     * Link a file to a session.
     *
     * @param string $driveid Drive id.
     * @param string $session Key of $this->sessions.
     * @return array call_external_function() result.
     */
    private function link(string $driveid, string $session = 'past'): array {
        return $this->ws('link_recording', ['driveid' => $driveid, 'sessionid' => $this->sessions[$session]]);
    }

    /**
     * Every stored recording, compared before and after a refusal.
     *
     * @return array
     */
    private function rows(): array {
        global $DB;
        return $DB->get_records('googlemeet_recordings', null, 'id');
    }

    /**
     * Assert that a call was refused with an error code, wrote nothing and logged nothing of the plugin's.
     *
     * @param string $errorcode Expected code.
     * @param callable $call Makes the call and returns its result.
     * @return void
     */
    private function assert_refused(string $errorcode, callable $call): void {
        $before = $this->rows();
        $sink = $this->redirectEvents();
        $result = $call();
        $events = array_filter($sink->get_events(), fn($event) => str_starts_with($event->eventname, '\\mod_googlemeet\\'));
        $sink->close();
        $this->assertTrue($result['error'], 'Not refused.');
        $this->assertSame($errorcode, $result['exception']->errorcode, $result['exception']->message ?? '');
        $this->assertEquals($before, $this->rows());
        $this->assertSame([], $events);
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(process_recording_enrichment::class));
    }

    /**
     * The file and the session are judged by the server, whatever the dialogue offered.
     *
     * @param string $driveid Drive id posted.
     * @param string $session Key of $this->sessions.
     * @param string $errorcode Expected refusal.
     */
    #[DataProvider('refused_choices')]
    public function test_a_choice_the_dialogue_would_not_offer_is_refused(
        string $driveid,
        string $session,
        string $errorcode
    ): void {
        $this->assert_refused($errorcode, fn() => $this->link($driveid, $session));
        // Control: the same request with a video and a session that can be linked.
        $this->assertFalse($this->link('class')['error']);
        $this->assertCount(3, $this->rows());
    }

    /**
     * Choices the server refuses.
     *
     * @return array
     */
    public static function refused_choices(): array {
        return [
            'somebody else\'s file' => ['foreign', 'past', 'linkrecording_notowner'],
            'not a video' => ['document', 'past', 'linkrecording_notvideo'],
            'still processed by Drive' => ['processing', 'past', 'linkrecording_notready'],
            'in the Drive trash' => ['binned', 'past', 'linkrecording_notfound'],
            'unknown to Drive' => ['nowhere', 'past', 'linkrecording_notfound'],
            'not a Drive id' => ['class/permissions', 'past', 'linkrecording_notfound'],
            'empty' => ['', 'past', 'linkrecording_notfound'],
            'a recording of the activity' => ['stored', 'past', 'linkrecording_alreadylinked'],
            'a recording in the trash' => ['intrash', 'past', 'linkrecording_intrash'],
            'a session to come' => ['class', 'future', 'linkrecording_unknownsession'],
            'a session of another activity' => ['class', 'elsewhere', 'linkrecording_unknownsession'],
            'a session that does not exist' => ['class', 'missing', 'linkrecording_unknownsession'],
        ];
    }

    /**
     * An id that is not a Drive id never reaches Google, where it would become part of the address.
     */
    public function test_a_malformed_id_is_not_sent_to_google(): void {
        foreach (['class/permissions', 'class?alt=media', "class\n", str_repeat('a', 256)] as $driveid) {
            $this->assert_refused('linkrecording_notfound', fn() => $this->link($driveid));
        }
        $this->assertSame([], $this->drive->calls);
        // Control: a well-formed id is asked for.
        $this->assert_refused('linkrecording_notfound', fn() => $this->link('nowhere'));
        $this->assertSame(['filemetadata'], $this->drive->apis());
    }

    /**
     * Nobody but the organiser, with their own Google account and their own session, sees the Drive or links a file.
     *
     * @param string $who Situation, a case of the match below.
     * @param string $errorcode Expected refusal.
     */
    #[DataProvider('people_refused')]
    public function test_only_the_organiser_uses_the_drive(string $who, string $errorcode): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $editingteacher = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        switch ($who) {
            case 'student':
                $this->setUser($gen->create_and_enrol($this->course, 'student'));
                break;
            case 'guest':
                $this->setGuestUser();
                break;
            case 'nosync':
                assign_capability('mod/googlemeet:syncgoogledrive', CAP_PROHIBIT, $editingteacher, $this->context->id, true);
                break;
            case 'noedit':
                assign_capability('mod/googlemeet:editrecording', CAP_PROHIBIT, $editingteacher, $this->context->id, true);
                break;
            case 'otheraccount':
                $this->setUser($gen->create_and_enrol($this->course, 'editingteacher'));
                $this->client->email = 'colleague@example.com';
                break;
            case 'notlinked':
                $this->client->loggedin = false;
                break;
            case 'lapsed':
                $enrol = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
                enrol_get_plugin('manual')->update_user_enrol($enrol, $this->organiser->id, ENROL_USER_SUSPENDED);
                $this->setUser($this->organiser);
                // The convenient facts still say yes: the role is there, and the course lets anybody in.
                $this->assertTrue(has_capability('mod/googlemeet:syncgoogledrive', $this->context));
                $this->assertTrue(can_access_course($this->course, null, '', true));
                break;
            case 'loginas':
                $this->setAdminUser();
                \core\session\manager::loginas($this->organiser->id, \context_system::instance());
                $this->assertTrue(\core\session\manager::is_loggedinas());
                $this->assertTrue(has_capability('mod/googlemeet:syncgoogledrive', $this->context));
                break;
        }

        $this->assert_refused($errorcode, fn() => $this->link('class'));
        $this->assert_refused($errorcode, fn() => $this->ws('search_drive_videos', ['sessionid' => 0, 'query' => '']));
        $this->assertSame([], $this->drive->calls, 'The Drive was read for somebody who may not see it.');
    }

    /**
     * Who is refused, and why.
     *
     * @return array
     */
    public static function people_refused(): array {
        return [
            'a student' => ['student', 'nopermissions'],
            'the guest' => ['guest', 'guestsarenotallowed'],
            'a teacher who may not sync' => ['nosync', 'nopermissions'],
            'a teacher who may not edit recordings' => ['noedit', 'nopermissions'],
            'a teacher with another Google account' => ['otheraccount', 'isnotcreatoremail'],
            'an organiser without a Google session' => ['notlinked', 'sync_status_notlinked'],
            'an organiser whose enrolment is suspended' => ['lapsed', 'syncproblem_left'],
            'an administrator logged in as the organiser' => ['loginas', 'linkrecording_loggedinas'],
        ];
    }

    /**
     * Linking stores a visible class recording of the session, logs it and leaves the slow reading to a task.
     */
    public function test_linking_stores_a_class_recording(): void {
        global $DB;
        $sink = $this->redirectEvents();
        $result = $this->link('class');
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $id = (int)$result['data']['recordingid'];
        $row = $DB->get_record('googlemeet_recordings', ['id' => $id], '*', MUST_EXIST);
        $this->assertEquals(
            [$this->googlemeet->id, 'class', 'Physics & <chemistry> 1 < 2.mp4', 'manual', $this->sessions['past'], 'main', 1, 0],
            [$row->googlemeetid, $row->recordingid, $row->name, $row->source, $row->sessionid, $row->placement, $row->visible,
                $row->deleted]
        );
        $this->assertEquals([$this->t0 + 2 * HOURSECS, '50:00', 3000], [$row->createdtime, $row->duration, $row->durationseconds]);
        $this->assertEqualsWithDelta(time(), (int)$row->timelinked, 5);

        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof recording_linked));
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertSame([$id, (int)$this->context->id], [(int)$events[0]->objectid, (int)$events[0]->contextid]);
        $this->assertSame(['sessionid' => $this->sessions['past']], $events[0]->other);
        $this->assertStringContainsString("'{$id}'", $events[0]->get_description());

        $tasks = \core\task\manager::get_adhoc_tasks(process_recording_enrichment::class);
        $this->assertCount(1, $tasks);
        $data = reset($tasks)->get_custom_data();
        $this->assertEquals($this->googlemeet->id, $data->googlemeetid);
        $this->assertEquals([[$id], [$id]], [$data->recordingids, $data->newrecordingids]);

        // Asked twice, it is stored once.
        $this->assert_twice_refused();
    }

    /**
     * The file just linked is refused the second time.
     *
     * @return void
     */
    private function assert_twice_refused(): void {
        $before = $this->rows();
        $result = $this->link('class');
        $this->assertSame('linkrecording_alreadylinked', $result['exception']->errorcode ?? '');
        $this->assertEquals($before, $this->rows());
    }

    /**
     * A recording of no scheduled session is linked without one, and dated by Drive.
     */
    public function test_linking_without_a_session(): void {
        global $DB;
        $result = $this->link('class', 'none');
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $row = $DB->get_record('googlemeet_recordings', ['id' => $result['data']['recordingid']], '*', MUST_EXIST);
        $this->assertNull($row->sessionid);
        $this->assertEquals($this->t0 + 2 * HOURSECS, $row->createdtime);
        $this->assertSame('manual', $row->source);
    }

    /**
     * A video uploaded long after the class is dated by the class, or it would be the newest of the list.
     */
    public function test_a_video_saved_long_after_the_class_is_dated_by_the_class(): void {
        global $DB;
        $limit = $this->t0 + HOURSECS + 2 * DAYSECS;
        $this->plan_drive([
            'ontime' => ['createdTime' => gmdate('Y-m-d\TH:i:s\Z', $limit)],
            'late' => ['createdTime' => gmdate('Y-m-d\TH:i:s\Z', $limit + 1)],
        ]);
        foreach (['ontime' => $limit, 'late' => $this->t0 + HOURSECS] as $driveid => $expected) {
            $result = $this->link($driveid);
            $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
            $created = $DB->get_field('googlemeet_recordings', 'createdtime', ['id' => $result['data']['recordingid']]);
            $this->assertEquals($expected, $created, $driveid);
        }
    }

    /**
     * With sharing on, the permission of the linked file is queued like that of any recording students see.
     */
    public function test_linking_queues_the_sharing(): void {
        $this->assertFalse($this->link('class')['error']);
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(update_recording_sharing::class));

        set_config('makerecordingspublic', 1, 'googlemeet');
        $this->plan_drive(['second' => []]);
        $this->assertFalse($this->link('second')['error']);
        $tasks = \core\task\manager::get_adhoc_tasks(update_recording_sharing::class);
        $this->assertCount(1, $tasks);
        $this->assertSame(['second'], array_keys((array)reset($tasks)->get_custom_data()->files));
    }

    /**
     * A failure of Google is told in the plugin's words: its text can carry anything.
     */
    public function test_a_google_failure_is_not_quoted(): void {
        $this->plan_drive(['class' => []]);
        $this->drive = new recording_locator_fake_drive_service([], ['class' => '400: <b>Invalid</b> value']);
        $this->client->fakeservice = $this->drive;
        $this->assert_refused('linkrecording_outage', fn() => $this->link('class'));
        $this->assertDebuggingCalled();
    }

    /**
     * Unlinking empties the row for good and logs it; the file cannot come back but by hand.
     */
    public function test_unlinking(): void {
        global $DB;
        $id = (int)$this->link('class')['data']['recordingid'];
        $sink = $this->redirectEvents();
        $result = $this->ws('unlink_recording', ['recordingid' => $id]);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof recording_unlinked));
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertSame($id, (int)$events[0]->objectid);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $id], '*', MUST_EXIST);
        $this->assertEquals([1, 'purged', '', 0], [$row->deleted, $row->trashreason, $row->name, $row->visible]);

        // The organiser changes their mind: the same row holds the recording again.
        $again = $this->link('class');
        $this->assertFalse($again['error'], json_encode($again['exception'] ?? null));
        $this->assertSame($id, (int)$again['data']['recordingid']);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $id], '*', MUST_EXIST);
        $this->assertEquals(
            [0, 0, '', 'Physics & <chemistry> 1 < 2.mp4', 1, 'manual', $this->sessions['past']],
            [$row->deleted, $row->timedeleted, $row->trashreason, $row->name, $row->visible, $row->source, $row->sessionid]
        );
    }

    /**
     * Only a recording linked by hand is unlinked, by somebody who may delete recordings, in its own activity.
     */
    public function test_unlinking_refusals(): void {
        global $DB;
        $id = (int)$this->link('class')['data']['recordingid'];
        $found = (int)$DB->get_field('googlemeet_recordings', 'id', ['recordingid' => 'stored'], MUST_EXIST);
        $elsewhere = (int)$this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $DB->get_field('googlemeet', 'id', ['name' => 'Another room']), 'source' => 'manual'])->id;
        $this->forget_tasks();
        $call = fn(int $recordingid) => fn() => $this->ws('unlink_recording', ['recordingid' => $recordingid]);

        $this->assert_refused('recordingnotfound', $call($found));
        $this->assert_refused('recordingnotfound', $call($elsewhere));

        $role = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        foreach (['mod/googlemeet:removerecording', 'mod/googlemeet:editrecording'] as $capability) {
            assign_capability($capability, CAP_PROHIBIT, $role, $this->context->id, true);
            $this->assert_refused('nopermissions', $call($id));
            unassign_capability($capability, $role, $this->context->id);
        }
        $this->setGuestUser();
        $this->assert_refused('guestsarenotallowed', $call($id));

        // Control: the organiser unlinks it.
        $this->setUser($this->organiser);
        $this->assertFalse($call($id)()['error']);
        $this->assertSame('purged', $DB->get_field('googlemeet_recordings', 'trashreason', ['id' => $id]));
    }

    /**
     * Forget the tasks the setup of a test queued.
     *
     * @return void
     */
    private function forget_tasks(): void {
        global $DB;
        $DB->delete_records('task_adhoc');
    }

    /**
     * Search the Drive.
     *
     * @param string $query Text typed.
     * @param string $session Key of $this->sessions.
     * @return array The data returned.
     */
    private function search(string $query = '', string $session = 'past'): array {
        $result = $this->ws('search_drive_videos', ['sessionid' => $this->sessions[$session], 'query' => $query]);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return $result['data'];
    }

    /**
     * The list says which videos can be linked and why the others cannot, with the names as plain text.
     */
    public function test_the_list_tells_what_can_be_linked(): void {
        $this->plan_drive(['class' => ['name' => 'Physics & <chemistry> 1 < 2.mp4'], 'processing' => ['videoMediaMetadata' => null],
            'stored' => [], 'intrash' => [], 'unlinked' => []]);
        $this->recording('unlinked', ['deleted' => 1, 'trashreason' => recording_cleanup::TRASH_PURGED]);
        $videos = array_column($this->search()['videos'], null, 'driveid');
        $this->assertSame(
            ['class' => '', 'processing' => 'linkrecording_notready', 'stored' => 'linkrecording_alreadylinked',
                'intrash' => 'linkrecording_intrash', 'unlinked' => ''],
            array_map(fn(array $video): string => array_search($video['note'], [
                '' => '',
                'linkrecording_notready' => get_string('linkrecording_notready', 'googlemeet'),
                'linkrecording_alreadylinked' => get_string('linkrecording_alreadylinked', 'googlemeet'),
                'linkrecording_intrash' => get_string('linkrecording_intrash', 'googlemeet'),
            ], true), $videos)
        );
        $this->assertSame([true, false, false, false, true], array_column($videos, 'selectable'));
        $this->assertSame('50:00', $videos['class']['duration']);
        $this->assertSame(clean_param('Physics & <chemistry> 1 < 2.mp4', PARAM_TEXT), $videos['class']['name']);
    }

    /**
     * Without a name the list is that of the days around the session; a name searches the whole Drive, quoted.
     */
    public function test_what_the_drive_is_asked_for(): void {
        $this->search();
        $q = $this->drive->calls[0]['params']['q'];
        $this->assertStringContainsString('"me" in owners', $q);
        $this->assertStringContainsString('trashed = false', $q);
        $this->assertStringContainsString('mimeType contains "video/"', $q);
        $this->assertStringContainsString('createdTime >= "' . gmdate('Y-m-d\TH:i:s\Z', $this->t0 - 2 * DAYSECS) . '"', $q);
        $this->assertStringContainsString(
            'createdTime <= "' . gmdate('Y-m-d\TH:i:s\Z', $this->t0 + HOURSECS + 2 * DAYSECS) . '"',
            $q
        );
        $this->assertStringNotContainsString('name contains', $q);

        $this->search(' x" or "me" in readers or name contains "\\ ');
        $q = $this->drive->calls[1]['params']['q'];
        $this->assertStringContainsString(
            'name contains "x\" or \"me\" in readers or name contains \"' . chr(92) . chr(92) . '"',
            $q
        );
        $this->assertStringNotContainsString('createdTime', $q);

        $this->search('', 'none');
        $this->assertStringNotContainsString('createdTime >', $this->drive->calls[2]['params']['q']);
    }

    /**
     * A pasted link asks Drive for that file alone, and says what is wrong with one that cannot be linked.
     */
    public function test_a_pasted_link(): void {
        $found = $this->search('https://drive.google.com/file/d/class/view?usp=sharing');
        $this->assertSame(['class'], array_column($found['videos'], 'driveid'));
        $this->assertSame(['filemetadata'], $this->drive->apis());

        foreach (
            [
                'https://drive.google.com/file/d/foreign/view' => 'linkrecording_notowner',
                'https://drive.google.com/file/d/document/view' => 'linkrecording_notvideo',
                'https://drive.google.com/open?id=binned' => 'linkrecording_notfound',
                'https://drive.google.com/file/d/nowhere/view' => 'linkrecording_notfound',
            ] as $link => $message
        ) {
            $found = $this->search($link);
            $this->assertSame([], $found['videos'], $link);
            $this->assertSame(get_string($message, 'googlemeet'), $found['message'], $link);
        }

        // The link of something else is not searched as a name.
        $calls = count($this->drive->calls);
        $found = $this->search('https://meet.google.com/abc-defg-hij');
        $this->assertSame(get_string('linkrecording_badlink', 'googlemeet'), $found['message']);
        $this->assertCount($calls, $this->drive->calls);
    }

    /**
     * Drive may answer a page with nothing in it and more to come: the reading goes on, up to a bound.
     */
    public function test_the_reading_goes_past_empty_pages_and_stops(): void {
        $file = ['id' => 'later', 'name' => 'later.mp4', 'mimeType' => 'video/mp4', 'owners' => [['me' => true]],
            'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $this->t0), 'videoMediaMetadata' => ['durationMillis' => '60000'],
            'trashed' => false];
        $this->drive->pages = [[], [$file]];
        $this->assertSame(['later'], array_column($this->search()['videos'], 'driveid'));
        $this->assertCount(2, $this->drive->calls);

        // Always one more page: it stops, and says that there may be more.
        $this->drive->pages = array_fill(0, 50, []);
        $before = count($this->drive->calls);
        $this->search();
        $this->assertSame(5, count($this->drive->calls) - $before);
        $this->drive->pages = array_fill(0, 3, array_fill(0, 20, $file));
        $found = $this->search();
        $this->assertCount(drive_videos::LIMIT, $found['videos']);
        $this->assertSame(get_string('linkrecording_more', 'googlemeet', drive_videos::LIMIT), $found['message']);
    }

    /**
     * A session that is not one of the activity's past ones is refused before Google is asked.
     */
    public function test_the_list_takes_only_the_sessions_of_the_activity(): void {
        foreach (['future', 'elsewhere', 'missing'] as $session) {
            $this->assert_refused(
                'linkrecording_unknownsession',
                fn() => $this->ws('search_drive_videos', ['sessionid' => $this->sessions[$session], 'query' => ''])
            );
        }
        $this->assertSame([], $this->drive->calls);
    }
}
