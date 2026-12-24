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
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recordings;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_drive_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');

/**
 * The recording sync with the Meet meeting records as its first source.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(client::class)]
#[CoversClass(recordings::class)]
#[CoversClass(recording_locator::class)]
final class recording_lookup_sync_test extends \advanced_testcase {
    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var int First session start, two days ago on the hour. */
    private $t0;

    /** @var int[] Session ids: the first, and the second a day later. */
    private $sessions;

    /**
     * An activity with two recent one-hour sessions, a granted Meet scope and both sources on.
     */
    protected function setUp(): void {
        global $DB, $USER;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        set_config('recordingsources', 'meetapi,drivesearch', 'googlemeet');
        set_config('makerecordingspublic', 0, 'googlemeet');
        set_config('ai_autogenerate', 0, 'googlemeet');
        set_user_preference(scope::PREF_GRANTED, time(), $USER->id);

        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', [
            'course' => $course->id,
            'name' => 'Bate-papo Moodle',
            'url' => 'https://meet.google.com/abc-defg-hij',
            'creatoremail' => 'organiser@example.com',
        ]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $this->t0 = intdiv(time() - 2 * DAYSECS, HOURSECS) * HOURSECS;
        $this->sessions = [];
        foreach ([$this->t0, $this->t0 + DAYSECS] as $start) {
            $this->sessions[] = (int)$DB->insert_record('googlemeet_events', (object)[
                'googlemeetid' => $gm->id,
                'eventdate' => $start,
                'duration' => HOURSECS,
                'timemodified' => $start,
            ]);
        }
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
    }

    /**
     * Drive metadata of a processed recording.
     *
     * @param string $id Drive id.
     * @param int $created Drive creation time.
     * @param bool $mine Whether the linked account owns it.
     * @param bool $trashed Whether it is in the Drive trash.
     * @return array
     */
    private static function video(string $id, int $created, bool $mine = true, bool $trashed = false): array {
        return [
            'id' => $id,
            'name' => 'Bate-papo Moodle - ' . gmdate('Y/m/d H:i', $created) . ' GMT - Recording',
            'permissionIds' => ['anyoneWithLink'],
            'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $created),
            'videoMediaMetadata' => ['durationMillis' => '2400000'],
            'webViewLink' => "https://drive.google.com/file/d/{$id}/view",
            'trashed' => $trashed,
            'owners' => [['me' => $mine]],
        ];
    }

    /**
     * One conference with a recording and, optionally, its notes document.
     *
     * @param string $name Conference record name.
     * @param int $start Recording start.
     * @param int $end Recording end.
     * @param string $fileid Drive id of the recording ('' while not saved).
     * @param string $state Recording state.
     * @param string $notesid Notes (and transcript) document id, '' for none.
     * @return array [conferences, artifacts] for recording_locator_fake_meet_source.
     */
    private static function conference(
        string $name,
        int $start,
        int $end,
        string $fileid,
        string $state = 'FILE_GENERATED',
        string $notesid = ''
    ): array {
        $doc = $notesid === '' ? [] : [['name' => 'd', 'state' => 'FILE_GENERATED', 'start' => 0, 'end' => 0,
            'fileid' => $notesid, 'exporturi' => '']];
        return [
            [['name' => $name, 'start' => $start, 'end' => $end]],
            [$name => [
                'recordings' => [['name' => 'r', 'state' => $state, 'start' => $start, 'end' => $end, 'fileid' => $fileid,
                    'exporturi' => '']],
                'transcripts' => $doc,
                'smartnotes' => $doc,
            ]],
        ];
    }

    /**
     * Run the real sync with the doubles.
     *
     * @param recording_locator_fake_drive_service $drive Drive double.
     * @param recording_locator_fake_meet_source $meet Meet double.
     * @param bool $defer Deferred enrichment (the manual sync) instead of inline (autosync).
     * @return array Stats.
     */
    private function sync($drive, $meet, bool $defer = false): array {
        return recording_locator_testable_client::make($drive, $meet)->syncrecordings($this->googlemeet, true, $defer);
    }

    /**
     * A Meet recording in the window is stored with its session, conference and recorded span; its
     * notes come from the notes document Meet names (no Docs search by name) and its transcript from
     * the transcript part of that document.
     */
    public function test_meet_recording_is_inserted_with_session_times_and_documents(): void {
        global $DB;
        $start = $this->t0 - 50 * MINSECS;
        $end = $start + 40 * MINSECS;
        [$conferences, $artifacts] = self::conference('conferenceRecords/c1', $start, $end, 'vid1', 'FILE_GENERATED', 'notes1');
        $meet = new recording_locator_fake_meet_source($conferences, $artifacts);
        $drive = new recording_locator_fake_drive_service(
            ['videos' => [], 'docs' => [['id' => 'otherdoc', 'name' => 'Bate-papo Moodle - Notes by Gemini']]],
            ['vid1' => self::video('vid1', $start + 50 * MINSECS)],
            [
                'notes1|text/html' => '<html><body><h2>Resumo</h2><p>Notas da aula</p></body></html>',
                'notes1|text/plain' => "Resumo\nNotas da aula\n📖 Transcrição\nAna: Bom dia.\n",
            ]
        );

        $stats = $this->sync($drive, $meet);

        $this->assertSame(1, (int)$stats['inserted']);
        $this->assertSame([], $stats['pending']);
        $row = $DB->get_record('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id], '*', MUST_EXIST);
        $this->assertSame('vid1', $row->recordingid);
        $this->assertSame('meetapi', $row->source);
        $this->assertSame($this->sessions[0], (int)$row->sessionid);
        $this->assertSame('conferenceRecords/c1', $row->conferencerecord);
        $this->assertSame($start, (int)$row->recordingstart);
        $this->assertSame($start + 40 * MINSECS, (int)$row->recordingend);
        // Wholly before the scheduled start: the window accepts it, the placement rule puts it among the extras.
        $this->assertSame('extra', $row->placement);
        $this->assertSame('notes1', $row->notesdocid);
        $this->assertStringContainsString('Notas da aula', $row->notestext);
        $this->assertSame('notes1', $row->transcriptfileid);
        $this->assertSame('Ana: Bom dia.', $row->transcripttext);

        // The Meet file was confirmed in Drive, and no Google Doc was searched by name.
        $this->assertContains('filemetadata', $drive->apis());
        foreach ($drive->calls as $call) {
            if ($call['api'] === 'list') {
                $this->assertStringNotContainsString('vnd.google-apps.document', $call['params']['q']);
            }
        }
    }

    /**
     * A Meet recording outside every session window is not stored, not even read from Drive.
     */
    public function test_meet_recording_outside_every_window_is_not_inserted(): void {
        global $DB;
        $start = $this->t0 + 10 * HOURSECS;
        [$conferences, $artifacts] = self::conference('conferenceRecords/late', $start, $start + HOURSECS, 'vidlate');
        $drive = new recording_locator_fake_drive_service(['videos' => []], ['vidlate' => self::video('vidlate', $start)]);

        $stats = $this->sync($drive, new recording_locator_fake_meet_source($conferences, $artifacts));

        $this->assertSame(0, (int)$stats['inserted']);
        $this->assertFalse($DB->record_exists('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id]));
        $this->assertNotContains('filemetadata', $drive->apis());
    }

    /**
     * A Meet file in the Drive trash or owned by another account is dropped.
     */
    public function test_trashed_or_foreign_meet_file_is_dropped(): void {
        global $DB;
        [$c1, $a1] = self::conference('conferenceRecords/c1', $this->t0, $this->t0 + HOURSECS, 'binned');
        [$c2, $a2] = self::conference('conferenceRecords/c2', $this->t0 + DAYSECS, $this->t0 + DAYSECS + HOURSECS, 'foreign');
        $drive = new recording_locator_fake_drive_service(['videos' => []], [
            'binned' => self::video('binned', $this->t0 + HOURSECS, true, true),
            'foreign' => self::video('foreign', $this->t0 + DAYSECS + HOURSECS, false),
        ]);

        $stats = $this->sync($drive, new recording_locator_fake_meet_source(array_merge($c1, $c2), $a1 + $a2));

        $this->assertSame(0, (int)$stats['inserted']);
        $this->assertFalse($DB->record_exists('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id]));
    }

    /**
     * A Meet scope error does not stop the name search, whose file gets the session of its Drive
     * creation time; the organiser's grant is forgotten so the relink notice shows again.
     */
    public function test_scope_error_falls_back_to_name_search(): void {
        global $DB, $USER;
        $created = $this->t0 + 70 * MINSECS;
        $video = self::video('vid9', $created);
        $drive = new recording_locator_fake_drive_service(['videos' => [$video], 'docs' => [], 'captions' => []]);
        $meet = new recording_locator_fake_meet_source([], [], '403: Request had insufficient authentication scopes.');

        $stats = $this->sync($drive, $meet);

        $this->assertSame(1, (int)$stats['inserted']);
        $this->assertStringContainsString('insufficient authentication scopes', $stats['meeterror']);
        $row = $DB->get_record('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id], '*', MUST_EXIST);
        $this->assertSame('vid9', $row->recordingid);
        $this->assertSame('drivesearch', $row->source);
        $this->assertSame($this->sessions[0], (int)$row->sessionid);
        $this->assertSame(0, (int)$row->recordingstart);
        $this->assertFalse(scope::granted((int)$USER->id));
        $this->assertNotEmpty($this->getDebuggingMessages());
        $this->resetDebugging();
    }

    /**
     * Without a recorded grant of the Meet scope the Meet source is not called at all.
     */
    public function test_meet_source_waits_for_the_grant(): void {
        global $USER;
        unset_user_preference(scope::PREF_GRANTED, $USER->id);
        [$conferences, $artifacts] = self::conference('conferenceRecords/c1', $this->t0, $this->t0 + HOURSECS, 'vid1');
        $meet = new recording_locator_fake_meet_source($conferences, $artifacts);
        $drive = new recording_locator_fake_drive_service(['videos' => []], ['vid1' => self::video('vid1', $this->t0)]);

        $stats = $this->sync($drive, $meet);

        $this->assertSame(0, (int)$stats['inserted']);
        $this->assertSame([], $meet->conferencecalls);
    }

    /**
     * A row the name search stored earlier takes its session, source and recorded span from a later
     * Meet match; it stays one row.
     */
    public function test_existing_name_search_row_takes_session_and_times_from_meet(): void {
        global $DB;
        $rowid = (int)$DB->insert_record('googlemeet_recordings', (object)[
            'googlemeetid' => $this->googlemeet->id,
            'recordingid' => 'vid1',
            'name' => 'Bate-papo Moodle - Recording',
            'createdtime' => $this->t0 + 3 * HOURSECS,
            'duration' => '40:00',
            'webviewlink' => 'https://drive.google.com/file/d/vid1/view',
            'notestext' => '<p>Kept</p>',
            'transcripttext' => 'Kept transcript',
            'trashreason' => '',
            'timemodified' => $this->t0,
        ]);
        $this->assertSame('drivesearch', $DB->get_field('googlemeet_recordings', 'source', ['id' => $rowid]));
        $start = $this->t0 - 5 * MINSECS;
        [$conferences, $artifacts] = self::conference('conferenceRecords/c1', $start, $this->t0 + 50 * MINSECS, 'vid1');
        $drive = new recording_locator_fake_drive_service(
            ['videos' => [self::video('vid1', $this->t0 + 3 * HOURSECS)]],
            ['vid1' => self::video('vid1', $this->t0 + 3 * HOURSECS)]
        );

        $stats = $this->sync($drive, new recording_locator_fake_meet_source($conferences, $artifacts));

        $this->assertSame(0, (int)$stats['inserted']);
        $this->assertSame(1, (int)$stats['updated']);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $rowid], '*', MUST_EXIST);
        $this->assertSame('meetapi', $row->source);
        $this->assertSame($this->sessions[0], (int)$row->sessionid);
        $this->assertSame('conferenceRecords/c1', $row->conferencerecord);
        $this->assertSame($this->t0 - 5 * MINSECS, (int)$row->recordingstart);
        $this->assertSame('<p>Kept</p>', $row->notestext);
        $this->assertSame(1, $DB->count_records('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id]));
    }

    /**
     * A recording Meet has not saved to Drive yet is reported pending for its session.
     */
    public function test_unsaved_meet_recording_reports_its_session_pending(): void {
        $start = $this->t0 + DAYSECS;
        [$conferences, $artifacts] = self::conference('conferenceRecords/c2', $start, $start + HOURSECS, '', 'ENDED');
        $drive = new recording_locator_fake_drive_service(['videos' => []]);

        $stats = $this->sync($drive, new recording_locator_fake_meet_source($conferences, $artifacts));

        $this->assertSame(0, (int)$stats['inserted']);
        $this->assertSame([$this->sessions[1]], $stats['pending']);
    }

    /**
     * The deferred (manual) sync stores the documents Meet named, and the enrichment task reads exactly them.
     */
    public function test_deferred_sync_keeps_meet_documents_for_enrichment(): void {
        global $DB;
        $end = $this->t0 + HOURSECS;
        [$conferences, $artifacts] = self::conference('conferenceRecords/c1', $this->t0, $end, 'vid1', 'FILE_GENERATED', 'notes1');
        $meet = new recording_locator_fake_meet_source($conferences, $artifacts);
        $drive = new recording_locator_fake_drive_service(
            ['videos' => [], 'folders' => [], 'docs' => [], 'captions' => []],
            ['vid1' => self::video('vid1', $this->t0 + HOURSECS)],
            [
                'notes1|text/html' => '<html><body><h2>Summary</h2><p>Class notes</p></body></html>',
                'notes1|text/plain' => "Summary\nClass notes\nTranscript\nAna: Hello.\n",
            ]
        );
        $client = recording_locator_testable_client::make($drive, $meet);

        $stats = $client->syncrecordings($this->googlemeet, true, true);

        $this->assertSame(1, (int)$stats['inserted']);
        $row = $DB->get_record('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id], '*', MUST_EXIST);
        $this->assertSame('notes1', $row->notesdocid);
        $this->assertSame('notes1', $row->transcriptfileid);
        $this->assertEmpty($row->notestext);
        $this->assertEmpty($row->transcripttext);

        $this->assertSame([(int)$row->id], $client->enrich_recordings($this->googlemeet, [(int)$row->id]));
        $row = $DB->get_record('googlemeet_recordings', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertStringContainsString('Class notes', $row->notestext);
        $this->assertSame('Ana: Hello.', $row->transcripttext);
    }

    /**
     * Only a Meet match rewrites the lookup fields of a row; other sources fill empty fields only,
     * and a row linked or placed by hand is never rewritten.
     */
    public function test_lookup_fields_update_rules(): void {
        $existing = (object)['source' => 'drivesearch', 'sessionid' => null, 'conferencerecord' => null,
            'recordingstart' => 0, 'recordingend' => 0, 'placementmanual' => 0];
        $byname = (object)['source' => 'drivesearch', 'sessionid' => 5];
        $bymeet = (object)['source' => 'meetapi', 'sessionid' => 7, 'conferencerecord' => 'conferenceRecords/c',
            'recordingstart' => 100, 'recordingend' => 200];

        $this->assertSame(['sessionid' => 5], recordings::lookup_fields_update($existing, $byname));
        $existing->sessionid = 5;
        $this->assertSame([], recordings::lookup_fields_update($existing, (object)['source' => 'drivesearch', 'sessionid' => 6]));
        $this->assertSame(
            ['source' => 'meetapi', 'sessionid' => 7, 'conferencerecord' => 'conferenceRecords/c', 'recordingstart' => 100,
                'recordingend' => 200],
            recordings::lookup_fields_update($existing, $bymeet)
        );
        // An empty incoming value never blanks a stored one.
        $this->assertSame([], recordings::lookup_fields_update($existing, (object)['source' => 'drivesearch', 'sessionid' => 0]));

        $manual = clone $existing;
        $manual->source = 'manual';
        $this->assertSame([], recordings::lookup_fields_update($manual, $bymeet));
        $placed = clone $existing;
        $placed->placementmanual = 1;
        $this->assertSame([], recordings::lookup_fields_update($placed, $bymeet));
    }

    /**
     * The plain-text cut keeps what follows the transcript heading, or the whole text without one.
     */
    public function test_transcript_part(): void {
        $this->assertSame("Ana: Oi.\nLuis: Olá.", client::transcript_part("Resumo\nx\n📖 Transcrição\nAna: Oi.\nLuis: Olá.\n"));
        $this->assertSame('Ana: Hello.', client::transcript_part("Summary\nTranscript\nAna: Hello."));
        $this->assertSame("Only notes\nmore", client::transcript_part("Only notes\nmore\n"));
    }
}
