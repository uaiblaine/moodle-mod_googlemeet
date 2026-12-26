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
use mod_googlemeet\local\creator;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recordings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_drive_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * What the organiser's Google Drive is searched for is decided by the organiser or an administrator.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(client::class)]
#[CoversClass(creator::class)]
#[CoversClass(recordings::class)]
#[CoversClass(recording_locator::class)]
#[CoversClass(\mod_googlemeet_mod_form::class)]
#[CoversFunction('googlemeet_add_instance')]
#[CoversFunction('googlemeet_update_instance')]
final class drive_search_names_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Editing teacher whose Google account the activity uses. */
    private $organiser;

    /** @var \stdClass Another editing teacher of the course. */
    private $teacher;

    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var int Start of its only session, two days ago. */
    private $t0;

    /**
     * An activity of the organiser with one past session, and a second editing teacher.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('recordingsources', 'drivesearch', 'googlemeet');
        set_config('makerecordingspublic', 1, 'googlemeet');
        set_config('ai_autogenerate', 0, 'googlemeet');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->organiser = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'organiser@example.com']);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher', ['email' => 'teacher@example.com']);
        $gm = $gen->create_module('googlemeet', [
            'course' => $this->course->id, 'name' => 'Room A', 'creatoremail' => 'organiser@example.com',
            'url' => 'https://meet.google.com/abc-defg-hij', 'recordingfilter' => 'Unit 1',
        ]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $this->t0 = intdiv(time() - 2 * DAYSECS, HOURSECS) * HOURSECS;
        $DB->insert_record('googlemeet_events', (object)['googlemeetid' => $gm->id, 'eventdate' => $this->t0,
            'duration' => HOURSECS, 'timemodified' => $this->t0]);
        $this->reload((int)$gm->id);
        $this->assertEquals($this->organiser->id, $this->googlemeet->creatoruserid);
    }

    /**
     * Read the activity again.
     *
     * @param int $id Activity id.
     * @return void
     */
    private function reload(int $id): void {
        global $DB;
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Save the activity as core's update_moduleinfo() does, with some fields changed.
     *
     * @param array $changes Field => value.
     * @return void
     */
    private function save(array $changes): void {
        $data = clone $this->googlemeet;
        $data->instance = $data->id;
        $data->coursemodule = get_coursemodule_from_instance('googlemeet', $data->id)->id;
        unset($data->addmultiply, $data->days);
        foreach ($changes as $field => $value) {
            $data->$field = $value;
        }
        googlemeet_update_instance($data);
        $this->reload((int)$this->googlemeet->id);
    }

    /**
     * Drive metadata of a processed 40-minute video of the organiser.
     *
     * @param string $id Drive id.
     * @param string $name File name.
     * @param int $created Drive creation time.
     * @return array
     */
    private static function video(string $id, string $name, int $created): array {
        return [
            'id' => $id, 'name' => $name, 'permissionIds' => ['owner'],
            'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $created),
            'videoMediaMetadata' => ['durationMillis' => (string)(40 * MINSECS * 1000)],
            'webViewLink' => "https://drive.google.com/file/d/{$id}/view", 'trashed' => false, 'owners' => [['me' => true]],
        ];
    }

    /**
     * Run the sync as the organiser over a Drive that holds $videos.
     *
     * @param array[] $videos Files the name search returns.
     * @param array[] $captions Text files the transcript search returns.
     * @param array[] $folders Folders of the account.
     * @return recording_locator_fake_drive_service
     */
    private function sync(array $videos, array $captions = [], array $folders = []): recording_locator_fake_drive_service {
        $this->setUser($this->organiser);
        $drive = new recording_locator_fake_drive_service(
            ['videos' => $videos, 'captions' => $captions, 'folders' => $folders],
            array_column($videos, null, 'id'),
            [],
            array_fill_keys(array_column($captions, 'id'), 'Ana: Hello.')
        );
        $client = recording_locator_testable_client::make($drive, new recording_locator_fake_meet_source([], []));
        $client->syncrecordings($this->googlemeet, true);
        return $drive;
    }

    /**
     * googlemeet_update_instance() refuses another teacher's filter and room URL and writes nothing; the same
     * teacher renames, and the organiser and an administrator change both.
     */
    public function test_update_refuses_filter_and_url_of_another_teacher(): void {
        $before = $this->googlemeet;
        foreach (
            [
                ['recordingfilter' => 'Private', 'name' => 'Renamed'],
                ['recordingfilter' => '', 'name' => 'Renamed'],
                ['url' => 'https://meet.google.com/zzz-zzzz-zzz', 'name' => 'Renamed'],
            ] as $changes
        ) {
            $this->setUser($this->teacher);
            try {
                $this->save($changes);
                $this->fail('Another teacher changed ' . array_key_first($changes));
            } catch (\moodle_exception $e) {
                $this->assertSame('drivesource_changedenied', $e->errorcode);
            }
            $this->reload((int)$before->id);
            $this->assertEquals($before, $this->googlemeet);
        }

        // The same teacher saves the form with both fields as they are, spelled as the browser may post them.
        $url = 'https://meet.google.com/abc-defg-hij?authuser=0';
        $this->save(['name' => 'Renamed', 'recordingfilter' => ' Unit 1 ', 'url' => $url]);
        $this->assertSame('Renamed', $this->googlemeet->name);

        foreach ([$this->organiser, get_admin()] as $i => $user) {
            $this->setUser($user);
            $this->save(['recordingfilter' => "Unit 1{$i}", 'url' => "https://meet.google.com/abc-defg-hi{$i}"]);
            $this->assertSame("Unit 1{$i}", $this->googlemeet->recordingfilter);
            $this->assertSame("https://meet.google.com/abc-defg-hi{$i}", $this->googlemeet->url);
        }
    }

    /**
     * The form says so on the field, with the same rule.
     */
    public function test_form_refuses_filter_and_url_of_another_teacher(): void {
        global $PAGE, $COURSE;
        // A page of its own: the shared one may already have a theme, which fixes its course.
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        $COURSE = $this->course;
        $cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, 0, false, MUST_EXIST);
        $errors = function (\stdClass $user, array $changes) use ($cm): array {
            $this->setUser($user);
            $current = clone $this->googlemeet;
            $current->instance = $current->id;
            $current->coursemodule = $cm->id;
            $current->section = 0;
            $current->modulename = 'googlemeet';
            $form = new \mod_googlemeet_mod_form($current, 0, $cm, $this->course);
            $data = $changes + (array)$this->googlemeet + ['modulename' => 'googlemeet', 'instance' => $current->id,
                'coursemodule' => $cm->id, 'cmidnumber' => '', 'availabilityconditionsjson' => ''];
            unset($data['addmultiply'], $data['days']);
            return array_intersect_key($form->validation($data, []), array_flip(['recordingfilter', 'url']));
        };
        $url = 'https://meet.google.com/zzz-zzzz-zzz';

        $this->assertSame(
            ['recordingfilter', 'url'],
            array_keys($errors($this->teacher, ['recordingfilter' => 'Private', 'url' => $url]))
        );
        $this->assertSame([], $errors($this->teacher, ['name' => 'Renamed']));
        $this->assertSame([], $errors($this->organiser, ['recordingfilter' => 'Private', 'url' => $url]));
        // Taking the activity over with their own e-mail makes it their own Drive.
        $this->assertSame([], $errors($this->teacher, ['recordingfilter' => 'Mine', 'creatoremail' => 'teacher@example.com']));
    }

    /**
     * While nobody is the organiser anybody who may edit sets the filter and the room; an organiser e-mail
     * that names no active user yet is an organiser all the same.
     */
    public function test_only_an_activity_without_organiser_is_open(): void {
        global $DB;
        $DB->update_record('googlemeet', (object)['id' => $this->googlemeet->id, 'creatoremail' => '', 'creatoruserid' => 0]);
        $this->reload((int)$this->googlemeet->id);
        $this->setUser($this->teacher);
        $this->save(['recordingfilter' => 'Unit 2']);
        $this->assertSame('Unit 2', $this->googlemeet->recordingfilter);

        $DB->set_field('googlemeet', 'creatoremail', 'later@example.com', ['id' => $this->googlemeet->id]);
        $this->reload((int)$this->googlemeet->id);
        $this->expectExceptionMessage(get_string('drivesource_changedenied', 'googlemeet'));
        $this->save(['recordingfilter' => 'Unit 3']);
    }

    /**
     * A rename by another teacher keeps the name the organiser saved: the sync finds files by both, and what only
     * the new name finds enters hidden, is not shared and brings no transcript. The organiser's save adopts the name.
     */
    public function test_rename_by_another_teacher_finds_files_hidden_and_unshared(): void {
        global $DB;
        $this->assertSame('Room A', $this->googlemeet->searchname);
        $this->setUser($this->teacher);
        $this->save(['name' => 'Therapy', 'searchname' => 'Therapy', 'originalname' => 'Therapy']);
        $this->assertSame('Room A', $this->googlemeet->searchname);
        $this->assertSame('Room A', $this->googlemeet->originalname);

        $videos = [
            self::video('old', 'Room A - 2026/10/20 17:06 GMT - Recording', $this->t0 + HOURSECS),
            self::video('new', 'Therapy - 2026/10/20 17:06 GMT - Recording', $this->t0 + HOURSECS),
        ];
        $drive = $this->sync($videos, [['id' => 'txt', 'name' => 'x.txt']]);

        $visible = $DB->get_records_menu(
            'googlemeet_recordings',
            ['googlemeetid' => $this->googlemeet->id],
            'recordingid',
            'recordingid, visible'
        );
        $this->assertSame(['new' => 0, 'old' => 1], array_map('intval', $visible));
        $this->assertTrue($drive->is_public('old'));
        $this->assertFalse($drive->is_public('new'));
        $searched = array_filter($drive->calls, static fn($c) => str_contains((string)($c['params']['q'] ?? ''), 'text/plain'));
        $this->assertCount(1, $searched, 'Only the recording found by a saved name has its transcript looked up.');
        $this->resetDebugging();

        // Showing it does not share it either: the organiser never saved that name.
        $DB->set_field('googlemeet_recordings', 'visible', 1, ['recordingid' => 'new']);
        $this->assertFalse($this->sync($videos)->is_public('new'));

        $this->setUser($this->organiser);
        $this->save(['recordingfilter' => 'Unit 1']);
        $this->assertSame('Therapy', $this->googlemeet->searchname);
        $this->assertTrue($this->sync($videos)->is_public('new'));
        $this->resetDebugging();
    }

    /**
     * The title the Calendar event had when the room was created is searched too.
     */
    public function test_original_title_is_searched(): void {
        global $DB;
        $DB->update_record('googlemeet', (object)['id' => $this->googlemeet->id, 'originalname' => 'Calendar title']);
        $this->reload((int)$this->googlemeet->id);

        $drive = $this->sync([self::video('byt', 'Calendar title - 2026/10/20 17:06 GMT - Recording', $this->t0 + HOURSECS)]);

        $queries = implode("\n", array_map(static fn($c) => (string)($c['params']['q'] ?? ''), $drive->calls));
        $this->assertStringContainsString('name contains "Calendar title"', $queries);
        $this->assertSame(1, (int)$DB->get_field('googlemeet_recordings', 'visible', ['recordingid' => 'byt']));
        $this->resetDebugging();
    }

    /**
     * A file Drive saved late belongs to the session it was recorded in: its time is the creation time minus the
     * duration.
     */
    public function test_file_saved_late_gets_the_session_it_was_recorded_in(): void {
        global $DB;
        $session = (int)$DB->get_field('googlemeet_events', 'id', ['googlemeetid' => $this->googlemeet->id]);
        // The window ends 180 minutes after the session; both files start 170 and 190 minutes after its end.
        $end = $this->t0 + HOURSECS;
        $this->sync([
            self::video('in', 'Room A - Recording', $end + 210 * MINSECS),
            self::video('out', 'Room A - Recording', $end + 230 * MINSECS),
        ]);
        $this->assertEquals($session, $DB->get_field('googlemeet_recordings', 'sessionid', ['recordingid' => 'in']));
        $this->assertNull($DB->get_field('googlemeet_recordings', 'sessionid', ['recordingid' => 'out']));
        $this->resetDebugging();
    }

    /**
     * A session whose schedule holds the time wins over one that merely starts nearer.
     */
    public function test_scheduled_session_wins_over_the_nearest(): void {
        $sessions = [['id' => 1, 'start' => 10000, 'end' => 10000 + 2 * HOURSECS],
            ['id' => 2, 'start' => 10000 + 2 * HOURSECS, 'end' => 10000 + 3 * HOURSECS]];
        $at = static fn(int $minutes): int => recording_locator::assign_session(
            $sessions,
            10000 + $minutes * MINSECS,
            HOURSECS,
            3 * HOURSECS
        );
        $this->assertSame(1, $at(110));
        $this->assertSame(2, $at(120));
        // In nobody's schedule: the nearest start.
        $this->assertSame(1, $at(-20));
        $this->assertSame(2, $at(190));
    }

    /**
     * A copy may search with the backup's names only when its restorer could name the organiser.
     */
    public function test_restored_copy_keeps_the_name_with_the_organiser(): void {
        global $DB;
        foreach ([[$this->organiser, 'Room A'], [$this->teacher, null]] as [$restorer, $expected]) {
            $this->setUser($restorer);
            $cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, 0, false, MUST_EXIST);
            $newcm = \core_courseformat\formatactions::cm((int)$this->course->id)->duplicate((int)$cm->id);
            $copy = $DB->get_record('googlemeet', ['id' => $newcm->instance], '*', MUST_EXIST);
            $this->assertSame($expected, $copy->searchname);
            $this->assertEquals($expected === null ? 0 : $restorer->id, $copy->creatoruserid);
        }
    }

    /**
     * The folders of an account, and the one its recordings are looked for in.
     *
     * @return array
     */
    public static function folder_provider(): array {
        $old = ['id' => 'oldfolder', 'name' => 'Meet Recordings'];
        $new = ['id' => 'newfolder', 'name' => 'Google Meet'];
        return [
            'only the old folder' => [[$old], 'oldfolder'],
            'both folders' => [[$old, $new], null],
            'none' => [[], null],
            'only the new folder' => [[$new], null],
        ];
    }

    /**
     * An account with Google's new folder is searched whole, for the recordings and for their transcripts.
     *
     * @param array $folders Folders of the account.
     * @param string|null $inside The folder searched, null for the whole Drive.
     */
    #[DataProvider('folder_provider')]
    public function test_the_folder_recordings_are_looked_for_in(array $folders, ?string $inside): void {
        $drive = $this->sync(
            [self::video('vid1', 'Unit 1 - Recording', $this->t0 + HOURSECS)],
            [['id' => 'cap1', 'name' => 'Unit 1 - Recording.txt', 'mimeType' => 'text/plain']],
            $folders
        );

        foreach (['video/mp4', 'text/plain'] as $type) {
            $queries = array_filter(
                array_map(static fn(array $call): string => (string)($call['params']['q'] ?? ''), $drive->calls),
                static fn(string $q): bool => str_contains($q, "mimeType = \"{$type}\"")
            );
            $this->assertCount(1, $queries, $type);
            $q = reset($queries);
            $this->assertStringContainsString('name contains "Unit 1', $q);
            if ($inside === null) {
                $this->assertStringNotContainsString('parents', $q);
            } else {
                $this->assertStringContainsString("parents=\"{$inside}\"", $q);
            }
        }
    }
}
