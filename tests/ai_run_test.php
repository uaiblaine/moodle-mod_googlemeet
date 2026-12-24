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
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recordings;
use mod_googlemeet\task\process_video_analysis;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/fixtures/mtrace_hook.php');

/**
 * One analysis run: the teacher's choice kept by the retry, what is retried, what a run may overwrite,
 * and which recordings are sent to the AI by themselves.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(ai_service::class)]
#[CoversClass(process_video_analysis::class)]
#[CoversClass(gemini_client::class)]
#[CoversClass(recordings::class)]
#[CoversClass(\mod_googlemeet\external\set_recording_placement::class)]
#[CoversClass(\mod_googlemeet_external::class)]
final class ai_run_test extends \advanced_testcase {
    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;

    /** @var \stdClass Course module. */
    private \stdClass $cm;

    /**
     * An activity with AI on; its editing teacher acts.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        // An answer that an earlier test scripted and never used would be taken for one of this test's.
        (new \ReflectionProperty(\curl::class, 'mockresponses'))->setValue(null, []);
        set_config('enableai', 1, 'googlemeet');
        set_config('geminiapikey', 'test-key', 'googlemeet');
        set_config('aimodel', 'gemini-3.1-flash-lite', 'googlemeet');
        set_config('ai_autogenerate', 1, 'googlemeet');
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $course->id, false, MUST_EXIST);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
    }

    /**
     * Undo the output hook of a test.
     */
    protected function tearDown(): void {
        global $CFG;
        unset($CFG->mtrace_wrapper, $GLOBALS['mod_googlemeet_test_on_mtrace']);
        parent::tearDown();
    }

    /**
     * A recording of the activity.
     *
     * @param array $fields Field overrides.
     * @return int Recording id.
     */
    private function recording(array $fields = []): int {
        return (int)$this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording($fields + [
            'googlemeetid' => $this->googlemeet->id,
            'transcripttext' => 'A transcript of the class.',
        ])->id;
    }

    /**
     * Call a web service the way the AJAX layer does and expect it to work.
     *
     * @param string $function Web service name.
     * @param array $args Arguments besides the course module.
     * @return array Its data.
     */
    private function ws(string $function, array $args): array {
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function($function, $args + ['coursemoduleid' => $this->cm->id]);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return $result['data'];
    }

    /**
     * Queued analysis tasks.
     *
     * @return process_video_analysis[]
     */
    private function tasks(): array {
        // Core reads them in no particular order.
        $tasks = \core\task\manager::get_adhoc_tasks('\\' . process_video_analysis::class);
        usort($tasks, static fn($a, $b) => $a->get_id() <=> $b->get_id());
        return $tasks;
    }

    /**
     * The stored analysis of a recording.
     *
     * @param int $recordingid Recording.
     * @return \stdClass|false
     */
    private function row(int $recordingid) {
        global $DB;
        return $DB->get_record('googlemeet_ai_analysis', ['recordingid' => $recordingid]);
    }

    /**
     * Run a task without its output.
     *
     * @param process_video_analysis $task Task.
     */
    private function run_task(process_video_analysis $task): void {
        ob_start();
        try {
            $task->execute();
        } finally {
            ob_end_clean();
            $this->resetDebugging();
        }
    }

    /**
     * A Gemini analysis answer.
     *
     * @return string
     */
    private function answer(): string {
        $analysis = ['summary' => 'From Gemini', 'keypoints' => ['K'], 'topics' => ['T'], 'language' => 'en'];
        return json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($analysis)]]]]]]);
    }

    /**
     * Send every request to a closed local port: a network failure, with nothing leaving the machine.
     */
    private function break_the_network(): void {
        global $CFG;
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        $CFG->proxyhost = '127.0.0.1';
        $CFG->proxyport = '9';
        $CFG->proxytype = 'HTTP';
        $CFG->proxybypass = '';
    }

    /**
     * Fail the current run as an overload would and let its retry fall due; then run the scheduled selection.
     *
     * @param int $recordingid Recording.
     * @return bool Whether the retry it queued may download the video.
     */
    private function retry_downloads(int $recordingid): bool {
        global $DB;
        $DB->delete_records('task_adhoc');
        $service = new ai_service();
        $service->record_transient_failure((int)$this->row($recordingid)->id, 0, 'Overloaded');
        $DB->set_field('googlemeet_ai_analysis', 'nextretry', time() - 1, ['recordingid' => $recordingid]);
        $this->assertSame(1, $service->process_pending());
        $tasks = $this->tasks();
        $this->assertCount(1, $tasks);
        return !empty($tasks[0]->get_custom_data()->forcedownload);
    }

    /**
     * "Transcribe from the video" survives the automatic retry; a run nobody asked that for never gets it, and a
     * later plain request forgets it.
     */
    public function test_the_retry_keeps_the_choice_of_the_video_and_only_that_choice(): void {
        global $DB;
        $chosen = $this->recording();
        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $chosen, 'forcedownload' => true]);
        $this->assertTrue($this->retry_downloads($chosen));

        $plain = $this->recording();
        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $plain]);
        $this->assertFalse($this->retry_downloads($plain));

        // The transcript answers the run, so the choice is spent; the next plain request starts without it.
        \curl::mock_response($this->answer());
        $this->run_task($this->tasks()[0]);
        $DB->set_field('googlemeet_ai_analysis', 'status', 'failed', ['recordingid' => $chosen]);
        $this->ws('mod_googlemeet_generate_ai_analysis', [
            'recordingid' => $chosen, 'regenerate' => true, 'forcedownload' => true,
        ]);
        $this->assertSame(1, (int)$this->row($chosen)->forcedownload);
        \curl::mock_response($this->answer());
        $this->run_task(\core\task\manager::adhoc_task_from_record($this->last_task_record()));
        $this->assertSame(0, (int)$this->row($chosen)->forcedownload);
        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $chosen, 'regenerate' => true]);
        $this->assertFalse($this->retry_downloads($chosen));
    }

    /**
     * The newest queued task.
     *
     * @return \stdClass
     */
    private function last_task_record(): \stdClass {
        global $DB;
        $records = $DB->get_records('task_adhoc', null, 'id DESC', '*', 0, 1);
        return reset($records);
    }

    /**
     * A network failure is transient and scheduled again; an address the site blocks is not.
     */
    public function test_a_network_failure_is_retried(): void {
        $recordingid = $this->recording();
        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $recordingid]);
        set_config('curlsecurityblockedhosts', 'generativelanguage.googleapis.com');
        $this->run_task($this->tasks()[0]);
        $row = $this->row($recordingid);
        $this->assertSame(['failed', ai_service::PERMANENT_RETRYCOUNT], [$row->status, (int)$row->retrycount]);

        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $recordingid, 'regenerate' => true]);
        $this->break_the_network();
        $this->run_task($this->tasks()[0]);
        $row = $this->row($recordingid);
        $this->assertSame(['failed', 1], [$row->status, (int)$row->retrycount]);
        $this->assertGreaterThan(time(), (int)$row->nextretry);
    }

    /**
     * What a teacher saved while a run was waiting, or while Gemini was answering, is not overwritten.
     */
    public function test_a_run_never_overwrites_what_was_saved_meanwhile(): void {
        global $CFG;
        // Saved while the task waited for cron.
        $waiting = $this->recording();
        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $waiting]);
        $task = $this->tasks()[0];
        $this->ws('mod_googlemeet_save_ai_analysis', ['recordingid' => $waiting, 'summary' => 'By hand']);
        \curl::mock_response($this->answer());
        $this->run_task($task);
        $this->assertSame(['By hand', 'completed', '1'], $this->state($waiting));

        // Saved while the run was under way. The answer above is still waiting in the mock.
        $running = $this->recording();
        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $running]);
        $this->save_during_the_run($running);
        $this->run_task($this->tasks()[1]);
        $this->assertSame(['By hand', 'completed', '1'], $this->state($running));
        unset($CFG->mtrace_wrapper);

        // Its failure is not written over the saved text either.
        $failing = $this->recording();
        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $failing]);
        set_config('curlsecurityblockedhosts', 'generativelanguage.googleapis.com');
        $this->save_during_the_run($failing);
        $this->run_task($this->tasks()[2]);
        $this->assertSame(['By hand', 'completed', '1'], $this->state($failing));
        unset($CFG->mtrace_wrapper);

        // Control: a run nobody interrupted stores its answer.
        $alone = $this->recording();
        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $alone]);
        \curl::mock_response($this->answer());
        $this->run_task($this->tasks()[3]);
        $this->assertSame(['From Gemini', 'completed', '0'], $this->state($alone));
    }

    /**
     * Save an analysis by hand at the moment the next task has started its run.
     *
     * @param int $recordingid Recording.
     */
    private function save_during_the_run(int $recordingid): void {
        global $CFG;
        $CFG->mtrace_wrapper = 'mod_googlemeet_test_mtrace';
        $GLOBALS['mod_googlemeet_test_on_mtrace'] = function (string $line) use ($recordingid): void {
            if (str_contains($line, 'using fast text-based analysis')) {
                $this->ws('mod_googlemeet_save_ai_analysis', ['recordingid' => $recordingid, 'summary' => 'By hand']);
            }
        };
    }

    /**
     * Summary, status and review state of an analysis.
     *
     * @param int $recordingid Recording.
     * @return string[]
     */
    private function state(int $recordingid): array {
        $row = $this->row($recordingid);
        return [$row->summary, $row->status, $row->reviewed];
    }

    /**
     * While another request writes the analysis, a save waits and then refuses, writing nothing.
     */
    public function test_a_save_waits_for_the_other_writer(): void {
        global $CFG;
        // PostgreSQL's advisory locks belong to the connection, which this test shares with the "other" writer.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $recordingid = $this->recording();
        $factory = \core\lock\lock_config::get_lock_factory('mod_googlemeet');
        $lock = $factory->get_lock('ai_analysis_' . $recordingid, 0);
        $_POST['sesskey'] = sesskey();
        $args = ['recordingid' => $recordingid, 'coursemoduleid' => $this->cm->id, 'summary' => 'By hand'];
        $result = external_api::call_external_function('mod_googlemeet_save_ai_analysis', $args);
        $lock->release();
        $this->assertTrue($result['error']);
        $this->assertSame('ai_busy', $result['exception']->errorcode);
        $this->assertFalse($this->row($recordingid));

        $this->ws('mod_googlemeet_save_ai_analysis', ['recordingid' => $recordingid, 'summary' => 'By hand']);
        $this->assertSame('By hand', $this->row($recordingid)->summary);
    }

    /**
     * The sync queues the classes it inserts, never a hidden extra; the extra is queued when a teacher makes it a
     * class, and a teacher may ask for it before that.
     */
    public function test_a_hidden_extra_is_not_sent_by_itself(): void {
        global $DB;
        $this->sync_two_files();
        $class = (int)$DB->get_field('googlemeet_recordings', 'id', ['recordingid' => 'class']);
        $extra = (int)$DB->get_field('googlemeet_recordings', 'id', ['recordingid' => 'short']);
        $other = (int)$DB->get_field('googlemeet_recordings', 'id', ['recordingid' => 'short2']);
        $this->assertSame('extra', $DB->get_field('googlemeet_recordings', 'placement', ['id' => $extra]));

        $this->assertSame('pending', $this->row($class)->status);
        $this->assertFalse($this->row($extra));

        $this->ws('mod_googlemeet_set_recording_placement', ['recordingid' => $extra, 'placement' => 'main']);
        $this->assertSame('pending', $this->row($extra)->status);

        $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $other]);
        $this->assertSame('processing', $this->row($other)->status);
    }

    /**
     * Sync one class and two extras.
     */
    private function sync_two_files(): void {
        global $DB;
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $this->googlemeet->id]);
        $start = intdiv(time() - 2 * DAYSECS, HOURSECS) * HOURSECS;
        $sessionid = (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => $this->googlemeet->id, 'eventdate' => $start, 'duration' => HOURSECS, 'timemodified' => $start,
        ]);
        $files = [];
        foreach (['class' => 45 * MINSECS, 'short' => 40, 'short2' => 45] as $id => $length) {
            $files[] = (object)[
                'recordingId' => $id, 'name' => 'Class ' . $id, 'createdTime' => $start, 'duration' => '40:00',
                'webViewLink' => "https://drive.google.com/file/d/{$id}/view",
                'source' => recording_locator::SOURCE_MEETAPI, 'sessionid' => $sessionid,
                'conferencerecord' => 'conferenceRecords/' . $id,
                'recordingstart' => $start + 5 * MINSECS, 'recordingend' => $start + 5 * MINSECS + $length,
            ];
        }
        recordings::sync_recordings($this->googlemeet->id, $files);
    }

    /**
     * A hidden class is queued when it is shown; nothing is queued with automatic generation off, nor for an extra.
     */
    public function test_showing_a_class_queues_it_only_with_automatic_generation(): void {
        $hidden = $this->recording(['visible' => 0]);
        $this->ws('mod_googlemeet_showhide_recording', ['recordingid' => $hidden]);
        $this->assertSame('pending', $this->row($hidden)->status);

        $extra = $this->recording(['visible' => 0, 'placement' => 'extra']);
        $this->ws('mod_googlemeet_showhide_recording', ['recordingid' => $extra]);
        $this->assertFalse($this->row($extra));

        set_config('ai_autogenerate', 0, 'googlemeet');
        $off = $this->recording(['visible' => 0]);
        $this->ws('mod_googlemeet_showhide_recording', ['recordingid' => $off]);
        $this->assertFalse($this->row($off));
    }

    /**
     * A class that comes back from the trash without an analysis is queued, whether a teacher or the sync restores
     * it; one that comes back hidden is not, and an analysis it already had stays.
     */
    public function test_a_restored_class_is_queued(): void {
        global $DB;
        $trashed = ['deleted' => 1, 'timedeleted' => time(), 'trashreason' => 'manual'];
        $byhand = $this->recording($trashed);
        $hidden = $this->recording($trashed + ['visible' => 0]);
        $analysed = $this->recording($trashed);
        $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_ai_analysis(['recordingid' => $analysed]);
        foreach ([$byhand, $hidden, $analysed] as $recordingid) {
            $this->ws('mod_googlemeet_restore_recording', ['recordingid' => $recordingid]);
        }
        $this->assertSame('pending', $this->row($byhand)->status ?? null);
        $this->assertFalse($this->row($hidden));
        $this->assertSame('completed', $this->row($analysed)->status);

        $bysync = $this->recording(['recordingid' => 'class', 'trashreason' => 'sync'] + $trashed);
        $this->sync_two_files();
        $this->assertSame(0, (int)$DB->get_field('googlemeet_recordings', 'deleted', ['id' => $bysync]));
        $this->assertSame('pending', $this->row($bysync)->status ?? null);
    }

    /**
     * A recording hidden after it was queued waits until it is shown again.
     */
    public function test_a_queued_recording_hidden_meanwhile_is_not_sent(): void {
        global $DB;
        $recordingid = $this->recording();
        $service = new ai_service();
        $service->queue_for_analysis($recordingid);
        $DB->set_field('googlemeet_recordings', 'visible', 0, ['id' => $recordingid]);
        $this->assertSame(0, $service->process_pending());
        $DB->set_field('googlemeet_recordings', 'visible', 1, ['id' => $recordingid]);
        $DB->set_field('googlemeet_recordings', 'placement', 'extra', ['id' => $recordingid]);
        $this->assertSame(0, $service->process_pending());
        $DB->set_field('googlemeet_recordings', 'placement', 'main', ['id' => $recordingid]);
        $this->assertSame(1, $service->process_pending());
    }
}
