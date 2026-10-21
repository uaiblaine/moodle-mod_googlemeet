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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The placement rule (class recording or other video of the meeting) and the recorded span line.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_locator::class)]
#[CoversClass(recording_span::class)]
final class recording_placement_test extends \advanced_testcase {
    /** @var int Session start (2026-10-20 10:00 UTC). */
    private const T = 1792490400;

    /**
     * Recorded spans against a one-hour session, with the default two minutes.
     *
     * @return array [recording start, recording end, has session, expected placement]
     */
    public static function placement_provider(): array {
        $t = self::T;
        return [
            'overlaps the schedule' => [$t + 5 * MINSECS, $t + 50 * MINSECS, true, 'main'],
            'started early, overlaps' => [$t - 10 * MINSECS, $t + 20 * MINSECS, true, 'main'],
            'runs past the end, overlaps' => [$t + 30 * MINSECS, $t + 3 * HOURSECS, true, 'main'],
            'exactly the threshold' => [$t + MINSECS, $t + 3 * MINSECS, true, 'main'],
            'wholly before the session' => [$t - 40 * MINSECS, $t - 10 * MINSECS, true, 'extra'],
            'ends at the session start' => [$t - 40 * MINSECS, $t, true, 'extra'],
            'wholly after the session' => [$t + 70 * MINSECS, $t + 100 * MINSECS, true, 'extra'],
            'starts at the session end' => [$t + HOURSECS, $t + 2 * HOURSECS, true, 'extra'],
            'too short inside the session' => [$t + 10 * MINSECS, $t + 10 * MINSECS + 119, true, 'extra'],
            'no recorded span' => [0, 0, true, 'main'],
            'no recorded end' => [$t - 3 * HOURSECS, 0, true, 'main'],
            'no session' => [$t - 3 * HOURSECS, $t - 3 * HOURSECS + 30, false, 'main'],
        ];
    }

    /**
     * The rule demotes only what it can measure against a session.
     *
     * @param int $start Recording start.
     * @param int $end Recording end.
     * @param bool $hassession Whether the recording has a session.
     * @param string $expected Expected placement.
     */
    #[DataProvider('placement_provider')]
    public function test_placement(int $start, int $end, bool $hassession, string $expected): void {
        $session = $hassession ? ['start' => self::T, 'end' => self::T + HOURSECS] : null;
        $this->assertSame($expected, recording_locator::placement($start, $end, $session, 2));
    }

    /**
     * The threshold is the one passed in: 0 keeps a one-second overlap as a class recording, 60
     * demotes a 59-minute one.
     */
    public function test_placement_follows_the_threshold(): void {
        $session = ['start' => self::T, 'end' => self::T + HOURSECS];
        $this->assertSame('main', recording_locator::placement(self::T + 10, self::T + 11, $session, 0));
        $this->assertSame('extra', recording_locator::placement(self::T + 10, self::T + 11, $session, 2));
        $this->assertSame('extra', recording_locator::placement(self::T, self::T + 59 * MINSECS, $session, 60));
        $this->assertSame('main', recording_locator::placement(self::T, self::T + 60 * MINSECS, $session, 60));
    }

    /**
     * A session without a duration is still overlapped by a recording that spans its start.
     */
    public function test_placement_with_a_session_without_duration(): void {
        $session = ['start' => self::T, 'end' => self::T];
        $this->assertSame('main', recording_locator::placement(self::T - MINSECS, self::T + 10 * MINSECS, $session, 2));
        $this->assertSame('extra', recording_locator::placement(self::T + MINSECS, self::T + 10 * MINSECS, $session, 2));
    }

    /**
     * placement_of() reads the row's session from the map and treats an unknown session as none.
     */
    public function test_placement_of_a_row(): void {
        $sessions = [7 => ['start' => self::T, 'end' => self::T + HOURSECS]];
        $row = (object)['sessionid' => 7, 'recordingstart' => self::T + 2 * HOURSECS, 'recordingend' => self::T + 3 * HOURSECS];
        $this->assertSame('extra', recording_locator::placement_of($row, $sessions, 2));
        $row->sessionid = 8;
        $this->assertSame('main', recording_locator::placement_of($row, $sessions, 2));
        $row->sessionid = null;
        $this->assertSame('main', recording_locator::placement_of($row, $sessions, 2));
    }

    /**
     * googlemeet/extraminutes: default 2 while never saved, kept within 0 to 60.
     */
    public function test_extra_minutes_setting(): void {
        $this->resetAfterTest();
        unset_config('extraminutes', 'googlemeet');
        $this->assertSame(2, recording_locator::extra_minutes());
        set_config('extraminutes', '0', 'googlemeet');
        $this->assertSame(0, recording_locator::extra_minutes());
        set_config('extraminutes', '15', 'googlemeet');
        $this->assertSame(15, recording_locator::extra_minutes());
        set_config('extraminutes', '500', 'googlemeet');
        $this->assertSame(60, recording_locator::extra_minutes());
    }

    /**
     * The span line, the run-past-end flag (only beyond one minute) and the bar on one axis.
     */
    public function test_span_context(): void {
        $this->resetAfterTest();
        $this->setTimezone('UTC');
        $this->setAdminUser();
        $sessions = [3 => ['start' => self::T, 'end' => self::T + HOURSECS]];

        // Started 5 minutes early, ended 15 minutes late: the axis runs 09:55-11:15 (80 minutes).
        $row = (object)['sessionid' => 3, 'recordingstart' => self::T - 5 * MINSECS, 'recordingend' => self::T + 75 * MINSECS];
        $context = recording_span::context($row, $sessions);
        $this->assertTrue($context['hasrecordedspan']);
        $this->assertSame(get_string('recordedspan', 'googlemeet', (object)[
            'start' => '09:55', 'end' => '11:15', 'duration' => get_string('event_time_minutes', 'googlemeet', 80),
        ]), $context['recordedspanlabel']);
        $this->assertSame(get_string('recordingrunspastend', 'googlemeet', 15), $context['runspastendlabel']);
        $this->assertTrue($context['hasspanbar']);
        $this->assertSame('left: 6.25%; width: 75.00%;', $context['spanscheduledstyle']);
        $this->assertSame('left: 0.00%; width: 100.00%;', $context['spanrecordedstyle']);

        // One minute past the end is on time.
        $row->recordingend = self::T + HOURSECS + MINSECS;
        $this->assertSame('', recording_span::context($row, $sessions)['runspastendlabel']);
        $row->recordingend = self::T + HOURSECS + MINSECS + 1;
        $this->assertNotSame('', recording_span::context($row, $sessions)['runspastendlabel']);

        // Without a session: the line, no bar and no flag.
        $row->sessionid = null;
        $context = recording_span::context($row, $sessions);
        $this->assertTrue($context['hasrecordedspan']);
        $this->assertFalse($context['hasspanbar']);
        $this->assertSame('', $context['runspastendlabel']);

        // Without a recorded span: nothing at all.
        $context = recording_span::context((object)['sessionid' => 3, 'recordingstart' => 0, 'recordingend' => 0], $sessions);
        $this->assertFalse($context['hasrecordedspan']);
        $this->assertFalse($context['hasspanbar']);
        $this->assertSame('', $context['recordedspanlabel']);
    }

    /**
     * A recording under a minute shows its seconds, not "0 min".
     */
    public function test_duration_label_under_a_minute(): void {
        $this->assertSame(format_time(40), recording_span::duration_label(40));
        $this->assertSame(get_string('event_time_minutes', 'googlemeet', 11), recording_span::duration_label(11 * MINSECS + 10));
    }
}
