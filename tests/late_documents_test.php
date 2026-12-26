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
use mod_googlemeet\local\recordings;
use mod_googlemeet\task\process_recording_enrichment;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_drive_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/process_recording_enrichment_testable_task.php');

/**
 * Notes and transcripts Google publishes after the recording are still fetched, for recent recordings.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(client::class)]
#[CoversClass(recordings::class)]
#[CoversClass(process_recording_enrichment::class)]
final class late_documents_test extends \advanced_testcase {
    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var \stdClass Organiser, an editing teacher. */
    private $organiser;

    /**
     * An activity of an editing teacher, with a recording stored before its texts were published.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('recordingsources', 'drivesearch', 'googlemeet');
        set_config('makerecordingspublic', 0, 'googlemeet');
        set_config('ai_autogenerate', 0, 'googlemeet');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->organiser = $gen->create_and_enrol($course, 'editingteacher', ['email' => 'organiser@example.com']);
        $gm = $gen->create_module('googlemeet', ['course' => $course->id, 'name' => 'Room',
            'creatoremail' => 'organiser@example.com']);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->setUser($this->organiser);
    }

    /**
     * Forget the planned client (static state shared by every test).
     */
    protected function tearDown(): void {
        task\process_recording_enrichment_testable_task::$client = null;
        parent::tearDown();
    }

    /**
     * The organiser's Drive: one video per age, a caption file and a notes document for all of them.
     *
     * @param int[] $ages Drive id => age in seconds.
     * @param bool $published Whether Google has published the texts.
     * @param string $name Name of the videos.
     * @return recording_locator_testable_client
     */
    private function client(array $ages, bool $published, string $name = 'Room - Recording'): recording_locator_testable_client {
        $files = [];
        $docs = [];
        foreach ($ages as $id => $age) {
            $created = gmdate('Y-m-d\TH:i:s\Z', time() - $age);
            $files[$id] = ['id' => $id, 'name' => $name, 'permissionIds' => ['owner'], 'createdTime' => $created,
                'videoMediaMetadata' => ['durationMillis' => '2400000'], 'owners' => [['me' => true]],
                'webViewLink' => "https://drive.google.com/file/d/{$id}/view"];
            $docs[] = ['id' => 'notes', 'name' => 'Room - Notes by Gemini', 'createdTime' => $created];
        }
        $drive = new recording_locator_fake_drive_service(
            ['videos' => array_values($files), 'docs' => $published ? $docs : [],
                'captions' => $published ? [['id' => 'caption', 'name' => 'Room.txt']] : []],
            $files,
            ['notes|text/html' => '<body><h2>Summary</h2><p>Class notes</p></body>'],
            ['caption' => 'Ana: Hello.']
        );
        return recording_locator_testable_client::make($drive, new recording_locator_fake_meet_source([], []));
    }

    /**
     * Texts of a recording.
     *
     * @param string $driveid Drive id.
     * @return array [has notes, transcript].
     */
    private function texts(string $driveid): array {
        global $DB;
        $row = $DB->get_record('googlemeet_recordings', ['recordingid' => $driveid], '*', MUST_EXIST);
        return [str_contains((string)$row->notestext, 'Class notes'), $row->transcripttext];
    }

    /**
     * The automatic sync fills a recent stored recording and leaves one older than the bound alone.
     */
    public function test_automatic_sync_fills_recent_recordings(): void {
        $ages = ['recent' => 2 * DAYSECS, 'old' => recordings::LATE_DOCUMENTS_AGE + DAYSECS];
        $this->client($ages, false)->syncrecordings($this->googlemeet, true);
        $this->assertSame([false, null], $this->texts('recent'));

        $this->client($ages, true)->syncrecordings($this->googlemeet, true);
        $this->assertSame([true, 'Ana: Hello.'], $this->texts('recent'));
        $this->assertSame([false, null], $this->texts('old'));
        $this->resetDebugging();
    }

    /**
     * The manual sync hands the same recordings to the enrichment task, though nothing new was found.
     */
    public function test_manual_sync_queues_recent_recordings(): void {
        global $DB;
        $ages = ['recent' => 2 * DAYSECS, 'old' => recordings::LATE_DOCUMENTS_AGE + DAYSECS];
        $this->client($ages, false)->syncrecordings($this->googlemeet, true, true);
        $DB->delete_records('task_adhoc');

        $client = $this->client($ages, true);
        $client->syncrecordings($this->googlemeet, true, true);
        $tasks = \core\task\manager::get_adhoc_tasks(process_recording_enrichment::class);
        $this->assertCount(1, $tasks);
        $this->run_task(reset($tasks), $client);
        $this->assertSame([true, 'Ana: Hello.'], $this->texts('recent'));
        $this->assertSame([false, null], $this->texts('old'));
    }

    /**
     * Run a queued enrichment with a planned client, as cron.
     *
     * @param process_recording_enrichment $queued Task as queued.
     * @param client $client Client.
     * @return void
     */
    private function run_task(process_recording_enrichment $queued, client $client): void {
        $this->setAdminUser();
        task\process_recording_enrichment_testable_task::$client = $client;
        $task = new task\process_recording_enrichment_testable_task();
        $task->set_custom_data($queued->get_custom_data());
        ob_start();
        $task->execute();
        ob_end_clean();
        $this->setUser($this->organiser);
        $this->resetDebugging();
    }

    /**
     * With no other sync to come, a new recording without texts is looked at again later, a few times at most, and
     * not again once it has them.
     */
    public function test_later_looks_are_bounded(): void {
        global $DB;
        $ages = ['last' => HOURSECS];
        $this->client($ages, false)->syncrecordings($this->googlemeet, true);
        $rounds = 0;
        while ($tasks = \core\task\manager::get_adhoc_tasks(process_recording_enrichment::class)) {
            $this->assertCount(1, $tasks);
            $task = reset($tasks);
            $this->assertGreaterThan(time() + HOURSECS, $task->get_next_run_time());
            $DB->delete_records('task_adhoc');
            $this->run_task($task, $this->client($ages, false));
            $this->assertLessThan(10, ++$rounds);
        }
        $this->assertSame(3, $rounds);

        $this->assertTrue(recordings::queue_late_documents((int)$this->googlemeet->id, 1));
        $tasks = \core\task\manager::get_adhoc_tasks(process_recording_enrichment::class);
        $DB->delete_records('task_adhoc');
        $this->run_task(reset($tasks), $this->client($ages, true));
        $this->assertSame([true, 'Ana: Hello.'], $this->texts('last'));
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(process_recording_enrichment::class));
    }

    /**
     * The name a teacher gave a recording does not search the organiser's Drive: the file's own name does, and only
     * when the organiser stands for it.
     */
    public function test_the_stored_name_searches_nothing(): void {
        global $DB;
        $ages = ['last' => HOURSECS];
        $this->client($ages, false)->syncrecordings($this->googlemeet, true);
        $DB->set_field('googlemeet_recordings', 'name', 'Payslip', ['recordingid' => 'last']);
        $id = (int)$DB->get_field('googlemeet_recordings', 'id', ['recordingid' => 'last']);

        $client = $this->client($ages, true);
        $client->enrich_recordings($this->googlemeet, [$id]);
        $queries = implode("\n", array_map(static fn($c) => (string)($c['params']['q'] ?? ''), $client->fakeservice->calls));
        $this->assertStringContainsString('name contains "Room', $queries);
        $this->assertStringNotContainsString('Payslip', $queries);

        $DB->set_field('googlemeet_recordings', 'transcripttext', null, ['id' => $id]);
        $this->client($ages, true, 'Private call')->enrich_recordings($this->googlemeet, [$id]);
        $this->assertNull($this->texts('last')[1]);
        $this->resetDebugging();
    }

    /**
     * Without a transcript of its own, a recording takes the one Google wrote inside its notes document, and nothing
     * of a document that has none.
     */
    public function test_the_transcript_inside_the_notes(): void {
        global $DB;
        $ages = ['last' => HOURSECS];
        $said = "Room\nSummary\nClass notes\nRoom - Transcript\n00:00:01\nAna: Hello from the notes.";
        $client = function (string $text, bool $caption = false) use ($ages): recording_locator_testable_client {
            $created = gmdate('Y-m-d\TH:i:s\Z', time() - $ages['last']);
            $file = ['id' => 'last', 'name' => 'Room - Recording', 'permissionIds' => ['owner'], 'createdTime' => $created,
                'videoMediaMetadata' => ['durationMillis' => '2400000'], 'owners' => [['me' => true]],
                'webViewLink' => 'https://drive.google.com/file/d/last/view'];
            return recording_locator_testable_client::make(
                new recording_locator_fake_drive_service(
                    ['videos' => [$file],
                        'docs' => [['id' => 'notes', 'name' => 'Room - Notes by Gemini', 'createdTime' => $created]],
                        'captions' => $caption ? [['id' => 'caption', 'name' => 'Room.txt']] : []],
                    ['last' => $file],
                    ['notes|text/html' => '<body><h2>Summary</h2><p>Class notes</p></body>', 'notes|text/plain' => $text],
                    ['caption' => 'Ana: Hello.']
                ),
                new recording_locator_fake_meet_source([], [])
            );
        };
        $again = static function (array $fields) use ($DB): int {
            $id = (int)$DB->get_field('googlemeet_recordings', 'id', ['recordingid' => 'last'], MUST_EXIST);
            $DB->update_record('googlemeet_recordings', (object)(['id' => $id, 'transcripttext' => null,
                'transcriptfileid' => null] + $fields));
            return $id;
        };
        $expected = "00:00:01\nAna: Hello from the notes.";

        // The sync that reads the texts itself: a document without a transcript, then one with it.
        $client("Room\nSummary\nClass notes")->syncrecordings($this->googlemeet, true);
        $this->assertSame([true, null], $this->texts('last'));
        $again(['notestext' => null, 'notesdocid' => null]);
        $client($said)->syncrecordings($this->googlemeet, true);
        $this->assertSame([true, $expected], $this->texts('last'));

        // The background task: the notes found now, or stored before.
        $id = $again(['notestext' => null, 'notesdocid' => null]);
        $client($said)->enrich_recordings($this->googlemeet, [$id]);
        $this->assertSame([true, $expected], $this->texts('last'));
        $again([]);
        $client("Room\nSummary\nClass notes")->enrich_recordings($this->googlemeet, [$id]);
        $this->assertSame([true, null], $this->texts('last'));
        $silent = "Room\nSummary\nClass notes\nRoom - Transcript\nIt ended after 00:01:58\nMade by a computer.";
        $client($silent)->enrich_recordings($this->googlemeet, [$id]);
        $this->assertSame([true, null], $this->texts('last'));
        $client($said)->enrich_recordings($this->googlemeet, [$id]);
        $this->assertSame([true, $expected], $this->texts('last'));

        // A transcript of its own comes first.
        $again([]);
        $client($said, true)->enrich_recordings($this->googlemeet, [$id]);
        $this->assertSame([true, 'Ana: Hello.'], $this->texts('last'));
        $this->resetDebugging();
    }

    /**
     * The enrichment asks the same account check as the sync, and gives up on an organiser problem.
     */
    public function test_enrichment_checks_the_account(): void {
        $ages = ['last' => HOURSECS];
        $this->client($ages, false)->syncrecordings($this->googlemeet, true, true);
        $tasks = \core\task\manager::get_adhoc_tasks(process_recording_enrichment::class);
        $client = $this->client($ages, true);
        $client->email = 'personal@example.com';
        $this->run_task(reset($tasks), $client);
        $this->assertSame([], $client->fakeservice->calls);
        $this->assertSame([false, null], $this->texts('last'));

        $client->email = 'organiser@example.com';
        $this->run_task(reset($tasks), $client);
        $this->assertSame([true, 'Ana: Hello.'], $this->texts('last'));
    }

    /**
     * A class a deferred sync brings back from the trash is queued for the AI once its texts were looked for.
     */
    public function test_a_class_restored_by_a_deferred_sync_is_queued_for_the_ai(): void {
        global $DB;
        set_config('enableai', 1, 'googlemeet');
        set_config('geminiapikey', 'test-key', 'googlemeet');
        set_config('ai_autogenerate', 1, 'googlemeet');
        $ages = ['back' => HOURSECS];
        $this->client($ages, true)->syncrecordings($this->googlemeet, true, true);
        $id = (int)$DB->get_field('googlemeet_recordings', 'id', ['recordingid' => 'back'], MUST_EXIST);
        $DB->delete_records('task_adhoc');
        $DB->delete_records('googlemeet_ai_analysis');
        $DB->update_record('googlemeet_recordings', (object)[
            'id' => $id, 'deleted' => 1, 'timedeleted' => time(), 'trashreason' => 'sync',
        ]);

        $client = $this->client($ages, true);
        $client->syncrecordings($this->googlemeet, true, true);
        $this->assertSame(0, (int)$DB->get_field('googlemeet_recordings', 'deleted', ['id' => $id]));
        $this->assertFalse($DB->record_exists('googlemeet_ai_analysis', ['recordingid' => $id]));
        $tasks = \core\task\manager::get_adhoc_tasks(process_recording_enrichment::class);
        $this->run_task(reset($tasks), $client);
        $this->assertSame('pending', $DB->get_field('googlemeet_ai_analysis', 'status', ['recordingid' => $id]));
    }
}
