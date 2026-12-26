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

use stdClass;

/**
 * What is wrong with the dates and times somebody writes for a schedule.
 *
 * Asked by the settings form of an activity and by the table that makes activities for the groups of a course, before
 * anything is saved: the save itself takes whatever it is given.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class schedule_check {
    /** @var string The day and the hours of the first class. */
    public const TIME = 'eventtime';

    /** @var string The days of the week it is repeated on. */
    public const DAYS = 'days';

    /** @var string The last day of the series. */
    public const UNTIL = 'eventenddategroup';

    /**
     * The errors of a schedule.
     *
     * @param stdClass $settings timezone, eventdate, starthour, startminute, endhour and endminute; and, for a series,
     *     addmultiply, days, period and eventenddate.
     * @param stdClass[] $holidays Periods without class ({@see schedule::holidays_from_form()}).
     * @param int $coursestart When the course starts.
     * @return string[] What is wrong, a constant of this class, which is the field of the settings form => why.
     */
    public static function errors(stdClass $settings, array $holidays, int $coursestart): array {
        $errors = [];
        $starttime = $settings->starthour * HOURSECS + $settings->startminute * MINSECS;
        $endtime = $settings->endhour * HOURSECS + $settings->endminute * MINSECS;
        if ($endtime < $starttime) {
            $errors[self::TIME] = get_string('invalideventendtime', 'googlemeet');
        }

        if (!empty($settings->addmultiply)) {
            $first = (int)$settings->eventdate;
            $last = (int)($settings->eventenddate ?? 0);
            if ($first !== 0 && $last !== 0 && $last < $first) {
                $errors[self::UNTIL] = get_string('invalideventenddate', 'googlemeet');
            }
            if (!calendar_sync::normalise_days($settings->days ?? null)) {
                $errors[self::DAYS] = get_string('checkweekdays', 'googlemeet');
            } else if (!self::has_class($settings, $holidays)) {
                $errors[self::DAYS] = get_string('noeventswithperiod', 'googlemeet');
            }
            if (round(($last - $first) / DAYSECS) > YEARSECS / DAYSECS) {
                $errors[self::UNTIL] = get_string('timeahead', 'googlemeet');
            }
        }

        $day = schedule_zone::day((int)$settings->eventdate, $settings->timezone);
        if (schedule::start_on($day, $settings) < $coursestart) {
            $errors[self::TIME] = get_string(
                'earlierto',
                'googlemeet',
                recording_format::short_date($coursestart, 'strftimedmyhm')
            );
        }
        return $errors;
    }

    /**
     * Whether a schedule has a class outside its holidays.
     *
     * @param stdClass $settings As in {@see self::errors()}.
     * @param stdClass[] $holidays Periods without class.
     * @return bool
     */
    private static function has_class(stdClass $settings, array $holidays): bool {
        foreach (schedule::session_days($settings, $settings->timezone) as $day) {
            if (!schedule::is_holiday(schedule::start_on($day, $settings), $holidays)) {
                return true;
            }
        }
        return false;
    }
}
