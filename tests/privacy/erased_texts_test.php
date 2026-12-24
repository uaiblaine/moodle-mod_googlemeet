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

namespace mod_googlemeet\privacy;

use core_external\external_api;
use mod_googlemeet\ai_service;
use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\erased_texts;
use mod_googlemeet\local\recordings;
use mod_googlemeet\recording_locator_fake_drive_service;
use mod_googlemeet\recording_locator_testable_client;
use mod_googlemeet\task\process_video_analysis;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_drive_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');

/**
 * Erased transcripts and notes stay erased on every road that writes them: the syncs, the enrichment, the AI and a copy.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(erased_texts::class)]
#[CoversClass(provider::class)]
#[CoversClass(recordings::class)]
#[CoversClass(ai_service::class)]
#[CoversClass(process_video_analysis::class)]
final class erased_texts_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;

    /** @var \context_module Its context. */
    private \context_module $context;

    /** @var int Start of its past session. */
    private int $start;

    /**
     * An activity with one past session, AI on and an administrator whose Google account is the organiser's.
     */
    protected function setUp(): void {
        global $DB, $USER;
        parent::setUp();
        $this->resetAfterTest();
        // An answer that an earlier test scripted and never used would be taken for one of this test's.
        (new \ReflectionProperty(\curl::class, 'mockresponses'))->setValue(null, []);
        $this->setAdminUser();
        set_config('recordingsources', 'meetapi,drivesearch', 'googlemeet');
        set_config('makerecordingspublic', 0, 'googlemeet');
        set_config('enableai', 1, 'googlemeet');
        set_config('geminiapikey', 'test-key', 'googlemeet');
        set_config('aimodel', 'gemini-3.1-flash-lite', 'googlemeet');
        set_config('ai_autogenerate', 1, 'googlemeet');
        set_user_preference(scope::PREF_GRANTED, time(), $USER->id);
        $this->course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id, 'name' => 'Class',
            'url' => 'https://meet.google.com/abc-defg-hij', 'creatoremail' => 'organiser@example.com']);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $this->start = intdiv(time() - 2 * DAYSECS, HOURSECS) * HOURSECS;
        $DB->insert_record('googlemeet_events', (object)['googlemeetid' => $gm->id, 'eventdate' => $this->start,
            'duration' => HOURSECS, 'timemodified' => $this->start]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->context = \context_module::instance($gm->cmid);
    }

    /**
     * Sync the activity as autosync does, or as the manual sync and its enrichment task do.
     *
     * @param bool $manual The manual sync.
     * @param bool $documents Whether Google has published the notes and the transcript.
     * @return string[] The Drive calls made.
     */
    private function sync(bool $manual, bool $documents = true): array {
        $doc = $documents ? [['name' => 'd', 'state' => 'FILE_GENERATED', 'start' => 0, 'end' => 0, 'fileid' => 'notes1',
            'exporturi' => '']] : [];
        $end = $this->start + 40 * MINSECS;
        $meet = new recording_locator_fake_meet_source(
            [['name' => 'conferenceRecords/c1', 'start' => $this->start, 'end' => $end]],
            ['conferenceRecords/c1' => [
                'recordings' => [['name' => 'r', 'state' => 'FILE_GENERATED', 'start' => $this->start, 'end' => $end,
                    'fileid' => 'vid1', 'exporturi' => '']],
                'transcripts' => $doc,
                'smartnotes' => $doc,
            ]]
        );
        $drive = new recording_locator_fake_drive_service(['videos' => [], 'folders' => [], 'docs' => [], 'captions' => []], [
            'vid1' => [
                'id' => 'vid1',
                'name' => 'Class - ' . gmdate('Y/m/d H:i', $end) . ' GMT - Recording',
                'permissionIds' => [],
                'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $end),
                'videoMediaMetadata' => ['durationMillis' => '2400000'],
                'webViewLink' => 'https://drive.google.com/file/d/vid1/view',
                'trashed' => false,
                'owners' => [['me' => true]],
            ],
        ], [
            'notes1|text/html' => '<html><body><h2>Summary</h2><p>Ana spoke</p></body></html>',
            'notes1|text/plain' => "Summary\nAna spoke\nTranscript\nAna: Hello.\n",
        ]);
        $client = recording_locator_testable_client::make($drive, $meet);
        $client->syncrecordings($this->googlemeet, true, $manual);
        if ($manual) {
            $client->enrich_recordings($this->googlemeet, [(int)$this->row()->id]);
        }
        return $drive->apis();
    }

    /**
     * The recording of the activity.
     *
     * @return \stdClass
     */
    private function row(): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id], '*', MUST_EXIST);
    }

    /**
     * Assert that the recording holds no text and still says that its texts were erased.
     *
     * @param string $road What just ran.
     */
    private function assert_erased(string $road): void {
        $row = $this->row();
        $this->assertNull($row->transcripttext, "The transcript came back by {$road}.");
        $this->assertNull($row->notestext, "The notes came back by {$road}.");
        $this->assertSame(['erased', 'erased'], [$row->transcriptfileid, $row->notesdocid], "The mark was lost by {$road}.");
    }

    /**
     * Both syncs fill a recording Google published the texts of later (the control), and neither does
     * once they were erased, not even when the sync takes the recording out of the trash.
     *
     * @param bool $manual The manual sync.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sync_provider')]
    public function test_no_sync_brings_erased_texts_back(bool $manual): void {
        global $DB;
        $this->sync($manual, false);
        $this->assertNull($this->row()->transcripttext);
        $this->sync($manual);
        $this->assertStringContainsString('Ana: Hello', $this->row()->transcripttext);
        $this->assertStringContainsString('Ana spoke', $this->row()->notestext);

        provider::delete_data_for_all_users_in_context($this->context);
        $this->assert_erased('the erasure');
        $this->assertSame([], recordings::missing_documents((int)$this->googlemeet->id));
        $calls = $this->sync($manual);
        $this->assert_erased('the sync');
        $this->assertNotContains('export', $calls, 'The erased documents were read from Drive.');

        $DB->update_record('googlemeet_recordings', (object)['id' => $this->row()->id, 'deleted' => 1, 'timedeleted' => time(),
            'trashreason' => 'sync']);
        $this->sync($manual);
        $this->assertEquals(0, $this->row()->deleted);
        $this->assert_erased('the restore from the trash');
    }

    /**
     * The two syncs.
     *
     * @return array[]
     */
    public static function sync_provider(): array {
        return ['automatic' => [false], 'manual' => [true]];
    }

    /**
     * Texts that a slow answer brings after the erasure are dropped, whoever fetched them.
     */
    public function test_texts_fetched_before_the_erasure_are_dropped(): void {
        $this->sync(false, false);
        $id = (int)$this->row()->id;
        $fields = ['transcripttext' => 'Ana', 'transcriptfileid' => 'f', 'notestext' => 'Ana', 'notesdocid' => 'd',
            'notesreviewed' => 0, 'sessionid' => 5];
        $this->assertSame($fields, erased_texts::drop($id, $fields));
        provider::delete_data_for_all_users_in_context($this->context);
        $this->assertSame(['sessionid' => 5], erased_texts::drop($id, $fields));

        $file = (object)['recordingId' => 'vid1', 'name' => 'Class', 'createdTime' => time(), 'duration' => '1:00',
            'webViewLink' => 'https://drive.google.com/file/d/vid1/view', 'transcripttext' => 'Ana: Hello',
            'transcriptfileid' => 'f', 'notestext' => '<p>Ana</p>', 'notesdocid' => 'd'];
        recordings::sync_recordings($this->googlemeet->id, [$file]);
        $this->assert_erased('the rows of a sync');
    }

    /**
     * A teacher who asks for the analysis is told why there is none, and showing or placing the
     * recording queues nothing; a recording nobody erased (the control) is queued by both.
     */
    public function test_the_ai_is_not_asked_about_erased_texts(): void {
        global $DB;
        $ask = function (int $recordingid): array {
            $_POST['sesskey'] = sesskey();
            return external_api::call_external_function('mod_googlemeet_generate_ai_analysis', [
                'recordingid' => $recordingid, 'coursemoduleid' => $this->context->instanceid, 'regenerate' => false,
                'forcedownload' => true,
            ]);
        };
        $this->sync(false, false);
        $id = (int)$this->row()->id;
        provider::delete_data_for_all_users_in_context($this->context);
        $DB->delete_records('task_adhoc');
        ai_service::queue_automatically([$id]);
        $this->assertDebuggingNotCalled();
        $this->assertFalse($DB->record_exists('googlemeet_ai_analysis', ['recordingid' => $id]));
        $answer = $ask($id);
        $this->assertTrue($answer['error']);
        $this->assertSame('ai_texts_erased', $answer['exception']->errorcode);
        try {
            (new ai_service())->queue_for_analysis($id);
            $this->fail('The erased recording was queued.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ai_texts_erased', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('googlemeet_ai_analysis', ['recordingid' => $id]));
        $this->assertSame([], \core\task\manager::get_adhoc_tasks('\\' . process_video_analysis::class));

        $DB->update_record('googlemeet_recordings', (object)['id' => $id, 'transcriptfileid' => null, 'notesdocid' => null]);
        ai_service::queue_automatically([$id]);
        $this->assertSame('pending', $DB->get_field('googlemeet_ai_analysis', 'status', ['recordingid' => $id]));
        $this->assertFalse($ask($id)['error']);
    }

    /**
     * A run queued before the erasure, or in the middle of its extraction, stores no subtitles and ends;
     * a recording nobody erased (the control) keeps the subtitles found.
     */
    public function test_an_analysis_task_stores_no_subtitles_of_an_erased_recording(): void {
        global $DB;
        $this->sync(false, false);
        $id = (int)$this->row()->id;
        $run = function (?callable $during) use ($id, $DB): \stdClass {
            $DB->delete_records('googlemeet_ai_analysis');
            $analysisid = $DB->insert_record('googlemeet_ai_analysis', (object)['recordingid' => $id, 'status' => 'processing',
                'timecreated' => time(), 'timemodified' => time()]);
            $task = new class extends process_video_analysis {
                /** @var callable|null What happens while the subtitles are read. */
                public $during;
                /** @var int Times the subtitles were read. */
                public int $extractions = 0;
                /**
                 * Subtitles, slowly.
                 *
                 * @param \stdClass $recording Recording.
                 * @return string|null
                 */
                protected function try_extract_subtitles(\stdClass $recording): ?string {
                    $this->extractions++;
                    if ($this->during) {
                        ($this->during)();
                    }
                    return 'Ana: Hello from the subtitles.';
                }
            };
            $task->during = $during;
            $task->set_custom_data(['recordingid' => $id, 'analysisid' => $analysisid, 'forcedownload' => true]);
            $analysis = ['summary' => 'S', 'keypoints' => ['K'], 'topics' => ['T'], 'language' => 'en'];
            \curl::mock_response(json_encode(['candidates' => [['content' => ['parts' => [
                ['text' => json_encode($analysis)]]]]]]));
            ob_start();
            $task->execute();
            ob_end_clean();
            $this->resetDebugging();
            return (object)['extractions' => $task->extractions,
                'analysis' => $DB->get_record('googlemeet_ai_analysis', ['id' => $analysisid])];
        };

        $this->assertSame('completed', $run(null)->analysis->status);
        $this->assertStringContainsString('subtitles', $this->row()->transcripttext);
        $DB->set_field('googlemeet_recordings', 'transcripttext', null, ['id' => $id]);

        // The mark alone, as an erasure leaves it: the analysis row of this run stays to say how it ended.
        $mark = fn() => $DB->update_record('googlemeet_recordings', (object)['id' => $id, 'transcriptfileid' => 'erased',
            'notesdocid' => 'erased']);
        $result = $run($mark);
        $this->assert_erased('a run in progress');
        $this->assertSame('failed', $result->analysis->status);
        $this->assertSame(get_string('ai_texts_erased', 'googlemeet'), $result->analysis->error);
        $this->assertEquals(ai_service::PERMANENT_RETRYCOUNT, $result->analysis->retrycount);

        $result = $run(null);
        $this->assertSame(0, $result->extractions);
        $this->assertSame('failed', $result->analysis->status);
        $this->assert_erased('a run queued before');
    }

    /**
     * A copy made without user data carries the mark and none of the texts, so its syncs read nothing
     * either; the copy of a recording nobody erased (the control) carries no mark.
     */
    public function test_a_copy_without_user_data_keeps_the_mark(): void {
        global $DB;
        $this->sync(false);
        $cm = get_coursemodule_from_id('googlemeet', $this->context->instanceid);
        $copy = function () use ($cm, $DB): \stdClass {
            $new = \core_courseformat\formatactions::cm((int)$cm->course)->duplicate((int)$cm->id);
            return $DB->get_record('googlemeet_recordings', ['googlemeetid' => $new->instance], '*', MUST_EXIST);
        };
        $row = $copy();
        $this->assertSame([null, null, null, null], [$row->transcripttext, $row->transcriptfileid, $row->notestext,
            $row->notesdocid]);

        provider::delete_data_for_all_users_in_context($this->context);
        $row = $copy();
        $this->assertTrue(erased_texts::is_erased($row));
        $this->assertNull($row->transcripttext);
        $this->assertSame([], recordings::missing_documents((int)$row->googlemeetid));
    }

    /**
     * The one door that stores a transcript refuses an erased recording and leaves its mark.
     */
    public function test_an_erased_recording_refuses_a_transcript(): void {
        global $DB;
        $this->sync(false);
        $id = (int)$this->row()->id;
        $this->assertTrue(erased_texts::store_transcript($id, 'Read before the erasure'), 'Control: a transcript is stored.');
        $this->assertSame('Read before the erasure', $this->row()->transcripttext);

        $DB->update_record('googlemeet_recordings', (object)['id' => $id, 'transcripttext' => null, 'notestext' => null,
            'transcriptfileid' => 'erased', 'notesdocid' => 'erased']);
        $this->assertFalse(erased_texts::store_transcript($id, 'Read after it'));
        $this->assert_erased('a direct store');
    }

    /**
     * No file but erased_texts writes a transcript straight into a recording, and the command line
     * script, which no test can run, asks it before it stores what it read.
     */
    public function test_transcripts_are_stored_through_one_door(): void {
        $root = dirname(__DIR__, 2);
        $writers = [];
        foreach (['classes', 'cli'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$dir}"));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $code = file_get_contents($file->getPathname());
                if (preg_match('/set_field\(\s*.googlemeet_recordings.,\s*.(transcripttext|notestext)./', $code)) {
                    $writers[] = $file->getFilename();
                }
            }
        }
        $this->assertSame([], $writers);
        $cli = file_get_contents("{$root}/cli/process_transcripts.php");
        $stored = strpos($cli, 'if (!erased_texts::store_transcript(');
        $this->assertNotFalse($stored);
        $this->assertLessThan(strpos($cli, "'googlemeet_ai_analysis', (object)["), $stored);
    }
}
