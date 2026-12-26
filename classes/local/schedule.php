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

use mod_googlemeet\helper;
use mod_googlemeet\local\attendance\service as attendance_service;
use stdClass;

/**
 * The session schedule of an activity: holiday periods and cancelled dates, the session day, the
 * googlemeet_events rows built from the recurrence settings and their core calendar mirrors, the
 * upcoming-session list and the auto-sync retry reset. Every date is a day of the schedule's timezone
 * ({@see schedule_zone}).
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class schedule {
    /** @var int Seconds a save waits for another one of the same activity. */
    private const LOCK_TIMEOUT = 10;

    /**
     * Take the lock every writer of an activity's schedule holds. The caller releases it in a finally.
     *
     * @param int $googlemeetid Activity id.
     * @return \core\lock\lock
     * @throws \moodle_exception When another save holds it for too long.
     */
    public static function lock(int $googlemeetid): \core\lock\lock {
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')
            ->get_lock('schedule_' . $googlemeetid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        return $lock;
    }

    /**
     * Store an edited activity with its holidays, cancelled dates and sessions, and queue the Google Calendar
     * patch when the edit changed what the Google event holds.
     *
     * The patch is queued last: a task that starts at once must find everything it sends already stored.
     *
     * @param stdClass $googlemeet Form data ready for update_record(): days as JSON, null without recurrence.
     * @return bool Result of the update.
     */
    public static function save_edited(stdClass $googlemeet): bool {
        global $DB;

        $id = (int)$googlemeet->id;
        $lock = self::lock($id);
        try {
            schedule_zone::ensure_locked($id);
            $before = $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
            // The timezone belongs to the activity, not to whoever saves it.
            $googlemeet->timezone = $before->timezone;
            // Asked before the lock too: a class may have begun since, or somebody else have saved.
            if (group_choice::denied($before, (array)$googlemeet, (int)$before->course)) {
                throw new \moodle_exception('group_changedenied', 'googlemeet');
            }
            if (group_choice::starts_over($before, (array)$googlemeet)) {
                foreach (group_choice::NO_ROOM as $field => $value) {
                    $googlemeet->$field = $value;
                }
            }
            // Asked before the lock too: the activity may have got an organiser since.
            foreach (creator::denied_source_changes($before, (array)$googlemeet) as $field) {
                unset($googlemeet->$field);
            }
            $organiser = (object)[
                'id' => $id,
                'creatoremail' => $googlemeet->creatoremail ?? $before->creatoremail,
                'creatoruserid' => $googlemeet->creatoruserid ?? $before->creatoruserid,
            ];
            if (!creator::may_change_source($organiser)) {
                unset($googlemeet->searchname);
            }
            $holidaysbefore = self::get_holidays($id);
            $bodybefore = calendar_sync::current_body($before);

            $updated = $DB->update_record('googlemeet', $googlemeet);
            self::save_holidays($googlemeet);
            self::save_cancelled($googlemeet);

            $movedfrom = null;
            if (empty($before->addmultiply) && empty($googlemeet->addmultiply)) {
                $movedfrom = self::start_on(schedule_zone::day((int)$before->eventdate, $before->timezone), $before);
            }
            self::merge_events($googlemeet, self::construct_events_data_for_add($googlemeet), $holidaysbefore, $movedfrom);
        } finally {
            $lock->release();
        }
        self::queue_patch($id, $bodybefore);
        return $updated;
    }

    /**
     * Give an activity other exclusion periods, cancelled classes or another last day, and exactly the classes that were said to
     * enter and to leave. The rest of the schedule is not made again, and nothing is added to what is past.
     *
     * The caller holds {@see self::lock()}, and calls {@see self::queue_patch()} once what is written here is committed.
     *
     * @param stdClass $stored Activity record as it is stored now, with its timezone.
     * @param int $cmid Its course module.
     * @param stdClass $to holidays (name, startdate, enddate) and cancelled (cancelleddate, reason), all the ones it is to have;
     *     eventenddate; enters and leaves, starts of classes to come.
     * @return array What Google was told until now, for {@see self::queue_patch()}.
     */
    public static function rewrite(stdClass $stored, int $cmid, stdClass $to): array {
        global $DB;
        $id = (int)$stored->id;
        $now = \core\di::get(\core\clock::class)->time();
        $bodybefore = calendar_sync::current_body($stored);

        // As the form would post them: their writers delete what they are not given.
        $schedule = (object)([
            'eventenddate' => $to->eventenddate,
            'coursemodule' => $cmid,
            'holiday_repeats' => count($to->holidays),
            'holidayname' => array_column($to->holidays, 'name'),
            'holidaystartdate' => array_column($to->holidays, 'startdate'),
            'holidayenddate' => array_column($to->holidays, 'enddate'),
            'cancelled_repeats' => count($to->cancelled),
            'cancelleddate' => array_column($to->cancelled, 'cancelleddate'),
            'cancelledreason' => array_column($to->cancelled, 'reason'),
        ] + (array)$stored);
        $DB->update_record('googlemeet', (object)['id' => $id, 'eventenddate' => $to->eventenddate, 'timemodified' => $now]);
        self::save_holidays($schedule);
        self::save_cancelled($schedule);

        self::delete_sessions($id, array_filter(
            $DB->get_records('googlemeet_events', ['googlemeetid' => $id]),
            static fn(stdClass $session): bool => in_array((int)$session->eventdate, $to->leaves, true)
        ));
        foreach (self::construct_events_data_for_add($schedule) as $event) {
            if (in_array((int)$event->eventdate, $to->enters, true)) {
                self::insert_session($schedule, $event, $now);
            }
        }
        self::release_recordings($id);
        self::reconcile_cancelled_calendar_events($schedule);
        return $bodybefore;
    }

    /**
     * Tell Google of a schedule that was stored, in the background, when what its event holds is another.
     *
     * Neither Google nor the task queue ever keeps a schedule from being saved.
     *
     * @param int $googlemeetid Activity id.
     * @param array $bodybefore What Google was told until now.
     * @return void
     */
    public static function queue_patch(int $googlemeetid, array $bodybefore): void {
        global $DB, $USER;
        try {
            $after = $DB->get_record('googlemeet', ['id' => $googlemeetid], '*', MUST_EXIST);
            if (calendar_sync::needs_patch($bodybefore, calendar_sync::current_body($after))) {
                calendar_sync::queue_update($after, (int)$USER->id);
            }
        } catch (\Throwable $e) {
            debugging('mod_googlemeet: could not queue the Google Calendar update: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Holiday periods in submitted form data: rows with both dates, in order, and recurrence on.
     *
     * @param stdClass $googlemeet Form data (addmultiply, holiday_repeats, holidayname, holidaystartdate, holidayenddate).
     * @return stdClass[] name, startdate, enddate and timezone.
     */
    public static function holidays_from_form(stdClass $googlemeet): array {
        $holidays = [];
        if (empty($googlemeet->addmultiply)) {
            return $holidays;
        }
        for ($i = 0; $i < (int)($googlemeet->holiday_repeats ?? 0); $i++) {
            $startdate = (int)($googlemeet->holidaystartdate[$i] ?? 0);
            $enddate = (int)($googlemeet->holidayenddate[$i] ?? 0);
            if ($startdate && $enddate >= $startdate) {
                $holidays[] = (object)[
                    'name' => $googlemeet->holidayname[$i] ?? '',
                    'startdate' => $startdate,
                    'enddate' => $enddate,
                    'timezone' => $googlemeet->timezone ?? null,
                ];
            }
        }
        return $holidays;
    }

    /**
     * Cancelled dates in submitted form data: one per day, in calendar order, keeping the reason when a day is repeated.
     *
     * @param stdClass $googlemeet Form data (id or timezone, cancelled_repeats, cancelleddate, cancelledreason).
     * @return stdClass[] cancelleddate, reason and timezone.
     */
    public static function cancelled_from_form(stdClass $googlemeet): array {
        $timezone = schedule_zone::of($googlemeet);
        $byday = [];
        for ($i = 0; $i < (int)($googlemeet->cancelled_repeats ?? 0); $i++) {
            $date = (int)($googlemeet->cancelleddate[$i] ?? 0);
            $reason = trim((string)($googlemeet->cancelledreason[$i] ?? ''));
            if (!$date) {
                continue;
            }
            $day = schedule_zone::day($date, $timezone);
            if (isset($byday[$day]) && $byday[$day]->reason !== '' && $reason === '') {
                continue;
            }
            $byday[$day] = (object)['cancelleddate' => $date, 'reason' => $reason, 'timezone' => $timezone];
        }
        ksort($byday);
        return array_values($byday);
    }

    /**
     * Save holiday/exclusion periods for a googlemeet instance.
     *
     * @param object $googlemeet The googlemeet instance data from the form.
     * @return void
     */
    public static function save_holidays($googlemeet) {
        global $DB;

        // Delete all existing holiday periods for this instance.
        $DB->delete_records('googlemeet_holidays', ['googlemeetid' => $googlemeet->id]);

        foreach (self::holidays_from_form($googlemeet) as $holiday) {
            $DB->insert_record('googlemeet_holidays', (object)[
                'googlemeetid' => $googlemeet->id,
                'name' => $holiday->name,
                'startdate' => $holiday->startdate,
                'enddate' => $holiday->enddate,
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * Get holiday/exclusion periods for a googlemeet instance.
     *
     * @param int $googlemeetid The googlemeet instance ID.
     * @return array Array of holiday period objects, each with the timezone its dates are read in.
     */
    public static function get_holidays($googlemeetid) {
        global $DB;
        return self::with_zone(
            $DB->get_records('googlemeet_holidays', ['googlemeetid' => $googlemeetid], 'startdate ASC'),
            (int)$googlemeetid
        );
    }

    /**
     * Give date rows the timezone of their activity, so that whoever compares a day with them needs no other fact.
     *
     * @param stdClass[] $rows Holiday or cancelled rows of one activity.
     * @param int $googlemeetid Activity id.
     * @return stdClass[] The same rows, with a timezone property.
     */
    private static function with_zone(array $rows, int $googlemeetid): array {
        if ($rows) {
            $timezone = schedule_zone::of((object)['id' => $googlemeetid]);
            foreach ($rows as $row) {
                $row->timezone = $timezone;
            }
        }
        return $rows;
    }

    /**
     * Check if a session falls within any holiday period.
     *
     * The day is the one of the timezone each period carries ({@see self::get_holidays()}), so a viewer
     * elsewhere and cron, which runs as a user in the site timezone, agree on it near midnight.
     *
     * @param int $timestamp The timestamp to check.
     * @param array $holidays Array of holiday period objects (startdate, enddate, timezone).
     * @return bool True if the date is within a holiday period.
     */
    public static function is_holiday($timestamp, $holidays) {
        foreach ($holidays as $holiday) {
            $timezone = schedule_zone::of((object)['timezone' => $holiday->timezone ?? null]);
            $day = schedule_zone::day((int)$timestamp, $timezone);
            if (
                $day >= schedule_zone::day((int)$holiday->startdate, $timezone)
                    && $day <= schedule_zone::day((int)$holiday->enddate, $timezone)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Save cancelled dates for a googlemeet instance.
     *
     * @param object $googlemeet The googlemeet instance data from the form.
     * @return void
     */
    public static function save_cancelled($googlemeet) {
        global $DB;

        // Delete all existing cancelled dates for this instance.
        $DB->delete_records('googlemeet_cancelled', ['googlemeetid' => $googlemeet->id]);

        foreach (self::cancelled_from_form($googlemeet) as $cancelled) {
            $DB->insert_record('googlemeet_cancelled', (object)[
                'googlemeetid' => $googlemeet->id,
                'cancelleddate' => $cancelled->cancelleddate,
                'reason' => $cancelled->reason,
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * Get cancelled dates for a googlemeet instance.
     *
     * @param int $googlemeetid The googlemeet instance ID.
     * @return array Array of cancelled date objects, each with the timezone its date is read in.
     */
    public static function get_cancelled($googlemeetid) {
        global $DB;
        return self::with_zone(
            $DB->get_records('googlemeet_cancelled', ['googlemeetid' => $googlemeetid], 'cancelleddate ASC'),
            (int)$googlemeetid
        );
    }

    /**
     * Check if a given date is in the cancelled list.
     *
     * The day is the one of the timezone each date carries, as in {@see self::is_holiday()}.
     *
     * @param int $timestamp The timestamp to check.
     * @param array $cancelleddates Array of cancelled date objects (cancelleddate, timezone).
     * @return object|false The cancelled date object if found, false otherwise.
     */
    public static function is_cancelled($timestamp, $cancelleddates) {
        foreach ($cancelleddates as $cancelled) {
            $timezone = schedule_zone::of((object)['timezone' => $cancelled->timezone ?? null]);
            if (
                schedule_zone::day((int)$timestamp, $timezone)
                    === schedule_zone::day((int)$cancelled->cancelleddate, $timezone)
            ) {
                return $cancelled;
            }
        }

        return false;
    }

    /**
     * The days with class a schedule describes: the first one always, then the ticked weekdays of every Nth week,
     * counted from the week of the first day, up to and including the last day.
     *
     * The only place that walks a recurrence: the sessions, the form's validation and the dates left out of the
     * Google series all come from it. It walks calendar days, so a clock change neither drops nor moves a class.
     *
     * @param stdClass $settings eventdate and, with addmultiply, days, period and eventenddate.
     * @param string $timezone Timezone of the schedule.
     * @return string[] Days as Y-m-d, in order.
     */
    public static function session_days(stdClass $settings, string $timezone): array {
        $first = schedule_zone::day((int)$settings->eventdate, $timezone);
        $days = [$first];
        if (empty($settings->addmultiply) || empty($settings->eventenddate)) {
            return $days;
        }
        $weekdays = calendar_sync::normalise_days($settings->days ?? null);
        $period = max(1, (int)($settings->period ?? 1));
        $last = schedule_zone::day((int)$settings->eventenddate, $timezone);
        // Days between the start of the first week and the first day.
        $into = (int)gmdate('w', strtotime($first . ' 12:00 UTC'));
        $into = self::week_starts_on_sunday() ? $into : ($into + 6) % 7;

        for ($n = 1, $day = schedule_zone::add_days($first, 1); $day <= $last; $n++, $day = schedule_zone::add_days($day, 1)) {
            $weekday = gmdate('D', strtotime($day . ' 12:00 UTC'));
            if (isset($weekdays[$weekday]) && intdiv($into + $n, 7) % $period === 0) {
                $days[] = $day;
            }
        }
        return $days;
    }

    /**
     * Whether the weeks of a recurrence start on Sunday (core's calendar setting) rather than on Monday.
     *
     * @return bool
     */
    public static function week_starts_on_sunday(): bool {
        global $CFG;
        return (string)($CFG->calendar_startwday ?? '1') === '0';
    }

    /**
     * When the class of a day starts.
     *
     * @param string $day Y-m-d.
     * @param stdClass $settings starthour, startminute and timezone (or id).
     * @return int
     */
    public static function start_on(string $day, stdClass $settings): int {
        return schedule_zone::at($day, (int)$settings->starthour, (int)$settings->startminute, schedule_zone::of($settings));
    }

    /**
     * Build the unsaved googlemeet_events rows from the date, time and recurrence settings.
     *
     * Holiday periods are read from the database, so self::save_holidays() must run first.
     * Cancelled dates still produce rows; self::reconcile_cancelled_calendar_events() hides them
     * from the core calendar.
     *
     * @param stdClass $googlemeet Activity data from the form (id, eventdate, start/end hour and minute,
     *     addmultiply, days, period, eventenddate).
     * @return array list of events
     */
    public static function construct_events_data_for_add($googlemeet) {
        $timezone = schedule_zone::of($googlemeet);
        $duration = ($googlemeet->endhour - $googlemeet->starthour) * HOURSECS
            + ($googlemeet->endminute - $googlemeet->startminute) * MINSECS;
        $holidays = self::get_holidays($googlemeet->id);

        $events = [];
        foreach (self::session_days($googlemeet, $timezone) as $day) {
            $start = self::start_on($day, $googlemeet);
            if (!self::is_holiday($start, $holidays)) {
                $events[] = (object)[
                    'googlemeetid' => $googlemeet->id,
                    'eventdate' => $start,
                    'duration' => $duration,
                    'timemodified' => time(),
                ];
            }
        }
        return $events;
    }

    /**
     * Delete every session of an instance with its notify_done rows and core calendar events.
     *
     * @param int $googlemeetid
     * @return void
     */
    public static function delete_events($googlemeetid) {
        global $DB;

        $eventids = $DB->get_fieldset_select('googlemeet_events', 'id', 'googlemeetid = ?', [$googlemeetid]);

        if (!empty($eventids)) {
            [$insql, $params] = $DB->get_in_or_equal($eventids);
            $DB->delete_records_select('googlemeet_notify_done', "eventid $insql", $params);
        }

        $DB->delete_records('googlemeet_events', ['googlemeetid' => $googlemeetid]);
        self::release_recordings((int)$googlemeetid);

        // Delete Calendar Events.
        $DB->delete_records('event', [
            'modulename' => 'googlemeet',
            'instance' => $googlemeetid,
            'eventtype' => helper::GOOGLEMEET_EVENT_START,
        ]);
    }

    /**
     * Replace every session of an instance with $events (wipe and recreate), with calendar mirrors.
     *
     * Used on add; updates go through self::merge_events() to keep existing rows. Sessions already over are
     * created closed ({@see self::insert_session()}).
     *
     * @param stdClass $googlemeet moodleform
     * @param array $events list of events
     * @return void
     */
    public static function set_events($googlemeet, $events) {
        self::delete_events($googlemeet->id);

        if (empty($events)) {
            return;
        }

        foreach ($events as $event) {
            self::insert_session($googlemeet, $event, time());
        }

        self::reconcile_cancelled_calendar_events($googlemeet);
    }

    /**
     * Reconcile core calendar mirrors with the instance cancelled-date list.
     *
     * Deletes the mirror of each cancelled session and recreates a missing one for a session that is
     * not cancelled. Sessions are identified by googlemeet_events.eventdate; cancellation uses the same
     * day-level self::is_cancelled() as self::get_upcoming_events(). Core calendar mirrors are
     * matched by instance + eventtype + timestart.
     *
     * @param stdClass $googlemeet Activity record.
     * @return void
     */
    public static function reconcile_cancelled_calendar_events(stdClass $googlemeet): void {
        global $DB;

        $googlemeetid = (int)$googlemeet->id;
        $events = $DB->get_records(
            'googlemeet_events',
            ['googlemeetid' => $googlemeetid],
            'eventdate ASC',
            'id,eventdate,duration'
        );
        if (empty($events)) {
            return;
        }

        $cancelleddates = self::get_cancelled($googlemeetid);
        foreach ($events as $event) {
            $match = [
                'modulename' => 'googlemeet',
                'instance' => $googlemeetid,
                'eventtype' => helper::GOOGLEMEET_EVENT_START,
                'timestart' => $event->eventdate,
            ];

            if (self::is_cancelled((int)$event->eventdate, $cancelleddates) !== false) {
                $DB->delete_records('event', $match);
                continue;
            }

            if (!$DB->record_exists('event', $match)) {
                helper::create_calendar_event($googlemeet, $event);
            }
        }
    }

    /**
     * Bring the stored sessions in line with the regenerated ones. What took place is history: an edit rewrites
     * only what is still to come.
     *
     *  - A session already over, or running and no longer scheduled, keeps its row: id, start, length, auto-sync
     *    state, attendance and recordings.
     *  - A session to come that the schedule no longer has is deleted; one whose start did not change keeps its row,
     *    with the new length. A running one moved to later the same day is the same class, moved.
     *  - A past date is added only where the teacher opened it: before the first known session, or in a period that
     *    was excluded until now. It enters closed ({@see self::insert_session()}).
     *  - An activity with one single date is the exception, since there the teacher edits that very class: its
     *    session moves to the new date with all it holds. Only when it already took place, holds a recording or
     *    attendance, and the new date is to come, it stays and the new date is another class.
     *
     * @param stdClass $googlemeet Activity data (id, addmultiply and what the calendar event needs).
     * @param array $events list of regenerated events (output of self::construct_events_data_for_add)
     * @param array $reopened Holiday periods in force before the edit.
     * @param int|null $movedfrom Start of the only session before the edit, when the activity had and has one date.
     * @return void
     */
    public static function merge_events($googlemeet, $events, array $reopened = [], ?int $movedfrom = null) {
        global $DB;

        $now = time();
        $googlemeetid = (int)$googlemeet->id;
        $timezone = schedule_zone::of($googlemeet);
        $existing = $DB->get_records('googlemeet_events', ['googlemeetid' => $googlemeetid], 'eventdate ASC, id ASC');
        $ends = static fn(stdClass $session): int => (int)$session->eventdate + (int)$session->duration;
        $bystart = [];
        $history = [];
        $running = [];
        foreach ($existing as $session) {
            $bystart[(int)$session->eventdate] ??= $session;
            $day = schedule_zone::day((int)$session->eventdate, $timezone);
            if ($ends($session) <= $now) {
                $history[$day] = true;
            } else if ((int)$session->eventdate <= $now) {
                $running[$day] = $session;
            }
        }
        $firstday = $existing ? schedule_zone::day((int)reset($existing)->eventdate, $timezone) : null;

        $kept = [];
        $single = $movedfrom === null ? null : ($bystart[$movedfrom] ?? null);
        if ($single && count($events) === 1) {
            $event = reset($events);
            $another = $bystart[(int)$event->eventdate] ?? $single;
            // The class of a group was held in its room, even before anything of it arrives: the group stays with it.
            $washeld = self::holds_records((int)$single->id) || self::was_held_by_a_group($googlemeetid);
            $nextclass = $ends($single) <= $now && $ends($event) > $now && $washeld;
            if ((int)$another->id === (int)$single->id && !$nextclass) {
                self::move_session($googlemeetid, $single, $event, $now);
                $kept[$single->id] = true;
                $events = [];
            }
        }

        foreach ($events as $event) {
            $over = $ends($event) <= $now;
            $same = $bystart[(int)$event->eventdate] ?? null;
            $day = schedule_zone::day((int)$event->eventdate, $timezone);
            if ($same) {
                $kept[$same->id] = true;
                if ($ends($same) > $now || !$over) {
                    self::move_session($googlemeetid, $same, $event, $now);
                }
            } else if ($over) {
                if (
                    $firstday === null || $day < $firstday || self::is_holiday((int)$event->eventdate, $reopened)
                        || (empty($googlemeet->addmultiply) && empty($history[$day]))
                ) {
                    self::insert_session($googlemeet, $event, $now);
                }
            } else if (isset($running[$day]) && empty($kept[$running[$day]->id])) {
                $kept[$running[$day]->id] = true;
                self::move_session($googlemeetid, $running[$day], $event, $now);
            } else if (empty($history[$day]) || empty($googlemeet->addmultiply)) {
                self::insert_session($googlemeet, $event, $now);
            }
        }

        $delete = array_filter(
            $existing,
            static fn(stdClass $session): bool => empty($kept[$session->id]) && (int)$session->eventdate > $now
        );
        self::delete_sessions($googlemeetid, $delete);
        self::release_recordings($googlemeetid);

        self::reconcile_cancelled_calendar_events($googlemeet);
    }

    /**
     * Give a stored session a new start or length, and the state that goes with being over or to come.
     *
     * Its calendar mirror is removed; self::reconcile_cancelled_calendar_events() creates the new one.
     *
     * @param int $googlemeetid Activity id.
     * @param stdClass $session Stored row.
     * @param stdClass $event Row with the new eventdate and duration.
     * @param int $now Current time.
     * @return void
     */
    private static function move_session(int $googlemeetid, stdClass $session, stdClass $event, int $now): void {
        global $DB;

        $moved = (int)$session->eventdate !== (int)$event->eventdate;
        if (!$moved && (int)$session->duration === (int)$event->duration) {
            return;
        }
        $wasover = (int)$session->eventdate + (int)$session->duration <= $now;
        $isover = (int)$event->eventdate + (int)$event->duration <= $now;
        $DB->update_record('googlemeet_events', (object)[
            'id' => $session->id, 'eventdate' => $event->eventdate, 'duration' => $event->duration, 'timemodified' => $now,
        ]);
        self::delete_calendar_event($googlemeetid, (int)$session->eventdate);
        if ($isover && !$wasover) {
            self::close_session($googlemeetid, (int)$session->id, (int)$event->eventdate + (int)$event->duration, $now);
        } else if (!$isover) {
            if ($wasover) {
                self::reopen_sessions([(int)$session->id]);
            }
            if ($moved) {
                // Reminders already sent named another time.
                $DB->delete_records('googlemeet_notify_done', ['eventid' => $session->id]);
            }
        }
    }

    /**
     * Delete sessions, with the reminders and the reading of attendance they had and their places in the Moodle calendar.
     *
     * @param int $googlemeetid Activity id.
     * @param stdClass[] $sessions Sessions, by id.
     * @return void
     */
    private static function delete_sessions(int $googlemeetid, array $sessions): void {
        global $DB;
        if (!$sessions) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($sessions));
        $DB->delete_records_select('googlemeet_notify_done', "eventid $insql", $params);
        $DB->delete_records_select('googlemeet_attendance_sync', "eventid $insql", $params);
        $DB->delete_records_select('googlemeet_events', "id $insql", $params);
        foreach ($sessions as $session) {
            self::delete_calendar_event($googlemeetid, (int)$session->eventdate);
        }
    }

    /**
     * Insert a session with its calendar mirror.
     *
     * One already over when it is created is stored closed: nobody was waiting for its recording or attendance, and
     * auto-sync would report every one of them as missing.
     *
     * @param stdClass $googlemeet Activity data.
     * @param stdClass $event Unsaved row; its id is set.
     * @param int $now Current time.
     * @return void
     */
    private static function insert_session(stdClass $googlemeet, stdClass $event, int $now): void {
        global $DB;

        $event->id = $DB->insert_record('googlemeet_events', $event);
        $end = (int)$event->eventdate + (int)$event->duration;
        if ($end <= $now) {
            self::close_session((int)$googlemeet->id, (int)$event->id, $end, $now);
        }
        helper::create_calendar_event($googlemeet, $event);
    }

    /**
     * Close a session for auto-sync and for the attendance reading; a teacher can still sync and fetch by hand.
     *
     * @param int $googlemeetid Activity id.
     * @param int $sessionid Session id.
     * @param int $end When it ended.
     * @param int $now Current time.
     * @return void
     */
    public static function close_session(int $googlemeetid, int $sessionid, int $end, int $now): void {
        global $DB;

        $DB->update_record('googlemeet_events', (object)['id' => $sessionid, 'autosynced' => $now]);
        // Older sessions are never queued, so only these need the row that says "no more attempts".
        if (
            $end >= $now - attendance_service::LOOKBACK
                && !$DB->record_exists('googlemeet_attendance_sync', ['eventid' => $sessionid])
        ) {
            $DB->insert_record('googlemeet_attendance_sync', (object)[
                'googlemeetid' => $googlemeetid,
                'eventid' => $sessionid,
                'status' => attendance_service::STATUS_NODATA,
                'attempts' => attendance_service::MAX_ATTEMPTS,
                'timemodified' => $now,
            ]);
        }
    }

    /**
     * Close the sessions already over that nothing was read for, of an activity that had no room for them.
     *
     * @param int $googlemeetid Activity id.
     * @return void
     */
    public static function close_past_sessions(int $googlemeetid): void {
        global $DB;

        $now = time();
        $over = $DB->get_records_select(
            'googlemeet_events',
            'googlemeetid = :googlemeetid AND autosynced = 0 AND eventdate + duration <= :now',
            ['googlemeetid' => $googlemeetid, 'now' => $now]
        );
        foreach ($over as $session) {
            self::close_session($googlemeetid, (int)$session->id, (int)$session->eventdate + (int)$session->duration, $now);
        }
    }

    /**
     * Give sessions that are to come again a fresh auto-sync and attendance state.
     *
     * A fetch state that still has attendance is kept, or a new fetch would replace that attendance. The
     * empty row of an erased person is none: it is about the class that was, and goes with its state.
     *
     * @param int[] $sessionids Session ids.
     * @return void
     */
    private static function reopen_sessions(array $sessionids): void {
        global $DB;

        foreach (array_chunk($sessionids, 1000) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'ev');
            $DB->execute("UPDATE {googlemeet_events}
                             SET autosynced = 0, syncattempts = 0, nextsyncattempt = 0, noticesent = 0
                           WHERE id $insql", $params);
            $read = $DB->get_fieldset_select(
                'googlemeet_attendance',
                'DISTINCT eventid',
                "eventid $insql AND matchedby <> :erased",
                $params + ['erased' => attendance_service::MATCH_ERASED]
            );
            $unread = array_diff($chunk, array_map('intval', $read));
            if ($unread) {
                [$insql, $params] = $DB->get_in_or_equal($unread, SQL_PARAMS_NAMED, 'un');
                $DB->delete_records_select('googlemeet_attendance_sync', "eventid $insql", $params);
                $DB->delete_records_select('googlemeet_attendance', "eventid $insql", $params);
            }
        }
    }

    /**
     * Whether a past class of an activity was one of a group, in a room of its own.
     *
     * @param int $googlemeetid Activity id.
     * @return bool
     */
    private static function was_held_by_a_group(int $googlemeetid): bool {
        global $DB;
        $stored = $DB->get_record('googlemeet', ['id' => $googlemeetid]);
        return $stored && group_fence::group_of($stored) !== group_fence::EVERYBODY && room_creation::need($stored) === '';
    }

    /**
     * Whether a recording or attendance hangs from a session.
     *
     * @param int $sessionid Session id.
     * @return bool
     */
    private static function holds_records(int $sessionid): bool {
        global $DB;
        return $DB->record_exists('googlemeet_recordings', ['sessionid' => $sessionid])
            || $DB->record_exists('googlemeet_attendance', ['eventid' => $sessionid])
            || $DB->record_exists_select('googlemeet_attendance_sync', 'eventid = ? AND participants > 0', [$sessionid]);
    }

    /**
     * Leave the recordings of an activity whose session no longer exists without one, trashed ones included.
     *
     * @param int $googlemeetid Activity id.
     * @return void
     */
    private static function release_recordings(int $googlemeetid): void {
        global $DB;
        $DB->set_field_select(
            'googlemeet_recordings',
            'sessionid',
            null,
            'googlemeetid = :googlemeetid AND sessionid IS NOT NULL
                AND sessionid NOT IN (SELECT id FROM {googlemeet_events} WHERE googlemeetid = :sessionsof)',
            ['googlemeetid' => $googlemeetid, 'sessionsof' => $googlemeetid]
        );
    }

    /**
     * Delete the core calendar event that mirrors the session starting at a time.
     *
     * @param int $googlemeetid Activity id.
     * @param int $start Start of the session.
     * @return void
     */
    private static function delete_calendar_event(int $googlemeetid, int $start): void {
        global $DB;
        $DB->delete_records('event', [
            'modulename' => 'googlemeet',
            'instance' => $googlemeetid,
            'eventtype' => helper::GOOGLEMEET_EVENT_START,
            'timestart' => $start,
        ]);
    }

    /**
     * Move the schedule of activities by a course reset's shift: their dates, sessions, holiday periods, cancelled
     * dates and calendar mirrors, and what is only ever shown and judged beside a session: the recorded span of its
     * recordings and the join and leave times of its attendance.
     *
     * The dates are the ones the restore step moves ({@see \restore_googlemeet_activity_structure_step}): the two
     * lists must stay in step. Restore also offsets bookkeeping stamps (timecreated, timemodified); reset leaves those,
     * as core modules do: they record when something happened.
     *
     * Core moves no activity calendar event on reset, so the mirrors are moved here. As in restore, a session moved
     * into the future is opened again, and one moved into the past before it took place is closed.
     *
     * @param int[] $googlemeetids Activity ids.
     * @param int $timeshift Seconds between the old and the new start date ({@see schedule_zone::shift()}).
     * @param int $now Current time.
     * @return void
     */
    public static function shift_dates(array $googlemeetids, int $timeshift, int $now): void {
        global $DB;

        foreach ($timeshift ? $googlemeetids : [] as $googlemeetid) {
            $googlemeetid = (int)$googlemeetid;
            $lock = self::lock($googlemeetid);
            try {
                schedule_zone::ensure_locked($googlemeetid);
                self::shift_activity($DB->get_record('googlemeet', ['id' => $googlemeetid], '*', MUST_EXIST), $timeshift, $now);
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * {@see self::shift_dates()} for one activity, under its schedule lock.
     *
     * @param stdClass $googlemeet Activity record with its timezone recorded.
     * @param int $timeshift Seconds between the old and the new start date.
     * @param int $now Current time.
     * @return void
     */
    private static function shift_activity(stdClass $googlemeet, int $timeshift, int $now): void {
        global $DB;

        $sessions = $DB->get_records('googlemeet_events', ['googlemeetid' => $googlemeet->id], '', 'id, eventdate, duration');
        $owned = ['googlemeetid' => $googlemeet->id];
        $mirrors = ['modulename' => 'googlemeet', 'instance' => $googlemeet->id, 'eventtype' => helper::GOOGLEMEET_EVENT_START];
        $columns = [
            ['googlemeet', ['id' => $googlemeet->id], ['eventdate', 'eventenddate']],
            ['googlemeet_events', $owned, ['eventdate']],
            ['googlemeet_holidays', $owned, ['startdate', 'enddate']],
            ['googlemeet_cancelled', $owned, ['cancelleddate']],
            ['event', $mirrors, ['timestart', 'timesort']],
        ];
        foreach ($columns as [$table, $conditions, $fields]) {
            foreach ($DB->get_records($table, $conditions, '', 'id, ' . implode(', ', $fields)) as $row) {
                foreach ($fields as $field) {
                    $row->$field = schedule_zone::shift((int)$row->$field, $timeshift, $googlemeet->timezone);
                }
                $DB->update_record($table, $row);
            }
        }

        $reopened = [];
        foreach ($sessions as $session) {
            $start = schedule_zone::shift((int)$session->eventdate, $timeshift, $googlemeet->timezone);
            $end = $start + (int)$session->duration;
            if ($end > $now) {
                $reopened[] = (int)$session->id;
            } else if ((int)$session->eventdate + (int)$session->duration > $now) {
                self::close_session((int)$googlemeet->id, (int)$session->id, $end, $now);
            }
        }
        self::reopen_sessions($reopened);

        $delta = static fn(int $sessionid): int => schedule_zone::shift(
            (int)$sessions[$sessionid]->eventdate,
            $timeshift,
            $googlemeet->timezone
        ) - (int)$sessions[$sessionid]->eventdate;

        // Relative and in one statement, so it needs no lock of the attendance: a reset moves the dates also while
        // somebody else holds it.
        $attended = $DB->get_fieldset_select('googlemeet_attendance', 'DISTINCT eventid', 'googlemeetid = ?', [$googlemeet->id]);
        foreach (array_intersect($attended, array_keys($sessions)) as $sessionid) {
            $moved = $delta((int)$sessionid);
            $DB->execute(
                "UPDATE {googlemeet_attendance}
                    SET timejoined = timejoined + :joinmoved, timeleft = timeleft + :leavemoved
                  WHERE eventid = :eventid AND timejoined > 0",
                ['joinmoved' => $moved, 'leavemoved' => $moved, 'eventid' => (int)$sessionid]
            );
        }

        $recordings = $DB->get_records_select(
            'googlemeet_recordings',
            'googlemeetid = ? AND sessionid IS NOT NULL AND recordingstart > 0',
            [$googlemeet->id],
            '',
            'id, sessionid, recordingstart, recordingend'
        );
        foreach ($recordings as $recording) {
            if (isset($sessions[$recording->sessionid])) {
                $moved = $delta((int)$recording->sessionid);
                $DB->update_record('googlemeet_recordings', (object)[
                    'id' => $recording->id,
                    'recordingstart' => (int)$recording->recordingstart + $moved,
                    'recordingend' => (int)$recording->recordingend > 0 ? (int)$recording->recordingend + $moved : 0,
                ]);
            }
        }
    }

    /**
     * Let auto-sync retry exhausted events after a teacher manually syncs the activity.
     *
     * @param int $googlemeetid Activity instance id.
     * @return int Number of events reset.
     */
    public static function reset_exhausted_autosync_events(int $googlemeetid): int {
        global $DB;

        $max = (int)get_config('googlemeet', 'maxsyncattempts');
        if ($max < 1) {
            $max = 1;
        }

        // The process_autosync::close_event() method stamps autosynced on both success and give-up; a
        // give-up leaves syncattempts >= max (a success on the last attempt does too, and reopening it
        // is harmless: the sync is idempotent and the event closes again on the next run). The due-events
        // query only selects autosynced = 0 and syncattempts < max, hence both are reset.
        $eventids = $DB->get_fieldset_select(
            'googlemeet_events',
            'id',
            'googlemeetid = :googlemeetid AND autosynced <> 0 AND syncattempts >= :maxattempts',
            ['googlemeetid' => $googlemeetid, 'maxattempts' => $max]
        );

        if (empty($eventids)) {
            return 0;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($eventids, SQL_PARAMS_NAMED);
        $DB->execute("UPDATE {googlemeet_events}
                         SET autosynced = 0,
                             syncattempts = 0,
                             nextsyncattempt = 0
                       WHERE id $insql", $inparams);

        return count($eventids);
    }

    /**
     * Upcoming and in-progress sessions of an activity, with their display status.
     *
     * Each session gets a status: cancelled, live (started, not ended), soon (starts within 30 minutes)
     * or scheduled.
     *
     * @param int $googlemeetid Activity instance id.
     * @param int $maxevents Maximum number of events to return (default 3), clamped to 1-10; ignored when $nolimit is set.
     * @param bool $nolimit Whether to skip the display limit.
     * @return array hasupcomingevents and upcomingevents (stdClass[]); with events, also starttime, endtime,
     *     duration and hasliveevent of the first one.
     */
    public static function get_upcoming_events($googlemeetid, $maxevents = 3, bool $nolimit = false) {
        global $DB, $USER;

        $now = time();

        // Get cancelled dates for this instance.
        $cancelleddates = self::get_cancelled($googlemeetid);
        $timezone = schedule_zone::of((object)['id' => $googlemeetid]);

        // Ensure maxevents is within bounds unless the full schedule explicitly requests all rows.
        $maxevents = max(1, min(10, (int)$maxevents));

        // Get events that are upcoming or currently in progress (started less than duration ago).
        $sql = "SELECT id, eventdate, duration
                  FROM {googlemeet_events}
                 WHERE googlemeetid = :googlemeetid
                   AND (eventdate + duration) > :now
              ORDER BY eventdate ASC";

        $events = $DB->get_records_sql($sql, ['googlemeetid' => $googlemeetid, 'now' => $now], 0, $nolimit ? 0 : $maxevents);
        $upcomingevents = [];

        if ($events) {
            foreach ($events as $event) {
                $start = $event->eventdate;
                $end = $event->eventdate + $event->duration;
                $duration = $event->duration;

                $upcomingevent = new stdClass();
                $upcomingevent->today = schedule_zone::day($now, $timezone) === schedule_zone::day((int)$start, $timezone);
                $upcomingevent->startdate = recording_format::short_date((int)$start, 'strftimedmy', $USER->timezone);
                $upcomingevent->starttime = userdate($start, get_string('strftimehm', 'googlemeet'), $USER->timezone);
                $upcomingevent->endtime = userdate($end, get_string('strftimehm', 'googlemeet'), $USER->timezone);
                $upcomingevent->timestamp = $start;
                $upcomingevent->duration = $duration;
                $upcomingevent->durationformatted = self::format_length((int)$duration);

                // Check if this event is cancelled.
                $cancelled = self::is_cancelled($start, $cancelleddates);
                if ($cancelled !== false) {
                    $upcomingevent->status = 'cancelled';
                    $upcomingevent->islive = false;
                    $upcomingevent->issoon = false;
                    $upcomingevent->isscheduled = false;
                    $upcomingevent->iscancelled = true;
                    $upcomingevent->cancelledreason = $cancelled->reason ?? '';
                    $upcomingevent->timeinfo = '';
                } else {
                    $upcomingevent->iscancelled = false;
                    $upcomingevent->cancelledreason = '';

                    // Calculate status.
                    $timediff = $start - $now;

                    if ($now >= $start && $now < $end) {
                        // Event is currently in progress.
                        $upcomingevent->status = 'live';
                        $upcomingevent->islive = true;
                        $upcomingevent->issoon = false;
                        $upcomingevent->isscheduled = false;
                        $elapsed = $now - $start;
                        $upcomingevent->timeinfo = get_string('event_started_ago', 'googlemeet', self::format_time_diff($elapsed));
                    } else if ($timediff > 0 && $timediff <= 1800) {
                        // Event starts within 30 minutes.
                        $upcomingevent->status = 'soon';
                        $upcomingevent->islive = false;
                        $upcomingevent->issoon = true;
                        $upcomingevent->isscheduled = false;
                        $upcomingevent->countdownprefix = get_string('event_countdown_starts_in_prefix', 'googlemeet');
                        $upcomingevent->countdownexpired = get_string('event_countdown_started', 'googlemeet');
                        $upcomingevent->timeinfo = get_string('event_starts_in', 'googlemeet', self::format_time_diff($timediff));
                    } else {
                        // Event is scheduled for later.
                        $upcomingevent->status = 'scheduled';
                        $upcomingevent->islive = false;
                        $upcomingevent->issoon = false;
                        $upcomingevent->isscheduled = true;
                        $upcomingevent->countdownprefix = get_string('event_countdown_starts_in_prefix', 'googlemeet');
                        $upcomingevent->countdownexpired = get_string('event_countdown_started', 'googlemeet');
                        $upcomingevent->timeinfo = get_string('event_starts_in', 'googlemeet', self::format_time_diff($timediff));
                    }
                }

                $upcomingevents[] = $upcomingevent;
            }

            // Get first event for backward compatibility.
            $firstevent = reset($upcomingevents);

            return [
                'hasupcomingevents' => true,
                'upcomingevents' => $upcomingevents,
                'starttime' => $firstevent->starttime,
                'endtime' => $firstevent->endtime,
                'duration' => $firstevent->duration,
                'hasliveevent' => $firstevent->islive ?? false,
            ];
        }

        return [
            'hasupcomingevents' => false,
            'upcomingevents' => [],
        ];
    }

    /**
     * Length of a class as text, exact to the minute: it stands beside the start and end times.
     *
     * @param int $seconds Length in seconds.
     * @return string
     */
    public static function format_length(int $seconds): string {
        $minutes = (int)round($seconds / MINSECS);
        if ($minutes < 60) {
            return get_string('event_time_minutes', 'googlemeet', $minutes);
        }
        $a = (object)['hours' => intdiv($minutes, 60), 'minutes' => $minutes % 60];
        return $a->minutes === 0
            ? get_string('length_hours', 'googlemeet', $a->hours)
            : get_string('length_hoursminutes', 'googlemeet', $a);
    }

    /**
     * Format the time left or gone by for display, rounded to its largest unit; a length is self::format_length().
     *
     * @param int $seconds Time difference in seconds
     * @return string Formatted time string
     */
    public static function format_time_diff($seconds) {
        $seconds = abs($seconds);

        if ($seconds < 60) {
            return get_string('event_time_minutes', 'googlemeet', 1);
        } else if ($seconds < 3600) {
            $minutes = round($seconds / 60);
            return get_string('event_time_minutes', 'googlemeet', $minutes);
        } else if ($seconds < 86400) {
            $hours = round($seconds / 3600);
            return get_string('event_time_hours', 'googlemeet', $hours);
        } else {
            $days = round($seconds / 86400);
            return get_string('event_time_days', 'googlemeet', $days);
        }
    }
}
