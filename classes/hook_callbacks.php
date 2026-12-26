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

namespace mod_googlemeet;

use core\hook\output\before_http_headers;
use mod_googlemeet\local\group_fence;

/**
 * Callbacks of core hooks.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /** @var string Page core draws, instead of the activity, for who sees it on the course page and may not enter. */
    private const RESTRICTED_PAGE = 'mod-googlemeet-restricted';

    /**
     * Say to a teacher of another group why they do not enter, where core would show the description of the activity.
     *
     * Core reads the description from the database there, without asking the activity, and it may hold the address of the
     * room. Whoever an access restriction keeps out reads it, as in any activity.
     *
     * @param before_http_headers $hook
     * @return void
     */
    public static function before_http_headers(before_http_headers $hook): void {
        global $USER;
        $page = $hook->renderer->get_page();
        if ($page->pagetype !== self::RESTRICTED_PAGE || !$page->cm) {
            return;
        }
        $groupid = group_fence::group_of((object)['id' => $page->cm->instance]);
        if (!group_fence::allows($groupid, \context_module::instance($page->cm->id), (int)$USER->id)) {
            $page->activityheader->set_description(get_string('group_other', 'googlemeet'));
        }
    }
}
