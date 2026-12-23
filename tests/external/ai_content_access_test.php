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
use mod_googlemeet\local\ai_review;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Who receives an analysis from the web services, and which saves may replace one.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_googlemeet_external::class)]
#[CoversClass(ai_review::class)]
final class ai_content_access_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Course module. */
    private \stdClass $cm;

    /** @var \mod_googlemeet_generator Plugin generator. */
    private \mod_googlemeet_generator $generator;

    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;

    /**
     * An activity with AI on.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        // An answer that an earlier test scripted and never used would be taken for one of this test's.
        (new \ReflectionProperty(\curl::class, 'mockresponses'))->setValue(null, []);
        set_config('enableai', 1, 'googlemeet');
        set_config('geminiapikey', 'test-key', 'googlemeet');
        $this->course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $this->course->id, false, MUST_EXIST);
        $this->generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
    }

    /**
     * Call a web service the way the AJAX layer does.
     *
     * @param string $function Web service name.
     * @param array $args Arguments besides the course module.
     * @return array call_external_function() result.
     */
    private function ws(string $function, array $args): array {
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function($function, $args + ['coursemoduleid' => $this->cm->id]);
        $this->resetDebugging();
        return $result;
    }

    /**
     * A user who may ask for analyses and nothing else a teacher may.
     *
     * @return \stdClass
     */
    private function generate_only_user(): \stdClass {
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('mod/googlemeet:generateai', CAP_ALLOW, $roleid, \context_system::instance()->id);
        assign_capability('mod/googlemeet:view', CAP_ALLOW, $roleid, \context_system::instance()->id);
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        role_assign($roleid, $user->id, \context_course::instance($this->course->id)->id);
        return $user;
    }

    /**
     * A recording with a completed analysis.
     *
     * @param array $recording Recording overrides.
     * @param array $analysis Analysis overrides.
     * @return int Recording id.
     */
    private function analysed(array $recording = [], array $analysis = []): int {
        $id = (int)$this->generator->create_recording($recording + ['googlemeetid' => $this->googlemeet->id])->id;
        $this->generator->create_ai_analysis($analysis + [
            'recordingid' => $id, 'summary' => 'Unreviewed text', 'transcript' => 'Who said what', 'reviewed' => 0,
        ]);
        return $id;
    }

    /**
     * generate_ai_analysis returns what the caller could read on the page: no transcript and no unreviewed text to a
     * role that only generates, both to an editor.
     */
    public function test_generate_returns_only_what_the_page_shows(): void {
        $unreviewed = $this->analysed();
        $reviewed = $this->analysed([], ['reviewed' => 1, 'summary' => 'Reviewed text']);
        $running = $this->analysed([], ['status' => 'processing', 'timemodified' => time()]);

        $this->setUser($this->generate_only_user());
        foreach ([$unreviewed, $running] as $recordingid) {
            $result = $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $recordingid]);
            $this->assertFalse($result['error']);
            $data = $result['data'];
            $this->assertSame(['', [], [], ''], [$data['summary'], $data['keypoints'], $data['topics'], $data['transcript']]);
        }
        $data = $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $reviewed])['data'];
        $this->assertSame(['Reviewed text', ''], [$data['summary'], $data['transcript']]);

        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        $data = $this->ws('mod_googlemeet_generate_ai_analysis', ['recordingid' => $unreviewed])['data'];
        $this->assertSame(['Unreviewed text', 'Who said what'], [$data['summary'], $data['transcript']]);
    }

    /**
     * A hidden recording does not exist for a role that only generates; an editor may ask for it.
     */
    public function test_generate_refuses_a_hidden_recording_to_who_cannot_open_it(): void {
        global $DB;
        $hidden = $this->analysed(['visible' => 0]);
        $args = ['recordingid' => $hidden, 'regenerate' => true];

        $this->setUser($this->generate_only_user());
        $result = $this->ws('mod_googlemeet_generate_ai_analysis', $args);
        $this->assertTrue($result['error']);
        $this->assertSame('recordingnotfound', $result['exception']->errorcode);
        $this->assertSame('completed', $DB->get_field('googlemeet_ai_analysis', 'status', ['recordingid' => $hidden]));

        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        $this->assertFalse($this->ws('mod_googlemeet_generate_ai_analysis', $args)['error']);
        $this->assertSame('processing', $DB->get_field('googlemeet_ai_analysis', 'status', ['recordingid' => $hidden]));
    }

    /**
     * An all-empty save is refused and changes nothing; one field is enough.
     */
    public function test_an_all_empty_save_is_refused(): void {
        global $DB;
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        $recordingid = $this->analysed();
        $before = $DB->get_record('googlemeet_ai_analysis', ['recordingid' => $recordingid], '*', MUST_EXIST);

        $empty = [
            'recordingid' => $recordingid, 'summary' => "  \n", 'keypoints' => "- \n*", 'topics' => ' , ', 'transcript' => ' ',
        ];
        $result = $this->ws('mod_googlemeet_save_ai_analysis', $empty);
        $this->assertTrue($result['error']);
        $this->assertSame('ai_save_empty', $result['exception']->errorcode);
        $this->assertEquals(
            $before,
            $DB->get_record('googlemeet_ai_analysis', ['recordingid' => $recordingid], '*', MUST_EXIST)
        );

        $this->assertFalse($this->ws('mod_googlemeet_save_ai_analysis', ['topics' => 'One'] + $empty)['error']);
        $this->assertSame('["One"]', $DB->get_field('googlemeet_ai_analysis', 'topics', ['recordingid' => $recordingid]));
    }

    /**
     * A save made from an older version of the analysis is refused; from the current one it is stored.
     */
    public function test_a_save_from_an_older_version_is_refused(): void {
        global $DB;
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        $recordingid = $this->analysed();
        $loaded = $this->ws('mod_googlemeet_get_ai_analysis', ['recordingid' => $recordingid])['data'];
        $args = ['recordingid' => $recordingid, 'seen' => $loaded['timemodified']];

        // Another teacher saves first, in the same second.
        $this->assertFalse($this->ws('mod_googlemeet_save_ai_analysis', ['summary' => 'First'] + $args)['error']);
        $result = $this->ws('mod_googlemeet_save_ai_analysis', ['summary' => 'Second'] + $args);
        $this->assertTrue($result['error']);
        $this->assertSame('ai_analysis_changed', $result['exception']->errorcode);
        $this->assertSame('First', $DB->get_field('googlemeet_ai_analysis', 'summary', ['recordingid' => $recordingid]));

        $loaded = $this->ws('mod_googlemeet_get_ai_analysis', ['recordingid' => $recordingid])['data'];
        $args['seen'] = $loaded['timemodified'];
        $this->assertFalse($this->ws('mod_googlemeet_save_ai_analysis', ['summary' => 'Second'] + $args)['error']);
        $this->assertSame('Second', $DB->get_field('googlemeet_ai_analysis', 'summary', ['recordingid' => $recordingid]));

        // A base of 0, "there was none", is a version too.
        $result = $this->ws('mod_googlemeet_save_ai_analysis', ['summary' => 'Third', 'seen' => 0] + $args);
        $this->assertSame('ai_analysis_changed', $result['exception']->errorcode);
    }

    /**
     * An analysis asked from an older version of the form is refused before Gemini is called and replaces nothing; from
     * the current version it is stored.
     */
    public function test_an_analysis_asked_from_an_older_version_is_refused(): void {
        global $DB;
        set_config('aimodel', 'gemini-3.1-flash-lite', 'googlemeet');
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        $recordingid = $this->analysed();
        $loaded = $this->ws('mod_googlemeet_get_ai_analysis', ['recordingid' => $recordingid])['data'];
        $args = ['recordingid' => $recordingid, 'transcript' => 'Who said what', 'seen' => $loaded['timemodified']];

        // Another teacher saves while the form is open.
        $this->assertFalse($this->ws('mod_googlemeet_save_ai_analysis', [
            'recordingid' => $recordingid, 'summary' => 'By hand',
        ])['error']);
        $answer = json_encode(['summary' => 'From Gemini', 'keypoints' => [], 'topics' => [], 'language' => 'en']);
        \curl::mock_response(json_encode(['candidates' => [['content' => ['parts' => [['text' => $answer]]]]]]));
        $result = $this->ws('mod_googlemeet_analyze_transcript', $args);
        $this->assertTrue($result['error']);
        $this->assertSame('ai_analysis_changed', $result['exception']->errorcode);
        $this->assertSame('By hand', $DB->get_field('googlemeet_ai_analysis', 'summary', ['recordingid' => $recordingid]));

        // Control: from the current version. The answer is still there, so the refusal called nobody.
        $loaded = $this->ws('mod_googlemeet_get_ai_analysis', ['recordingid' => $recordingid])['data'];
        $result = $this->ws('mod_googlemeet_analyze_transcript', ['seen' => $loaded['timemodified']] + $args);
        $this->assertFalse($result['error']);
        $this->assertTrue($result['data']['success']);
        $this->assertSame('From Gemini', $DB->get_field('googlemeet_ai_analysis', 'summary', ['recordingid' => $recordingid]));
    }

    /**
     * A draft question of a recording.
     *
     * @param int $recordingid Recording.
     * @return int Question id.
     */
    private function draft(int $recordingid): int {
        return (int)$this->generator->create_practice_question([
            'recordingid' => $recordingid, 'stem' => 'Question', 'options' => 'A,B,C,D', 'correct' => 0, 'ready' => 0,
        ])->id;
    }

    /**
     * The questions of a hidden recording do not exist for a non-editing teacher, at every function; those of a visible
     * one do, and an editing teacher has both.
     */
    public function test_the_questions_of_a_hidden_recording_need_access_to_it(): void {
        global $DB;
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $editor = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $context = \context_module::instance($this->cm->id);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('mod/googlemeet:generateai', CAP_ALLOW, $roleid, $context->id, true);
        $this->assertTrue(has_capability('mod/googlemeet:managequestions', $context, $teacher));
        $this->assertFalse(has_capability('mod/googlemeet:editrecording', $context, $teacher));

        foreach ([[0, $teacher, 'recordingnotfound'], [1, $teacher, ''], [0, $editor, '']] as [$visible, $user, $expected]) {
            $recordingid = $this->analysed(['visible' => $visible]);
            $question = $this->draft($recordingid);
            $edit = ['stem' => 'Edited', 'options' => ['E', 'F', 'G', 'H'], 'correctindex' => 1, 'explanation' => ''];
            $calls = [
                'get_questions' => [],
                'update_question' => ['questionid' => $question] + $edit,
                'publish_questions' => ['questionids' => [$question]],
                'unpublish_questions' => ['questionids' => [$question]],
                'discard_questions' => ['questionids' => [$question]],
                'queue_generate_questions' => [],
            ];
            $this->setUser($user);
            $stored = [$DB->get_record('question', ['id' => $question]), $DB->get_record('question_versions', [
                'questionid' => $question,
            ])];
            foreach ($calls as $name => $args) {
                $result = $this->ws('mod_googlemeet_' . $name, ['recordingid' => $recordingid] + $args);
                $code = $result['error'] ? $result['exception']->errorcode : '';
                $this->assertSame($expected, $code, "{$name}, visible {$visible}, {$user->username}");
            }
            if ($expected !== '') {
                $this->assertEquals($stored, [$DB->get_record('question', ['id' => $question]), $DB->get_record(
                    'question_versions',
                    ['questionid' => $question]
                )]);
                $this->assertSame(0, $DB->count_records('task_adhoc', [
                    'classname' => '\\mod_googlemeet\\task\\generate_questions',
                ]));
            }
        }
    }

    /**
     * "Publish all" of a non-editing teacher neither publishes nor names a hidden recording; an editing teacher's does.
     */
    public function test_publish_all_leaves_out_what_the_caller_cannot_open(): void {
        global $DB;
        $hidden = $this->analysed(['visible' => 0]);
        $visible = $this->analysed();
        $drafts = [$hidden => $this->draft($hidden), $visible => $this->draft($visible)];
        $status = static fn(int $id) => $DB->get_field('question_versions', 'status', ['questionid' => $id], MUST_EXIST);

        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'teacher'));
        $data = $this->ws('mod_googlemeet_publish_activity_drafts', [])['data'];
        $this->assertSame([$visible], array_column($data['results'], 'recordingid'));
        $this->assertSame(['draft', 'ready'], [$status($drafts[$hidden]), $status($drafts[$visible])]);

        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        $data = $this->ws('mod_googlemeet_publish_activity_drafts', [])['data'];
        $this->assertSame([$hidden], array_column($data['results'], 'recordingid'));
        $this->assertSame('ready', $status($drafts[$hidden]));
    }
}
