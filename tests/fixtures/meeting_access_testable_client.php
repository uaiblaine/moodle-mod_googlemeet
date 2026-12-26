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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/recording_locator_testable_client.php');

/**
 * Google client double with the Calendar and the Meet services of one organiser.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class meeting_access_testable_client extends recording_locator_testable_client {
    /**
     * The Calendar double.
     *
     * @return rest
     */
    public function get_rest_service(): rest {
        return $this->fakeservice;
    }

    /**
     * Forget the login of the double.
     *
     * @return void
     */
    public function forget_login(): void {
        $this->loggedin = false;
    }
}
