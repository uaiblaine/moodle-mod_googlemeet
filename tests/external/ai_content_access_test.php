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
}
