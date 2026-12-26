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
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\erased_texts;
use mod_googlemeet\local\recording_cleanup;
use mod_googlemeet\local\recording_link;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recording_sharing;
use mod_googlemeet\local\recordings;
use mod_googlemeet\output\recordings_list;
use mod_googlemeet\privacy\provider;
use mod_googlemeet\task\update_recording_sharing;
use mod_googlemeet\tests\impatient_file_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_drive_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/impatient_file_lock_factory.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/offline_issuer.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * What the rest of the plugin does with a recording linked by hand: the sync, the texts, the sharing, an erasure,
 * a copy and the page.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_link::class)]
#[CoversClass(client::class)]
#[CoversClass(recordings::class)]
#[CoversClass(recording_cleanup::class)]
#[CoversClass(recording_sharing::class)]
#[CoversClass(erased_texts::class)]
#[CoversClass(recordings_list::class)]
#[CoversClass(provider::class)]
#[CoversClass(\restore_googlemeet_activity_structure_step::class)]
final class recording_link_effects_test extends \advanced_testcase {
    use offline_issuer;

    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Organiser, an editing teacher, who acts. */
    private $organiser;

    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var int[] Ids of two past sessions of the activity, a day apart. */
    private array $sessions;

    /** @var int Start of the first session. */
    private int $t0;

    /** @var recording_locator_fake_drive_service The organiser's Drive. */
    private $drive;

    /** @var recording_locator_testable_client Client of the organiser. */
    private $client;

    /**
     * An activity called "Room" with two past sessions, and the organiser's Drive behind every client.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('recordingsources', 'meetapi,drivesearch', 'googlemeet');
        set_config('makerecordingspublic', 0, 'googlemeet');
        set_config('ai_autogenerate', 0, 'googlemeet');
        $this->course = $this->getDataGenerator()->create_course();
        $this->organiser = $this->getDataGenerator()->create_and_enrol(
            $this->course,
            'editingteacher',
            ['email' => 'organiser@example.com']
        );
        set_user_preference(scope::PREF_GRANTED, time(), $this->organiser->id);
        $this->t0 = intdiv(time() - 3 * DAYSECS, HOURSECS) * HOURSECS;
        [$this->googlemeet, $this->sessions] = $this->activity('Room', $this->course);
        $this->plan_drive(['v1' => []]);
        recording_link::set_client_factory(fn() => $this->client);
        recording_sharing::set_client_factory(fn() => $this->client);
        $this->setUser($this->organiser);
    }

    /**
     * Restore the real clients (static state shared by every test).
     */
    protected function tearDown(): void {
        recording_link::set_client_factory(null);
        recording_sharing::set_client_factory(null);
        parent::tearDown();
    }

    /**
     * An activity of the organiser with two past sessions.
     *
     * @param string $name Name.
     * @param \stdClass $course Course.
     * @return array [activity record, session ids]
     */
    private function activity(string $name, \stdClass $course): array {
        global $DB;
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id, 'name' => $name,
            'url' => 'https://meet.google.com/abc-defg-hij', 'creatoremail' => 'organiser@example.com']);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $sessions = [];
        foreach ([$this->t0, $this->t0 + DAYSECS] as $start) {
            $sessions[] = (int)$DB->insert_record('googlemeet_events', (object)[
                'googlemeetid' => $gm->id, 'eventdate' => $start, 'duration' => HOURSECS, 'timemodified' => $start]);
        }
        return [$DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST), $sessions];
    }

    /**
     * Fill the organiser's Drive and the room's meeting records.
     *
     * @param array $files Drive id => metadata that differs from an own video whose name says nothing of the room.
     * @param array $lists More answers of the Drive double, by query kind.
     * @param array $meet Conferences and artifacts of {@see recording_locator_fake_meet_source}.
     * @param array $exports Exported documents.
     * @param array $downloads Downloaded files.
     * @return void
     */
    private function plan_drive(
        array $files,
        array $lists = [],
        array $meet = [[], []],
        array $exports = [],
        array $downloads = []
    ): void {
        foreach ($files as $id => $file) {
            $files[$id] = $file + ['id' => $id, 'name' => 'lesson.mp4', 'mimeType' => 'video/mp4', 'permissionIds' => ['owner'],
                'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $this->t0 + HOURSECS), 'trashed' => false,
                'videoMediaMetadata' => ['durationMillis' => '2400000'],
                'webViewLink' => "https://drive.google.com/file/d/{$id}/view", 'owners' => [['me' => true]]];
        }
        $this->drive = new recording_locator_fake_drive_service(
            $lists + ['videos' => [], 'ownvideos' => array_values($files)],
            $files,
            $exports,
            $downloads
        );
        $this->client = recording_locator_testable_client::make($this->drive, new recording_locator_fake_meet_source(...$meet));
    }

    /**
     * Link a video through the web service, as the organiser.
     *
     * @param string $driveid Drive id.
     * @param int|null $sessionid Session, the first one when null.
     * @param \stdClass|null $googlemeet Activity, the one of the test when null.
     * @return \stdClass The stored row.
     */
    private function link(string $driveid = 'v1', ?int $sessionid = null, ?\stdClass $googlemeet = null): \stdClass {
        global $DB;
        $this->setUser($this->organiser);
        $_POST['sesskey'] = sesskey();
        $googlemeet = $googlemeet ?? $this->googlemeet;
        $result = external_api::call_external_function('mod_googlemeet_link_recording', [
            'coursemoduleid' => (int)get_coursemodule_from_instance('googlemeet', $googlemeet->id)->id,
            'driveid' => $driveid,
            'sessionid' => $sessionid ?? $this->sessions[0],
        ]);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return $DB->get_record('googlemeet_recordings', ['id' => $result['data']['recordingid']], '*', MUST_EXIST);
    }

    /**
     * Unlink a recording through the web service, as the organiser.
     *
     * @param int $id Recording id.
     * @return void
     */
    private function unlink(int $id): void {
        $this->setUser($this->organiser);
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function('mod_googlemeet_unlink_recording', [
            'coursemoduleid' => (int)get_coursemodule_from_instance('googlemeet', $this->googlemeet->id)->id,
            'recordingid' => $id,
        ]);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
    }

    /**
     * Run a sync of an activity as the organiser.
     *
     * @param \stdClass|null $googlemeet Activity, the one of the test when null.
     * @param bool $deferenrichment Leave the texts to the enrichment task.
     * @return array Stats.
     */
    private function sync(?\stdClass $googlemeet = null, bool $deferenrichment = false): array {
        $this->setUser($this->organiser);
        return $this->client->syncrecordings($googlemeet ?? $this->googlemeet, true, $deferenrichment);
    }

    /**
     * One conference of the second day whose recording is the file.
     *
     * @param string $fileid Drive id.
     * @param string $docid Notes and transcript document, '' for none.
     * @return array [conferences, artifacts]
     */
    private function conference(string $fileid, string $docid = ''): array {
        $start = $this->t0 + DAYSECS;
        $doc = $docid === '' ? [] : [['name' => 'd', 'state' => 'FILE_GENERATED', 'start' => 0, 'end' => 0, 'fileid' => $docid,
            'exporturi' => '']];
        return [
            [['name' => 'conferenceRecords/c1', 'start' => $start, 'end' => $start + 3000]],
            ['conferenceRecords/c1' => ['recordings' => [['name' => 'r', 'state' => 'FILE_GENERATED', 'start' => $start,
                'end' => $start + 3000, 'fileid' => $fileid, 'exporturi' => '']], 'transcripts' => $doc, 'smartnotes' => $doc]],
        ];
    }

    /**
     * What the organiser chose stays: neither a search that misses the file nor a meeting record of another
     * session changes the row. A row the sync found itself (the control) takes the session Meet names.
     */
    public function test_the_sync_leaves_a_linked_recording_as_it_is(): void {
        global $DB;
        $before = $this->link();
        $stats = $this->sync();
        $this->assertSame([0, 0, 1], [$stats['inserted'], $stats['trashed'], $stats['missing']]);
        $this->assertEquals($before, $DB->get_record('googlemeet_recordings', ['id' => $before->id]));

        $this->plan_drive(['v1' => []], [], $this->conference('v1'));
        $stats = $this->sync();
        $this->assertSame([0, 0], [$stats['inserted'], $stats['updated']]);
        $this->assertEquals($before, $DB->get_record('googlemeet_recordings', ['id' => $before->id]));

        $DB->set_field('googlemeet_recordings', 'source', 'drivesearch', ['id' => $before->id]);
        $this->assertSame(1, $this->sync()['updated']);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $before->id]);
        $this->assertEquals(['meetapi', $this->sessions[1]], [$row->source, $row->sessionid]);
    }

    /**
     * A link waits for the sync of the activity: one that already read the rows would store the file twice.
     */
    public function test_linking_waits_for_the_sync(): void {
        global $CFG, $DB;
        $CFG->lock_factory = impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('sync_' . $this->googlemeet->id, 0);
        $context = \context_module::instance(get_coursemodule_from_instance('googlemeet', $this->googlemeet->id)->id);
        try {
            recording_link::link($this->googlemeet, $context, 'v1', $this->sessions[0]);
            $this->fail('The link did not wait.');
        } catch (\moodle_exception $e) {
            $this->assertSame('linkrecording_busy', $e->errorcode);
        } finally {
            $lock->release();
        }
        $this->assertSame(0, $DB->count_records('googlemeet_recordings'));
        // Control: once the sync is over.
        recording_link::link($this->googlemeet, $context, 'v1', $this->sessions[0]);
        $this->assertSame(1, $DB->count_records('googlemeet_recordings'));
    }

    /**
     * What another request stored while Google was asked is seen: the rows are read again under the lock.
     */
    public function test_a_file_stored_meanwhile_is_not_stored_twice(): void {
        global $DB;
        $this->drive->meanwhile = function (string $api): void {
            $this->drive->meanwhile = null;
            $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
                'googlemeetid' => $this->googlemeet->id, 'recordingid' => 'v1']);
        };
        $context = \context_module::instance(get_coursemodule_from_instance('googlemeet', $this->googlemeet->id)->id);
        try {
            recording_link::link($this->googlemeet, $context, 'v1', $this->sessions[0]);
            $this->fail('Stored twice.');
        } catch (\moodle_exception $e) {
            $this->assertSame('linkrecording_alreadylinked', $e->errorcode);
        }
        $this->assertSame(1, $DB->count_records('googlemeet_recordings'));
    }

    /**
     * An unlinked recording does not come back to its activity by a sync, and is free for another of the course.
     *
     * One deleted for good (the control) is kept from both: the students are the same. It still is when it was linked
     * again and unlinked.
     *
     * @param string[] $steps What is done with it, in order: 'delete', 'link', 'unlink'.
     * @param int $elsewhere Recordings the other activity's sync stores.
     */
    #[DataProvider('ways_to_remove')]
    public function test_what_the_syncs_do_with_a_removed_recording(array $steps, int $elsewhere): void {
        global $DB;
        $named = ['name' => 'Room - Recording', 'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $this->t0 + HOURSECS)];
        $this->plan_drive(['v1' => $named], ['videos' => [$named + ['id' => 'v1', 'permissionIds' => ['owner'],
            'videoMediaMetadata' => ['durationMillis' => '2400000'], 'webViewLink' => 'https://drive.google.com/file/d/v1/view']]]);
        $row = $this->link();
        foreach ($steps as $step) {
            match ($step) {
                'delete' => recording_cleanup::purge_recordings([(int)$row->id], null),
                'link' => $this->link(),
                'unlink' => $this->unlink((int)$row->id),
            };
        }
        [$other] = $this->activity('Room', $this->course);

        $stats = $this->sync();
        $this->assertSame([0, 0], [$stats['inserted'], $stats['restored']]);
        $this->assertSame(1, (int)$DB->get_field('googlemeet_recordings', 'deleted', ['id' => $row->id]));
        $this->assertSame($elsewhere, $this->sync($other)['inserted']);
    }

    /**
     * How a recording leaves an activity.
     *
     * @return array
     */
    public static function ways_to_remove(): array {
        return [
            'unlinked' => [['unlink'], 1],
            'unlinked twice' => [['unlink', 'link', 'unlink'], 1],
            'deleted for good' => [['delete'], 0],
            'deleted for good, then linked and unlinked' => [['delete', 'link', 'unlink'], 0],
            'the same, twice' => [['delete', 'link', 'unlink', 'link', 'unlink'], 0],
        ];
    }

    /**
     * The texts of a linked recording are read: the organiser stands for the file, whatever its name.
     *
     * Its name can be any, so only a caption file named exactly like it is taken.
     */
    public function test_the_texts_of_a_linked_recording(): void {
        global $DB;
        $caption = fn(string $id, string $name): array => ['id' => $id, 'name' => $name, 'mimeType' => 'text/plain'];
        $private = $caption('private', 'Private lesson plan.txt');
        $this->plan_drive(['v1' => []], ['captions' => [$private]], [[], []], [], ['private' => 'My private notes']);
        $row = $this->link();
        $this->client->enrich_recordings($this->googlemeet, [(int)$row->id]);
        $this->assertNull($DB->get_field('googlemeet_recordings', 'transcripttext', ['id' => $row->id]));
        $this->assertContains('list', $this->drive->apis());

        $own = $caption('own', 'LESSON.txt');
        $downloads = ['private' => 'My private notes', 'own' => 'What was said'];
        $this->plan_drive(['v1' => []], ['captions' => [$private, $own]], [[], []], [], $downloads);
        $this->client->enrich_recordings($this->googlemeet, [(int)$row->id]);
        $this->assertSame('What was said', $DB->get_field('googlemeet_recordings', 'transcripttext', ['id' => $row->id]));

        // The same for a sync that reads the texts itself.
        $DB->set_field('googlemeet_recordings', 'transcripttext', null, ['id' => $row->id]);
        $listed = ['videos' => [['id' => 'v1', 'name' => 'lesson.mp4', 'permissionIds' => ['owner'],
            'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $this->t0 + HOURSECS),
            'videoMediaMetadata' => ['durationMillis' => '2400000'], 'webViewLink' => 'https://drive.google.com/file/d/v1/view']]];
        $this->plan_drive(['v1' => []], ['captions' => [$private]] + $listed, [[], []], [], $downloads);
        $this->sync();
        $this->assertNull($DB->get_field('googlemeet_recordings', 'transcripttext', ['id' => $row->id]));
        $this->plan_drive(['v1' => []], ['captions' => [$private, $own]] + $listed, [[], []], [], $downloads);
        $this->sync();
        $this->assertSame('What was said', $DB->get_field('googlemeet_recordings', 'transcripttext', ['id' => $row->id]));
    }

    /**
     * Notes are searched by name only for a linked video that still has the date Meet writes: those of any meeting
     * called like "lesson.mp4" would be taken.
     */
    public function test_the_notes_of_a_linked_recording(): void {
        global $DB;
        $dated = 'Physics - 2026/12/20 10:00 GMT-03:00';
        $doc = fn(string $id, string $name): array => ['id' => $id, 'name' => $name . ' - Notes by Gemini',
            'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $this->t0 + HOURSECS)];
        $lists = ['docs' => [$doc('other', 'lesson'), $doc('own', $dated)]];
        $exports = ['other|text/html' => '<p>Another meeting</p>', 'own|text/html' => '<p>This class</p>',
            'own|text/plain' => 'This class'];
        $video = fn(string $id, string $name): array => ['id' => $id, 'name' => $name, 'permissionIds' => ['owner'],
            'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $this->t0 + HOURSECS),
            'videoMediaMetadata' => ['durationMillis' => '2400000'], 'webViewLink' => "https://drive.google.com/file/d/{$id}/view"];
        $files = ['v1' => [], 'v2' => ['name' => $dated . ' - Recording']];
        $this->plan_drive($files, $lists, [[], []], $exports);
        $ids = ['v1' => (int)$this->link('v1')->id, 'v2' => (int)$this->link('v2', $this->sessions[1])->id];
        $notes = fn(string $id): ?string => $DB->get_field('googlemeet_recordings', 'notestext', ['id' => $ids[$id]]);

        $this->client->enrich_recordings($this->googlemeet, array_values($ids));
        $this->assertNull($notes('v1'));
        $this->assertStringContainsString('This class', $notes('v2'));

        // The same for a sync that reads the texts itself.
        $DB->set_field('googlemeet_recordings', 'notestext', null, ['id' => $ids['v2']]);
        $DB->set_field('googlemeet_recordings', 'notesdocid', null, ['id' => $ids['v2']]);
        $lists['videos'] = [$video('v1', 'lesson.mp4'), $video('v2', $dated . ' - Recording')];
        $this->plan_drive($files, $lists, [[], []], $exports);
        $this->sync();
        $this->assertNull($notes('v1'));
        $this->assertStringContainsString('This class', $notes('v2'));
    }

    /**
     * A document Google Meet names later for a linked recording is read, as for one Meet found.
     */
    public function test_a_document_meet_names_later_is_read(): void {
        global $DB;
        $row = $this->link();
        $exports = ['doc|text/plain' => 'What was said', 'doc|text/html' => '<p>Summary</p>'];
        $this->plan_drive(['v1' => []], [], $this->conference('v1', 'doc'), $exports);
        $this->sync(null, true);
        $this->assertSame('doc', $DB->get_field('googlemeet_recordings', 'transcriptfileid', ['id' => $row->id]));
        $this->client->enrich_recordings($this->googlemeet, [(int)$row->id]);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $row->id]);
        $this->assertSame('What was said', $row->transcripttext);
        $this->assertSame('manual', $row->source);
    }

    /**
     * A linked file is shared like one Meet found, and taken back when it is unlinked. A row of the name search
     * whose file name says nothing of the room (the control) is not shared.
     */
    public function test_the_sharing_of_a_linked_recording(): void {
        global $DB;
        set_config('makerecordingspublic', 1, 'googlemeet');
        $row = $this->link();
        $this->run_sharing();
        $this->assertTrue($this->drive->is_public('v1'));
        $this->unlink((int)$row->id);
        $this->run_sharing();
        $this->assertFalse($this->drive->is_public('v1'));

        $this->plan_drive(['v2' => []]);
        $found = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $this->googlemeet->id, 'recordingid' => 'v2']);
        recording_sharing::queue_for_rows([(int)$found->id]);
        $this->run_sharing();
        $this->assertFalse($this->drive->is_public('v2'));
        $DB->set_field('googlemeet_recordings', 'source', 'manual', ['id' => $found->id]);
        recording_sharing::queue_for_rows([(int)$found->id]);
        $this->run_sharing();
        $this->assertTrue($this->drive->is_public('v2'));
    }

    /**
     * Undoing a link takes back the organiser's word: another activity that finds the file by a name nobody saved
     * does not share it, as it does not share one that was never linked.
     */
    public function test_an_unlinked_file_is_not_shared_by_another_activity(): void {
        global $DB;
        set_config('makerecordingspublic', 1, 'googlemeet');
        $row = $this->link();
        $this->run_sharing();
        $this->assertTrue($this->drive->is_public('v1'));
        $this->unlink((int)$row->id);
        $this->run_sharing();

        [$other] = $this->activity('Another', $this->course);
        $found = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $other->id, 'recordingid' => 'v1']);
        recording_sharing::queue_for_rows([(int)$found->id]);
        $this->run_sharing();
        $this->assertFalse($this->drive->is_public('v1'));
        // Control: linked there by the organiser, it is.
        $DB->delete_records('googlemeet_recordings', ['id' => $found->id]);
        $this->link('v1', 0, $other);
        $this->run_sharing();
        $this->assertTrue($this->drive->is_public('v1'));
    }

    /**
     * Run the queued permission changes.
     *
     * @return void
     */
    private function run_sharing(): void {
        $this->setAdminUser();
        ob_start();
        $this->runAdhocTasks(update_recording_sharing::class);
        ob_end_clean();
        $this->setUser($this->organiser);
    }

    /**
     * Texts erased under the Privacy API do not come back because the file is linked again.
     *
     * The mark survives the deletion for good, reaches a recording already deleted, and holds in another
     * activity the same file is linked to.
     *
     * @param string $when When the activity is erased: 'before' the recording is deleted for good, or 'after'.
     */
    #[DataProvider('erasure_moments')]
    public function test_erased_texts_stay_erased(string $when): void {
        global $DB;
        $exports = ['doc|text/plain' => 'Ana said', 'doc|text/html' => '<p>Ana said</p>'];
        $captions = ['captions' => [['id' => 'cap', 'name' => 'lesson.txt', 'mimeType' => 'text/plain']]];
        $plan = fn() => $this->plan_drive(['v1' => []], $captions, [[], []], $exports, ['cap' => 'Ana said']);
        $plan();
        $row = $this->link();
        $context = \context_module::instance(get_coursemodule_from_instance('googlemeet', $this->googlemeet->id)->id);
        $steps = [
            fn() => provider::delete_data_for_all_users_in_context($context),
            fn() => $this->unlink((int)$row->id),
        ];
        foreach ($when === 'before' ? $steps : array_reverse($steps) as $step) {
            $step();
        }
        $this->assertSame('purged', $DB->get_field('googlemeet_recordings', 'trashreason', ['id' => $row->id]));

        [$other, $othersessions] = $this->activity('Another', $this->getDataGenerator()->create_course());
        $this->getDataGenerator()->enrol_user($this->organiser->id, $other->course, 'editingteacher');
        foreach ([[null, null], [$other, $othersessions[0]]] as [$googlemeet, $sessionid]) {
            $linked = $this->link('v1', $sessionid, $googlemeet);
            $this->assertTrue(erased_texts::is_erased($linked));
            $this->client->enrich_recordings($googlemeet ?? $this->googlemeet, [(int)$linked->id]);
            $this->assertNull($DB->get_field('googlemeet_recordings', 'transcripttext', ['id' => $linked->id]));
        }

        // Control: the texts of a file nobody erased are read by the same steps.
        $this->plan_drive(['v2' => []], $captions, [[], []], $exports, ['cap' => 'Ana said']);
        $linked = $this->link('v2');
        $this->client->enrich_recordings($this->googlemeet, [(int)$linked->id]);
        $this->assertSame('Ana said', $DB->get_field('googlemeet_recordings', 'transcripttext', ['id' => $linked->id]));
    }

    /**
     * When the erasure comes.
     *
     * @return array
     */
    public static function erasure_moments(): array {
        return ['before the recording is deleted' => ['before'], 'after' => ['after']];
    }

    /**
     * A sync marks the row too when it finds a file whose texts were erased elsewhere, and cuts a name too long
     * for the column instead of stopping.
     */
    public function test_a_row_the_sync_stores_takes_the_mark_and_a_long_name(): void {
        global $DB;
        $gen = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        [$elsewhere] = $this->activity('Elsewhere', $this->getDataGenerator()->create_course());
        $gen->create_recording(['googlemeetid' => $elsewhere->id, 'recordingid' => 'v1', 'deleted' => 1,
            'trashreason' => 'purged', 'transcriptfileid' => provider::TEXT_ERASED, 'notesdocid' => provider::TEXT_ERASED]);
        $file = fn(string $id): \stdClass => (object)['recordingId' => $id, 'name' => str_repeat('ã', 300), 'createdTime' => time(),
            'duration' => '1:00', 'webViewLink' => 'https://drive.google.com/file/d/x/view', 'transcripttext' => 'Ana said',
            'transcriptfileid' => 'cap', 'notestext' => '<p>Ana</p>', 'notesdocid' => 'doc'];
        recordings::sync_recordings($this->googlemeet->id, [$file('v1'), $file('v2')]);
        $rows = $DB->get_records('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id]);
        $rows = array_column($rows, null, 'recordingid');
        $this->assertTrue(erased_texts::is_erased($rows['v1']));
        $this->assertNull($rows['v1']->transcripttext);
        $this->assertNull($rows['v1']->notestext);
        $this->assertSame(['Ana said', 'cap'], [$rows['v2']->transcripttext, $rows['v2']->transcriptfileid]);
        $this->assertSame(str_repeat('ã', 255), $rows['v2']->name);
    }

    /**
     * A copy does not say that the organiser linked its recordings, or a backup could name any file and have it
     * read and shared; what was unlinked and what was erased does travel.
     */
    public function test_a_copy_of_the_activity(): void {
        global $DB;
        $this->plan_drive(['v1' => [], 'v2' => [], 'v3' => []]);
        $this->link('v1');
        $this->unlink((int)$this->link('v2', $this->sessions[1])->id);
        $purged = (int)$this->link('v3', $this->sessions[1])->id;
        recording_cleanup::purge_recordings([$purged], null);
        $DB->set_field('googlemeet_recordings', 'transcriptfileid', provider::TEXT_ERASED, ['id' => $purged]);

        $this->setAdminUser();
        $cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, 0, false, MUST_EXIST);
        $copy = \core_courseformat\formatactions::cm((int)$this->course->id)->duplicate((int)$cm->id);
        $rows = array_column($DB->get_records('googlemeet_recordings', ['googlemeetid' => $copy->instance]), null, 'recordingid');
        $this->assertCount(3, $rows);
        $this->assertSame('drivesearch', $rows['v1']->source);
        $this->assertFalse(recording_locator::vouches($rows['v1']->source));
        $this->assertSame(['purged', 'purged'], [$rows['v2']->trashreason, $rows['v3']->trashreason]);
        $this->assertGreaterThan(0, (int)$rows['v2']->timelinked);
        $this->assertSame(0, (int)$rows['v3']->timelinked);
        $this->assertSame([false, true], [erased_texts::is_erased($rows['v2']), erased_texts::is_erased($rows['v3'])]);
    }

    /**
     * A backup older than an erasure brings back neither the texts nor the analysis made from them: a row of the
     * file on the site says so. Without such a row (the control) both are restored.
     */
    public function test_a_backup_older_than_an_erasure(): void {
        global $DB;
        $gen = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        [$elsewhere] = $this->activity('Elsewhere', $this->getDataGenerator()->create_course());
        $gen->create_recording(['googlemeetid' => $elsewhere->id, 'recordingid' => 'v1',
            'transcriptfileid' => provider::TEXT_ERASED, 'notesdocid' => provider::TEXT_ERASED]);
        foreach (['v1', 'v2'] as $driveid) {
            $id = $gen->create_recording(['googlemeetid' => $this->googlemeet->id, 'recordingid' => $driveid])->id;
            $gen->create_ai_analysis(['recordingid' => $id]);
        }
        $this->setAdminUser();
        $cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, 0, false, MUST_EXIST);
        $copy = \core_courseformat\formatactions::cm((int)$this->course->id)->duplicate((int)$cm->id);
        $rows = array_column($DB->get_records('googlemeet_recordings', ['googlemeetid' => $copy->instance]), null, 'recordingid');
        $state = fn(string $driveid): array => [erased_texts::is_erased($rows[$driveid]),
            $DB->record_exists('googlemeet_ai_analysis', ['recordingid' => $rows[$driveid]->id])];
        $this->assertSame([true, false], $state('v1'));
        $this->assertSame([false, true], $state('v2'));
    }

    /**
     * The dialogue offers the past sessions, newest first, and starts at the newest one without a class recording.
     */
    public function test_the_sessions_offered(): void {
        global $DB;
        $future = $DB->insert_record('googlemeet_events', (object)['googlemeetid' => $this->googlemeet->id,
            'eventdate' => time() + DAYSECS, 'duration' => HOURSECS, 'timemodified' => time()]);
        $offered = fn(): array => array_map(
            fn(array $session): array => [$session['id'], $session['text'] !== $session['label'], $session['selected']],
            recording_link::dialogue_context($this->googlemeet)['sessions']
        );
        $this->assertSame([[$this->sessions[1], true, true], [$this->sessions[0], true, false]], $offered());

        $gen = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $record = fn(int $sessionid, array $fields = []) => $gen->create_recording(
            $fields + ['googlemeetid' => $this->googlemeet->id, 'sessionid' => $sessionid]
        );
        // Another video of the meeting is no class, nor is one in the trash.
        $record($this->sessions[1], ['placement' => 'extra']);
        $record($this->sessions[1], ['deleted' => 1]);
        $this->assertSame([[$this->sessions[1], true, true], [$this->sessions[0], true, false]], $offered());
        $record($this->sessions[1], ['visible' => 0]);
        $this->assertSame([[$this->sessions[1], false, false], [$this->sessions[0], true, true]], $offered());
        $record($this->sessions[0]);
        $this->assertSame([[$this->sessions[1], false, true], [$this->sessions[0], false, false]], $offered());
        $this->assertNotContains((int)$future, array_column($offered(), 0));
    }

    /**
     * "Unlink" is offered for a recording linked by hand, to whoever may delete recordings.
     */
    public function test_unlink_is_offered_for_linked_recordings(): void {
        global $DB;
        $this->configure_offline_issuer();
        $gen = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $gen->create_recording(['googlemeetid' => $this->googlemeet->id, 'name' => 'Found by the sync']);
        $linked = $this->link();
        $extra = $gen->create_recording(['googlemeetid' => $this->googlemeet->id, 'source' => 'manual', 'placement' => 'extra']);
        $cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $offered = function () use ($cm, $context): array {
            global $PAGE;
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $cm->id]);
            $PAGE->set_context($context);
            ob_start();
            recordings_list::print_recordings($this->googlemeet, $cm, $context);
            preg_match_all('/googlemeet-unlink-recording" data-id="(\d+)"/', ob_get_clean(), $matches);
            return array_map('intval', $matches[1]);
        };
        $this->assertEqualsCanonicalizing([(int)$linked->id, (int)$extra->id], $offered());

        $role = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('mod/googlemeet:removerecording', CAP_PROHIBIT, $role, $context->id, true);
        $this->assertSame([], $offered());
    }
}
