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

use mod_googlemeet\local\calendar_sync;
use mod_googlemeet\local\room_creation;
use mod_googlemeet\local\room_entry;
use mod_googlemeet\local\schedule;
use mod_googlemeet\local\view_page;
use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use mod_googlemeet\tests\impatient_file_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/meeting_access_testable_client.php');
require_once(__DIR__ . '/fixtures/recording_locator_fake_meet_source.php');
require_once(__DIR__ . '/fixtures/room_calendar_fake.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');
require_once(__DIR__ . '/fixtures/impatient_file_lock_factory.php');

/**
 * The room of an activity that has none of its own: who creates it, what is stored and what Google may do meanwhile.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(room_creation::class)]
#[CoversClass(view_page::class)]
#[CoversClass(\mod_googlemeet\event\room_created::class)]
#[CoversFunction('googlemeet_add_instance')]
#[CoversFunction('googlemeet_update_instance')]
final class room_creation_test extends \advanced_testcase {
    use offline_issuer;

    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Editing teacher who added the activity. */
    private $teacher;

    /** @var \stdClass Another editing teacher. */
    private $colleague;

    /** @var \stdClass Activity record, as added: it waits for its room. */
    private $googlemeet;

    /** @var int Session to come. */
    private $sessionid;

    /**
     * An activity left without a room, with one class to come.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->colleague = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($this->teacher);
        // Left for later, what was typed before does not count.
        $this->googlemeet = $this->add(['roomlater' => 1, 'url' => 'https://meet.google.com/old-link-old',
            'creatoremail' => $this->teacher->email]);
        $this->sessionid = $this->session(time() + DAYSECS);
    }

    /**
     * Add an activity as the current user, without a Google login.
     *
     * @param array $fields Fields of the form.
     * @return \stdClass Activity record.
     */
    private function add(array $fields): \stdClass {
        global $DB;
        $fields += ['course' => $this->course->id, 'name' => 'Class', 'autosynchours' => 1, 'attendanceenabled' => 1];
        $module = $this->getDataGenerator()->create_module('googlemeet', $fields);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $module->id]);
        $record = $DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST);
        $record->cmid = (int)$module->cmid;
        return $record;
    }

    /**
     * Add a class of one hour.
     *
     * @param int $start When it starts.
     * @param int|null $googlemeetid Activity, the one of the test by default.
     * @return int Session id.
     */
    private function session(int $start, ?int $googlemeetid = null): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_events', (object)['googlemeetid' => $googlemeetid ?? $this->googlemeet->id,
            'eventdate' => $start, 'duration' => HOURSECS, 'timemodified' => time()]);
    }

    /**
     * The Google account of a user.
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
     * The activity as it is stored now.
     *
     * @return \stdClass
     */
    private function stored(): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet', ['id' => $this->googlemeet->id], '*', MUST_EXIST);
    }

    /**
     * Ask for the room as somebody and check that nothing came of it, in Google or here.
     *
     * @param string $reason Expected answer.
     * @param \stdClass|null $user Who asks, the current user by default.
     */
    private function assert_no_room(string $reason, ?\stdClass $user = null): void {
        if ($user) {
            $this->setUser($user);
        }
        $before = $this->stored();
        $calendar = new room_calendar_fake('somebody@example.com');
        $this->assertSame($reason, room_creation::create((int)$this->googlemeet->id, $this->client($calendar)));
        $this->assertSame([], $calendar->asked);
        $this->assertEquals($before, $this->stored());
    }

    /**
     * Ask for the room as the current user and check that they have it.
     *
     * @param string $email Their Google account.
     * @return room_calendar_fake Their calendar.
     */
    private function assert_room(string $email = 'somebody@example.com'): room_calendar_fake {
        global $USER;
        $calendar = new room_calendar_fake($email);
        $this->assertSame(room_creation::CREATED, room_creation::create((int)$this->googlemeet->id, $this->client($calendar)));
        $this->assertEquals($USER->id, $this->stored()->creatoruserid);
        return $calendar;
    }

    /**
     * Whoever creates the room is its organiser, with the name they saw, and one event is in their calendar.
     */
    public function test_whoever_creates_it_organises_it(): void {
        $this->assertSame('', $this->googlemeet->url);
        $this->assertSame('', (string)$this->googlemeet->creatoremail);
        $this->assertEquals(0, $this->googlemeet->creatoruserid);

        $this->setUser($this->colleague);
        $sink = $this->redirectEvents();
        $calendar = $this->assert_room('colleague@example.com');
        $logged = array_values(array_filter($sink->get_events(), static fn($event) => $event instanceof event\room_created));

        $stored = $this->stored();
        [$event] = $calendar->alive();
        $this->assertSame($event->hangoutLink, $stored->url);
        $this->assertNotNull(room_entry::room_url($stored));
        $this->assertSame($event->id, calendar_sync::decode_event_id($stored->eventid));
        $this->assertSame('colleague@example.com', $stored->creatoremail);
        $this->assertSame(['Class', 'Class', 'Class'], [$event->summary, $stored->searchname, $stored->originalname]);
        $this->assertGreaterThan(0, $stored->organisersince);
        $this->assertCount(1, $logged);
        $this->assertEquals([$this->colleague->id, $this->googlemeet->id], [$logged[0]->userid, $logged[0]->objectid]);
        $this->assertStringContainsString("'{$this->googlemeet->cmid}'", $logged[0]->get_description());

        // There is nothing left to create, for anybody.
        $this->assert_no_room(room_creation::REFUSED);
        $this->assert_no_room(room_creation::REFUSED, $this->teacher);
    }

    /**
     * People who may not create the room, and what lets them.
     *
     * @return array[]
     */
    public static function people(): array {
        return [
            'student' => ['student', 'mod/googlemeet:syncgoogledrive'],
            'non-editing teacher' => ['teacher', 'mod/googlemeet:syncgoogledrive'],
            'editing teacher suspended in the course' => ['editingteacher', ''],
        ];
    }

    /**
     * It takes the capability to sync and an active place in the course.
     *
     * @param string $role Role in the course.
     * @param string $capability What is missing, '' for an active enrolment.
     */
    #[DataProvider('people')]
    public function test_who_may_create_it(string $role, string $capability): void {
        global $DB;
        $status = $capability === '' ? ENROL_USER_SUSPENDED : ENROL_USER_ACTIVE;
        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role, null, 'manual', 0, 0, $status);
        $this->assert_no_room(room_creation::REFUSED, $user);

        if ($capability === '') {
            $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $user->id]);
        } else {
            $roleid = $DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
            assign_capability($capability, CAP_ALLOW, $roleid, \context_course::instance($this->course->id));
        }
        $this->assert_room();
    }

    /**
     * Nobody creates it in somebody else's name.
     */
    public function test_not_while_logged_in_as_somebody(): void {
        $context = \context_module::instance($this->googlemeet->cmid);
        $this->setAdminUser();
        \core\session\manager::loginas($this->teacher->id, \context_system::instance());
        $this->assertFalse(room_creation::may_create($this->googlemeet, $context));
        $this->setUser($this->teacher);
        $this->assertTrue(room_creation::may_create($this->googlemeet, $context));
        $this->setGuestUser();
        $this->assertFalse(room_creation::may_create($this->googlemeet, $context));
    }

    /**
     * An activity whose organiser is named is for them, or for an administrator, to give a room.
     */
    public function test_an_organiser_already_named(): void {
        global $DB;
        $DB->update_record('googlemeet', (object)['id' => $this->googlemeet->id, 'creatoruserid' => $this->teacher->id,
            'creatoremail' => 'teacher@example.com']);
        $this->assert_no_room(room_creation::REFUSED, $this->colleague);
        $context = \context_module::instance($this->googlemeet->cmid);
        $this->setAdminUser();
        $this->assertTrue(room_creation::may_create($this->stored(), $context));

        $this->setUser($this->teacher);
        $DB->set_field('googlemeet', 'recordingfilter', 'Mine', ['id' => $this->googlemeet->id]);
        $this->assert_room('Teacher@example.com');
        $this->assertSame('Mine', $this->stored()->recordingfilter);
        $this->assertEquals(0, $this->stored()->organisersince);
    }

    /**
     * What somebody else wrote is not looked for in the Drive of a new organiser.
     */
    public function test_the_filter_of_somebody_else_is_emptied(): void {
        global $DB;
        $DB->set_field('googlemeet', 'recordingfilter', 'Salary', ['id' => $this->googlemeet->id]);
        $this->setUser($this->colleague);
        $this->assert_room();
        $this->assertSame('', (string)$this->stored()->recordingfilter);
    }

    /**
     * A copy leaves the room of its source, which keeps it; a link somebody typed for this activity alone is no copy.
     */
    public function test_a_copy_gets_its_own_room(): void {
        global $DB;
        $link = 'https://meet.google.com/abc-defg-hij';
        $source = $this->add(['url' => $link, 'name' => 'Source']);
        $context = \context_module::instance($this->googlemeet->cmid);
        $DB->set_field('googlemeet', 'url', $link, ['id' => $this->googlemeet->id]);
        $this->assertSame(room_creation::NEED_COPY, room_creation::need($this->stored()));

        // It is an edit of the activity, which a room for one that has none is not.
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $roleid, $context);
        $this->assert_no_room(room_creation::REFUSED);
        unassign_capability('moodle/course:manageactivities', $roleid, $context);

        $over = $this->session(time() - DAYSECS);
        $this->assert_room();
        $this->assertNotSame($link, $this->stored()->url);
        $this->assertSame($link, $DB->get_field('googlemeet', 'url', ['id' => $source->id]));
        // Its last class was in the old room, and may have been recorded there.
        $this->assertEquals(0, $DB->get_field('googlemeet_events', 'autosynced', ['id' => $over]));

        $this->assertSame('', room_creation::need($DB->get_record('googlemeet', ['id' => $source->id])));
    }

    /**
     * A series that is over gets no room, and the classes that had none are not looked for afterwards.
     */
    public function test_only_for_a_class_to_come(): void {
        global $DB;
        $over = $this->session(time() - 2 * HOURSECS);
        $start = (int)$DB->get_field('googlemeet_events', 'eventdate', ['id' => $this->sessionid]);
        $cancelled = (object)['googlemeetid' => $this->googlemeet->id, 'cancelleddate' => $start, 'timemodified' => 1];
        $DB->insert_record('googlemeet_cancelled', $cancelled);
        $this->assert_no_room(room_creation::NO_CLASS);
        $DB->delete_records('googlemeet_events', ['id' => $this->sessionid]);
        $this->assert_no_room(room_creation::NO_CLASS);

        // One that has begun is still to come.
        $running = $this->session(time() - 10 * MINSECS);
        $this->assert_room();
        $this->assertGreaterThan(0, $DB->get_field('googlemeet_events', 'autosynced', ['id' => $over]));
        $this->assertEquals(0, $DB->get_field('googlemeet_events', 'autosynced', ['id' => $running]));
        $this->assertSame([$over], array_map('intval', $DB->get_fieldset('googlemeet_attendance_sync', 'eventid')));
    }

    /**
     * An event whose answer got lost is found by the next attempt, with the schedule of now: there are never two.
     */
    public function test_a_lost_answer_leaves_one_event(): void {
        $id = (int)$this->googlemeet->id;
        $calendar = new room_calendar_fake('teacher@example.com');
        // No answer comes, and what would clean up does not get through.
        $calendar->throws = ['insertevent' => new \core\oauth2\rest_exception('Operation timed out', 28),
            'deleteevent' => new \core\oauth2\rest_exception('Operation timed out', 28)];
        $calendar->answerlost = true;
        $calendar->meanwhile = static function (string $function) use ($calendar): void {
            $calendar->answerlost = $function === 'insertevent';
        };
        $this->assertSame(room_creation::FAILED, room_creation::create($id, $this->client($calendar)));
        $this->assertDebuggingCalledCount(2);
        $this->assertCount(1, $calendar->alive());
        $this->assertSame('', $this->stored()->url);

        global $DB;
        $DB->set_field('googlemeet', 'name', 'Renamed', ['id' => $id]);
        [$calendar->throws, $calendar->meanwhile] = [[], null];
        $this->assertSame(room_creation::CREATED, room_creation::create($id, $this->client($calendar)));
        $this->assertCount(1, $calendar->events);
        [$event] = $calendar->alive();
        $this->assertSame([$event->hangoutLink, 'Renamed'], [$this->stored()->url, $event->summary]);
    }

    /**
     * The event of an answer that got lost does not stay in the calendar of who gives up.
     */
    public function test_a_lost_answer_is_cleaned_up(): void {
        $calendar = new room_calendar_fake('teacher@example.com');
        $calendar->throws = ['insertevent' => new \core\oauth2\rest_exception('Operation timed out', 28)];
        $calendar->answerlost = true;
        $this->assertSame(room_creation::FAILED, room_creation::create((int)$this->googlemeet->id, $this->client($calendar)));
        $this->assertDebuggingCalled();
        $this->assertCount(1, $calendar->events);
        $this->assertSame([], $calendar->alive());
    }

    /**
     * An event Google makes no room for is deleted, and the next attempt makes another.
     */
    public function test_an_event_without_a_room_is_deleted(): void {
        $id = (int)$this->googlemeet->id;
        $calendar = new room_calendar_fake('teacher@example.com');
        $calendar->throws = ['createconference' => new \core\oauth2\rest_exception('403: Not allowed (forbidden)')];
        $this->assertSame(room_creation::DENIED, room_creation::create($id, $this->client($calendar)));
        $this->assertDebuggingCalled();
        $this->assertCount(1, $calendar->events);
        $this->assertSame([], $calendar->alive());
        $this->assertSame('', $this->stored()->url);

        $calendar->throws = [];
        $this->assertSame(room_creation::CREATED, room_creation::create($id, $this->client($calendar)));
        $this->assertCount(2, $calendar->events);
        $this->assertCount(1, $calendar->alive());
    }

    /**
     * However many times Google refused before, the person can still create the room once it does not.
     */
    public function test_after_many_failures(): void {
        $id = (int)$this->googlemeet->id;
        $calendar = new room_calendar_fake('teacher@example.com');
        $calendar->throws = ['createconference' => new \core\oauth2\rest_exception('403: Not allowed (forbidden)')];
        for ($try = 0; $try < 6; $try++) {
            $this->assertSame(room_creation::DENIED, room_creation::create($id, $this->client($calendar)));
        }
        $this->assertDebuggingCalledCount(6);
        $this->assertSame([], $calendar->alive());
        $calendar->throws = [];
        $this->assertSame(room_creation::CREATED, room_creation::create($id, $this->client($calendar)));
        $this->assertCount(1, $calendar->alive());
    }

    /**
     * A copy of the site has the same people and activities, and must not find the events of this one.
     */
    public function test_another_site_makes_another_event(): void {
        global $CFG, $DB;
        $calendar = $this->assert_room('teacher@example.com');
        $CFG->wwwroot = 'https://staging.example.com/moodle';
        $DB->update_record('googlemeet', (object)['id' => $this->googlemeet->id, 'url' => '', 'eventid' => null]);
        $this->assertSame(room_creation::CREATED, room_creation::create((int)$this->googlemeet->id, $this->client($calendar)));
        $this->assertCount(2, $calendar->alive());
    }

    /**
     * Google may take a moment to make the room.
     */
    public function test_a_room_that_is_not_ready_at_once(): void {
        $calendar = new room_calendar_fake('teacher@example.com');
        $calendar->pendingreads = 1;
        $this->assertSame(room_creation::CREATED, room_creation::create((int)$this->googlemeet->id, $this->client($calendar)));
        $this->assertSame(['insertevent', 'createconference', 'getevent'], $calendar->asked);
        $this->assertNotNull(room_entry::room_url($this->stored()));
    }

    /**
     * What the person is told of each failure.
     */
    public function test_reasons(): void {
        $id = (int)$this->googlemeet->id;
        $answers = [
            '401: Invalid Credentials (authError)' => room_creation::LOGIN,
            '403: Request had insufficient authentication scopes. (insufficientPermissions)' => room_creation::LOGIN,
            '403: Forbidden (forbidden)' => room_creation::DENIED,
            '403: Calendar usage limits exceeded. (quotaExceeded)' => room_creation::FAILED,
            '403: Access Not Configured. (accessNotConfigured)' => room_creation::SETUP,
        ];
        foreach ($answers as $message => $reason) {
            $calendar = new room_calendar_fake('teacher@example.com');
            $calendar->throws = ['insertevent' => new \core\oauth2\rest_exception($message)];
            $this->assertSame($reason, room_creation::create($id, $this->client($calendar)), $message);
            $this->resetDebugging();
        }
        $client = $this->client(new room_calendar_fake('teacher@example.com'));
        $client->loggedin = false;
        $this->assertSame(room_creation::LOGIN, room_creation::create($id, $client));
        // The site stopped using Google after the page was opened.
        [$client->loggedin, $client->enabled] = [true, false];
        $this->assertSame(room_creation::REFUSED, room_creation::create($id, $client));
        $this->assertSame([], $client->fakeservice->asked);
    }

    /**
     * Somebody else is creating it, or gave the activity a room while Google was making this one.
     */
    public function test_two_at_once(): void {
        global $CFG, $DB;
        $CFG->lock_factory = impatient_file_lock_factory::class;
        $lock = calendar_sync::lock((int)$this->googlemeet->id, 0);
        $this->assert_no_room(room_creation::BUSY);
        $lock->release();

        $calendar = new room_calendar_fake('teacher@example.com');
        $typed = ['id' => $this->googlemeet->id, 'url' => 'https://meet.google.com/xyz-wxyz-xyz'];
        $calendar->meanwhile = static function (string $function) use ($DB, $typed): void {
            if ($function === 'createconference') {
                $DB->update_record('googlemeet', (object)$typed);
            }
        };
        $this->assertSame(
            room_creation::REFUSED,
            room_creation::create((int)$this->googlemeet->id, $this->client($calendar))
        );
        $this->assertSame($typed['url'], $this->stored()->url);
        $this->assertEquals([0, ''], [$this->stored()->creatoruserid, (string)$this->stored()->eventid]);
        $this->assertCount(1, $calendar->events);
        $this->assertSame([], $calendar->alive());
    }

    /**
     * A schedule saved while Google was making the room reaches the event.
     */
    public function test_an_edit_meanwhile_reaches_google(): void {
        global $DB;
        $id = (int)$this->googlemeet->id;
        $queued = static fn(): int => count(\core\task\manager::get_adhoc_tasks(task\calendar_update_event::class));
        $calendar = new room_calendar_fake('teacher@example.com');
        $calendar->meanwhile = static function () use ($DB, $id): void {
            $DB->set_field('googlemeet', 'starthour', 7, ['id' => $id]);
        };
        $this->assertSame(room_creation::CREATED, room_creation::create($id, $this->client($calendar)));
        $this->assertSame(1, $queued());

        // Control: nothing to tell when nothing changed.
        $this->googlemeet = $this->add(['roomlater' => 1]);
        $this->session(time() + DAYSECS);
        $this->assert_room();
        $this->assertSame(1, $queued());
    }

    /**
     * The button is a POST with the session key, and is refused like the function.
     */
    public function test_the_button(): void {
        $cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, 0, false, MUST_EXIST);
        $press = function (array $post, string $method = 'POST', ?client $client = null) use ($cm): string {
            [$_POST, $_SERVER['REQUEST_METHOD']] = [$post, $method];
            try {
                view_page::handle_room_action($this->googlemeet, $cm, $client);
                return '';
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            } finally {
                $_POST = [];
                unset($_SERVER['REQUEST_METHOD']);
            }
        };
        $this->assertSame('', $press([]));
        $this->assertSame('missingparam', $press(['createroom' => 1]));
        $this->assertSame('invalidrequest', $press(['createroom' => 1, 'sesskey' => sesskey()], 'GET'));
        // Under PHPUnit a redirect is an exception; nobody is logged in to Google here.
        $this->assertSame('redirecterrordetected', $press(['createroom' => 1, 'sesskey' => sesskey()]));
        $this->assertSame('', $this->stored()->url);

        // A login Google refuses is forgotten, or the popup would go on using it.
        $calendar = new room_calendar_fake('teacher@example.com');
        $calendar->throws = ['insertevent' => new \core\oauth2\rest_exception('401: Invalid Credentials (authError)')];
        $client = $this->client($calendar);
        $this->assertSame('redirecterrordetected', $press(['createroom' => 1, 'sesskey' => sesskey()], 'POST', $client));
        $this->resetDebugging();
        $this->assertFalse($client->check_login());

        [$client->loggedin, $calendar->throws] = [true, []];
        $this->assertSame('redirecterrordetected', $press(['createroom' => 1, 'sesskey' => sesskey()], 'POST', $client));
        $this->assertNotSame('', $this->stored()->url);
        $this->assertTrue($client->check_login());
    }

    /**
     * Each viewer reads what is for them, and a result in the address says nothing to who has no part in it.
     */
    public function test_the_notice(): void {
        global $DB;
        $context = \context_module::instance($this->googlemeet->cmid);
        $client = $this->client(new room_calendar_fake('teacher@example.com'));
        $notice = fn(string $result = ''): string => room_creation::notice($this->stored(), $context, $result, $client);
        $reads = function (array $strings, array $others, string $html): void {
            foreach ($strings as $string) {
                $this->assertStringContainsString(s(get_string($string, 'googlemeet')), $html);
            }
            foreach ($others as $string) {
                $this->assertStringNotContainsString(s(get_string($string, 'googlemeet')), $html);
            }
        };
        $first = ['room_none', 'room_create', 'room_create_colleague'];
        $reads($first, ['room_create_filter', 'room_create_again'], $notice());
        $this->assertStringContainsString('teacher@example.com', $notice());
        $this->assertStringContainsString('name="createroom"', $notice());
        $reads(['room_create_failed', 'room_create_again'], ['room_create_login'], $notice(room_creation::FAILED));
        // The person logged in after Google asked for it: the address of the page still says it did.
        $reads($first, ['room_create_login', 'room_create_again'], $notice(room_creation::LOGIN));
        $this->assertStringNotContainsString('<b>', $notice('<b>'));
        $DB->set_field('googlemeet', 'recordingfilter', 'Salary', ['id' => $this->googlemeet->id]);
        $reads(['room_create_filter'], [], $notice());

        // Without a button there is a reason.
        $client->enabled = false;
        $reads(['room_create_disabled'], [], $notice());
        $this->assertStringNotContainsString('name="createroom"', $notice());
        $client->enabled = true;
        $DB->set_field('googlemeet_events', 'eventdate', time() - DAYSECS, ['id' => $this->sessionid]);
        $reads(['room_create_noclass'], [], $notice(room_creation::FAILED));
        $DB->set_field('googlemeet_events', 'eventdate', time() + DAYSECS, ['id' => $this->sessionid]);
        $DB->set_field('googlemeet', 'creatoremail', 'other@example.com', ['id' => $this->googlemeet->id]);
        $reads(['room_create_notyours'], ['room_create_colleague'], $notice());
        $this->assertStringNotContainsString('name="createroom"', $notice());
        $DB->set_field('googlemeet', 'creatoremail', '', ['id' => $this->googlemeet->id]);

        // A room two activities share works: who may give it a room of its own reads so, and nobody else.
        $link = 'https://meet.google.com/abc-defg-hij';
        $this->add(['url' => $link]);
        $DB->set_field('googlemeet', 'url', $link, ['id' => $this->googlemeet->id]);
        $reads(['room_shared', 'room_create_own', 'room_create_copy'], ['room_none', 'room_create_colleague'], $notice());
        $tutor = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->setUser($tutor);
        $this->assertSame('', $notice());
        $DB->set_field('googlemeet', 'url', '', ['id' => $this->googlemeet->id]);

        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $this->assertSame('', $notice(room_creation::FAILED));

        // A room that is there is announced to who created it.
        $this->setUser($this->teacher);
        $this->assert_room();
        $this->assertStringContainsString(get_string('room_created', 'googlemeet'), $notice(room_creation::CREATED));
        $this->assertSame('', $notice());
        // The copy of the activity of a colleague comes with auto-sync off.
        $syncoff = get_string('room_created_syncoff', 'googlemeet');
        $this->assertStringNotContainsString($syncoff, $notice(room_creation::CREATED));
        $DB->set_field('googlemeet', 'autosynchours', 0, ['id' => $this->googlemeet->id]);
        $this->assertStringContainsString($syncoff, $notice(room_creation::CREATED));
        $this->setUser($this->colleague);
        $this->assertSame('', $notice(room_creation::CREATED));
    }

    /**
     * Students read that the room is not ready while a class is to come, on the page and in the app.
     */
    public function test_what_students_read(): void {
        $context = \context_module::instance($this->googlemeet->cmid);
        $next = (object)['islive' => false, 'issoon' => false];
        $page = fn(?\stdClass $next): bool =>
            !empty(output\hero::get_room_cta_context($this->googlemeet, $context, $next, false)['roomnotready']);
        $app = function (): string {
            global $PAGE;
            // Each view is a request of its own. Outside a transaction, the welcome e-mail has set the theme of this page.
            $PAGE = new \moodle_page();
            return output\mobile::mobile_course_view(['cmid' => $this->googlemeet->cmid,
                'courseid' => $this->course->id])['templates'][0]['html'];
        };
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $this->assertTrue($page($next));
        $this->assertFalse($page(null));
        $this->assertStringContainsString('room_notready', $app());

        $this->setUser($this->teacher);
        $this->assertFalse($page($next), 'Teachers have the notice.');
        $this->assert_room();
        $this->setUser($student);
        $this->assertStringNotContainsString('room_notready', $app());
    }

    /**
     * An activity that waits for its room had no meeting: no task looks for one, nor tells the teachers.
     */
    public function test_tasks_leave_a_waiting_activity_alone(): void {
        global $DB;
        set_config('attendanceenabled', 1, 'googlemeet');
        $over = $this->session(time() - 3 * HOURSECS);
        $run = function () use ($DB, $over): array {
            ob_start();
            (new task\process_autosync())->execute();
            local\attendance\service::queue_due_sessions(time());
            ob_end_clean();
            $this->resetDebugging();
            return [
                (int)$DB->get_field('googlemeet_events', 'syncattempts', ['id' => $over]) > 0,
                $DB->record_exists('googlemeet_attendance_sync', ['eventid' => $over]),
            ];
        };
        $this->assertSame([false, false], $run());

        $DB->set_field('googlemeet', 'url', 'https://meet.google.com/abc-defg-hij', ['id' => $this->googlemeet->id]);
        $this->assertSame([true, true], $run());
    }

    /**
     * A form opened before the room was created takes nothing away, and a filter is asked again under the lock.
     */
    public function test_an_old_form_takes_no_room_away(): void {
        global $DB;
        $form = function (array $changes): void {
            $data = (object)($changes + (array)$this->googlemeet + ['instance' => $this->googlemeet->id]);
            $data->coursemodule = $this->googlemeet->cmid;
            googlemeet_update_instance($data);
        };
        $this->assert_room('teacher@example.com');
        $before = $this->stored();
        $form(['intro' => 'Edited']);
        $after = $this->stored();
        $this->assertSame('Edited', $after->intro);
        $room = ['url', 'eventid', 'creatoremail', 'creatoruserid', 'organisersince'];
        foreach ($room as $field) {
            $this->assertSame($before->$field, $after->$field, $field);
        }

        // The form of a copy, opened when it still had the room of its source.
        $source = ['url' => 'https://meet.google.com/abc-defg-hij', 'creatoremail' => $this->teacher->email];
        $form($source + ['urlshown' => $source['url'], 'creatoremailshown' => $source['creatoremail']]);
        foreach ($room as $field) {
            $this->assertSame($before->$field, $this->stored()->$field, $field);
        }
        // Both emptied by hand, which the form refuses and a caller without the form may send.
        $form(['url' => '', 'urlshown' => $before->url, 'creatoremail' => '', 'creatoremailshown' => $before->creatoremail]);
        foreach ($room as $field) {
            $this->assertSame($before->$field, $this->stored()->$field, $field);
        }
        // Control: a link the organiser typed.
        $form($source + ['urlshown' => $before->url, 'creatoremailshown' => $before->creatoremail]);
        $this->assertSame($source['url'], $this->stored()->url);
    }

    /**
     * What the form takes: the room and the organiser of the activity, and what was typed.
     *
     * @return array[]
     */
    public static function forms(): array {
        $link = 'https://meet.google.com/abc-defg-hij';
        return [
            'added for later' => [null, ['roomlater' => 1, 'url' => '', 'creatoremail' => ''], []],
            'added with nothing' => [null, ['roomlater' => 0, 'url' => '', 'creatoremail' => ''], ['creatoremail', 'url']],
            'still waiting' => [['', ''], ['url' => '', 'creatoremail' => ''], []],
            'a link without an organiser' => [['', ''], ['url' => $link, 'creatoremail' => ''], ['creatoremail']],
            'an organiser without a link' => [['', ''], ['url' => '', 'creatoremail' => 'me'], ['url']],
            'a link and an organiser' => [['', ''], ['url' => $link, 'creatoremail' => 'me'], []],
            'a copy without an organiser' => [[$link, ''], ['url' => $link, 'creatoremail' => ''], []],
            'its link taken away' => [[$link, ''], ['url' => '', 'creatoremail' => ''], ['url', 'creatoremail']],
            'its organiser taken away' => [[$link, 'me'], ['url' => $link, 'creatoremail' => ''], ['creatoremail']],
            'both taken away' => [[$link, 'me'], ['url' => '', 'creatoremail' => '', 'urlshown' => $link,
                'creatoremailshown' => 'me'], ['url', 'creatoremail']],
        ];
    }

    /**
     * An activity can be saved while it waits for its room, and never loses the one it has.
     *
     * @param string[]|null $stored Room and organiser of the activity, null for one being added.
     * @param array $posted What the form posts.
     * @param string[] $refused Fields with an error.
     */
    #[DataProvider('forms')]
    public function test_the_form(?array $stored, array $posted, array $refused): void {
        global $DB;
        $this->configure_offline_issuer();
        $me = fn(string $value): string => $value === 'me' ? $this->teacher->email : $value;
        if ($stored !== null) {
            $DB->update_record('googlemeet', (object)['id' => $this->googlemeet->id, 'url' => $stored[0],
                'creatoremail' => $me($stored[1]), 'creatoruserid' => $stored[1] === '' ? 0 : $this->teacher->id]);
        }
        $posted = array_map(static fn($value) => is_string($value) ? $me($value) : $value, $posted);
        [$errors] = $this->submit($posted, $stored === null);
        $this->assertEqualsCanonicalizing($refused, $errors);
    }

    /**
     * The settings form as the current user gets it now.
     *
     * @param bool $isnew Whether it adds an activity instead of editing the one of the test.
     * @return array The form, and the data it is opened with.
     */
    private function settings_form(bool $isnew = false): array {
        global $CFG, $COURSE, $PAGE;
        require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $COURSE = $this->course;
        // Each form is of a page of its own.
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        $cm = null;
        if ($isnew) {
            [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'googlemeet', 1);
        } else {
            $cm = get_fast_modinfo($this->course->id)->get_cm($this->googlemeet->cmid);
            [, , , $data] = get_moduleinfo_data($cm, $this->course);
        }
        $data->return = 0;
        return [new \mod_googlemeet_mod_form($data, 1, $cm, $this->course), $data];
    }

    /**
     * Send the settings form: it is made again, as in a request, and checks what is posted.
     *
     * @param array $posted Fields the test is about, over the ones any form posts.
     * @param bool $isnew Whether it adds an activity.
     * @return array Fields with an error, and everything that was posted.
     */
    private function submit(array $posted, bool $isnew = false): array {
        $posted += ['name' => 'Class', 'starthour' => 9, 'startminute' => 0, 'endhour' => 10, 'endminute' => 0,
            'eventdate' => $this->course->startdate + DAYSECS, 'availabilityconditionsjson' => '', 'completionunlocked' => 1,
            'modulename' => 'googlemeet', 'cmidnumber' => '', 'instance' => $isnew ? 0 : $this->googlemeet->id,
            'coursemodule' => $isnew ? 0 : $this->googlemeet->cmid];
        return [array_keys($this->settings_form($isnew)[0]->validation($posted, [])), $posted];
    }

    /**
     * Who had the settings open while the room was created can save them, and takes back nothing the creation wrote.
     */
    public function test_a_form_opened_before_the_room(): void {
        global $DB;
        $this->configure_offline_issuer();
        $DB->set_field('googlemeet', 'recordingfilter', 'Salary', ['id' => $this->googlemeet->id]);
        [$form, $data] = $this->settings_form();
        $form->set_data($data);
        $fields = ['url', 'creatoremail', 'recordingfilter'];
        $fields = [...$fields, ...array_map(static fn(string $field): string => $field . 'shown', $fields)];
        $quickform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
        $opened = array_combine($fields, array_map(static fn($field) => (string)$quickform->getElementValue($field), $fields));
        $this->assertSame(['', 'Salary'], [$opened['url'], $opened['recordingfilter']]);

        $this->assert_room('teacher@example.com');
        $before = $this->stored();
        $this->assertSame('', (string)$before->recordingfilter);
        $save = function (array $changes) use ($opened): array {
            [$errors, $posted] = $this->submit($changes + $opened);
            if (!$errors) {
                googlemeet_update_instance((object)($posted + (array)$this->googlemeet));
            }
            return $errors;
        };
        foreach ([$this->colleague, get_admin()] as $user) {
            $this->setUser($user);
            $this->assertSame([], $save(['name' => "Saved by $user->id"]));
            $after = $this->stored();
            $this->assertSame("Saved by $user->id", $after->name);
            foreach (['url', 'eventid', 'creatoremail', 'creatoruserid', 'organisersince', 'recordingfilter'] as $field) {
                $this->assertSame($before->$field, $after->$field, $field);
            }
        }

        // Control: what they do change is asked about, and saved for who may.
        $this->setUser($this->colleague);
        $this->assertSame(['recordingfilter'], $save(['recordingfilter' => 'Other']));
        $this->assertSame(['url'], $save(['url' => 'https://meet.google.com/abc-defg-hij']));
        $this->setAdminUser();
        $this->assertSame([], $save(['recordingfilter' => 'Other']));
        $this->assertSame('Other', $this->stored()->recordingfilter);
    }

    /**
     * A duplicate has the room of its source until somebody creates one for it, and remembers since when the files
     * of the source are of another account.
     */
    public function test_a_duplicate(): void {
        global $DB;
        $this->setAdminUser();
        $DB->set_field('googlemeet', 'organisersince', 1000, ['id' => $this->googlemeet->id]);
        $this->assert_room();
        $this->assertSame('', room_creation::need($this->stored()));
        foreach ([1000 => 1000, time() + YEARSECS => time()] as $since => $most) {
            $DB->set_field('googlemeet', 'organisersince', $since, ['id' => $this->googlemeet->id]);
            $copy = \core_courseformat\formatactions::cm((int)$this->course->id)->duplicate($this->googlemeet->cmid);
            $record = $DB->get_record('googlemeet', ['id' => $copy->instance], '*', MUST_EXIST);
            $this->assertSame(room_creation::NEED_COPY, room_creation::need($record));
            $this->assertEqualsWithDelta($most, (int)$record->organisersince, $most === 1000 ? 0 : 5);
        }
    }

    /**
     * An activity that changes organiser in its form remembers when; a save that changes something else does not.
     */
    public function test_a_change_of_organiser_is_dated(): void {
        $this->assert_room('teacher@example.com');
        $first = (int)$this->stored()->organisersince;
        $save = function (array $changes): int {
            $data = (object)($changes + (array)$this->stored() + ['instance' => $this->googlemeet->id]);
            $data->coursemodule = $this->googlemeet->cmid;
            googlemeet_update_instance($data);
            return (int)$this->stored()->organisersince;
        };
        global $DB;
        $DB->set_field('googlemeet', 'organisersince', 1000, ['id' => $this->googlemeet->id]);
        $this->assertSame(1000, $save(['intro' => 'Edited', 'organisersince' => 5]));
        $this->setUser($this->colleague);
        $this->assertGreaterThanOrEqual($first, $save(['creatoremail' => $this->colleague->email]));
    }

    /**
     * The filter of a form that was checked while the activity had no organiser is refused under the lock.
     */
    public function test_a_filter_is_asked_again_under_the_lock(): void {
        $this->assert_room('teacher@example.com');
        $save = function (string $text): array {
            $data = clone $this->googlemeet;
            unset($data->url, $data->creatoremail, $data->creatoruserid, $data->eventid);
            $data->coursemodule = $data->cmid;
            $data->recordingfilter = $data->searchname = $text;
            schedule::save_edited($data);
            return [(string)$this->stored()->recordingfilter, $this->stored()->searchname];
        };
        $this->setUser($this->colleague);
        $this->assertSame(['', 'Class'], $save('Salary'));
        $this->setUser($this->teacher);
        $this->assertSame(['Mine', 'Mine'], $save('Mine'));
    }
}
