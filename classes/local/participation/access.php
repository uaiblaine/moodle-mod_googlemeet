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

namespace mod_googlemeet\local\participation;

use mod_googlemeet\local\group_fence;

/**
 * Who opens the pages that say what each student did: whoever holds the capability and still has a place in the course.
 *
 * A role outlives a suspended enrolment, and a course open to guests lets its holder past the login of the page.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class access {
    /**
     * Refuse whoever may not read the participation of an activity.
     *
     * @param \context_module $context Context of the activity.
     * @return void
     * @throws \require_login_exception Without a place in the course.
     * @throws \required_capability_exception Without mod/googlemeet:viewreports.
     */
    public static function require_view(\context_module $context): void {
        global $USER;

        if (!group_fence::has_place($context, (int)$USER->id)) {
            throw new \require_login_exception('Not enrolled');
        }
        require_capability('mod/googlemeet:viewreports', $context);
    }
}
