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

use mod_googlemeet\local\attendance\recording_probe_fake_meet_source;
use mod_googlemeet\recording_probe_fake_service;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_probe_fake_service.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_probe_fake_meet_source.php');

/**
 * The read-only recording probe (cli/probe_recording_sources.php).
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_probe::class)]
final class recording_probe_test extends \advanced_testcase {
    /** @var int Start of the first session (2026-10-20 20:00 UTC). */
    private const T = 1792526400;

    /**
     * Attachments are told apart by MIME type first and only then by title.
     */
    public function test_classify(): void {
        $doc = 'application/vnd.google-apps.document';
        $this->assertSame('video', recording_probe::classify('video/mp4', 'Anything - Transcript'));
        $this->assertSame('transcript', recording_probe::classify($doc, 'Bate-papo Moodle - Transcrição'));
        $this->assertSame('notes', recording_probe::classify($doc, 'Anotações do Gemini'));
        $this->assertSame('notes', recording_probe::classify($doc, 'Bate-papo Moodle - Notes by Gemini'));
        $this->assertSame('document', recording_probe::classify($doc, 'Agenda'));
        $this->assertSame('other', recording_probe::classify('application/pdf', 'Notes'));
    }

    /**
     * A recurring event: instances, conferences and files land in their sessions, nothing is written.
     */
    public function test_run_recurring_event(): void {
        global $DB;
        $this->resetAfterTest();
        [$googlemeet, $s1, $s2] = $this->create_activity('evtseries');
        $stored = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $googlemeet->id,
            'recordingid' => 'vid1',
        ]);
        $lastsync = (int)$DB->get_field('googlemeet', 'lastsync', ['id' => $googlemeet->id]);

        $service = new recording_probe_fake_service([
            'getevent' => [
                'summary' => 'Bate-papo Moodle',
                'conferenceData' => ['conferenceId' => 'abc-defg-hij'],
                'recurrence' => ['RRULE:FREQ=WEEKLY'],
            ],
            'eventinstances' => ['items' => [
                [
                    'id' => 'evtseries_20261020T200000Z',
                    'status' => 'confirmed',
                    'start' => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', self::T)],
                    'attachments' => [
                        ['title' => 'Bate-papo Moodle - Recording', 'mimeType' => 'video/mp4', 'fileId' => 'vid1'],
                        ['title' => 'Anotações do Gemini', 'mimeType' => 'application/vnd.google-apps.document',
                            'fileId' => 'doc1'],
                    ],
                ],
                [
                    'id' => 'evtseries_20261027T200000Z',
                    'status' => 'confirmed',
                    'start' => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', self::T + WEEKSECS)],
                ],
            ]],
            'filemetadata' => [
                'vid1' => ['name' => 'Bate-papo Moodle - Recording', 'mimeType' => 'video/mp4',
                    'createdTime' => gmdate('Y-m-d\TH:i:s\Z', self::T + 3100), 'parents' => ['fsub'],
                    'owners' => [['emailAddress' => 'teacher@example.com']]],
                'doc1' => ['name' => 'Anotações do Gemini', 'mimeType' => 'application/vnd.google-apps.document',
                    'parents' => ['fsub']],
                'fsub' => ['name' => 'Bate-papo Moodle', 'parents' => ['fgm']],
                'fgm' => ['name' => 'Google Meet', 'parents' => ['root']],
                'root' => ['name' => 'My Drive'],
            ],
        ]);
        $meet = new recording_probe_fake_meet_source(
            [
                ['name' => 'conferenceRecords/c1', 'start' => self::T - 30 * MINSECS, 'end' => self::T + 50 * MINSECS],
                ['name' => 'conferenceRecords/c2', 'start' => self::T + 3 * DAYSECS, 'end' => self::T + 3 * DAYSECS + HOURSECS],
            ],
            ['recordings' => [['name' => 'r1', 'state' => 'FILE_GENERATED', 'start' => self::T - 28 * MINSECS,
                'end' => self::T + 50 * MINSECS, 'fileid' => 'vid1', 'exporturi' => '']]],
            ['smartnotes' => '403: insufficient scope']
        );
        $namesearch = static function (): array {
            return ['parents' => '', 'files' => [(object)['id' => 'vid1', 'name' => 'Bate-papo Moodle - Recording',
                'createdTime' => gmdate('Y-m-d\TH:i:s\Z', self::T + 3100), 'videoMediaMetadata' => (object)[]]]];
        };

        $probe = new recording_probe($googlemeet, $service, $meet, $namesearch, HOURSECS, 3 * HOURSECS);
        $sessions = recording_probe::load_sessions((int)$googlemeet->id, 10, self::T + 8 * DAYSECS, HOURSECS);
        $report = $probe->run($sessions, self::T + 8 * DAYSECS);

        $this->assertSame([$s1, $s2], array_column($sessions, 'id'));
        $this->assertSame('', $report['calendar']['error']);
        $this->assertSame([$s1, $s2], array_column($report['calendar']['instances'], 'sessionid'));
        $this->assertSame(['video', 'notes'], array_column($report['calendar']['instances'][0]['attachments'], 'kind'));
        $this->assertSame([$s1, 0], array_column($report['meet']['conferences'], 'sessionid'));
        $this->assertSame($s1, $report['namesearch']['files'][0]['sessionid']);
        $this->assertSame((int)$stored->id, $report['stored'][0]['id']);
        $this->assertSame('My Drive / Google Meet / Bate-papo Moodle', $report['files']['vid1']['path']);
        $this->assertSame('teacher@example.com', $report['files']['vid1']['owner']);
        $this->assertSame(['abc-defg-hij', self::T - DAYSECS, self::T + 8 * DAYSECS], $meet->conferencecalls[0]);

        $answers = $report['answers'];
        $this->assertSame(2, $answers['calendarattachments']);
        $this->assertSame(['Anotações do Gemini'], $answers['calendardoctitles']);
        $this->assertStringStartsWith('error: ', $answers['smartnotes']);
        $this->assertStringContainsString('insufficient scope', $answers['smartnotes']);
        $this->assertSame(1, $answers['earlyrecordings']);
        $this->assertSame(1, $answers['outsidesessions']);

        // The sync's verdict on the same conferences: the early recording is a candidate of session 1
        // (the double answers the same recording for every conference, and its start decides).
        $candidates = $report['locator']['candidates'];
        $this->assertNotEmpty($candidates);
        $this->assertSame([$s1], array_values(array_unique(array_column($candidates, 'sessionid'))));
        $this->assertSame(['vid1'], array_values(array_unique(array_column($candidates, 'driveid'))));
        $this->assertSame([], $report['locator']['pending']);

        $this->assertSame(4, $report['autosync']['autosynchours']);
        $this->assertSame([], $report['autosync']['log']);
        $this->assertTrue($report['autosync']['task']['found']);

        $text = recording_probe::render_text($report);
        $this->assertStringContainsString('=== Outside every session window', $text);
        $due = userdate(self::T + HOURSECS + 4 * HOURSECS, '%Y-%m-%d %H:%M');
        $this->assertStringContainsString("session #{$s1}: first attempt due {$due}, attempts 0", $text);
        $this->assertStringContainsString('log: no sync recorded for this activity', $text);
        $this->assertStringContainsString('[notes] "Anotações do Gemini"', $text);
        $this->assertStringContainsString('Locator verdict: candidate vid1 recorded', $text);
        $this->assertStringContainsString('Locator verdict: no Meet recording for this session', $text);

        // Read-only: only read endpoints were called and the stored row and lastsync are untouched.
        $apis = array_unique(array_column($service->calls, 'api'));
        $this->assertSame([], array_diff($apis, ['getevent', 'eventinstances', 'filemetadata']));
        $this->assertEquals($stored, $DB->get_record('googlemeet_recordings', ['id' => $stored->id]));
        $this->assertSame($lastsync, (int)$DB->get_field('googlemeet', 'lastsync', ['id' => $googlemeet->id]));
    }

    /**
     * The instance of a session about to start is asked for; the Meet conferences are still read only up to now.
     */
    public function test_the_calendar_is_read_up_to_a_session_about_to_start(): void {
        $this->resetAfterTest();
        [$googlemeet] = $this->create_activity('evtseries');
        $service = new recording_probe_fake_service([
            'getevent' => ['summary' => 'Bate-papo Moodle', 'recurrence' => ['RRULE:FREQ=WEEKLY']],
            'eventinstances' => ['items' => []],
        ]);
        $meet = new recording_probe_fake_meet_source([], []);
        $probe = new recording_probe($googlemeet, $service, $meet, null, HOURSECS, 3 * HOURSECS);
        $now = self::T - 30 * MINSECS;

        $probe->run(recording_probe::load_sessions((int)$googlemeet->id, 1, $now, HOURSECS), $now);

        $asked = array_values(array_filter($service->calls, static fn(array $call): bool => $call['api'] === 'eventinstances'));
        // Google leaves out an instance that starts at timeMax, hence the extra second.
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $now + HOURSECS + 1), $asked[0]['params']['timeMax']);
        $this->assertSame($now, $meet->conferencecalls[0][2]);
    }

    /**
     * A single event is read once, without listing instances; a missing event id still lets Meet run.
     */
    public function test_run_single_event_and_missing_event_id(): void {
        $this->resetAfterTest();
        [$googlemeet, $s1] = $this->create_activity('evtsingle');

        $service = new recording_probe_fake_service([
            'getevent' => [
                'summary' => 'Bate-papo Moodle',
                'start' => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', self::T)],
                'attachments' => [['title' => 'Bate-papo Moodle - Recording', 'mimeType' => 'video/mp4', 'fileId' => 'vid9']],
            ],
            'filemetadata' => [],
        ]);
        $meet = new recording_probe_fake_meet_source([], []);
        $probe = new recording_probe($googlemeet, $service, $meet, null, HOURSECS, 3 * HOURSECS);
        $now = self::T + DAYSECS;
        $report = $probe->run(recording_probe::load_sessions((int)$googlemeet->id, 1, $now, HOURSECS), $now);

        $this->assertNotContains('eventinstances', array_column($service->calls, 'api'));
        $this->assertSame($s1, $report['calendar']['instances'][0]['sessionid']);
        $this->assertStringContainsString('404', $report['files']['vid9']['error']);
        $this->assertSame('Name search skipped.', $report['namesearch']['error']);

        $googlemeet->eventid = '';
        $probe = new recording_probe($googlemeet, $service, $meet, null, HOURSECS, 3 * HOURSECS);
        $report = $probe->run([], self::T + DAYSECS);
        $this->assertStringContainsString('No Google Calendar event id', $report['calendar']['error']);
        $this->assertSame('', $report['meet']['error']);
        $this->assertCount(2, $meet->conferencecalls);
    }

    /**
     * A session about to start is there while its early recording can exist, as in the sync.
     */
    public function test_a_session_about_to_start_is_probed(): void {
        $this->resetAfterTest();
        [$googlemeet, $s1, $s2] = $this->create_activity('evtseries');
        $ids = static fn(int $now): array => array_column(
            recording_probe::load_sessions((int)$googlemeet->id, 10, $now, HOURSECS),
            'id'
        );
        $second = self::T + WEEKSECS;

        $this->assertSame([$s1, $s2], $ids($second - 20 * MINSECS));
        $this->assertSame([$s1], $ids($second - 2 * HOURSECS));
    }

    /**
     * An activity with a Meet URL, a Calendar event id and two past weekly sessions.
     *
     * @param string $eventid Calendar event id stored on the activity.
     * @return array [activity record, first session id, second session id].
     */
    private function create_activity(string $eventid): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', [
            'course' => $course->id,
            'name' => 'Bate-papo Moodle',
            'url' => 'https://meet.google.com/abc-defg-hij',
        ]);
        $DB->set_field('googlemeet', 'eventid', $eventid, ['id' => $gm->id]);
        $DB->set_field('googlemeet', 'autosynchours', 4, ['id' => $gm->id]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $ids = [];
        foreach ([self::T, self::T + WEEKSECS] as $start) {
            $ids[] = (int)$DB->insert_record('googlemeet_events', (object)[
                'googlemeetid' => $gm->id,
                'eventdate' => $start,
                'duration' => HOURSECS,
                'timemodified' => self::T,
                'autosynced' => 0,
                'syncattempts' => 0,
                'nextsyncattempt' => 0,
            ]);
        }
        return array_merge([$DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST)], $ids);
    }
}
