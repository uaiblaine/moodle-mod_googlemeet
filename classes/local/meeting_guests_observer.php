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

use core\event\base;

/**
 * Tell the guest lists that something that decides who is invited has changed.
 *
 * Every observer only marks lists, one update however many there are, and runs after the transaction of the change
 * (db/events.php): a sync that reads the mark reads the change too. What raises no event is found by the daily
 * comparison ({@see meeting_guests::sync_due()}).
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_guests_observer {
    /**
     * Enrolments, roles, groups, visibility or restrictions of a course changed.
     *
     * @param base $event Any event of a course.
     * @return void
     */
    public static function course_changed(base $event): void {
        if (meeting_guests::site_enabled() && (int)$event->courseid > 0) {
            meeting_guests::changed_in_course((int)$event->courseid);
        }
    }

    /**
     * An activity of this plugin was shown, hidden or restricted: its teacher waits for the effect.
     *
     * @param \core\event\course_module_updated $event Event.
     * @return void
     */
    public static function module_changed(\core\event\course_module_updated $event): void {
        if (!meeting_guests::site_enabled()) {
            return;
        }
        meeting_guests::changed_in_course((int)$event->courseid);
        if (($event->other['modulename'] ?? '') === 'googlemeet') {
            meeting_guests::changed((int)$event->other['instanceid']);
        }
    }

    /**
     * An account was suspended, or has another e-mail or profile.
     *
     * @param \core\event\user_updated $event Event.
     * @return void
     */
    public static function user_changed(\core\event\user_updated $event): void {
        if (meeting_guests::site_enabled()) {
            meeting_guests::changed_for_user((int)$event->objectid);
        }
    }
}
