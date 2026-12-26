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

use core_date;
use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/**
 * The timezone a schedule is written in (googlemeet.timezone), and the calendar arithmetic done in it.
 *
 * Dates of a schedule are stored as the midnight of a day and its times as an hour and a minute, so they only
 * mean something in one timezone: the one of the person who created the activity, whoever saves the form later.
 * Days are walked and moved as calendar days, never as 86400 seconds, so a clock change moves no class.
 *
 * An activity without a recorded timezone (made before the column, or restored from a backup without a usable
 * one) gets the organiser's, or the server's when it has no organiser, through {@see self::ensure()}: its dates
 * are rewritten so that every session stays at the instant it had. Until then, holidays and cancelled dates are
 * days of the server, as they were stored.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class schedule_zone {
    /** @var int Seconds past UTC midnight from which a stored midnight is read as one east of Greenwich. */
    private const EAST_FROM = 10 * HOURSECS + 30 * MINSECS;

    /**
     * Whether a value names a timezone this site can compute in.
     *
     * Only names PHP lists are accepted: a bare offset or a number has no clock changes to follow.
     *
     * @param string|null $timezone Value to check, for instance the one a backup carries.
     * @return bool
     */
    public static function is_valid(?string $timezone): bool {
        static $names = null;
        $names ??= array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC));
        return $timezone !== null && isset($names[$timezone]);
    }

    /**
     * Timezone of a person, the server's when they have none of their own.
     *
     * @param stdClass|null $user User record, null for the current user.
     * @return string
     */
    public static function of_user(?stdClass $user = null): string {
        return core_date::get_user_timezone($user);
    }

    /**
     * Timezone the stored days of an activity are read in: the recorded one, or the server's while there is none.
     *
     * @param stdClass $googlemeet Activity record, or data with its id only.
     * @return string
     */
    public static function of(stdClass $googlemeet): string {
        global $DB;
        $timezone = property_exists($googlemeet, 'timezone')
            ? $googlemeet->timezone
            : ($DB->get_field('googlemeet', 'timezone', ['id' => (int)($googlemeet->id ?? 0)]) ?: null);
        return self::is_valid($timezone) ? $timezone : core_date::get_server_timezone();
    }

    /**
     * Calendar day of an instant.
     *
     * @param int $timestamp Instant.
     * @param string $timezone Timezone.
     * @return string Y-m-d; such days compare in calendar order.
     */
    public static function day(int $timestamp, string $timezone): string {
        return self::local($timestamp, $timezone)->format('Y-m-d');
    }

    /**
     * Instant of a local time on a day. A time the clocks skip is read as the one an hour later.
     *
     * @param string $day Y-m-d.
     * @param int $hour Hour.
     * @param int $minute Minute.
     * @param string $timezone Timezone.
     * @return int
     */
    public static function at(string $day, int $hour, int $minute, string $timezone): int {
        return (new DateTimeImmutable($day, new DateTimeZone($timezone)))->setTime($hour, $minute)->getTimestamp();
    }

    /**
     * The day and the times a new activity is offered: an hour of class from the next full hour.
     *
     * A class ends on the day it starts, so when the next full hour is 23 or later it is the next day from 8 to 9.
     *
     * @param int $now Current time.
     * @param string $timezone Timezone of the schedule.
     * @return int[] Columns of googlemeet: eventdate, starthour, startminute, endhour and endminute.
     */
    public static function first_class(int $now, string $timezone): array {
        $day = self::day($now, $timezone);
        $hour = (int)self::local($now, $timezone)->format('G') + 1;
        if ($hour >= 23) {
            $day = self::add_days($day, 1);
            $hour = 8;
        }
        return ['eventdate' => self::at($day, 0, 0, $timezone), 'starthour' => $hour, 'startminute' => 0,
            'endhour' => $hour + 1, 'endminute' => 0];
    }

    /**
     * The day some days before or after another.
     *
     * @param string $day Y-m-d.
     * @param int $days Days to add; negative goes back.
     * @return string Y-m-d.
     */
    public static function add_days(string $day, int $days): string {
        return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    /**
     * Move an instant by the whole days of a shift, keeping its local time.
     *
     * A course start date moves by a number of seconds that carries the clock change between the two dates, and may
     * change its hour too; a class keeps its own time.
     *
     * @param int $timestamp Instant; 0 (no date) stays 0.
     * @param int $timeshift Seconds between the old and the new start date.
     * @param string $timezone Timezone of the schedule.
     * @return int
     */
    public static function shift(int $timestamp, int $timeshift, string $timezone): int {
        if ($timestamp === 0) {
            return 0;
        }
        return self::local($timestamp, $timezone)
            ->modify(sprintf('%+d days', (int)round($timeshift / DAYSECS)))
            ->getTimestamp();
    }

    /**
     * Record the timezone of an activity that has none, with its dates rewritten in it.
     *
     * Runs under the schedule lock, taken here: a second rewrite would read already converted days as days of the
     * server. No session row is touched.
     *
     * @param int $googlemeetid Activity id.
     * @return void
     */
    public static function ensure(int $googlemeetid): void {
        global $DB;
        if (self::is_valid($DB->get_field('googlemeet', 'timezone', ['id' => $googlemeetid]) ?: null)) {
            return;
        }
        $lock = schedule::lock($googlemeetid);
        try {
            self::ensure_locked($googlemeetid);
        } finally {
            $lock->release();
        }
    }

    /**
     * {@see self::ensure()} for a caller that already holds the schedule lock of the activity.
     *
     * @param int $googlemeetid Activity id.
     * @return void
     */
    public static function ensure_locked(int $googlemeetid): void {
        global $DB;
        $googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid]);
        if (!$googlemeet || self::is_valid($googlemeet->timezone)) {
            return;
        }
        $written = self::written_schedule($googlemeet);
        foreach ($written->holidays as $holiday) {
            $DB->update_record('googlemeet_holidays', (object)[
                'id' => $holiday->id, 'startdate' => $holiday->startdate, 'enddate' => $holiday->enddate,
            ]);
        }
        foreach ($written->cancelled as $cancelled) {
            $DB->update_record('googlemeet_cancelled', (object)[
                'id' => $cancelled->id, 'cancelleddate' => $cancelled->cancelleddate,
            ]);
        }
        $DB->update_record('googlemeet', (object)(['id' => $googlemeetid] + $written->settings));
    }

    /**
     * The schedule of an activity as its form shows it, in one valid timezone. Writes nothing.
     *
     * @param stdClass $googlemeet Full activity record.
     * @return stdClass timezone; settings (the googlemeet columns, timezone included); holidays and cancelled (rows).
     */
    public static function written_schedule(stdClass $googlemeet): stdClass {
        $holidays = schedule::get_holidays($googlemeet->id);
        $cancelled = schedule::get_cancelled($googlemeet->id);
        $columns = ['timezone', 'eventdate', 'eventenddate', 'starthour', 'startminute', 'endhour', 'endminute', 'days'];
        $settings = array_intersect_key((array)$googlemeet, array_flip($columns));
        if (self::is_valid($googlemeet->timezone ?? null)) {
            return (object)['timezone' => $googlemeet->timezone, 'settings' => $settings, 'holidays' => $holidays,
                'cancelled' => $cancelled];
        }

        $settings = self::convert($googlemeet) + $settings;
        $timezone = $settings['timezone'];
        $server = core_date::get_server_timezone();
        $start = self::first_start($googlemeet);
        $moved = self::days_between(self::day($start, $server), self::day($start, $timezone));
        $rewrite = static fn($date): int => self::at(self::add_days(self::day((int)$date, $server), $moved), 0, 0, $timezone);
        foreach ($holidays as $holiday) {
            $holiday->startdate = $rewrite($holiday->startdate);
            $holiday->enddate = $rewrite($holiday->enddate);
            $holiday->timezone = $timezone;
        }
        foreach ($cancelled as $date) {
            $date->cancelleddate = $rewrite($date->cancelleddate);
            $date->timezone = $timezone;
        }
        return (object)['timezone' => $timezone, 'settings' => $settings, 'holidays' => $holidays, 'cancelled' => $cancelled];
    }

    /**
     * Choose the timezone of an activity that has none, and its settings written in it.
     *
     * The organiser's comes first, then the server's, then one with the offset the stored midnight shows. The first
     * one that keeps every session to come at its instant wins: a timezone with other clock changes than the one the
     * schedule was saved in would move some of them, and one where the class crosses midnight cannot be written in
     * the form.
     *
     * @param stdClass $googlemeet Activity record without a timezone.
     * @return array Columns of googlemeet: timezone, eventdate, eventenddate, hours, minutes and days.
     */
    private static function convert(stdClass $googlemeet): array {
        global $DB;
        $server = core_date::get_server_timezone();
        $organiser = creator::resolve($googlemeet);
        $candidates = array_unique(array_filter([
            $organiser ? self::of_user($organiser) : $server,
            $server,
            timezone_name_from_abbr('', self::written_offset((int)$googlemeet->eventdate), 0),
        ], [self::class, 'is_valid']));
        $next = $DB->get_fieldset_select(
            'googlemeet_events',
            'eventdate',
            'googlemeetid = ? AND eventdate > ?',
            [$googlemeet->id, time()]
        );

        $representable = null;
        foreach ($candidates as $timezone) {
            $settings = self::rewrite($googlemeet, $timezone, $candidates);
            if ($settings === null) {
                continue;
            }
            $representable ??= $settings;
            $time = sprintf('%02d:%02d', $settings['starthour'], $settings['startminute']);
            $moves = array_filter(
                $next,
                static fn($date): bool => self::local((int)$date, $timezone)->format('H:i') !== $time
            );
            if (!$moves) {
                return $settings;
            }
        }
        return $representable ?? ['timezone' => $server];
    }

    /**
     * The settings of a schedule written in another timezone, at the same instants.
     *
     * @param stdClass $googlemeet Activity record without a timezone.
     * @param string $timezone Timezone to write them in.
     * @param string[] $known Timezones a stored midnight is looked for in.
     * @return array|null Columns of googlemeet; null when the class would cross midnight.
     */
    private static function rewrite(stdClass $googlemeet, string $timezone, array $known): ?array {
        $eventdate = (int)$googlemeet->eventdate;
        if (self::is_midnight($eventdate, $timezone)) {
            $settings = ['timezone' => $timezone, 'eventdate' => $eventdate, 'starthour' => (int)$googlemeet->starthour,
                'startminute' => (int)$googlemeet->startminute];
            if (!empty($googlemeet->eventenddate)) {
                $settings['eventenddate'] = self::at(self::written_day((int)$googlemeet->eventenddate, $known), 0, 0, $timezone);
            }
            return $settings;
        }

        $start = self::local(self::first_start($googlemeet), $timezone);
        $startminutes = (int)$start->format('G') * 60 + (int)$start->format('i');
        $endminutes = $startminutes + ((int)$googlemeet->endhour - (int)$googlemeet->starthour) * 60
            + (int)$googlemeet->endminute - (int)$googlemeet->startminute;
        if ($endminutes >= 24 * 60) {
            return null;
        }
        $moved = self::days_between(self::written_day($eventdate, $known), $start->format('Y-m-d'));
        $settings = [
            'timezone' => $timezone,
            'eventdate' => $start->setTime(0, 0)->getTimestamp(),
            'starthour' => intdiv($startminutes, 60),
            'startminute' => $startminutes % 60,
            'endhour' => intdiv($endminutes, 60),
            'endminute' => $endminutes % 60,
        ];
        if (!empty($googlemeet->eventenddate)) {
            $lastday = self::add_days(self::written_day((int)$googlemeet->eventenddate, $known), $moved);
            $settings['eventenddate'] = self::at($lastday, 0, 0, $timezone);
        }
        $names = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $days = [];
        foreach (array_keys(calendar_sync::normalise_days($googlemeet->days ?? null)) as $name) {
            $days[$names[(array_search($name, $names, true) + $moved + 7) % 7]] = '1';
        }
        if ($days) {
            $settings['days'] = json_encode($days);
        }
        return $settings;
    }

    /**
     * Start of the first class of a schedule whose timezone is not known.
     *
     * @param stdClass $googlemeet Activity record.
     * @return int
     */
    private static function first_start(stdClass $googlemeet): int {
        return (int)$googlemeet->eventdate + (int)$googlemeet->starthour * HOURSECS + (int)$googlemeet->startminute * MINSECS;
    }

    /**
     * The day a stored midnight stood for, whatever the timezone it was saved in.
     *
     * @param int $midnight Stored date.
     * @param string[] $known Timezones to try first.
     * @return string Y-m-d.
     */
    private static function written_day(int $midnight, array $known): string {
        foreach ($known as $timezone) {
            if (self::is_midnight($midnight, $timezone)) {
                return self::day($midnight, $timezone);
            }
        }
        return self::day($midnight + self::written_offset($midnight), 'UTC');
    }

    /**
     * Offset from UTC of the timezone a stored midnight was saved in.
     *
     * An offset of +13 and one of -11 give the same instant; the eastern one is taken, where more people live.
     *
     * @param int $midnight Stored date.
     * @return int Seconds east of Greenwich.
     */
    private static function written_offset(int $midnight): int {
        $past = (($midnight % DAYSECS) + DAYSECS) % DAYSECS;
        return $past < self::EAST_FROM ? -$past : DAYSECS - $past;
    }

    /**
     * Whether an instant is the start of a day.
     *
     * @param int $timestamp Instant.
     * @param string $timezone Timezone.
     * @return bool
     */
    private static function is_midnight(int $timestamp, string $timezone): bool {
        return self::at(self::day($timestamp, $timezone), 0, 0, $timezone) === $timestamp;
    }

    /**
     * Days from one day to another.
     *
     * @param string $from Y-m-d.
     * @param string $to Y-m-d.
     * @return int Negative when $to is earlier.
     */
    private static function days_between(string $from, string $to): int {
        $utc = new DateTimeZone('UTC');
        return (int)(new DateTimeImmutable($from, $utc))->diff(new DateTimeImmutable($to, $utc))->format('%r%a');
    }

    /**
     * Local date and time of an instant.
     *
     * @param int $timestamp Instant.
     * @param string $timezone Timezone.
     * @return DateTimeImmutable
     */
    private static function local(int $timestamp, string $timezone): DateTimeImmutable {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($timezone));
    }
}
