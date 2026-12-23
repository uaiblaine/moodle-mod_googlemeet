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
use mod_googlemeet\local\recording_cleanup;
use mod_googlemeet\local\recordings;
use mod_googlemeet\output\recordings_list;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/backup_restore_testable_client.php');

/**
 * A recording a person trashed or deleted for good never comes back through a sync.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recordings::class)]
#[CoversClass(recording_cleanup::class)]
#[CoversClass(client::class)]
#[CoversClass(recordings_list::class)]
#[CoversClass(\mod_googlemeet_external::class)]
final class recording_tombstone_test extends \advanced_testcase {
    /** @var \stdClass Activity. */
    private $googlemeet;

    /** @var \stdClass Course module. */
    private $cm;

    /**
     * An activity, as the administrator.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ai_autogenerate', 0, 'googlemeet');
        $course = $this->getDataGenerator()->create_course();
        $this->googlemeet = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id, 'name' => 'Room']);
        $this->cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, $course->id, false, MUST_EXIST);
    }

    /**
     * Store a recording with everything a sync can learn about it.
     *
     * @param string $driveid Drive id.
     * @param array $fields Other fields.
     * @return int Row id.
     */
    private function recording(string $driveid, array $fields = []): int {
        return (int)$this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording($fields + [
            'googlemeetid' => $this->googlemeet->id, 'recordingid' => $driveid, 'name' => 'Secret name', 'trashreason' => '',
            'transcripttext' => 'Secret transcript', 'transcriptfileid' => 'secretdoc', 'notestext' => '<p>Secret notes</p>',
            'notesdocid' => 'secretnotes', 'notesreviewed' => 1, 'sessionid' => 7, 'conferencerecord' => 'conferenceRecords/secret',
            'recordingstart' => 100, 'recordingend' => 200, 'durationseconds' => 3600])->id;
    }

    /**
     * Run a sync that finds the given files.
     *
     * @param string[] $driveids Drive ids.
     * @return array Stats.
     */
    private function sync(array $driveids): array {
        $files = array_map(static fn(string $id) => (object)['recordingId' => $id, 'name' => 'Found again', 'createdTime' => time(),
            'duration' => '10:00', 'webViewLink' => "https://drive.google.com/file/d/{$id}/view", 'notestext' => '<p>New</p>',
            'notesdocid' => 'n'], $driveids);
        return recordings::sync_recordings($this->googlemeet->id, $files)['stats'];
    }

    /**
     * Call a web service of the recording list.
     *
     * @param string $function Function name without the plugin prefix.
     * @param int $id Row id.
     * @return array Result of call_external_function().
     */
    private function ws(string $function, int $id): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function(
            "mod_googlemeet_{$function}",
            ['recordingid' => $id, 'coursemoduleid' => $this->cm->id]
        );
    }

    /**
     * The sync restores what the sync trashed, whatever else happens to be in the trash.
     */
    public function test_sync_restores_only_what_the_sync_trashed(): void {
        global $DB;
        $manual = $this->recording('manual');
        $this->assertFalse($this->ws('trash_recording', $manual)['error']);
        $sync = $this->recording('sync', ['deleted' => 1, 'timedeleted' => 5, 'trashreason' => 'sync']);
        $unknown = $this->recording('unknown', ['deleted' => 1, 'timedeleted' => 5]);

        $stats = $this->sync(['manual', 'sync', 'unknown']);

        $this->assertSame([1, 0], [$stats['restored'], $stats['inserted']]);
        $deleted = $DB->get_records_menu('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id], '', 'id, deleted');
        $this->assertEquals([$manual => 1, $sync => 0, $unknown => 1], $deleted);
        $this->assertSame('Secret name', $DB->get_field('googlemeet_recordings', 'name', ['id' => $manual]));

        // A person may still take it out of the trash.
        $this->assertFalse($this->ws('restore_recording', $manual)['error']);
        $this->assertSame(0, (int)$DB->get_field('googlemeet_recordings', 'deleted', ['id' => $manual]));
    }

    /**
     * A recording a teacher trashes while the sync asks Drive about it keeps the teacher's reason.
     */
    public function test_sync_does_not_take_over_a_teachers_trash(): void {
        global $DB;
        $id = $this->recording('gone');
        $gone = function (array $driveids) use ($id): array {
            $this->ws('trash_recording', $id);
            return $driveids;
        };
        recordings::sync_recordings($this->googlemeet->id, [], false, $gone);
        $this->assertSame('manual', $DB->get_field('googlemeet_recordings', 'trashreason', ['id' => $id]));
    }

    /**
     * Deleting for good, by the web service or by the retention task, leaves a row that holds the Drive id and
     * nothing else, that the next sync respects, and that no page, count, service or backup shows.
     *
     * @param bool $bytask Whether the retention task purges.
     */
    #[DataProvider('purge_provider')]
    public function test_a_purged_recording_stays_gone(bool $bytask): void {
        global $DB, $PAGE;
        $id = $this->recording('gone');
        $kept = $this->recording('kept', ['name' => 'Kept name']);
        $this->ws('trash_recording', $id);
        if ($bytask) {
            $DB->set_field('googlemeet_recordings', 'timedeleted', time() - 90 * DAYSECS, ['id' => $id]);
            ob_start();
            (new task\purge_trash())->execute();
            ob_end_clean();
        } else {
            $this->assertFalse($this->ws('purge_recording', $id)['error']);
        }

        $row = $DB->get_record('googlemeet_recordings', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame(['gone', 'purged', 1, 0], [$row->recordingid, $row->trashreason, (int)$row->deleted, (int)$row->visible]);
        $expected = ['id', 'googlemeetid', 'recordingid', 'deleted', 'trashreason', 'timedeleted', 'timemodified', 'source',
            'placement'];
        $this->assertSame([], array_diff(array_keys(array_filter((array)$row)), $expected), 'A field was not emptied.');

        $stats = $this->sync(['gone', 'kept']);
        $this->assertSame([0, 0], [$stats['restored'], $stats['inserted']]);
        $this->assertEquals($row, $DB->get_record('googlemeet_recordings', ['id' => $id]));

        foreach (['restore_recording', 'purge_recording', 'trash_recording', 'showhide_recording'] as $function) {
            $result = $this->ws($function, $id);
            $this->assertSame('recordingnotfound', $result['exception']->errorcode ?? '', $function);
        }
        $this->assertSame(1, recordings::count_recordings(['googlemeetid' => $this->googlemeet->id]));
        $this->assertCount(1, recordings::list_recordings(['googlemeetid' => $this->googlemeet->id]));
        $this->assertSame([], recordings::missing_documents((int)$this->googlemeet->id));
        $this->assertSame([], recording_cleanup::find_orphans()['recordings']);

        // What somebody still wrote about it is an orphan, as when the row was deleted.
        $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_ai_analysis(['recordingid' => $id]);
        set_user_preference('mod_googlemeet_lastjump_' . $id, 5);
        set_user_preference('mod_googlemeet_lastjump_' . $kept, 5);
        $orphans = recording_cleanup::find_orphans();
        $this->assertCount(1, $orphans['analysis']);
        $this->assertSame(['mod_googlemeet_lastjump_' . $id], $orphans['preferences']);
    }

    /**
     * The two ways to delete for good.
     *
     * @return array
     */
    public static function purge_provider(): array {
        return ['web service' => [false], 'retention task' => [true]];
    }

    /**
     * The trash of the page lists a recording trashed by hand and not one deleted for good.
     */
    public function test_the_trash_does_not_list_a_purged_recording(): void {
        global $DB;
        $trashed = $this->recording('a', ['name' => 'In the trash', 'deleted' => 1, 'timedeleted' => 5, 'trashreason' => 'manual']);
        $purged = $this->recording('b', ['deleted' => 1, 'timedeleted' => 5, 'trashreason' => 'manual']);
        $this->ws('purge_recording', $purged);
        $this->assertSame([$trashed], array_map(static fn($row) => (int)$row->id, array_values(
            recording_cleanup::trashed_recordings((int)$this->googlemeet->id)
        )));
    }

    /**
     * What a person trashed or deleted for good in one activity stays out of the others of the course, whose students
     * are the same; another course may have the file. An active recording, or one the sync trashed, keeps it from both.
     */
    public function test_a_deletion_holds_for_the_course(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $other = $gen->create_module('googlemeet', ['course' => $this->cm->course, 'name' => 'Room']);
        $away = $gen->create_module('googlemeet', ['course' => $gen->create_course()->id, 'name' => 'Room']);
        $client = (new \ReflectionClass(backup_restore_testable_client::class))->newInstanceWithoutConstructor();
        $found = static fn(int $id): int => count($client->filter_for_test(
            [(object)['id' => 'file', 'name' => 'Room - Recording']],
            '',
            'Room',
            $id
        ));
        $all = fn(): array => array_map($found, [(int)$this->googlemeet->id, (int)$other->id, (int)$away->id]);
        $id = $this->recording('file');
        $this->assertSame([1, 0, 0], $all());
        $DB->update_record('googlemeet_recordings', (object)['id' => $id, 'deleted' => 1, 'trashreason' => 'sync']);
        $this->assertSame([1, 0, 0], $all());
        $DB->update_record('googlemeet_recordings', (object)['id' => $id, 'deleted' => 0, 'trashreason' => '']);
        $this->ws('trash_recording', $id);
        $this->assertSame([1, 0, 1], $all());
        $this->ws('purge_recording', $id);
        $this->assertSame([1, 0, 1], $all());

        // The other activity keeps a recording it already had: only its own people delete that one.
        $this->recording('file', ['googlemeetid' => $other->id]);
        $this->assertSame([1, 1, 0], $all());
    }

    /**
     * Deleting the activity deletes the emptied rows too.
     */
    public function test_activity_deletion_leaves_no_row(): void {
        global $DB;
        $id = $this->recording('gone', ['deleted' => 1, 'timedeleted' => 5, 'trashreason' => 'manual']);
        $this->ws('purge_recording', $id);
        $this->assertTrue($DB->record_exists('googlemeet_recordings', ['id' => $id]));
        \core_courseformat\formatactions::cm((int)$this->cm->course)->delete((int)$this->cm->id);
        $this->assertFalse($DB->record_exists('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id]));
    }
}
