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

use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');

/**
 * The Meet meeting-record locator of the recording sync.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_locator::class)]
final class recording_locator_test extends \advanced_testcase {
    /** @var int Start of the first session (2026-10-20 20:00 UTC). */
    private const T = 1792526400;

    /**
     * Two one-hour sessions a week apart.
     *
     * @return array[]
     */
    private static function sessions(): array {
        return [
            ['id' => 11, 'start' => self::T, 'end' => self::T + HOURSECS],
            ['id' => 12, 'start' => self::T + WEEKSECS, 'end' => self::T + WEEKSECS + HOURSECS],
        ];
    }

    /**
     * An activity record with a Meet URL and site windows.
     *
     * @return \stdClass
     */
    private static function activity(): \stdClass {
        return (object)['id' => 1, 'url' => 'https://meet.google.com/abc-defg-hij',
            'sessionwindowbefore' => null, 'sessionwindowafter' => null];
    }

    /**
     * A Meet artifact as meet_api_source::list_artifacts() returns it.
     *
     * @param string $state Artifact state.
     * @param int $start Start time.
     * @param int $end End time.
     * @param string $fileid Drive id.
     * @return array
     */
    private static function artifact(string $state, int $start, int $end, string $fileid): array {
        return ['name' => 'x', 'state' => $state, 'start' => $start, 'end' => $end, 'fileid' => $fileid, 'exporturi' => ''];
    }

    /**
     * A time belongs to the session whose widened window holds it, the nearest start winning.
     */
    public function test_assign_session(): void {
        $sessions = [
            ['id' => 1, 'start' => self::T, 'end' => self::T + HOURSECS],
            ['id' => 2, 'start' => self::T + 2 * HOURSECS, 'end' => self::T + 3 * HOURSECS],
        ];
        $before = HOURSECS;
        $after = 3 * HOURSECS;

        $this->assertSame(1, recording_locator::assign_session($sessions, self::T - 30 * MINSECS, $before, $after));
        $this->assertSame(0, recording_locator::assign_session($sessions, self::T - 2 * HOURSECS, $before, $after));
        // Inside both windows: session 2 starts nearer.
        $this->assertSame(2, recording_locator::assign_session($sessions, self::T + 110 * MINSECS, $before, $after));
        $this->assertSame(0, recording_locator::assign_session($sessions, self::T + 7 * HOURSECS, $before, $after));
        $this->assertSame(0, recording_locator::assign_session($sessions, 0, $before, $after));
    }

    /**
     * The activity override wins over the site setting, an empty override means the site value, and
     * every value is held within 0 and 720 minutes.
     */
    public function test_windows_follow_activity_then_site_within_bounds(): void {
        $this->resetAfterTest();
        $activity = self::activity();

        unset_config('sessionwindowbefore', 'googlemeet');
        unset_config('sessionwindowafter', 'googlemeet');
        $this->assertSame([60 * MINSECS, 180 * MINSECS], recording_locator::windows($activity));

        set_config('sessionwindowbefore', 30, 'googlemeet');
        set_config('sessionwindowafter', 90, 'googlemeet');
        $this->assertSame([30 * MINSECS, 90 * MINSECS], recording_locator::windows($activity));

        $activity->sessionwindowbefore = 0;
        $activity->sessionwindowafter = 5000;
        $this->assertSame([0, 720 * MINSECS], recording_locator::windows($activity));

        $activity->sessionwindowbefore = '';
        $this->assertSame(30 * MINSECS, recording_locator::windows($activity)[0]);
    }

    /**
     * Sources follow googlemeet/recordingsources; a site that never saved it has every source on.
     */
    public function test_enabled_sources(): void {
        $this->resetAfterTest();

        unset_config('recordingsources', 'googlemeet');
        $this->assertSame(['meetapi', 'drivesearch'], recording_locator::enabled_sources());
        set_config('recordingsources', 'drivesearch', 'googlemeet');
        $this->assertFalse(recording_locator::source_enabled(recording_locator::SOURCE_MEETAPI));
        $this->assertTrue(recording_locator::source_enabled(recording_locator::SOURCE_DRIVESEARCH));
        // Nothing ticked: no source at all, not the default.
        set_config('recordingsources', '', 'googlemeet');
        $this->assertSame([], recording_locator::enabled_sources());
        // Order is the run order, whatever order the setting stores.
        set_config('recordingsources', 'drivesearch,meetapi', 'googlemeet');
        $this->assertSame(['meetapi', 'drivesearch'], recording_locator::enabled_sources());
    }

    /**
     * A recording in the window is a candidate of its session with its times, notes and transcript
     * documents; one started before the session inside the window is assigned to it.
     */
    public function test_locate_assigns_recordings_in_the_window(): void {
        $this->resetAfterTest();
        $meet = new recording_locator_fake_meet_source(
            [
                ['name' => 'conferenceRecords/c1', 'start' => self::T - 54 * MINSECS, 'end' => self::T - 52 * MINSECS],
                ['name' => 'conferenceRecords/c2', 'start' => self::T + WEEKSECS, 'end' => self::T + WEEKSECS + HOURSECS],
            ],
            [
                'conferenceRecords/c1' => [
                    'recordings' => [self::artifact('FILE_GENERATED', self::T - 54 * MINSECS, self::T - 52 * MINSECS, 'vid1')],
                    'transcripts' => [self::artifact('FILE_GENERATED', 0, 0, 'notes1')],
                    'smartnotes' => [self::artifact('FILE_GENERATED', 0, 0, 'notes1')],
                ],
                'conferenceRecords/c2' => [
                    'recordings' => [
                        self::artifact('FILE_GENERATED', self::T + WEEKSECS + 60, self::T + WEEKSECS + HOURSECS, 'vid2'),
                    ],
                ],
            ]
        );
        $locator = new recording_locator($meet);

        $result = $locator->locate(self::activity(), self::sessions(), self::T + WEEKSECS + 2 * HOURSECS);

        $this->assertSame('', $result['error']);
        $this->assertSame([], $result['pending']);
        $this->assertSame([
            'driveid' => 'vid1',
            'source' => 'meetapi',
            'sessionid' => 11,
            'conferencerecord' => 'conferenceRecords/c1',
            'recordingstart' => self::T - 54 * MINSECS,
            'recordingend' => self::T - 52 * MINSECS,
            'notesdocid' => 'notes1',
            'transcriptdocid' => 'notes1',
        ], $result['candidates'][0]);
        $this->assertSame(12, $result['candidates'][1]['sessionid']);
        $this->assertSame('', $result['candidates'][1]['notesdocid']);
        // Conferences are read from the first session start minus the window before.
        $this->assertSame(['abc-defg-hij', self::T - HOURSECS, self::T + WEEKSECS + 2 * HOURSECS], $meet->conferencecalls[0]);
    }

    /**
     * A recording outside every window is no candidate, and a conference outside every window has
     * no artifacts listed at all.
     */
    public function test_locate_ignores_recordings_outside_every_window(): void {
        $this->resetAfterTest();
        $meet = new recording_locator_fake_meet_source(
            [
                // The room reused three days after session 11, far outside its windows.
                ['name' => 'conferenceRecords/away', 'start' => self::T + 3 * DAYSECS, 'end' => self::T + 3 * DAYSECS + HOURSECS],
                // Opened during session 11, but the recording only started 5 hours after its end.
                ['name' => 'conferenceRecords/late', 'start' => self::T + 30 * MINSECS, 'end' => self::T + 7 * HOURSECS],
            ],
            [
                'conferenceRecords/away' => [
                    'recordings' => [self::artifact('FILE_GENERATED', self::T + 3 * DAYSECS, self::T + 3 * DAYSECS + 600, 'vidx')],
                ],
                'conferenceRecords/late' => [
                    'recordings' => [self::artifact('FILE_GENERATED', self::T + 6 * HOURSECS, self::T + 7 * HOURSECS, 'vidy')],
                ],
            ]
        );

        $result = (new recording_locator($meet))->locate(self::activity(), self::sessions(), self::T + 8 * DAYSECS);

        $this->assertSame([], $result['candidates']);
        $this->assertNotContains('conferenceRecords/away', $meet->artifactcalls);
        $this->assertContains('conferenceRecords/late', $meet->artifactcalls);
    }

    /**
     * A recording Meet has not saved to Drive yet marks its session pending and is no candidate.
     */
    public function test_locate_marks_unsaved_recording_pending(): void {
        $this->resetAfterTest();
        $meet = new recording_locator_fake_meet_source(
            [['name' => 'conferenceRecords/c1', 'start' => self::T, 'end' => self::T + HOURSECS]],
            ['conferenceRecords/c1' => ['recordings' => [self::artifact('ENDED', self::T + 60, self::T + HOURSECS, '')]]]
        );

        $result = (new recording_locator($meet))->locate(self::activity(), self::sessions(), self::T + 2 * HOURSECS);

        $this->assertSame([], $result['candidates']);
        $this->assertSame([11 => true], $result['pending']);
    }

    /**
     * A scope error is reported, never thrown; a missing source is reported as skipped.
     */
    public function test_locate_reports_scope_error_and_skipped_source(): void {
        $this->resetAfterTest();
        $meet = new recording_locator_fake_meet_source([], [], '403: Request had insufficient authentication scopes.');

        $result = (new recording_locator($meet))->locate(self::activity(), self::sessions(), self::T + 2 * HOURSECS);
        $this->assertTrue($result['scopeerror']);
        $this->assertStringContainsString('insufficient authentication scopes', $result['error']);
        $this->assertSame([], $result['candidates']);

        $result = (new recording_locator(null, 'off'))->locate(self::activity(), self::sessions(), self::T + 2 * HOURSECS);
        $this->assertSame('off', $result['skipped']);
        $this->assertFalse($result['scopeerror']);

        // Sessions older than the lookback are not read from Meet at all.
        $meet = new recording_locator_fake_meet_source([], []);
        $result = (new recording_locator($meet))->locate(self::activity(), self::sessions(), self::T + 90 * DAYSECS);
        $this->assertSame([], $meet->conferencecalls);
        $this->assertNotSame('', $result['skipped']);
    }
}
