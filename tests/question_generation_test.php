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
use mod_googlemeet\output\recording_hub;
use mod_googlemeet\task\generate_questions;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/fixtures/question_service_failing_double.php');
require_once(__DIR__ . '/fixtures/question_service_racing_double.php');

/**
 * Asking Gemini for practice questions: the refusal, the bounded retry, the recorded failure and the drafts.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(ai_service::class)]
#[CoversClass(question_service::class)]
#[CoversClass(generate_questions::class)]
#[CoversClass(\mod_googlemeet_external::class)]
final class question_generation_test extends \advanced_testcase {
    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;

    /** @var \stdClass Course module. */
    private \stdClass $cm;

    /** @var \context_module Module context. */
    private \context_module $context;

    /** @var \stdClass Editing teacher. */
    private \stdClass $teacher;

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
        // One model, so one scripted answer is one attempt.
        set_config('aimodel', 'gemini-3.1-flash-lite', 'googlemeet');
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($this->teacher);
    }

    /**
     * A recording of the activity.
     *
     * @param string $transcript Its stored transcript.
     * @return int Recording id.
     */
    private function recording(string $transcript = 'A transcript of the class.'): int {
        return (int)$this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $this->googlemeet->id,
            'transcripttext' => $transcript,
        ])->id;
    }

    /**
     * Ask for questions through the web service.
     *
     * @param int $recordingid Recording.
     * @param int $count Questions requested.
     * @return string Error code, or '' when accepted.
     */
    private function ask(int $recordingid, int $count = 10): string {
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function('mod_googlemeet_queue_generate_questions', [
            'recordingid' => $recordingid, 'coursemoduleid' => $this->cm->id, 'count' => $count,
        ]);
        return $result['error'] ? $result['exception']->errorcode : '';
    }

    /**
     * Queued generation tasks.
     *
     * @return \core\task\adhoc_task[]
     */
    private function tasks(): array {
        return array_values(\core\task\manager::get_adhoc_tasks('\\' . generate_questions::class));
    }

    /**
     * A Gemini answer with the given number of valid questions.
     *
     * @param int $count Questions.
     * @return string
     */
    private function answer(int $count): string {
        $questions = [];
        for ($i = 1; $i <= $count; $i++) {
            $questions[] = ['stem' => "Question {$i}", 'options' => ['A', 'B', 'C', 'D'], 'correctindex' => 0,
                'explanation' => 'Because.', 'citation' => null];
        }
        return json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($questions)]]]]]]);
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
     * Run a task as cron does, without its output.
     *
     * @param \core\task\adhoc_task $task Task.
     * @return \Throwable|null What it threw.
     */
    private function run_task(\core\task\adhoc_task $task): ?\Throwable {
        ob_start();
        try {
            $task->execute();
            return null;
        } catch (\Throwable $e) {
            return $e;
        } finally {
            ob_end_clean();
            $this->resetDebugging();
        }
    }

    /**
     * The hub page of a recording as the current user sees it.
     *
     * @param int $recordingid Recording.
     * @return string
     */
    private function hub(int $recordingid): string {
        global $DB, $PAGE;
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id, 'recording' => $recordingid]);
        $PAGE->set_cm($this->cm);
        $PAGE->set_context($this->context);
        ob_start();
        recording_hub::print_recording_hub(
            $this->googlemeet,
            $this->cm,
            $this->context,
            $DB->get_record('googlemeet_recordings', ['id' => $recordingid], '*', MUST_EXIST)
        );
        return ob_get_clean();
    }

    /**
     * Whether the "Generate questions" button of a hub page can be pressed.
     *
     * @param string $html Hub page.
     * @return bool
     */
    private function button_works(string $html): bool {
        $this->assertSame(1, preg_match('/<button[^>]*googlemeet-question-generate"[^>]*>/', $html, $matches));
        return !str_contains($matches[0], 'disabled');
    }

    /**
     * A recording without a transcript is refused at once and queues nothing; one with a transcript is queued.
     */
    public function test_a_recording_without_a_transcript_is_refused_at_once(): void {
        $this->assertSame('question_no_transcript_error', $this->ask($this->recording('')));
        $this->assertSame('question_no_transcript_error', $this->ask($this->recording("  \n ")));
        $this->assertCount(0, $this->tasks());

        $this->assertSame('', $this->ask($this->recording()));
        $this->assertCount(1, $this->tasks());
    }

    /**
     * A second request while one is waiting joins it, whatever its count and whoever asks; another recording has its own.
     */
    public function test_a_second_request_joins_the_waiting_one(): void {
        $recordingid = $this->recording();
        $this->assertSame('', $this->ask($recordingid, 10));
        $this->assertSame('', $this->ask($recordingid, 5));
        $this->setAdminUser();
        $this->assertSame('', $this->ask($recordingid, 10));
        $this->assertCount(1, $this->tasks());

        $this->assertSame('', $this->ask($this->recording()));
        $this->assertCount(2, $this->tasks());
    }

    /**
     * A permanent failure ends the task; the teacher reads why and can press the button again.
     */
    public function test_a_permanent_failure_ends_and_is_shown(): void {
        set_config('curlsecurityblockedhosts', 'generativelanguage.googleapis.com');
        $recordingid = $this->recording();
        $this->assertSame('', $this->ask($recordingid));
        $this->assertFalse($this->button_works($this->hub($recordingid)));

        ob_start();
        $this->runAdhocTasks('\\' . generate_questions::class);
        ob_end_clean();
        $this->resetDebugging();

        $this->assertCount(0, $this->tasks());
        $html = $this->hub($recordingid);
        $this->assertTrue($this->button_works($html));
        $this->assertStringContainsString('googlemeet-question-generation-error', $html);
        $this->assertStringContainsString(s(get_string('curlsecurityurlblocked', 'admin')), $html);

        // Another recording of the activity shows no failure of its own.
        $this->assertStringNotContainsString('googlemeet-question-generation-error', $this->hub($this->recording()));

        // A generation that works takes the message away.
        set_config('curlsecurityblockedhosts', '');
        $this->assertSame('', $this->ask($recordingid));
        $this->assertStringNotContainsString('googlemeet-question-generation-error', $this->hub($recordingid));
        \curl::mock_response($this->answer(2));
        ob_start();
        $this->runAdhocTasks('\\' . generate_questions::class);
        ob_end_clean();
        $this->resetDebugging();
        $html = $this->hub($recordingid);
        $this->assertStringNotContainsString('googlemeet-question-generation-error', $html);
        $this->assertSame(2, substr_count($html, 'data-questionid='));
    }

    /**
     * A network failure is retried a bounded number of times; the last attempt ends and is recorded.
     */
    public function test_a_network_failure_is_retried_a_bounded_number_of_times(): void {
        $this->break_the_network();
        $recordingid = $this->recording();
        $this->assertSame('', $this->ask($recordingid));
        $task = $this->tasks()[0];
        $attempts = $task->get_attempts_available();
        $this->assertLessThanOrEqual(5, $attempts);
        $this->assertGreaterThan(1, $attempts);

        $this->assertInstanceOf(gemini_transient_exception::class, $this->run_task($task));
        $this->assertSame('', (new question_service())->last_generation_error((int)$this->googlemeet->id, $recordingid));

        $task->set_attempts_available(1);
        $this->assertNull($this->run_task($task));
        $this->assertNotSame('', (new question_service())->last_generation_error((int)$this->googlemeet->id, $recordingid));
    }

    /**
     * A task that core gave up on (its worker kept dying) no longer holds the button.
     */
    public function test_an_exhausted_task_does_not_hold_the_button(): void {
        global $DB;
        $recordingid = $this->recording();
        $this->assertSame('', $this->ask($recordingid));
        $this->assertFalse($this->button_works($this->hub($recordingid)));
        $DB->set_field('task_adhoc', 'attemptsavailable', 0, ['classname' => '\\' . generate_questions::class]);
        $this->assertTrue($this->button_works($this->hub($recordingid)));
        $this->assertSame('', $this->ask($recordingid));
        $this->assertFalse($this->button_works($this->hub($recordingid)));
    }

    /**
     * A task whose requester lost the capability, or whose recording went to the trash, calls nobody.
     */
    public function test_the_task_asks_again_what_the_request_was_allowed(): void {
        global $DB;
        $recordingid = $this->recording();
        $this->assertSame('', $this->ask($recordingid));
        $task = $this->tasks()[0];

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/googlemeet:generateai', CAP_PROHIBIT, $roleid, $this->context->id, true);
        \curl::mock_response($this->answer(1));
        $this->assertNull($this->run_task($task));
        $this->assertSame(0, $DB->count_records('question_bank_entries'));

        // Control: with the capability back, the answer that was still waiting is used.
        assign_capability('mod/googlemeet:generateai', CAP_ALLOW, $roleid, $this->context->id, true);
        $this->assertNull($this->run_task($task));
        $this->assertSame(1, $DB->count_records('question_bank_entries'));
    }

    /**
     * A task whose requester can no longer open the recording, hidden meanwhile, calls nobody.
     */
    public function test_the_task_leaves_a_recording_its_requester_cannot_open(): void {
        global $DB;
        $recordingid = $this->recording();
        $this->assertSame('', $this->ask($recordingid));
        $task = $this->tasks()[0];
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/googlemeet:editrecording', CAP_PROHIBIT, $roleid, $this->context->id, true);
        $DB->set_field('googlemeet_recordings', 'visible', 0, ['id' => $recordingid]);
        \curl::mock_response($this->answer(1));
        $this->assertNull($this->run_task($task));
        $this->assertSame(0, $DB->count_records('question_bank_entries'));

        // Control: visible again, the answer that was still waiting is used.
        $DB->set_field('googlemeet_recordings', 'visible', 1, ['id' => $recordingid]);
        $this->assertNull($this->run_task($task));
        $this->assertSame(1, $DB->count_records('question_bank_entries'));
    }

    /**
     * A failure half way leaves no draft of the batch; the same answer stored whole leaves them all.
     */
    public function test_a_failure_half_way_leaves_no_drafts(): void {
        global $DB;
        $this->preventResetByRollback();
        $recordingid = $this->recording();

        \curl::mock_response($this->answer(3));
        try {
            (new ai_service(null, new question_service_failing_double(3)))->generate_questions_for_recording($recordingid);
            $this->fail('The third question must fail');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('third', $e->getMessage());
        }
        $this->assertSame(0, $DB->count_records('question_bank_entries'));
        $this->assertSame(0, $DB->count_records('question'));

        \curl::mock_response($this->answer(3));
        $this->assertSame(3, (new ai_service())->generate_questions_for_recording($recordingid));
        $this->assertSame(3, $DB->count_records('question_bank_entries'));
        $this->resetDebugging();
    }

    /**
     * Two tasks creating the category of one activity end with one category, the first one's.
     */
    public function test_two_tasks_creating_the_category_do_not_collide(): void {
        global $DB;
        $racing = new question_service_racing_double();
        $category = $racing->get_category($this->googlemeet, $this->cm, $this->context, true);
        $this->assertNotEmpty($racing->winner);
        $this->assertEquals($racing->winner->id, $category->id);
        $this->assertSame(1, $DB->count_records('question_categories', [
            'contextid' => $this->context->id, 'idnumber' => question_service::category_idnumber((int)$this->cm->id),
        ]));
    }
}
