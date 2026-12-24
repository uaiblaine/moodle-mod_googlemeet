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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');

/**
 * The days and times a schedule produces: clock changes, fortnights, the first day of the week, and how a length reads.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(schedule::class)]
final class schedule_days_test extends \advanced_testcase {
    /**
     * Schedules and the local date and time of every session.
     *
     * @return array [zone, first day of the week, first day, last day, start, end, weekdays, weeks, expected]
     */
    public static function schedule_provider(): array {
        return [
            // Clocks change on 29 March and 25 October 2026 in Madrid.
            'Madrid, spring' => ['Europe/Madrid', '1', '2026-03-09', '2026-04-06', '10:00', '11:00', ['Mon'], 1,
                ['2026-03-09 10:00', '2026-03-16 10:00', '2026-03-23 10:00', '2026-03-30 10:00', '2026-04-06 10:00']],
            'Madrid, autumn' => ['Europe/Madrid', '1', '2026-10-12', '2026-11-02', '10:00', '11:00', ['Mon'], 1,
                ['2026-10-12 10:00', '2026-10-19 10:00', '2026-10-26 10:00', '2026-11-02 10:00']],
            'no clock change' => ['America/Sao_Paulo', '1', '2026-03-09', '2026-04-06', '10:00', '11:00', ['Mon'], 1,
                ['2026-03-09 10:00', '2026-03-16 10:00', '2026-03-23 10:00', '2026-03-30 10:00', '2026-04-06 10:00']],
            'first day is the spring change' => ['Europe/Madrid', '1', '2026-03-29', '2026-04-05', '10:00', '11:00', ['Sun'], 1,
                ['2026-03-29 10:00', '2026-04-05 10:00']],
            'first day is the autumn change' => ['Europe/Madrid', '1', '2026-10-25', '2026-11-01', '10:00', '11:00', ['Sun'], 1,
                ['2026-10-25 10:00', '2026-11-01 10:00']],
            'late at night over the autumn change' => ['Europe/Madrid', '1', '2026-10-23', '2026-10-27', '23:30', '23:59',
                ['Mon', 'Tue', 'Sat', 'Sun'], 1,
                ['2026-10-23 23:30', '2026-10-24 23:30', '2026-10-25 23:30', '2026-10-26 23:30', '2026-10-27 23:30']],
            'fortnightly, late, over the autumn change' => ['Europe/Madrid', '1', '2026-10-12', '2026-11-09', '23:30', '23:59',
                ['Mon'], 2, ['2026-10-12 23:30', '2026-10-26 23:30', '2026-11-09 23:30']],
            'fortnightly, starts on a Sunday, week from Monday' => ['America/Sao_Paulo', '1', '2026-06-07', '2026-06-30',
                '10:00', '11:00', ['Mon', 'Sun'], 2,
                ['2026-06-07 10:00', '2026-06-15 10:00', '2026-06-21 10:00', '2026-06-29 10:00']],
            'fortnightly, starts on a Sunday, week from Sunday' => ['America/Sao_Paulo', '0', '2026-06-07', '2026-06-30',
                '10:00', '11:00', ['Mon', 'Sun'], 2,
                ['2026-06-07 10:00', '2026-06-08 10:00', '2026-06-21 10:00', '2026-06-22 10:00']],
            'fortnightly, starts on a Saturday, week from Sunday' => ['America/Sao_Paulo', '0', '2026-06-06', '2026-06-22',
                '10:00', '11:00', ['Mon'], 2, ['2026-06-06 10:00', '2026-06-15 10:00']],
        ];
    }

    /**
     * Every class falls on its day at its local time, the last one included.
     *
     * @param string $zone Timezone of the schedule.
     * @param string $weekstart Core's first day of the week.
     * @param string $first First day.
     * @param string $last Last day.
     * @param string $start Start time.
     * @param string $end End time.
     * @param string[] $weekdays Days with class.
     * @param int $weeks Weeks between two weeks with class.
     * @param string[] $expected Local date and time of every session.
     */
    #[DataProvider('schedule_provider')]
    public function test_sessions_fall_on_their_days(
        string $zone,
        string $weekstart,
        string $first,
        string $last,
        string $start,
        string $end,
        array $weekdays,
        int $weeks,
        array $expected
    ): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setTimezone($zone, $zone);
        $this->setAdminUser();
        $CFG->calendar_startwday = $weekstart;
        $tz = new \DateTimeZone($zone);
        $midnight = static fn(string $day): int => (new \DateTime($day, $tz))->getTimestamp();
        [$starthour, $startminute] = array_map('intval', explode(':', $start));
        [$endhour, $endminute] = array_map('intval', explode(':', $end));

        $id = $this->getDataGenerator()->create_module('googlemeet', [
            'course' => $this->getDataGenerator()->create_course()->id,
            'eventdate' => $midnight($first), 'eventenddate' => $midnight($last),
            'starthour' => $starthour, 'startminute' => $startminute, 'endhour' => $endhour, 'endminute' => $endminute,
            'addmultiply' => 1, 'days' => array_fill_keys($weekdays, 1), 'period' => $weeks,
        ])->id;

        $dates = $DB->get_fieldset_select('googlemeet_events', 'eventdate', 'googlemeetid = ? ORDER BY eventdate', [$id]);
        $local = array_map(
            static fn($date): string => (new \DateTime('@' . $date))->setTimezone($tz)->format('Y-m-d H:i'),
            $dates
        );
        $this->assertSame($expected, $local);
    }

    /**
     * Lengths and how they read.
     *
     * @return array
     */
    public static function length_provider(): array {
        return [
            'under an hour' => [45, '45 min'],
            'one hour' => [60, '1 h'],
            'an hour and a half' => [90, '1 h 30 min'],
            'two hours less a minute' => [119, '1 h 59 min'],
            'three hours' => [180, '3 h'],
        ];
    }

    /**
     * The length of a class is written exactly, never rounded to the hour.
     *
     * @param int $minutes Length in minutes.
     * @param string $expected Text beside the times.
     */
    #[DataProvider('length_provider')]
    public function test_a_length_is_not_rounded(int $minutes, string $expected): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $id = $this->getDataGenerator()->create_module('googlemeet', [
            'course' => $this->getDataGenerator()->create_course()->id,
        ])->id;
        $DB->insert_record('googlemeet_events', (object)['googlemeetid' => $id, 'eventdate' => time() + 90 * MINSECS,
            'duration' => $minutes * MINSECS, 'timemodified' => time()]);

        $events = schedule::get_upcoming_events($id)['upcomingevents'];

        $this->assertSame($expected, $events[0]->durationformatted);
        $this->assertStringContainsString('2h', $events[0]->timeinfo, 'The time left may stay rounded.');
    }
}
