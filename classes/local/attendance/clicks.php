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

namespace mod_googlemeet\local\attendance;

use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\room_entry;

/**
 * Who clicked "Join" in Moodle for a session, and when: the room_entered events of the site's log.
 *
 * Nothing is stored here: the log keeps them for as long as the site says. A click is no attendance. Somebody may click
 * and not enter, and who enters from Google Calendar or from the link of the room leaves none.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class clicks {
    /**
     * When each user first clicked for a session.
     *
     * A click belongs to the session it was recorded with. One recorded with none (too early for the button, or after the
     * end), or with a session that is no longer there (an edit of the timetable writes the coming ones again), belongs to
     * the session whose window holds it, as a recording does ({@see recording_locator::assign_session()}). A click made by
     * somebody logged in as the user is not theirs.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Context of the activity.
     * @param \stdClass $session Session (id, eventdate, duration).
     * @return int[] User id => time of the first click; empty when the site has no log that can be read.
     */
    public static function of_session(\stdClass $googlemeet, \context_module $context, \stdClass $session): array {
        $readers = get_log_manager()->get_readers('\core\log\sql_reader');
        $reader = reset($readers);
        if (!$reader) {
            return [];
        }
        [$before, $after] = recording_locator::windows($googlemeet);
        $early = max($before, room_entry::EARLY_WINDOW);
        $until = (int)$session->eventdate + (int)$session->duration + $after;
        // The course and the time come first: the standard log is indexed by them.
        $events = $reader->get_events_select(
            'courseid = :courseid AND anonymous = 0 AND timecreated BETWEEN :since AND :until AND contextid = :contextid
                AND eventname = :eventname AND realuserid IS NULL',
            [
                'courseid' => (int)$googlemeet->course,
                'since' => (int)$session->eventdate - $early,
                'until' => $until,
                'contextid' => (int)$context->id,
                'eventname' => '\mod_googlemeet\event\room_entered',
            ],
            'timecreated ASC, id ASC',
            0,
            0
        );

        // Every session one of these clicks can have been recorded with, the next one included.
        $sessions = $events ? recording_locator::load_sessions((int)$googlemeet->id, $until, $early) : [];
        $known = array_column($sessions, 'id', 'id');
        $clicks = [];
        foreach ($events as $event) {
            $sessionid = (int)($event->other['sessionid'] ?? 0);
            if (!isset($known[$sessionid])) {
                $sessionid = recording_locator::assign_session($sessions, (int)$event->timecreated, $before, $after);
            }
            if ($sessionid === (int)$session->id) {
                $clicks[(int)$event->userid] ??= (int)$event->timecreated;
            }
        }
        return $clicks;
    }

    /**
     * Rows of the attendance report with the first click of their user.
     *
     * @param array[] $rows Rows of {@see report::session_rows()} or {@see report::staff_rows()}.
     * @param int[] $clicks Result of {@see self::of_session()}.
     * @return array[] The rows with 'clicked', 0 when no click of the user is known.
     */
    public static function add(array $rows, array $clicks): array {
        return array_map(static fn(array $row): array => $row + [
            'clicked' => $row['userid'] ? ($clicks[$row['userid']] ?? 0) : 0,
        ], $rows);
    }

    /**
     * Whether there is a click to show among these rows.
     *
     * With none, neither the page nor the download has the column: the log may be off or already emptied, and a column of
     * blanks would say that nobody clicked.
     *
     * @param array[] $rows Rows, with the 'clicked' of {@see self::add()} or without it.
     * @return bool
     */
    public static function any(array $rows): bool {
        return (bool)array_filter(array_column($rows, 'clicked'));
    }
}
