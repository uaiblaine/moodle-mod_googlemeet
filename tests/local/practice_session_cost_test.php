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

namespace mod_googlemeet\local;

use core_external\external_api;
use core_question\local\bank\question_version_status;
use mod_googlemeet\completion\custom_completion;
use mod_googlemeet\question_service;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a practice session costs and which questions it takes.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(practice_attempts::class)]
#[CoversClass(question_service::class)]
#[CoversClass(custom_completion::class)]
#[CoversClass(\mod_googlemeet\external\get_practice_session::class)]
final class practice_session_cost_test extends \advanced_testcase {
    /** @var int Queries the large bank may run above the small one. */
    private const TOLERANCE = 2;

    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;

    /** @var \stdClass Course module. */
    private \stdClass $cm;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /**
     * An activity with recordings of one topic and published questions, all failed once by the student, who acts.
     *
     * @param int $recordings Recordings.
     * @param int $questions Questions per recording.
     * @return int[][] Recording id => question ids.
     */
    private function activity(int $recordings, int $questions): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $course->id, false, MUST_EXIST);
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $bank = [];
        for ($r = 0; $r < $recordings; $r++) {
            $recording = $generator->create_recording(['googlemeetid' => $gm->id, 'name' => "Class {$r}"]);
            $generator->create_ai_analysis(['recordingid' => $recording->id, 'topics' => '["Topic"]', 'reviewed' => 1]);
            for ($q = 0; $q < $questions; $q++) {
                $id = (int)$generator->create_practice_question([
                    'recordingid' => $recording->id, 'stem' => "Class {$r} question {$q}", 'options' => 'A,B,C,D', 'correct' => 0,
                ])->id;
                practice_attempts::record((int)$gm->id, (int)$recording->id, $id, (int)$this->student->id, false);
                $bank[(int)$recording->id][] = $id;
            }
        }
        $this->setUser($this->student);
        return $bank;
    }

    /**
     * Call a web service and count its queries.
     *
     * @param string $function Web service name.
     * @param array $args Arguments besides the course module.
     * @return array [questions, queries]
     */
    private function session(string $function, array $args): array {
        global $DB;
        $_POST['sesskey'] = sesskey();
        $args += ['coursemoduleid' => $this->cm->id];
        // Once to warm the caches every request shares.
        external_api::call_external_function($function, $args);
        $before = $DB->perf_get_queries();
        $result = external_api::call_external_function($function, $args);
        $queries = $DB->perf_get_queries() - $before;
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return [$result['data']['questions'], $queries];
    }

    /**
     * The three ways to practise.
     *
     * @return array
     */
    public static function mode_provider(): array {
        return [
            'by topic' => ['mod_googlemeet_get_practice_session', ['mode' => 'topic', 'topic' => 'Topic']],
            'failed questions' => ['mod_googlemeet_get_practice_session', ['mode' => 'failed']],
            'one recording' => ['mod_googlemeet_get_practice_questions', []],
        ];
    }

    /**
     * A session costs the same number of queries whatever the size of the bank.
     *
     * @param string $function Web service name.
     * @param array $args Its arguments.
     */
    #[DataProvider('mode_provider')]
    public function test_the_cost_does_not_grow_with_the_bank(string $function, array $args): void {
        $this->resetAfterTest();
        $byrecording = $function === 'mod_googlemeet_get_practice_questions';

        $bank = $this->activity(1, 2);
        [$questions, $small] = $this->session($function, $args + ($byrecording ? ['recordingid' => array_key_first($bank)] : []));
        $this->assertCount(2, $questions);

        $bank = $byrecording ? $this->activity(1, 24) : $this->activity(6, 4);
        [$questions, $large] = $this->session($function, $args + ($byrecording ? ['recordingid' => array_key_first($bank)] : []));
        $this->assertCount(24, $questions);
        $this->assertLessThanOrEqual($small + self::TOLERANCE, $large);
    }

    /**
     * A session by topic is a random draw over the whole bank, each question once and with its own recording.
     */
    public function test_a_topic_session_draws_from_the_whole_bank(): void {
        $this->resetAfterTest();
        $bank = $this->activity(3, 14);
        $drawn = [];
        $orders = [];
        for ($i = 0; $i < 12; $i++) {
            [$questions] = $this->session('mod_googlemeet_get_practice_session', ['mode' => 'topic', 'topic' => 'Topic']);
            $this->assertCount(practice_attempts::SESSION_LIMIT, $questions);
            $ids = array_column($questions, 'questionid');
            $this->assertCount(practice_attempts::SESSION_LIMIT, array_unique($ids));
            foreach ($questions as $question) {
                $this->assertContains($question['questionid'], $bank[$question['recordingid']]);
                $this->assertCount(4, $question['options']);
            }
            $drawn += array_flip($ids);
            $orders[implode(',', $ids)] = true;
        }
        // 12 draws of 30 out of 42 miss one given question with probability (12/42)^12, below one in a million.
        $this->assertCount(42, $drawn);
        $this->assertGreaterThan(1, count($orders));
    }

    /**
     * A question answered, edited in the question bank and answered again is one question for completion.
     */
    public function test_an_edited_question_counts_once_in_completion(): void {
        global $DB;
        $this->resetAfterTest();
        $bank = $this->activity(1, 2);
        $recordingid = array_key_first($bank);
        $gmid = (int)$this->googlemeet->id;
        $userid = (int)$this->student->id;
        $this->assertSame(2, custom_completion::count_answered_questions($gmid, $userid));

        // As core's question editor does: a new question row that is the next version of the same bank entry.
        $question = $DB->get_record('question', ['id' => $bank[$recordingid][0]], '*', MUST_EXIST);
        $entryid = $DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $question->id], MUST_EXIST);
        unset($question->id);
        $newid = (int)$DB->insert_record('question', $question);
        $DB->insert_record('question_versions', (object)[
            'questionbankentryid' => $entryid, 'questionid' => $newid, 'version' => 2,
            'status' => question_version_status::QUESTION_STATUS_READY,
        ]);
        practice_attempts::record($gmid, $recordingid, $newid, $userid, true);
        $this->assertSame(2, custom_completion::count_answered_questions($gmid, $userid));

        // Control: a question that no longer exists still counts as one of its own.
        practice_attempts::record($gmid, $recordingid, 999999999, $userid, true);
        $this->assertSame(3, custom_completion::count_answered_questions($gmid, $userid));
    }
}
