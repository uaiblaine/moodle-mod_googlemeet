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

namespace mod_googlemeet\task;

/**
 * The enrichment task with the Google client of the test.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_recording_enrichment_testable_task extends process_recording_enrichment {
    /** @var \mod_googlemeet\client|null Client returned to the task. */
    public static $client = null;

    /**
     * The planned client.
     *
     * @return \mod_googlemeet\client
     */
    protected function make_client(): \mod_googlemeet\client {
        return self::$client;
    }
}
