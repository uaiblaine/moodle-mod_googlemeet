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

namespace mod_googlemeet\task;

use mod_googlemeet\helper;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\schedule;
use mod_googlemeet\process_autosync_fake_client;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/process_autosync_fake_client.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/process_autosync_testable_task.php');

/**
 * What closes a session of auto-sync, and what the teachers are told, when no class recording arrives.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(process_autosync::class)]
#[CoversClass(creator::class)]
#[CoversClass(helper::class)]
final class process_autosync_outcome_test extends \advanced_testcase {
    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Organiser, an editing teacher. */
    private $organiser;

    /** @var \stdClass Another editing teacher, who receives the notices. */
    private $teacher;

    /** @var process_autosync_fake_client Client of the task. */
    private $client;

    /**
     * An activity with auto-sync one hour after each session, its organiser and another teacher.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('maxsyncattempts', 2, 'googlemeet');
        set_config('syncretryinterval', 3600, 'googlemeet');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->organiser = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'organiser@example.com']);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $gm = $gen->create_module('googlemeet', ['course' => $this->course->id, 'creatoremail' => 'organiser@example.com',
            'autosynchours' => 1]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->plan(static function (): void {
        });
    }

    /**
     * Forget the planned client (static state shared by every test).
     */
    protected function tearDown(): void {
        process_autosync_testable_task::$client = null;
        parent::tearDown();
    }

    /**
     * Plan what every following sync does and reports.
     *
     * @param callable $sync fn(): void, stores the rows of the run or throws.
     * @param array $stats Stats beside the counters (pending, meetoutage).
     * @return void
     */
    private function plan(callable $sync, array $stats = []): void {
        $this->client = process_autosync_fake_client::make(static function () use ($sync, $stats): array {
            $sync();
            return $stats + ['inserted' => 0, 'updated' => 0, 'trashed' => 0, 'restored' => 0, 'missing' => 0, 'found' => 0,
                'pending' => []];
        });
        process_autosync_testable_task::$client = $this->client;
    }

    /**
     * A one-hour session that ended $ago seconds ago.
     *
     * @param int $ago Seconds since the session end.
     * @return int Event id.
     */
    private function add_session(int $ago): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_events', (object)['googlemeetid' => $this->googlemeet->id,
            'eventdate' => time() - $ago - HOURSECS, 'duration' => HOURSECS, 'timemodified' => time()]);
    }

    /**
     * Run the task $times times, each as if the cooldown of the previous run were over.
     *
     * @param int $times Runs.
     * @return string[] Subjects of the messages the other teacher got.
     */
    private function run_task(int $times = 1): array {
        global $DB;
        $sink = $this->redirectMessages();
        ob_start();
        for ($i = 0; $i < $times; $i++) {
            $DB->execute('UPDATE {googlemeet_events} SET nextsyncattempt = 1 WHERE nextsyncattempt > 0');
            (new process_autosync_testable_task())->execute();
        }
        ob_end_clean();
        $messages = array_filter($sink->get_messages(), fn($m) => (int)$m->useridto === (int)$this->teacher->id);
        $sink->close();
        $this->resetDebugging();
        return array_values(array_map(static fn($m) => $m->subject . ' ' . $m->fullmessage, $messages));
    }

    /**
     * One event row.
     *
     * @param int $id Event id.
     * @return \stdClass
     */
    private function event(int $id): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet_events', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Store a recording of a session.
     *
     * @param int $sessionid Session id.
     * @param string $placement main or extra.
     * @return void
     */
    private function store(int $sessionid, string $placement): void {
        $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $this->googlemeet->id, 'sessionid' => $sessionid, 'placement' => $placement, 'trashreason' => '']);
    }

    /**
     * An extra does not close its session, a class recording does.
     */
    public function test_only_a_class_recording_closes_a_session(): void {
        $id = $this->add_session(2 * HOURSECS);
        $this->store($id, 'extra');
        $this->run_task();
        $this->assertSame(0, (int)$this->event($id)->autosynced);
        $this->assertSame(1, (int)$this->event($id)->syncattempts);

        $this->store($id, 'main');
        $this->run_task();
        $this->assertGreaterThan(0, (int)$this->event($id)->autosynced);
    }

    /**
     * A recording Google is still saving keeps the session open beside one already stored, within the grace.
     */
    public function test_pending_wins_over_a_stored_recording_within_the_grace(): void {
        $recent = $this->add_session(2 * HOURSECS);
        $old = $this->add_session(2 * DAYSECS);
        $this->store($recent, 'main');
        $this->store($old, 'main');
        $this->plan(static function (): void {
        }, ['pending' => [$recent, $old]]);
        $this->run_task();
        $this->assertSame(0, (int)$this->event($recent)->autosynced);
        $this->assertSame(0, (int)$this->event($recent)->syncattempts);
        $this->assertGreaterThan(0, (int)$this->event($old)->autosynced);
    }

    /**
     * Google being out of reach, on every run and in every shape, spends no attempt; an ordinary empty answer does.
     *
     * @param string $case Shape of the outage, '' for the control.
     */
    #[DataProvider('outage_provider')]
    public function test_an_outage_never_spends_attempts(string $case): void {
        $id = $this->add_session(2 * HOURSECS);
        $throw = static function (string $message, int $code = 0): callable {
            return static function () use ($message, $code): void {
                throw new \core\oauth2\rest_exception($message, $code);
            };
        };
        match ($case) {
            'no token' => $this->client->loggedin = false,
            'account unknown' => $this->client->email = '',
            'http 503' => $this->plan($throw('503: Backend error')),
            'http 401' => $this->plan($throw('401: Invalid Credentials')),
            'no connection' => $this->plan($throw('Failed to connect to www.googleapis.com port 443: timed out', 28)),
            'rate limit' => $this->plan($throw('403: User Rate Limit Exceeded')),
            'meet down' => $this->plan(static function (): void {
            }, ['meetoutage' => true]),
            '' => null,
        };
        $messages = $this->run_task(5);

        $event = $this->event($id);
        if ($case === '') {
            $this->assertGreaterThan(0, (int)$event->autosynced);
            $this->assertCount(1, $messages);
            return;
        }
        $this->assertSame(0, (int)$event->syncattempts);
        $this->assertSame(0, (int)$event->autosynced);
        $this->assertSame([], $messages);
    }

    /**
     * Shapes of a Google outage.
     *
     * @return array
     */
    public static function outage_provider(): array {
        return ['control' => [''], 'no token' => ['no token'], 'account unknown' => ['account unknown'], '503' => ['http 503'],
            '401' => ['http 401'], 'no connection' => ['no connection'], 'rate limit' => ['rate limit'],
            'meet down' => ['meet down']];
    }

    /**
     * An outage is waited for only until the session is too old; then the teachers read what it was, once.
     */
    public function test_an_outage_is_bounded_by_the_age_of_the_session(): void {
        $id = $this->add_session(process_autosync::MAX_SESSION_AGE - 2 * HOURSECS);
        $this->client->loggedin = false;
        $messages = $this->run_task(3);

        $this->assertGreaterThan(0, (int)$this->event($id)->autosynced);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString(get_string('syncproblem_notlinked', 'googlemeet'), $messages[0]);
    }

    /**
     * An organiser who can no longer sync closes the due sessions with one notice that names the problem, and the
     * sync never runs; it is not repeated while the problem lasts.
     *
     * @param string $case What happened to the organiser.
     * @param string $string Text of the problem.
     */
    #[DataProvider('organiser_provider')]
    public function test_organiser_problem_is_told_once(string $case, string $string): void {
        global $DB;
        $context = \context_module::instance(get_coursemodule_from_instance('googlemeet', $this->googlemeet->id)->id);
        $enrol = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $ran = false;
        $this->plan(static function () use (&$ran): void {
            $ran = true;
        });
        switch ($case) {
            case 'left':
                enrol_get_plugin('manual')->unenrol_user($enrol, $this->organiser->id);
                break;
            case 'suspended':
                enrol_get_plugin('manual')->update_user_enrol($enrol, $this->organiser->id, ENROL_USER_SUSPENDED);
                $this->assertTrue(has_capability('mod/googlemeet:syncgoogledrive', $context, $this->organiser));
                break;
            case 'capability':
                $roleid = $this->getDataGenerator()->create_role();
                assign_capability('mod/googlemeet:syncgoogledrive', CAP_PROHIBIT, $roleid, $context->id, true);
                role_assign($roleid, $this->organiser->id, $context->id);
                break;
            case 'deleted':
                delete_user($DB->get_record('user', ['id' => $this->organiser->id]));
                break;
            case 'account':
                $this->client->email = 'personal@example.com';
                break;
            case 'none':
                $DB->update_record('googlemeet', (object)['id' => $this->googlemeet->id, 'creatoremail' => '',
                    'creatoruserid' => 0]);
                break;
        }
        $first = $this->add_session(2 * HOURSECS);
        $second = $this->add_session(26 * HOURSECS);

        $messages = $this->run_task(3);

        $this->assertFalse($ran);
        $this->assertGreaterThan(0, (int)$this->event($first)->autosynced);
        $this->assertGreaterThan(0, (int)$this->event($second)->autosynced);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString(get_string($string, 'googlemeet'), $messages[0]);
        $this->assertStringNotContainsString('personal@example.com', $messages[0]);

        // The next session meets the same problem: the teachers know already.
        $third = $this->add_session(2 * HOURSECS);
        $this->assertSame([], $this->run_task());
        $this->assertGreaterThan(0, (int)$this->event($third)->autosynced);
    }

    /**
     * What can happen to an organiser, with the text teachers read.
     *
     * @return array
     */
    public static function organiser_provider(): array {
        return [
            'left the course' => ['left', 'syncproblem_left'],
            'enrolment suspended' => ['suspended', 'syncproblem_left'],
            'capability lost' => ['capability', 'syncproblem_nocapability'],
            'account deleted' => ['deleted', 'syncproblem_gone'],
            'other google account' => ['account', 'syncproblem_otheraccount'],
            'never named' => ['none', 'syncproblem_noorganiser'],
        ];
    }

    /**
     * Switching auto-sync on closes sessions older than the bound without a try or a notice; recent ones are tried.
     */
    public function test_old_sessions_are_neither_tried_nor_announced(): void {
        $old = $this->add_session(process_autosync::MAX_SESSION_AGE + 2 * HOURSECS);
        $recent = $this->add_session(3 * DAYSECS);
        $messages = $this->run_task(2);

        $this->assertGreaterThan(0, (int)$this->event($old)->autosynced);
        $this->assertSame(0, (int)$this->event($old)->syncattempts);
        $this->assertSame(0, (int)$this->event($old)->noticesent);
        $this->assertCount(1, $messages);
        $this->assertGreaterThan(0, (int)$this->event($recent)->noticesent);
    }

    /**
     * A manual sync reopens a session the task gave up on: it is tried again and not announced again.
     */
    public function test_a_session_is_announced_once(): void {
        global $DB;
        $id = $this->add_session(2 * HOURSECS);
        $this->assertCount(1, $this->run_task(2));

        $this->assertSame(1, schedule::reset_exhausted_autosync_events((int)$this->googlemeet->id));
        $this->assertSame([], $this->run_task(2));
        $this->assertGreaterThan(0, (int)$this->event($id)->autosynced);

        // A course reset gave the row a later date: that session was never announced.
        $DB->update_record('googlemeet_events', (object)['id' => $id, 'autosynced' => 0, 'syncattempts' => 0,
            'noticesent' => time() - 4 * HOURSECS]);
        $this->assertCount(1, $this->run_task(2));
    }
}
