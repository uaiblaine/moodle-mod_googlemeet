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

namespace mod_googlemeet\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_googlemeet\local\recording_link;

/**
 * The organiser links a video of their Google Drive to a session ({@see recording_link::link()}).
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class link_recording extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'coursemoduleid' => new external_value(PARAM_INT, 'Course module ID'),
            'driveid' => new external_value(PARAM_RAW, 'Google Drive file id'),
            'sessionid' => new external_value(PARAM_INT, 'Session of that activity (googlemeet_events.id), 0 for none'),
        ]);
    }

    /**
     * Link the video.
     *
     * @param int $coursemoduleid Course module id.
     * @param string $driveid Drive id.
     * @param int $sessionid Session id, 0 for none.
     * @return array
     * @throws \moodle_exception When the user is not the organiser, or the video or the session cannot be used.
     */
    public static function execute(int $coursemoduleid, string $driveid, int $sessionid): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'coursemoduleid' => $coursemoduleid,
            'driveid' => $driveid,
            'sessionid' => $sessionid,
        ]);
        $cm = get_coursemodule_from_id('googlemeet', $params['coursemoduleid'], 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        $googlemeet = $DB->get_record('googlemeet', ['id' => $cm->instance], '*', MUST_EXIST);

        return recording_link::link($googlemeet, $context, $params['driveid'], $params['sessionid']);
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'recordingid' => new external_value(PARAM_INT, 'Recording ID (googlemeet_recordings.id)'),
            'message' => new external_value(PARAM_TEXT, 'What was done'),
        ]);
    }
}
