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

use mod_googlemeet\local\attendance\meet_api_source;
use mod_googlemeet\local\attendance\meet_rest;
use mod_googlemeet\local\attendance\meeting_rules_fake_source;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\organiser_client;
use mod_googlemeet\local\ops_status;
use mod_googlemeet\local\sync_log;
use mod_googlemeet\task\apply_meeting_rules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/meeting_rules_fake_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');

/**
 * Who decides what a Google Meet room does by itself, what is written to it, and how it goes back.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_rules::class)]
#[CoversClass(apply_meeting_rules::class)]
#[CoversClass(scope::class)]
#[CoversClass(meet_api_source::class)]
#[CoversClass(client::class)]
#[CoversClass(ops_status::class)]
#[CoversClass(\mod_googlemeet_mod_form::class)]
#[CoversClass(\restore_googlemeet_activity_structure_step::class)]
#[CoversFunction('googlemeet_add_instance')]
#[CoversFunction('googlemeet_update_instance')]
#[CoversFunction('googlemeet_delete_instance')]
final class meeting_rules_test extends \advanced_testcase {
    /** @var string Path of the recording rule. */
    private const RECORDING = meeting_rules::RULES['recording'];

    /** @var string Path of the notes rule. */
    private const NOTES = meeting_rules::RULES['notes'];

    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Organiser, an editing teacher. */
    private $organiser;

    /** @var \stdClass Another editing teacher. */
    private $teacher;

    /** @var \stdClass Activity that holds the event of its room. */
    private $googlemeet;

    /** @var \stdClass Its course module. */
    private $cm;

    /** @var meeting_rules_fake_source The organiser's room. */
    private $room;

    /** @var recording_locator_testable_client The organiser's Google client. */
    private $client;

    /**
     * A site that offers the rules, and an activity whose organiser granted the permission.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('meetingrules', 1, 'googlemeet');
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->organiser = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'organiser@example.com']);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'teacher@example.com']);
        $gm = $gen->create_module('googlemeet', ['course' => $this->course->id, 'name' => 'Room',
            'url' => 'https://meet.google.com/abc-defg-hij', 'creatoremail' => 'organiser@example.com']);
        $DB->set_field('googlemeet', 'eventid', 'ZXZlbnQ', ['id' => $gm->id]);
        $DB->set_field('googlemeet', 'creatoruserid', $this->organiser->id, ['id' => $gm->id]);
        $this->googlemeet = $this->activity((int)$gm->id);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $this->course->id, false, MUST_EXIST);
        set_user_preference(scope::PREF_SETTINGS, time(), $this->organiser->id);
        $this->room = new meeting_rules_fake_source();
        $this->client = recording_locator_testable_client::make(new \stdClass(), $this->room);
        organiser_client::set_factory(fn() => $this->client);
        $this->setUser($this->organiser);
    }

    /**
     * Restore the real client (static state shared by every test).
     */
    protected function tearDown(): void {
        organiser_client::set_factory(null);
        parent::tearDown();
    }

    /**
     * An activity record.
     *
     * @param int $id Id.
     * @return \stdClass
     */
    private function activity(int $id): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Save the activity through the callback core calls.
     *
     * @param array $changes Fields that differ from the stored record.
     * @return void
     */
    private function save(array $changes): void {
        $data = (object)($changes + (array)$this->activity((int)$this->googlemeet->id));
        $data->instance = $this->googlemeet->id;
        $data->coursemodule = $this->cm->id;
        googlemeet_update_instance($data);
    }

    /**
     * Run what was queued, as cron does.
     *
     * @return void
     */
    private function run_tasks(): void {
        global $USER;
        $user = $USER;
        $this->setAdminUser();
        ob_start();
        try {
            $this->runAdhocTasks(apply_meeting_rules::class);
        } finally {
            ob_end_clean();
            $this->setUser($user);
        }
    }

    /**
     * Take the queued tasks that put a room back out of the queue, to run them later than the others.
     *
     * @return \stdClass[] Their records.
     */
    private function hold_undo(): array {
        global $DB;
        $undo = array_filter(
            \core\task\manager::get_adhoc_tasks(apply_meeting_rules::class),
            static fn($task): bool => isset($task->get_custom_data()->undo)
        );
        $records = $DB->get_records_list('task_adhoc', 'id', array_map(static fn($task): int => (int)$task->get_id(), $undo));
        $DB->delete_records_list('task_adhoc', 'id', array_keys($records));
        return $records;
    }

    /**
     * Take the organiser out of the course.
     *
     * @return void
     */
    private function organiser_leaves(): void {
        global $DB;
        $enrol = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($enrol, $this->organiser->id);
    }

    /**
     * Another activity with the same room.
     *
     * @param \stdClass $organiser Its organiser.
     * @return \stdClass
     */
    private function another_activity(\stdClass $organiser): \stdClass {
        global $DB, $USER;
        $user = $USER;
        $this->setAdminUser();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id, 'name' => 'Other',
            'url' => $this->googlemeet->url, 'creatoremail' => $organiser->email]);
        $DB->set_field('googlemeet', 'eventid', 'b3RoZXI', ['id' => $gm->id]);
        $DB->set_field('googlemeet', 'creatoruserid', $organiser->id, ['id' => $gm->id]);
        $this->setUser($user);
        return $this->activity((int)$gm->id);
    }

    /**
     * How many tasks wait.
     *
     * @return int
     */
    private function queued(): int {
        return count(\core\task\manager::get_adhoc_tasks(apply_meeting_rules::class));
    }

    /**
     * The rules stored.
     *
     * @param int|null $id Activity, the one of the test when null.
     * @return array Rule => [choice, status]
     */
    private function stored(?int $id = null): array {
        $rows = meeting_rules::rows($id ?? (int)$this->googlemeet->id);
        return array_map(static fn($row): array => [$row->choice, $row->status], $rows);
    }

    /**
     * Save, run, and go back: only what was chosen is written, once, as the organiser, and undone.
     */
    public function test_a_rule_is_applied_and_undone(): void {
        $this->room->settings = [self::RECORDING => 'OFF', 'accessType' => 'TRUSTED'];
        $this->save(['meetingrule_recording' => 'on', 'meetingrule_transcription' => '', 'meetingrule_notes' => '']);
        $this->assertSame(['recording' => ['on', 'waiting']], $this->stored());
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());
        $this->assertSame(['get abc-defg-hij', 'patch autoRecordingGeneration=ON', 'get abc-defg-hij'], $this->room->log);
        $this->assertSame([(int)$this->organiser->id], array_values(array_unique($this->room->users)));
        $this->assertSame(['accessType' => 'TRUSTED', self::RECORDING => 'ON'], array_reverse($this->room->settings));

        // The same choice again asks Google nothing.
        $this->save(['meetingrule_recording' => 'on']);
        $this->assertSame(0, $this->queued());

        // A form without the fields (the site switch, another teacher) changes nothing.
        $this->save([]);
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());

        $this->save(['meetingrule_recording' => '']);
        $this->assertSame('', meeting_rules::choices((int)$this->googlemeet->id)['recording']);
        $this->run_tasks();
        $this->assertSame([], $this->stored());
        $this->assertSame('OFF', $this->room->settings[self::RECORDING]);
    }

    /**
     * What the room already shows is not written, and is not undone later.
     */
    public function test_what_the_room_already_has_is_left_alone(): void {
        $this->room->settings = [self::NOTES => 'ON'];
        $this->save(['meetingrule_notes' => 'on']);
        $this->run_tasks();
        $this->assertSame(['notes' => ['on', 'applied']], $this->stored());
        $this->save(['meetingrule_notes' => '']);
        $this->assertSame([], $this->stored());
        $this->run_tasks();
        $this->assertSame([], $this->room->patches());
        $this->assertSame('ON', $this->room->settings[self::NOTES]);
    }

    /**
     * The value put back is the first one found, also after the rule changed twice; a room that showed none is cleared.
     */
    public function test_the_first_value_found_is_the_one_put_back(): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->save(['meetingrule_recording' => 'off']);
        $this->run_tasks();
        $this->assertSame('OFF', $this->room->settings[self::RECORDING]);
        $this->save(['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertArrayNotHasKey(self::RECORDING, $this->room->settings);
        $this->assertSame('patch autoRecordingGeneration=', $this->room->patches()[2]);
    }

    /**
     * A second choice Google refuses, or whose answer never came, does not hide what the first one wrote.
     *
     * @param string $error What the second write gets.
     * @param string $status Status the rule has after it.
     */
    #[DataProvider('second_writes')]
    public function test_a_failed_second_choice_can_be_undone(string $error, string $status): void {
        $this->room->settings = [self::RECORDING => 'OFF'];
        $this->save(['meetingrule_recording' => 'off']);
        $this->run_tasks();
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->room->errors = [self::RECORDING => $error];
        $this->save(['meetingrule_recording' => 'off']);
        try {
            $this->run_tasks();
        } catch (\core\oauth2\rest_exception $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }
        $this->assertSame(['recording' => ['off', $status]], $this->stored());
        $this->assertSame('ON', $this->room->settings[self::RECORDING]);

        $this->room->errors = [];
        $this->save(['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertSame('OFF', $this->room->settings[self::RECORDING]);
        $this->assertSame([], $this->stored());
    }

    /**
     * How a second write fails.
     *
     * @return array
     */
    public static function second_writes(): array {
        return [
            'refused' => ['403: The caller does not have permission', 'refused'],
            'no answer' => ['503: The service is currently unavailable', 'waiting'],
        ];
    }

    /**
     * A write Google took and whose answer was lost is undone like any other.
     */
    public function test_a_write_whose_answer_was_lost_is_undone(): void {
        $this->room->settings = [self::RECORDING => 'OFF'];
        $this->room->lost = [self::RECORDING];
        $this->save(['meetingrule_recording' => 'on']);
        try {
            $this->run_tasks();
            $this->fail('The task did not ask to run again.');
        } catch (\core\oauth2\rest_exception $e) {
            $this->assertSame('ON', $this->room->settings[self::RECORDING]);
        }
        $this->room->lost = [];
        $this->save(['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertSame('OFF', $this->room->settings[self::RECORDING]);
        $this->assertSame([], $this->stored());
    }

    /**
     * A first choice Google refused leaves nothing to undo, also when the room has that value later.
     */
    public function test_a_refused_first_choice_leaves_nothing_to_undo(): void {
        $this->room->errors = [self::RECORDING => '403: The caller does not have permission'];
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'refused']], $this->stored());
        $this->room->errors = [];
        $this->room->settings = [self::RECORDING => 'ON'];
        $this->save(['meetingrule_recording' => '']);
        $this->assertSame([], $this->stored());
        $this->assertSame(0, $this->queued());
    }

    /**
     * What a person does in Google is theirs, also when the plugin had tried, or had written, the same value.
     */
    public function test_a_value_the_plugin_did_not_write_is_not_undone(): void {
        // The permission was missing: nothing was written.
        $this->room->settings = [self::RECORDING => 'OFF'];
        $this->room->errors = [self::RECORDING => 'scope'];
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'nopermission']], $this->stored());
        $this->room->errors = [];
        $this->room->settings[self::RECORDING] = 'ON';
        $this->save(['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertSame([], $this->stored());
        $this->assertSame('ON', $this->room->settings[self::RECORDING]);

        // Written by the plugin, changed by a person, and then chosen in the plugin too.
        $this->room->settings = [];
        set_user_preference(scope::PREF_SETTINGS, time(), $this->organiser->id);
        $this->save(['meetingrule_recording' => 'off']);
        $this->run_tasks();
        $this->assertSame(['patch autoRecordingGeneration=ON', 'patch autoRecordingGeneration=OFF'], $this->room->patches());
        $this->room->settings[self::RECORDING] = 'ON';
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());
        $this->room->log = [];
        $this->save(['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertSame([], $this->room->patches());
        $this->assertSame([], $this->stored());
    }

    /**
     * Saving again sends what is not in force, and only that.
     */
    public function test_saving_again_retries(): void {
        $this->room->errors = [self::NOTES => '403: The caller does not have permission'];
        $this->save(['meetingrule_notes' => 'on', 'meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->assertSame(['on', 'refused'], $this->stored()['notes']);
        $this->room->errors = $this->room->log = [];
        $this->save(['meetingrule_notes' => 'on', 'meetingrule_recording' => 'on']);
        $this->assertSame(['on', 'applied'], $this->stored()['recording']);
        $this->assertSame(1, $this->queued());
        $this->run_tasks();
        $this->assertSame(['patch autoSmartNotesGeneration=ON'], $this->room->patches());
        $this->assertSame(['on', 'applied'], $this->stored()['notes']);
    }

    /**
     * What somebody does between the reading of the room and the write is not overrun.
     *
     * @param string $what Their act.
     */
    #[DataProvider('interruptions')]
    public function test_a_change_before_the_write_stops_it(string $what): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->room->meanwhile = function (string $entry) use ($what): void {
            $this->room->meanwhile = null;
            if ($what === 'keep') {
                $this->save(['meetingrule_recording' => '']);
            } else {
                meeting_rules::release($this->googlemeet);
            }
        };
        $this->run_tasks();
        $this->assertSame(['get abc-defg-hij'], $this->room->log);
        $this->assertSame([], $this->stored());
        $this->assertSame([], $this->room->settings);
    }

    /**
     * What may happen meanwhile.
     *
     * @return array
     */
    public static function interruptions(): array {
        return ['the choice is taken back' => ['keep'], 'the activity is deleted' => ['release']];
    }

    /**
     * What is taken back while the write is on its way is put back after it.
     *
     * @param string $what How it is taken back.
     */
    #[DataProvider('interruptions')]
    public function test_a_change_during_the_write_is_undone_after_it(string $what): void {
        $this->room->settings = [self::RECORDING => 'OFF'];
        $this->save(['meetingrule_recording' => 'on']);
        $this->room->meanwhile = function (string $entry) use ($what): void {
            if (!str_starts_with($entry, 'patch')) {
                return;
            }
            $this->room->meanwhile = null;
            if ($what === 'keep') {
                $this->save(['meetingrule_recording' => '']);
            } else {
                meeting_rules::release($this->googlemeet);
            }
        };
        $this->run_tasks();
        $this->run_tasks();
        $this->assertSame(['patch autoRecordingGeneration=ON', 'patch autoRecordingGeneration=OFF'], $this->room->patches());
        $this->assertSame('OFF', $this->room->settings[self::RECORDING]);
        $this->assertSame([], $this->stored());
    }

    /**
     * Somebody who changed the setting in Google after the plugin did keeps their choice.
     */
    public function test_a_change_made_in_google_is_not_undone(): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->room->settings[self::RECORDING] = 'OFF';
        $this->room->log = [];
        $this->save(['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertSame([], $this->room->patches());
        $this->assertSame([], $this->stored());
    }

    /**
     * Only the organiser or an administrator changes a rule, in the form and in a save that skips it.
     */
    public function test_another_teacher_changes_no_rule(): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->setUser($this->teacher);
        $this->assertTrue(has_capability('moodle/course:manageactivities', \context_module::instance($this->cm->id)));
        foreach ([['meetingrule_recording' => 'off'], ['meetingrule_notes' => 'on'], ['meetingrule_recording' => '']] as $change) {
            $this->assertSame(array_keys($change), meeting_rules::denied($this->googlemeet, $change));
            try {
                $this->save($change + ['name' => 'Renamed']);
                $this->fail('The rule was changed.');
            } catch (\moodle_exception $e) {
                $this->assertSame('meetingrules_changedenied', $e->errorcode);
            }
            $this->assertSame('Room', $this->activity((int)$this->googlemeet->id)->name);
        }
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());
        $this->assertSame(0, $this->queued());

        // Controls: the same teacher saves everything else, and an administrator changes the rule.
        $this->save(['name' => 'Renamed', 'meetingrule_recording' => 'on']);
        $this->assertSame('Renamed', $this->activity((int)$this->googlemeet->id)->name);
        $this->setAdminUser();
        $this->save(['meetingrule_recording' => 'off']);
        $this->assertSame(['recording' => ['off', 'waiting']], $this->stored());
    }

    /**
     * A value the form does not offer is refused, from the organiser too, before anything is written.
     */
    public function test_an_unknown_value_is_refused(): void {
        foreach (['yes', 'undo', '1', ['on'], null] as $value) {
            try {
                $this->save(['meetingrule_recording' => $value, 'name' => 'Renamed']);
                $this->fail('Accepted: ' . json_encode($value));
            } catch (\moodle_exception $e) {
                $this->assertSame('meetingrules_changedenied', $e->errorcode);
            }
        }
        $this->assertSame('Room', $this->activity((int)$this->googlemeet->id)->name);
        $this->assertSame([], $this->stored());
        try {
            googlemeet_add_instance((object)['course' => $this->course->id, 'name' => 'New', 'meetingrule_notes' => 'yes']);
            $this->fail('Added.');
        } catch (\moodle_exception $e) {
            $this->assertSame('meetingrules_changedenied', $e->errorcode);
        }
    }

    /**
     * Activities that have no rules: the site does not offer them, or the room is not theirs.
     *
     * @param array $fields Fields of the activity.
     * @param int $site Site setting.
     */
    #[DataProvider('not_offered')]
    public function test_rules_are_not_offered(array $fields, int $site): void {
        global $DB;
        set_config('meetingrules', $site, 'googlemeet');
        foreach ($fields as $field => $value) {
            $DB->set_field('googlemeet', $field, $value, ['id' => $this->googlemeet->id]);
        }
        $this->save(['meetingrule_recording' => 'on']);
        $this->assertSame([], $this->stored());
        $this->assertSame(0, $this->queued());
    }

    /**
     * Activities without rules.
     *
     * @return array
     */
    public static function not_offered(): array {
        return [
            'the site does not offer them' => [[], 0],
            'a copy, without the event of the room' => [['eventid' => null], 1],
            'no room' => [['url' => ''], 1],
        ];
    }

    /**
     * A choice kept while the site did not offer it is sent when the site offers it again.
     */
    public function test_a_kept_choice_is_sent_when_the_site_offers_it(): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        set_config('meetingrules', 0, 'googlemeet');
        $this->save(['url' => 'https://meet.google.com/xyz-abcd-efg']);
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'waiting']], $this->stored());
        meeting_rules::switched();
        $this->assertSame(0, $this->queued(), 'Still off.');
        set_config('meetingrules', 1, 'googlemeet');
        meeting_rules::switched();
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());
    }

    /**
     * One refused rule does not take the others with it, and says so where people look.
     */
    public function test_a_refused_rule(): void {
        $this->room->errors = [self::NOTES => '403: The caller does not have permission'];
        $this->room->ignored = [meeting_rules::RULES['transcription']];
        $this->save(['meetingrule_notes' => 'on', 'meetingrule_recording' => 'on', 'meetingrule_transcription' => 'on']);
        $this->run_tasks();
        $this->assertEquals([
            'recording' => ['on', 'applied'],
            // Google said yes and the room does not show it.
            'transcription' => ['on', 'refused'],
            'notes' => ['on', 'refused'],
        ], $this->stored());
        $this->assertTrue(scope::settings_granted((int)$this->organiser->id));

        $failures = ops_status::calendar_failures();
        $this->assertCount(2, $failures);
        foreach ($failures as $failure) {
            $this->assertSame(sync_log::KIND_RULES, $failure->kind);
            $this->assertStringNotContainsString('caller', $failure->message);
            $this->assertSame(get_string('meetingrules', 'googlemeet'), ops_status::kind_label($failure->kind));
        }
        // Google knows the room and says no to it: that is not the account's fault.
        $this->room->geterror = '403: The caller does not have permission';
        $this->save(['meetingrule_notes' => 'off']);
        $this->run_tasks();
        $this->assertSame(['off', 'refused'], $this->stored()['notes']);
        $this->assertSame(['on', 'applied'], $this->stored()['recording']);

        $notice = meeting_rules::notice($this->googlemeet, \context_module::instance($this->cm->id));
        $this->assertStringContainsString(get_string('meetingrule_notes', 'googlemeet'), $notice);
        $this->assertStringContainsString(get_string('meetingrule_transcription', 'googlemeet'), $notice);
        $this->assertStringNotContainsString(get_string('meetingrule_recording', 'googlemeet'), $notice);
        $this->setUser($this->teacher);
        $this->assertSame('', meeting_rules::notice($this->googlemeet, \context_module::instance($this->cm->id)));
    }

    /**
     * Without the permission nothing is asked of Google; granting it sends the rules that waited.
     */
    public function test_the_permission(): void {
        global $DB;
        unset_user_preference(scope::PREF_SETTINGS, $this->organiser->id);
        $context = \context_module::instance($this->cm->id);
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'nopermission']], $this->stored());
        $this->assertSame([], $this->room->log);

        // Who has no link at all is asked to log in by the page; who has one gets the address that renews it.
        $this->assertSame('', meeting_rules::notice($this->googlemeet, $context));
        set_config('issuerid', 7, 'googlemeet');
        $DB->insert_record('oauth2_refresh_token', (object)['timecreated' => 1, 'timemodified' => 1, 'issuerid' => 7,
            'userid' => $this->organiser->id, 'token' => 'x', 'scopehash' => 'x']);
        $this->assertStringContainsString('action=relink', meeting_rules::notice($this->googlemeet, $context));
        $this->setAdminUser();
        $notice = meeting_rules::notice($this->googlemeet, $context);
        $this->assertStringContainsString('organiser@example.com', $notice);
        $this->assertStringNotContainsString('action=relink', $notice);
        $this->setUser($this->organiser);

        // Somebody else's login is not the organiser's.
        scope::after_login((int)$this->teacher->id);
        $this->assertSame(0, $this->queued());
        scope::after_login((int)$this->organiser->id);
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());
        $this->assertSame('', meeting_rules::notice($this->googlemeet, $context));

        // Google lets a person leave a permission out: its refusal is what counts.
        $this->room->errors = [self::RECORDING => 'scope'];
        $this->save(['meetingrule_recording' => 'off']);
        $this->run_tasks();
        $this->assertSame(['recording' => ['off', 'nopermission']], $this->stored());
        $this->assertFalse(scope::settings_granted((int)$this->organiser->id));
    }

    /**
     * A rule whose task gave up is sent when the organiser logs in to Google again.
     */
    public function test_a_login_sends_what_still_waits(): void {
        global $DB;
        $this->save(['meetingrule_recording' => 'on']);
        $DB->delete_records('task_adhoc');
        scope::after_login((int)$this->organiser->id);
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());
        scope::after_login((int)$this->organiser->id);
        $this->assertSame(0, $this->queued());
    }

    /**
     * The permission is requested, and its grant recorded, only while the site offers the rules.
     */
    public function test_the_permission_is_requested_with_the_site_setting(): void {
        $this->assertStringContainsString(scope::SETTINGS_SCOPE, client::get_scopes());
        set_config('meetingrules', 0, 'googlemeet');
        $this->assertStringNotContainsString(scope::SETTINGS_SCOPE, client::get_scopes());
        scope::reset_link((int)$this->organiser->id);
        $this->assertFalse(scope::settings_granted((int)$this->organiser->id));
        scope::after_login((int)$this->organiser->id);
        $this->assertFalse(scope::settings_granted((int)$this->organiser->id));
    }

    /**
     * An organiser who cannot act any more writes nothing.
     *
     * @param string $case What is wrong.
     * @param string $status Status the rule gets.
     */
    #[DataProvider('organisers')]
    public function test_only_the_organisers_account_writes(string $case, string $status): void {
        global $DB;
        $this->save(['meetingrule_recording' => 'on']);
        switch ($case) {
            case 'otheraccount':
                $this->client->email = 'somebody@example.com';
                break;
            case 'loggedout':
                $this->client->loggedin = false;
                break;
            case 'left':
                $enrol = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
                enrol_get_plugin('manual')->update_user_enrol($enrol, $this->organiser->id, ENROL_USER_SUSPENDED);
                break;
            case 'suspended':
                $DB->set_field('user', 'suspended', 1, ['id' => $this->organiser->id]);
                break;
        }
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', $status]], $this->stored());
        $this->assertSame([], $this->room->log);
    }

    /**
     * Somebody who left the course does not decide what the room does any more, and their room still goes back.
     */
    public function test_a_rule_is_undone_after_its_organiser_left(): void {
        $this->room->settings = [self::RECORDING => 'OFF'];
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->organiser_leaves();
        $this->setAdminUser();
        $this->save(['meetingrule_recording' => '', 'meetingrule_notes' => 'on']);
        $this->run_tasks();
        $this->assertSame([self::RECORDING => 'OFF'], $this->room->settings);
        $this->assertSame(['notes' => ['on', 'failed']], $this->stored());
    }

    /**
     * Organisers who cannot act.
     *
     * @return array
     */
    public static function organisers(): array {
        return [
            'linked another Google account' => ['otheraccount', 'failed'],
            'has no Google login' => ['loggedout', 'nopermission'],
            'left the course' => ['left', 'failed'],
            'is suspended' => ['suspended', 'failed'],
        ];
    }

    /**
     * A Google outage leaves the rule waiting and the task to be run again.
     */
    public function test_an_outage_is_retried(): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->room->geterror = '503: The service is currently unavailable';
        try {
            $this->run_tasks();
            $this->fail('The task did not ask to run again.');
        } catch (\core\oauth2\rest_exception $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }
        $this->assertSame(['recording' => ['on', 'waiting']], $this->stored());
    }

    /**
     * A choice made while Google was being asked is not marked as applied.
     */
    public function test_a_change_during_the_call_is_not_lost(): void {
        global $DB;
        $this->save(['meetingrule_recording' => 'on']);
        $this->room->meanwhile = function (string $entry) use ($DB): void {
            if (str_starts_with($entry, 'patch')) {
                $DB->set_field(meeting_rules::TABLE, 'choice', 'off', ['googlemeetid' => $this->googlemeet->id]);
            }
        };
        $this->run_tasks();
        $this->assertSame(['recording' => ['off', 'waiting']], $this->stored());
    }

    /**
     * Another room takes the rules with it and the one left goes back; another organiser starts without rules.
     */
    public function test_another_room_or_organiser(): void {
        $this->room->settings = [self::RECORDING => 'OFF'];
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->room->log = [];

        $this->save(['url' => 'https://meet.google.com/xyz-abcd-efg']);
        $this->assertSame(['recording' => ['on', 'waiting']], $this->stored());
        $this->run_tasks();
        $this->assertSame(['get abc-defg-hij', 'patch autoRecordingGeneration=OFF', 'get xyz-abcd-efg',
            'patch autoRecordingGeneration=ON', 'get xyz-abcd-efg'], $this->room->log);
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());

        // The new organiser names themselves; what is undone is undone by the old one.
        $this->room->log = $this->room->users = [];
        $this->setUser($this->teacher);
        $this->save(['creatoremail' => 'teacher@example.com']);
        $this->assertSame([], $this->stored());
        $this->run_tasks();
        $this->assertSame(['get xyz-abcd-efg', 'patch autoRecordingGeneration=OFF'], $this->room->log);
        $this->assertSame([(int)$this->organiser->id], array_values(array_unique($this->room->users)));
    }

    /**
     * One activity per room: the second one of the same organiser gets no rules, by a save or by a change of address.
     */
    public function test_one_activity_rules_a_room(): void {
        global $DB;
        $other = $this->another_activity($this->teacher);
        $this->assertFalse(meeting_rules::ruled_elsewhere($this->googlemeet), 'Control: nobody has rules.');
        meeting_rules::save((int)$other->id, ['meetingrule_recording' => 'on']);
        $this->assertSame(['recording' => ['on', 'waiting']], $this->stored((int)$other->id));

        // Somebody else's activity does not close the room to its organiser.
        $this->assertFalse(meeting_rules::ruled_elsewhere($this->googlemeet));
        $this->save(['meetingrule_recording' => 'on']);
        $this->assertSame(['recording' => ['on', 'waiting']], $this->stored());
        $this->assertFalse(meeting_rules::ruled_elsewhere($this->googlemeet), 'Its own rules are not elsewhere.');

        $second = $this->another_activity($this->organiser);
        $this->assertTrue(meeting_rules::ruled_elsewhere($second));
        meeting_rules::save((int)$second->id, ['meetingrule_recording' => 'off']);
        $this->assertSame([], $this->stored((int)$second->id));

        // Two that have rules all the same can both be edited: neither is shut out of its own.
        $DB->insert_record(meeting_rules::TABLE, (object)['googlemeetid' => $second->id, 'rule' => 'notes', 'choice' => 'on']);
        $this->assertFalse(meeting_rules::ruled_elsewhere($this->googlemeet));
        $this->assertFalse(meeting_rules::ruled_elsewhere($second));
        $DB->delete_records(meeting_rules::TABLE, ['googlemeetid' => $second->id]);

        $cm = get_coursemodule_from_instance('googlemeet', $second->id, $this->course->id, false, MUST_EXIST);
        $mform = $this->form($second, $cm);
        $this->assertTrue($mform->elementExists('meetingrules_elsewhere'));
        $this->assertFalse($mform->elementExists('meetingrule_recording'));
    }

    /**
     * An address changed to a room another activity rules leaves the rules behind, and the old room goes back.
     */
    public function test_moving_to_a_ruled_room(): void {
        global $DB;
        $second = $this->another_activity($this->organiser);
        $DB->set_field('googlemeet', 'url', 'https://meet.google.com/xyz-abcd-efg', ['id' => $second->id]);
        meeting_rules::save((int)$second->id, ['meetingrule_notes' => 'off']);
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->room->log = [];
        $this->save(['meetingrule_recording' => 'on', 'url' => 'https://meet.google.com/xyz-abcd-efg']);
        $this->assertSame([], $this->stored());
        $this->run_tasks();
        $this->assertSame(['get abc-defg-hij', 'patch autoRecordingGeneration='], $this->room->log);
    }

    /**
     * A save that fails after the room was let go leaves no rule of the old room beside the new address.
     */
    public function test_a_failed_save_does_not_strand_the_room(): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        try {
            $this->save(['meetingrule_recording' => 'on', 'url' => 'https://meet.google.com/xyz-abcd-efg',
                'name' => str_repeat('x', 2000)]);
            $this->fail('Saved.');
        } catch (\dml_exception $e) {
            $this->assertSame([], $this->stored());
        }
        $this->run_tasks();
        $this->assertSame([], $this->room->settings);
    }

    /**
     * Deleting the activity puts the room back, also after its organiser left the course, and leaves no row.
     */
    public function test_deleting_the_activity(): void {
        global $DB;
        $this->save(['meetingrule_recording' => 'on', 'meetingrule_notes' => 'off']);
        $this->run_tasks();
        $this->room->log = [];
        $this->setAdminUser();
        \core_courseformat\formatactions::cm((int)$this->course->id)->delete((int)$this->cm->id);
        $this->assertSame(0, $DB->count_records(meeting_rules::TABLE));
        // The room before its Calendar event.
        $classes = $DB->get_fieldset_sql('SELECT classname FROM {task_adhoc} WHERE component = ? ORDER BY id', ['mod_googlemeet']);
        $this->assertSame('\\' . apply_meeting_rules::class, reset($classes));
        $this->assertGreaterThan(1, count($classes));
        $this->organiser_leaves();
        $this->run_tasks();
        $this->assertSame([], $this->room->settings);
        $this->assertCount(2, $this->room->patches());
        $this->assertSame([], ops_status::calendar_failures());
    }

    /**
     * A room that cannot be put back is named in the sync status; one that is gone is not a failure.
     *
     * @param string $error Google's answer when the room is asked for.
     * @param int $failures How many failures are reported.
     */
    #[DataProvider('lost_rooms')]
    public function test_a_room_that_cannot_be_put_back(string $error, int $failures): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->room->geterror = $error;
        meeting_rules::release($this->googlemeet);
        $this->run_tasks();
        $reported = ops_status::calendar_failures();
        $this->assertCount($failures, $reported);
        foreach ($reported as $failure) {
            $this->assertStringContainsString('abc-defg-hij', $failure->message);
        }
    }

    /**
     * Rooms that do not answer as expected.
     *
     * @return array
     */
    public static function lost_rooms(): array {
        return [
            'refused' => ['403: The caller does not have permission', 1],
            'gone' => ['404: Requested entity was not found.', 0],
        ];
    }

    /**
     * A copy has no rules: it shares the room and not its event.
     */
    public function test_a_copy_has_no_rules(): void {
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->setAdminUser();
        $copy = \core_courseformat\formatactions::cm((int)$this->course->id)->duplicate((int)$this->cm->id);
        $this->assertSame([], $this->stored((int)$copy->instance));
        $this->assertSame(0, $this->queued());
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored());
    }

    /**
     * An activity back from the recycle bin gets its event and its rules, and sends them again.
     */
    public function test_back_from_the_recycle_bin(): void {
        global $DB;
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('coursebinexpiry', WEEKSECS, 'tool_recyclebin');
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        $this->setAdminUser();
        \core_courseformat\formatactions::cm((int)$this->course->id)->delete((int)$this->cm->id);
        $this->run_tasks();
        $this->assertSame([], $this->room->settings);

        $bin = new \tool_recyclebin\course_bin($this->course->id);
        $items = $bin->get_items();
        $bin->restore_item(reset($items));
        $back = $DB->get_record('googlemeet', ['course' => $this->course->id], '*', MUST_EXIST);
        $this->assertSame('ZXZlbnQ', $back->eventid);
        $this->assertSame(['recording' => ['on', 'waiting']], $this->stored((int)$back->id));
        $this->run_tasks();
        $this->assertSame('ON', $this->room->settings[self::RECORDING]);
    }

    /**
     * A restored activity served before the room it left is put back takes over what was found before the first rule.
     */
    public function test_a_late_undo_does_not_overrun_a_new_rule(): void {
        global $DB;
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('coursebinexpiry', WEEKSECS, 'tool_recyclebin');
        $this->room->settings = [self::RECORDING => 'OFF', self::NOTES => 'OFF'];
        $this->save(['meetingrule_recording' => 'on', 'meetingrule_notes' => 'on']);
        $this->run_tasks();
        $this->setAdminUser();
        \core_courseformat\formatactions::cm((int)$this->course->id)->delete((int)$this->cm->id);
        $undo = $this->hold_undo();
        $this->assertCount(1, $undo);
        $bin = new \tool_recyclebin\course_bin($this->course->id);
        $items = $bin->get_items();
        $bin->restore_item(reset($items));
        $back = (int)$DB->get_field('googlemeet', 'id', ['course' => $this->course->id], MUST_EXIST);
        meeting_rules::save($back, ['meetingrule_notes' => '']);
        $this->run_tasks();
        $this->assertSame(['recording' => ['on', 'applied']], $this->stored($back));

        // The rule chosen again stays, the one that was not goes back.
        $DB->insert_records('task_adhoc', $undo);
        $this->run_tasks();
        $this->assertSame([self::RECORDING => 'ON', self::NOTES => 'OFF'], $this->room->settings);
        meeting_rules::save($back, ['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertSame([self::RECORDING => 'OFF', self::NOTES => 'OFF'], $this->room->settings);
    }

    /**
     * What a late undo leaves to the activity that has the room now.
     *
     * @param array $first Settings before the first rule.
     * @param string|null $person What a person sets between the two activities, null for nothing.
     * @param string $second Choice in the second activity.
     * @param array $end Settings after everything is undone.
     */
    #[DataProvider('successions')]
    public function test_one_activity_after_another(array $first, ?string $person, string $second, array $end): void {
        global $DB;
        $this->room->settings = $first;
        $next = $this->another_activity($this->organiser);
        $this->save(['meetingrule_recording' => 'on', 'meetingrule_notes' => 'on']);
        $this->run_tasks();
        meeting_rules::release($this->googlemeet);
        $undo = $this->hold_undo();
        $this->assertCount(1, $undo);
        if ($person !== null) {
            $this->room->settings[self::RECORDING] = $person;
        }
        meeting_rules::save((int)$next->id, ['meetingrule_recording' => $second]);
        $this->run_tasks();
        $this->assertSame(['recording' => [$second, 'applied']], $this->stored((int)$next->id));

        // The undo is late, fails once on the other rule, and runs again.
        $DB->insert_records('task_adhoc', $undo);
        $this->room->errors = [self::NOTES => '503: The service is currently unavailable'];
        try {
            $this->run_tasks();
            $this->fail('The task did not ask to run again.');
        } catch (\core\oauth2\rest_exception $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }
        $this->room->errors = [];
        $this->run_tasks();
        $this->assertSame(strtoupper($second), $this->room->settings[self::RECORDING]);
        meeting_rules::save((int)$next->id, ['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertSame($end, $this->room->settings);
        $this->assertSame(0, $DB->count_records(meeting_rules::TABLE));
    }

    /**
     * Rooms that pass from one activity to another.
     *
     * @return array
     */
    public static function successions(): array {
        $off = [self::RECORDING => 'OFF'];
        return [
            'the same choice' => [$off, null, 'on', $off],
            'the other choice' => [$off, null, 'off', $off],
            'the other choice, in a room that showed none' => [[], null, 'off', []],
            'a person between them' => [[], 'OFF', 'on', $off],
        ];
    }

    /**
     * A person's change after a late undo is still theirs.
     */
    public function test_a_late_undo_claims_no_value_of_the_new_activity(): void {
        global $DB;
        $this->room->settings = [self::RECORDING => 'OFF'];
        $next = $this->another_activity($this->organiser);
        $this->save(['meetingrule_recording' => 'on']);
        $this->run_tasks();
        meeting_rules::release($this->googlemeet);
        $undo = $this->hold_undo();
        meeting_rules::save((int)$next->id, ['meetingrule_recording' => 'off']);
        $this->run_tasks();
        $DB->insert_records('task_adhoc', $undo);
        $this->run_tasks();
        $this->room->settings[self::RECORDING] = 'ON';
        meeting_rules::save((int)$next->id, ['meetingrule_recording' => '']);
        $this->run_tasks();
        $this->assertSame('ON', $this->room->settings[self::RECORDING]);
    }

    /**
     * The form of an activity, as it is shown to the current user.
     *
     * @param \stdClass $googlemeet Activity.
     * @param \stdClass $cm Its course module.
     * @return \MoodleQuickForm
     */
    private function form(\stdClass $googlemeet, \stdClass $cm): \MoodleQuickForm {
        global $PAGE;
        // A page of its own: what ran before may have set up the theme of the other one.
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        $current = (object)((array)$this->activity((int)$googlemeet->id) + ['instance' => $googlemeet->id,
            'coursemodule' => $cm->id, 'section' => 0, 'modulename' => 'googlemeet', 'update' => $cm->id]);
        $form = new \mod_googlemeet_mod_form($current, 0, $cm, $this->course);
        return (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
    }

    /**
     * The form offers the rules to who may change them, shows them to other teachers, and validates what is posted.
     */
    public function test_the_form(): void {
        $this->room->errors = [self::NOTES => '403: The caller does not have permission'];
        $this->save(['meetingrule_recording' => 'on', 'meetingrule_notes' => 'on']);
        $this->run_tasks();
        $mform = $this->form($this->googlemeet, $this->cm);
        $this->assertTrue($mform->elementExists('meetingrule_recording'));
        $this->assertSame(['on'], (array)$mform->getElement('meetingrule_recording')->getSelected());
        $labels = array_column($mform->getElement('meetingrule_recording')->_options, 'text');
        foreach (['recording', 'transcription', 'notes'] as $rule) {
            foreach ($labels as $label) {
                $this->assertStringContainsString("* **{$label}**", get_string("meetingrule_{$rule}_help", 'googlemeet'));
            }
        }
        $state = $mform->getElement('meetingrules_state_recording')->_text;
        $this->assertStringContainsString(explode('{', get_string('meetingrule_state_applied', 'googlemeet', '{'))[0], $state);
        $refused = $mform->getElement('meetingrules_state_notes')->_text;
        $this->assertSame(get_string('meetingrule_state_refused', 'googlemeet'), $refused);
        $this->assertFalse($mform->elementExists('meetingrules_state_transcription'));

        $this->setUser($this->teacher);
        $mform = $this->form($this->googlemeet, $this->cm);
        $this->assertFalse($mform->elementExists('meetingrule_recording'));
        $this->assertSame(get_string('meetingrule_on', 'googlemeet'), $mform->getElement('meetingrules_recording')->_text);

        $this->setUser($this->organiser);
        set_config('meetingrules', 0, 'googlemeet');
        $this->assertFalse($this->form($this->googlemeet, $this->cm)->elementExists('headermeetingrules'));
    }

    /**
     * What is sent to Google: one setting under its mask, to the room by its own name.
     */
    public function test_the_request(): void {
        $curl = new class extends \curl {
            /** @var array Requests: [address, body]. */
            public array $requests = [];
            /** @var string Answer. */
            public string $answer = '{}';
            /**
             * What the OAuth client adds to core's curl.
             *
             * @param array $params Parameters of the address.
             * @return string
             */
            public function build_post_data(array $params): string {
                return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            }
            /**
             * Note a request.
             *
             * @param string $url Address.
             * @param string|array $params Body.
             * @param array $options Unused.
             * @return string
             */
            public function patch($url, $params = '', $options = []) {
                $this->requests[] = [$url, $params];
                $this->errno = 0;
                return $this->answer;
            }
        };
        $source = new meet_api_source(new meet_rest($curl));
        $source->patch_space('spaces/jQCFfuBOdN5z', self::RECORDING, 'ON');
        $source->patch_space('spaces/jQCFfuBOdN5z', self::RECORDING, '');
        $address = 'https://meet.googleapis.com/v2/spaces/jQCFfuBOdN5z?updateMask=config.' . self::RECORDING;
        $this->assertSame([
            [$address, '{"config":{"artifactConfig":{"recordingConfig":{"autoRecordingGeneration":"ON"}}}}'],
            [$address, '{"config":{}}'],
        ], $curl->requests);

        foreach (['', 'spaces/', 'spaces/a/members', "spaces/a\n", 'conferenceRecords/a'] as $name) {
            try {
                $source->patch_space($name, self::RECORDING, 'ON');
                $this->fail('Sent to: ' . $name);
            } catch (\coding_exception $e) {
                $this->assertStringContainsString('Not a Google Meet room', $e->getMessage());
            }
        }
        $this->assertCount(2, $curl->requests);

        // Only the missing permission is one: any other refusal is about the room or the licence.
        foreach (
            [
                'Request had insufficient authentication scopes.' => \mod_googlemeet\local\attendance\scope_exception::class,
                'The caller does not have permission' => \core\oauth2\rest_exception::class,
                'Insufficient licence' => \core\oauth2\rest_exception::class,
            ] as $message => $class
        ) {
            $curl->answer = json_encode(['error' => ['code' => 403, 'message' => $message]]);
            try {
                $source->patch_space('spaces/a', self::RECORDING, 'ON');
                $this->fail('No error.');
            } catch (\Exception $e) {
                $this->assertSame($class, get_class($e), $message);
            }
        }
    }
}
