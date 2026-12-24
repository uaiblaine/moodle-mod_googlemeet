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
use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use mod_googlemeet\local\recording_cleanup;
use mod_googlemeet\local\recording_sharing;
use mod_googlemeet\local\recordings;
use mod_googlemeet\task\update_recording_sharing;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_drive_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * A recording file is open to anybody with the link while students can see a recording of it, and no longer.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_sharing::class)]
#[CoversClass(update_recording_sharing::class)]
#[CoversClass(client::class)]
#[CoversClass(recording_cleanup::class)]
#[CoversClass(\mod_googlemeet_external::class)]
#[CoversClass(external\set_recording_placement::class)]
#[CoversFunction('googlemeet_delete_instance')]
final class recording_sharing_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Organiser, an editing teacher. */
    private $organiser;

    /** @var \stdClass Another editing teacher, the one who acts on the page. */
    private $teacher;

    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var int Course module id. */
    private $cmid;

    /** @var recording_locator_fake_drive_service The organiser's Drive. */
    private $drive;

    /** @var recording_locator_testable_client Client the task gets. */
    private $client;

    /**
     * An activity with sharing on, and the organiser's Drive behind every client.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('recordingsources', 'drivesearch', 'googlemeet');
        set_config('makerecordingspublic', 1, 'googlemeet');
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->organiser = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'organiser@example.com']);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->googlemeet = $this->activity();
        $this->cmid = (int)get_coursemodule_from_instance('googlemeet', $this->googlemeet->id)->id;
        $this->plan_drive(['f1' => [], 'f2' => []]);
        recording_sharing::set_client_factory(fn() => $this->client);
    }

    /**
     * Restore the real client (static state shared by every test).
     */
    protected function tearDown(): void {
        recording_sharing::set_client_factory(null);
        parent::tearDown();
    }

    /**
     * An activity of the organiser called "Room".
     *
     * @return \stdClass
     */
    private function activity(): \stdClass {
        global $DB;
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id, 'name' => 'Room',
            'creatoremail' => 'organiser@example.com']);
        return $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
    }

    /**
     * Fill the organiser's Drive.
     *
     * @param array $files Drive id => metadata that differs from a private video of the room.
     * @return void
     */
    private function plan_drive(array $files): void {
        foreach ($files as $id => $file) {
            $files[$id] = $file + ['id' => $id, 'name' => 'Room - Recording', 'permissionIds' => ['owner'],
                'createdTime' => gmdate('Y-m-d\TH:i:s\Z', time() - DAYSECS),
                'videoMediaMetadata' => ['durationMillis' => '2400000'],
                'webViewLink' => "https://drive.google.com/file/d/{$id}/view", 'owners' => [['me' => true]]];
        }
        $this->drive = new recording_locator_fake_drive_service(['videos' => array_values($files)], $files);
        $this->client = recording_locator_testable_client::make($this->drive, new recording_locator_fake_meet_source([], []));
    }

    /**
     * Store a recording.
     *
     * @param string $driveid Drive id.
     * @param array $fields Other fields.
     * @return int Row id.
     */
    private function recording(string $driveid, array $fields = []): int {
        return (int)$this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording($fields + [
            'googlemeetid' => $this->googlemeet->id, 'recordingid' => $driveid, 'name' => 'Room', 'trashreason' => ''])->id;
    }

    /**
     * Call a web service as the other teacher, then run what it queued.
     *
     * @param string $function Function name without the plugin prefix.
     * @param array $args Arguments besides the course module.
     * @return void
     */
    private function teacher_calls(string $function, array $args): void {
        $this->setUser($this->teacher);
        $_POST['sesskey'] = sesskey();
        $before = count($this->drive->calls);
        $result = external_api::call_external_function("mod_googlemeet_{$function}", ['coursemoduleid' => $this->cmid] + $args);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? ''));
        $this->assertCount($before, $this->drive->calls, 'A web request never calls Google.');
        $this->run_queued();
    }

    /**
     * Run the queued permission changes.
     *
     * @return void
     */
    private function run_queued(): void {
        $this->setAdminUser();
        ob_start();
        try {
            $this->runAdhocTasks(update_recording_sharing::class);
        } catch (\moodle_exception $e) {
            // The task asked to run again: only expected of an organiser who is not logged in.
            $this->assertSame('sync_status_failed', $e->errorcode);
            $this->assertFalse($this->client->loggedin);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * When the plugin says it shared a recording's file.
     *
     * @param int $id Row id.
     * @return int
     */
    private function timeshared(int $id): int {
        global $DB;
        return (int)$DB->get_field('googlemeet_recordings', 'timeshared', ['id' => $id], MUST_EXIST);
    }

    /**
     * Every action of a teacher moves the permission with who can see the recording, as the organiser.
     */
    public function test_permission_follows_every_action(): void {
        $id = $this->recording('f1', ['visible' => 0, 'placement' => 'extra']);
        $args = ['recordingid' => $id];
        $steps = [
            ['showhide_recording', [], true],
            ['showhide_recording', [], false],
            ['set_recording_placement', ['placement' => 'main'], true],
            ['set_recording_placement', ['placement' => 'extra'], false],
            ['set_recording_placement', ['placement' => 'main'], true],
            ['trash_recording', [], false],
            ['restore_recording', [], true],
            ['delete_all_recordings', null, false],
        ];
        foreach ($steps as [$function, $extra, $public]) {
            $this->teacher_calls($function, $extra === null ? ['googlemeetid' => $this->googlemeet->id] : $args + $extra);
            $this->assertSame($public, $this->drive->is_public('f1'), $function);
            $this->assertSame($public, $this->timeshared($id) > 0, $function);
        }
        foreach ($this->drive->calls as $call) {
            $this->assertSame((int)$this->organiser->id, $call['userid']);
        }

        // Purged while still shared (Google was down when it was trashed): the emptied row still takes it back.
        $second = $this->recording('f2', ['visible' => 0]);
        $this->teacher_calls('showhide_recording', ['recordingid' => $second]);
        $this->client->loggedin = false;
        $this->teacher_calls('trash_recording', ['recordingid' => $second]);
        $this->assertTrue($this->drive->is_public('f2'));
        $this->client->loggedin = true;
        $this->teacher_calls('purge_recording', ['recordingid' => $second]);
        $this->assertFalse($this->drive->is_public('f2'));
        $this->assertLessThan(0, $this->timeshared($second));
    }

    /**
     * A recording shared once is shared again when it is shown again, whatever the activity is called by then; one
     * that never was is not.
     */
    public function test_showing_again_after_a_rename_shares_again(): void {
        global $DB;
        $shared = $this->recording('f1', ['visible' => 0]);
        $never = $this->recording('f2', ['visible' => 0]);
        $this->teacher_calls('showhide_recording', ['recordingid' => $shared]);
        $this->teacher_calls('showhide_recording', ['recordingid' => $shared]);
        $this->assertFalse($this->drive->is_public('f1'));
        $DB->update_record('googlemeet', (object)['id' => $this->googlemeet->id, 'name' => 'New', 'searchname' => 'New',
            'originalname' => 'New']);

        $this->teacher_calls('showhide_recording', ['recordingid' => $shared]);
        $this->teacher_calls('showhide_recording', ['recordingid' => $never]);
        $this->assertTrue($this->drive->is_public('f1'));
        $this->assertFalse($this->drive->is_public('f2'));
    }

    /**
     * With the setting off nothing is given, but what was given is still taken back.
     */
    public function test_setting_off_gives_nothing(): void {
        $given = $this->recording('f1', ['visible' => 0]);
        $this->teacher_calls('showhide_recording', ['recordingid' => $given]);
        $this->assertTrue($this->drive->is_public('f1'));

        set_config('makerecordingspublic', 0, 'googlemeet');
        $other = $this->recording('f2', ['visible' => 0]);
        $this->teacher_calls('showhide_recording', ['recordingid' => $other]);
        $this->assertFalse($this->drive->is_public('f2'));
        $this->assertTrue($this->drive->is_public('f1'));
        $this->teacher_calls('showhide_recording', ['recordingid' => $given]);
        $this->assertFalse($this->drive->is_public('f1'));
    }

    /**
     * A file somebody shared on Drive is not the plugin's to take back.
     */
    public function test_a_permission_given_by_a_person_stays(): void {
        $this->plan_drive(['f1' => ['permissionIds' => ['owner', 'anyoneWithLink']]]);
        $id = $this->recording('f1', ['visible' => 0]);
        $this->teacher_calls('showhide_recording', ['recordingid' => $id]);
        $this->assertSame(0, $this->timeshared($id));
        $this->teacher_calls('showhide_recording', ['recordingid' => $id]);
        $this->assertTrue($this->drive->is_public('f1'));
        $this->assertNotContains('delete_permission', $this->drive->apis());
    }

    /**
     * The file stays shared while another activity shows it, whichever row recorded the sharing, and also after
     * the activity that shared it is deleted.
     */
    public function test_another_activity_keeps_the_file_shared(): void {
        global $DB;
        $first = $this->recording('f1', ['visible' => 0]);
        $this->teacher_calls('showhide_recording', ['recordingid' => $first]);
        $copy = $this->activity();
        $second = $this->recording('f1', ['googlemeetid' => $copy->id]);

        $this->teacher_calls('showhide_recording', ['recordingid' => $first]);
        $this->assertTrue($this->drive->is_public('f1'));

        \core_courseformat\formatactions::cm((int)$this->course->id)->delete($this->cmid);
        $this->run_queued();
        $this->assertTrue($this->drive->is_public('f1'));
        $this->assertGreaterThan(0, $this->timeshared($second));

        // The control: deleting the last activity that shows it takes the permission back, its rows being gone.
        $cm = get_coursemodule_from_instance('googlemeet', $copy->id);
        \core_courseformat\formatactions::cm((int)$this->course->id)->delete((int)$cm->id);
        $this->assertSame(0, $DB->count_records('googlemeet_recordings', ['recordingid' => 'f1']));
        $this->assertTrue($this->drive->is_public('f1'));
        $this->run_queued();
        $this->assertFalse($this->drive->is_public('f1'));
    }

    /**
     * A sync shares what students can see only, takes back what a hidden row no longer needs, and one refused file
     * does not stop the rest.
     */
    public function test_sync_shares_visible_rows_only(): void {
        $hidden = $this->recording('f1', ['visible' => 0, 'timeshared' => 5]);
        $this->plan_drive(['f1' => ['permissionIds' => ['anyoneWithLink']], 'f2' => []]);
        $this->setUser($this->organiser);
        $this->client->syncrecordings($this->googlemeet, true);
        $this->assertFalse($this->drive->is_public('f1'));
        $this->assertLessThan(0, $this->timeshared($hidden));
        $this->assertTrue($this->drive->is_public('f2'));
        $this->resetDebugging();

        // The domain forbids public links: nothing is recorded as given, and the sync goes on.
        $this->plan_drive(['f3' => []]);
        $this->drive->shareerror = '403: The domain policy forbids it';
        $stats = $this->client->syncrecordings($this->googlemeet, true);
        $this->assertSame(1, $stats['inserted']);
        $this->assertSame(0, recording_sharing::files_given((int)$this->googlemeet->id)['f3'] ?? 0);
        $this->resetDebugging();
    }

    /**
     * Without the organiser's own account, or once the organiser lost their place in the course, nothing is given.
     */
    public function test_nothing_is_given_before_the_account_and_capability_checks(): void {
        global $DB;
        $id = $this->recording('f1', ['visible' => 0]);
        $enrol = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);

        $this->client->email = 'personal@example.com';
        $this->teacher_calls('showhide_recording', ['recordingid' => $id]);
        $this->assertSame([], $this->drive->calls);
        $this->client->email = 'organiser@example.com';

        enrol_get_plugin('manual')->unenrol_user($enrol, $this->organiser->id);
        $this->setUser($this->organiser);
        try {
            $this->client->syncrecordings($this->googlemeet, true);
            $this->fail('A sync ran for an organiser who left the course.');
        } catch (local\organiser_exception $e) {
            $this->assertSame('left', $e->problem);
        }
        recording_sharing::queue_for_rows([$id]);
        $this->run_queued();
        $this->assertSame([], $this->drive->calls);

        $this->getDataGenerator()->enrol_user($this->organiser->id, $this->course->id, 'editingteacher');
        recording_sharing::queue_for_rows([$id]);
        $this->run_queued();
        $this->assertTrue($this->drive->is_public('f1'));
    }

    /**
     * An answer that never came may have shared the file: the row says so, and the change is tried again.
     */
    public function test_an_unanswered_change_is_tried_again(): void {
        $id = $this->recording('f1', ['visible' => 1]);
        $this->drive->shareerror = '503: Backend error';
        recording_sharing::queue_for_rows([$id]);
        $task = \core\task\manager::get_adhoc_tasks(update_recording_sharing::class);
        ob_start();
        try {
            reset($task)->execute();
            $this->fail('The task did not ask to run again.');
        } catch (\moodle_exception $e) {
            $this->assertSame('sync_status_failed', $e->errorcode);
        } finally {
            ob_end_clean();
        }
        $this->assertGreaterThan(0, $this->timeshared($id));
        $this->resetDebugging();

        $this->drive->shareerror = '';
        $this->run_queued();
        $this->assertTrue($this->drive->is_public('f1'));
    }

    /**
     * A recording hidden or shown while Drive is being called ends as its row says, though the change itself found
     * nothing to queue.
     */
    public function test_a_change_during_the_call_is_not_lost(): void {
        global $DB;
        $id = $this->recording('f1', ['visible' => 0]);
        $meanwhile = function (string $during, int $visible) use ($id): void {
            $this->drive->meanwhile = function (string $api) use ($during, $visible, $id): void {
                global $DB;
                if ($api !== $during) {
                    return;
                }
                $this->drive->meanwhile = null;
                $DB->set_field('googlemeet_recordings', 'visible', $visible, ['id' => $id]);
                $queued = $DB->count_records('task_adhoc');
                recording_sharing::queue_for_rows([$id]);
                $this->assertSame($queued, $DB->count_records('task_adhoc'), 'The precondition: nothing is due yet.');
            };
        };

        // Shown, and hidden before the plugin recorded that it shares the file.
        $meanwhile('filemetadata', 0);
        $this->teacher_calls('showhide_recording', ['recordingid' => $id]);
        $this->assertNull($this->drive->meanwhile);
        $this->assertFalse($this->drive->is_public('f1'));
        $this->assertLessThan(0, $this->timeshared($id));

        // The control: nobody interferes.
        $this->teacher_calls('showhide_recording', ['recordingid' => $id]);
        $this->assertTrue($this->drive->is_public('f1'));

        // Hidden, and shown again while the permission is being taken back.
        $meanwhile('delete_permission', 1);
        $this->teacher_calls('showhide_recording', ['recordingid' => $id]);
        $this->assertNull($this->drive->meanwhile);
        $this->assertTrue($this->drive->is_public('f1'));
        $this->assertGreaterThan(0, $this->timeshared($id));
    }

    /**
     * A row that changes during every call does not hold the task: it is left for another run.
     */
    public function test_a_row_that_never_rests_is_left_for_later(): void {
        global $DB;
        $id = $this->recording('f1');
        $this->drive->meanwhile = static function (string $api) use ($id): void {
            global $DB;
            if (in_array($api, ['create_permission', 'delete_permission'], true)) {
                $DB->execute('UPDATE {googlemeet_recordings} SET visible = 1 - visible WHERE id = ?', [$id]);
            }
        };
        $this->setUser($this->organiser);
        $result = $this->client->share_recordings($this->googlemeet, ['f1' => 0]);
        $this->assertSame(['left' => ['f1' => 0], 'retry' => true], $result);
        $this->assertLessThan(12, count($this->drive->calls));

        $this->drive->meanwhile = null;
        $result = $this->client->share_recordings($this->googlemeet, ['f1' => 0]);
        $this->assertSame(['left' => [], 'retry' => false], $result);
    }

    /**
     * A restored activity gets its files shared again, by their names on Drive only: a backup can hold any file id
     * and claim that the room led to it or that this site shared it before.
     */
    public function test_a_backup_does_not_vouch_for_a_file(): void {
        global $DB, $USER;
        $this->plan_drive(['f1' => [], 'f2' => ['name' => 'Private call']]);
        $this->recording('f1');
        $this->recording('f2');
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $this->cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->execute_plan();
        $dir = 'googlemeet-sharing-' . random_string(6);
        $path = make_backup_temp_directory($dir);
        $bc->get_results()['backup_destination']->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path);
        $bc->destroy();
        $xml = $path . "/activities/googlemeet_{$this->cmid}/googlemeet.xml";
        file_put_contents(
            $xml,
            str_replace(
                '<source>drivesearch</source>',
                '<source>meetapi</source><timeshared>-5</timeshared>',
                file_get_contents($xml),
                $count
            )
        );
        $this->assertSame(2, $count);

        $rc = new \restore_controller(
            $dir,
            $this->course->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $this->assertSame(4, $DB->count_records('googlemeet_recordings'));
        $this->assertSame(0, $DB->count_records_select('googlemeet_recordings', 'timeshared <> 0'));

        $this->run_queued();
        $this->assertTrue($this->drive->is_public('f1'));
        $this->assertFalse($this->drive->is_public('f2'));
    }
}
