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

use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use mod_googlemeet\local\recording_cleanup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_drive_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/backup/moodle2/restore_stepslib.php');
require_once($CFG->dirroot . '/mod/googlemeet/backup/moodle2/restore_googlemeet_stepslib.php');

/**
 * A copy of an activity keeps what its people deleted and what its organiser vouched for, and a backup file
 * adds nothing to either.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_cleanup::class)]
#[CoversClass(client::class)]
#[CoversClass(\restore_googlemeet_activity_structure_step::class)]
final class sync_rules_backup_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Organiser, an editing teacher. */
    private $organiser;

    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var int Course module id. */
    private $cmid;

    /**
     * An activity of an editing teacher.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('recordingsources', 'drivesearch', 'googlemeet');
        set_config('makerecordingspublic', 0, 'googlemeet');
        set_config('ai_autogenerate', 0, 'googlemeet');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->organiser = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'organiser@example.com']);
        $gm = $gen->create_module('googlemeet', ['course' => $this->course->id, 'name' => 'Room',
            'creatoremail' => 'organiser@example.com']);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->cmid = (int)get_coursemodule_from_instance('googlemeet', $gm->id)->id;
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
            'googlemeetid' => $this->googlemeet->id, 'recordingid' => $driveid, 'name' => 'Secret name', 'trashreason' => ''])->id;
    }

    /**
     * Back the activity up and restore it into its course, with the backup file changed in between.
     *
     * @param bool $users Whether user data travels.
     * @param array $edits Text in googlemeet.xml => replacement; each must be there.
     * @return array The new activity record, and the XML of the backup as it was written.
     */
    private function copy(bool $users = false, array $edits = []): array {
        global $DB, $USER;
        $before = $DB->get_fieldset_select('googlemeet', 'id', '1 = 1');
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $this->cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $setting = $bc->get_plan()->get_setting('users');
        if ($setting->get_status() === \base_setting::NOT_LOCKED) {
            $setting->set_value($users);
        }
        $bc->execute_plan();
        $dir = 'googlemeet-rules-' . random_string(6);
        $path = make_backup_temp_directory($dir);
        $bc->get_results()['backup_destination']->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path);
        $bc->destroy();
        $file = $path . "/activities/googlemeet_{$this->cmid}/googlemeet.xml";
        $written = $xml = file_get_contents($file);
        foreach ($edits as $search => $replace) {
            $xml = str_replace($search, $replace, $xml, $count);
            $this->assertGreaterThan(0, $count, $search);
        }
        file_put_contents($file, $xml);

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
        [$notin, $params] = $DB->get_in_or_equal($before, SQL_PARAMS_QM, '', false);
        return [$DB->get_record_select('googlemeet', "id $notin", $params, '*', MUST_EXIST), $written];
    }

    /**
     * Run the sync of an activity as its organiser over a Drive with these videos.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param string[] $names Drive id => file name.
     * @return void
     */
    private function sync(\stdClass $googlemeet, array $names): void {
        $files = [];
        foreach ($names as $id => $name) {
            $files[$id] = ['id' => $id, 'name' => $name, 'permissionIds' => ['owner'], 'owners' => [['me' => true]],
                'createdTime' => gmdate('Y-m-d\TH:i:s\Z', time() - HOURSECS), 'webViewLink' => 'https://drive.google.com/x',
                'videoMediaMetadata' => ['durationMillis' => '2400000']];
        }
        $this->setUser($this->organiser);
        recording_locator_testable_client::make(
            new recording_locator_fake_drive_service(['videos' => array_values($files)], $files),
            new recording_locator_fake_meet_source([], [])
        )->syncrecordings($googlemeet, true);
        $this->setAdminUser();
        $this->resetDebugging();
    }

    /**
     * Rows of an activity: Drive id => trashreason, 'visible' or 'hidden'.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return array
     */
    private function rows(\stdClass $googlemeet): array {
        global $DB;
        $rows = [];
        foreach ($DB->get_records('googlemeet_recordings', ['googlemeetid' => $googlemeet->id], 'recordingid') as $row) {
            $rows[$row->recordingid] = $row->deleted ? "deleted:{$row->trashreason}" : ($row->visible ? 'visible' : 'hidden');
        }
        return $rows;
    }

    /**
     * What a person trashed or deleted for good stays out of the copy and of its next sync, and of the copy of the
     * copy; the copy learns the Drive id and the date only. What the sync trashed is nobody's decision.
     *
     * @param bool $users Whether user data travels.
     */
    #[DataProvider('users_provider')]
    public function test_deletions_travel_as_emptied_rows(bool $users): void {
        global $DB;
        $this->recording('active');
        $this->recording('trashed', ['deleted' => 1, 'timedeleted' => 1000, 'trashreason' => 'manual']);
        $this->recording('unsaid', ['deleted' => 1, 'timedeleted' => 1000]);
        $purged = $this->recording('purged', ['deleted' => 1, 'timedeleted' => 1000, 'trashreason' => 'manual']);
        recording_cleanup::purge_recordings([$purged], null);
        $this->recording('synced', ['deleted' => 1, 'timedeleted' => 1000, 'trashreason' => 'sync']);
        $expected = ['active' => 'visible', 'purged' => 'deleted:purged', 'trashed' => 'deleted:purged',
            'unsaid' => 'deleted:purged'];

        [$copy, $xml] = $this->copy($users);
        $this->assertSame($expected, $this->rows($copy));
        $this->assertSame(1, substr_count($xml, 'Secret name'), 'Only the active recording has its name in the backup.');
        $row = $DB->get_record('googlemeet_recordings', ['googlemeetid' => $copy->id, 'recordingid' => 'trashed']);
        $this->assertSame(1000, (int)$row->timedeleted);
        $kept = ['id', 'googlemeetid', 'recordingid', 'deleted', 'trashreason', 'timedeleted', 'timemodified', 'source',
            'placement'];
        $this->assertSame([], array_diff(array_keys(array_filter((array)$row)), $kept));

        $files = array_fill_keys(['active', 'trashed', 'unsaid', 'purged', 'synced'], 'Room - Recording');
        $this->sync($copy, $files);
        $this->assertSame($expected, $this->rows($copy));

        $this->googlemeet = $copy;
        $this->cmid = (int)get_coursemodule_from_instance('googlemeet', $copy->id)->id;
        [$second] = $this->copy($users);
        $this->assertSame($expected, $this->rows($second));
    }

    /**
     * With and without user data.
     *
     * @return array
     */
    public static function users_provider(): array {
        return ['with users' => [true], 'without users' => [false]];
    }

    /**
     * Whatever a backup file claims, a deletion in it only keeps files out, and a recording in it brings neither a
     * place in the trash the sync restores from, nor the word of Google Meet, nor a document to read.
     */
    public function test_a_crafted_backup_only_adds_deletions(): void {
        global $DB;
        $this->recording('active', ['source' => 'meetapi', 'transcriptfileid' => 'secretdoc', 'notesdocid' => 'secretnotes']);
        $this->recording('gone', ['deleted' => 1, 'timedeleted' => 1000, 'trashreason' => 'manual']);
        $this->recording('dup', ['deleted' => 1, 'timedeleted' => 1000, 'trashreason' => 'manual']);
        $this->recording('bad', ['deleted' => 1, 'timedeleted' => 1000, 'trashreason' => 'manual']);

        [$copy] = $this->copy(true, [
            '<timedeleted>1000</timedeleted>' => '<timedeleted>99999999999</timedeleted><deleted>0</deleted><visible>1</visible>'
                . '<trashreason>sync</trashreason><name>Shown</name><timeshared>5</timeshared>',
            '<recordingid>dup</recordingid>' => '<recordingid>active</recordingid>',
            '<recordingid>bad</recordingid>' => '<recordingid>no "file" &lt;id&gt;</recordingid>',
            '<visible>1</visible>' . "\n" => '<visible>1</visible><deleted>1</deleted><trashreason>sync</trashreason>' . "\n",
        ]);

        $this->assertSame(['active' => 'visible', 'gone' => 'deleted:purged'], $this->rows($copy));
        $gone = $DB->get_record('googlemeet_recordings', ['googlemeetid' => $copy->id, 'recordingid' => 'gone']);
        $this->assertSame(['', 0, 0], [$gone->name, (int)$gone->visible, (int)$gone->timeshared]);
        $this->assertLessThanOrEqual(time(), (int)$gone->timedeleted);
        $active = $DB->get_record('googlemeet_recordings', ['googlemeetid' => $copy->id, 'recordingid' => 'active']);
        $this->assertSame(
            ['drivesearch', null, null],
            [$active->source, $active->transcriptfileid, $active->notesdocid]
        );
    }

    /**
     * A deletion restored where no recording of its file exists says by itself that the texts were erased and that
     * it was a link undone; one that carries neither (an older backup) says neither.
     */
    public function test_a_deletion_carries_its_marks(): void {
        global $DB;
        $purged = ['deleted' => 1, 'timedeleted' => 1000, 'trashreason' => 'purged'];
        $this->recording('erased', $purged + ['transcriptfileid' => 'erased', 'notesdocid' => 'erased']);
        $this->recording('unlinked', $purged + ['timelinked' => 1000]);
        [$copy] = $this->copy(false, [
            '<recordingid>erased</recordingid>' => '<recordingid>erased2</recordingid>',
            '<recordingid>unlinked</recordingid>' => '<recordingid>unlinked2</recordingid>',
        ]);
        $marks = function (\stdClass $googlemeet) use ($DB): array {
            $rows = $DB->get_records('googlemeet_recordings', ['googlemeetid' => $googlemeet->id], 'recordingid');
            return array_map(fn($row): array => [$row->recordingid, \mod_googlemeet\local\erased_texts::is_erased($row),
                \mod_googlemeet\local\recording_cleanup::is_unlinked($row)], array_values($rows));
        };
        $this->assertSame([['erased2', true, false], ['unlinked2', false, true]], $marks($copy));

        [$older] = $this->copy(false, [
            '<recordingid>erased</recordingid>' => '<recordingid>erased3</recordingid>',
            '<recordingid>unlinked</recordingid>' => '<recordingid>unlinked3</recordingid>',
            '<textserased>1</textserased>' => '',
            '<unlinked>1</unlinked>' => '',
        ]);
        $this->assertSame([['erased3', false, false], ['unlinked3', false, false]], $marks($older));
    }

    /**
     * The copy vouches for the name the organiser saved, not for a later rename, and an older backup, which does
     * not say, for none.
     */
    public function test_a_copy_does_not_vouch_for_a_rename(): void {
        global $DB;
        $DB->set_field('googlemeet', 'name', 'Therapy', ['id' => $this->googlemeet->id]);
        [$copy] = $this->copy();
        $this->assertSame(['Therapy', 'Room'], [$copy->name, $copy->searchname]);
        $this->assertEquals($this->organiser->id, $copy->creatoruserid);
        $this->sync($copy, ['ours' => 'Room - Recording', 'private' => 'Therapy - Recording']);
        $this->assertSame(['ours' => 'visible', 'private' => 'hidden'], $this->rows($copy));

        [$old] = $this->copy(false, ['<searchname>Room</searchname>' => '']);
        $this->assertNull($old->searchname);
        $this->assertEquals($this->organiser->id, $old->creatoruserid);

        // Restored by somebody who may not name the organiser: no organiser, and no name of theirs either.
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);
        [$foreign] = $this->copy();
        $this->assertSame(['', null], [$foreign->creatoremail, $foreign->searchname]);
    }
}
