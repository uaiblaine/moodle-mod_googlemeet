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

use mod_googlemeet\process_autosync_fake_client;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/process_autosync_fake_client.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/process_autosync_testable_task.php');

/**
 * Auto-sync closes a session on a recording assigned to that session, not on "the sync found something".
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(process_autosync::class)]
final class process_autosync_session_test extends \advanced_testcase {
    /** @var \stdClass Activity record. */
    private $googlemeet;

    /**
     * An activity whose organiser is a real user, with auto-sync one hour after each session.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        set_config('maxsyncattempts', 3, 'googlemeet');
        set_config('syncretryinterval', 3600, 'googlemeet');
        $course = $this->getDataGenerator()->create_course();
        $organiser = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher', ['email' => 'organiser@example.com']);
        $gm = $this->getDataGenerator()->create_module('googlemeet', [
            'course' => $course->id,
            'name' => 'Bate-papo Moodle',
            'url' => 'https://meet.google.com/abc-defg-hij',
        ]);
        $DB->update_record('googlemeet', (object)['id' => $gm->id, 'creatoremail' => 'organiser@example.com',
            'creatoruserid' => $organiser->id, 'autosynchours' => 1]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
    }

    /**
     * Forget the planned client (static state shared by every test).
     */
    protected function tearDown(): void {
        process_autosync_testable_task::$client = null;
        parent::tearDown();
    }

    /**
     * A one-hour session that started $ago seconds ago, due for its first attempt.
     *
     * @param int $ago Seconds since the session start.
     * @return int Event id.
     */
    private function add_session(int $ago): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => $this->googlemeet->id, 'eventdate' => time() - $ago, 'duration' => HOURSECS,
            'timemodified' => time(), 'autosynced' => 0, 'syncattempts' => 0, 'nextsyncattempt' => 0,
        ]);
    }

    /**
     * Store a recording of a session, as the sync would.
     *
     * @param int $sessionid Session id.
     * @param string $driveid Drive id.
     * @return void
     */
    private function store_recording(int $sessionid, string $driveid): void {
        global $DB;
        $DB->insert_record('googlemeet_recordings', (object)[
            'googlemeetid' => $this->googlemeet->id, 'recordingid' => $driveid, 'name' => $driveid,
            'createdtime' => time(), 'duration' => '40:00', 'webviewlink' => 'https://drive.google.com/file/d/x/view',
            'trashreason' => '', 'timemodified' => time(), 'source' => 'meetapi', 'sessionid' => $sessionid,
        ]);
    }

    /**
     * Run the task with a sync that stores what $sync stores and reports $pending.
     *
     * @param callable $sync fn(): void, writes the rows of this run.
     * @param int[] $pending Session ids the sync reports pending.
     * @return string Task output.
     */
    private function run_task(callable $sync, array $pending = []): string {
        process_autosync_testable_task::$client = process_autosync_fake_client::make(
            static function () use ($sync, $pending): array {
                $sync();
                return ['inserted' => 1, 'updated' => 0, 'trashed' => 0, 'restored' => 0, 'missing' => 0, 'found' => 1,
                    'pending' => $pending];
            }
        );
        ob_start();
        (new process_autosync_testable_task())->execute();
        return (string)ob_get_clean();
    }

    /**
     * A recording of session A closes A only; B, due in the same run, is scheduled for a retry.
     */
    public function test_success_on_one_session_does_not_close_another(): void {
        global $DB;
        $a = $this->add_session(6 * HOURSECS);
        $b = $this->add_session(4 * HOURSECS);

        $output = $this->run_task(function () use ($a): void {
            $this->store_recording($a, 'vid-a');
        });

        $eventa = $DB->get_record('googlemeet_events', ['id' => $a]);
        $eventb = $DB->get_record('googlemeet_events', ['id' => $b]);
        $this->assertGreaterThan(0, (int)$eventa->autosynced);
        $this->assertSame(0, (int)$eventb->autosynced);
        $this->assertSame(1, (int)$eventb->syncattempts);
        $this->assertGreaterThan(time(), (int)$eventb->nextsyncattempt);
        $this->assertStringContainsString("event #{$b}: scheduled retry #1", $output);

        // The next run finds B's recording, stored by any run since: B closes then.
        $DB->set_field('googlemeet_events', 'nextsyncattempt', 0, ['id' => $b]);
        $this->run_task(function () use ($b): void {
            $this->store_recording($b, 'vid-b');
        });
        $this->assertGreaterThan(0, (int)$DB->get_field('googlemeet_events', 'autosynced', ['id' => $b]));
    }

    /**
     * A session whose Meet recording is not in Drive yet stays open without spending an attempt,
     * even when the run stored another session's recording; after the grace it is an ordinary retry.
     * A trashed recording of a session does not close it.
     */
    public function test_pending_session_stays_open_without_spending_an_attempt(): void {
        global $DB;
        $pending = $this->add_session(5 * HOURSECS);
        $other = $this->add_session(3 * HOURSECS);
        $old = $this->add_session(3 * DAYSECS);
        $trashed = $this->add_session(2 * HOURSECS);
        $this->store_recording($trashed, 'vid-trashed');
        $DB->set_field('googlemeet_recordings', 'deleted', 1, ['recordingid' => 'vid-trashed']);

        $this->run_task(function () use ($other): void {
            $this->store_recording($other, 'vid-other');
        }, [$pending, $old]);

        $event = $DB->get_record('googlemeet_events', ['id' => $pending]);
        $this->assertSame(0, (int)$event->autosynced);
        $this->assertSame(0, (int)$event->syncattempts);
        $this->assertGreaterThan(time(), (int)$event->nextsyncattempt);
        $this->assertGreaterThan(0, (int)$DB->get_field('googlemeet_events', 'autosynced', ['id' => $other]));
        // Three days after its end the grace is over: the pending session spends an attempt.
        $this->assertSame(1, (int)$DB->get_field('googlemeet_events', 'syncattempts', ['id' => $old]));
        $this->assertSame(0, (int)$DB->get_field('googlemeet_events', 'autosynced', ['id' => $trashed]));
        $this->assertSame(1, (int)$DB->get_field('googlemeet_events', 'syncattempts', ['id' => $trashed]));
    }
}
