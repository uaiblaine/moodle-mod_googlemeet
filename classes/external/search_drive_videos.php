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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_googlemeet\local\recording_link;

/**
 * The videos of the organiser's Google Drive one can be linked from ({@see recording_link}).
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search_drive_videos extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'coursemoduleid' => new external_value(PARAM_INT, 'Course module ID'),
            'sessionid' => new external_value(PARAM_INT, 'Session of that activity (googlemeet_events.id), 0 for none'),
            'query' => new external_value(PARAM_RAW, 'Part of a name, or address of a Drive file; empty: days of the session'),
        ]);
    }

    /**
     * List the videos.
     *
     * @param int $coursemoduleid Course module id.
     * @param int $sessionid Session id, 0 for none.
     * @param string $query Text typed.
     * @return array
     * @throws \moodle_exception When the user is not the organiser, or Google does not answer.
     */
    public static function execute(int $coursemoduleid, int $sessionid, string $query): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'coursemoduleid' => $coursemoduleid,
            'sessionid' => $sessionid,
            'query' => $query,
        ]);
        $cm = get_coursemodule_from_id('googlemeet', $params['coursemoduleid'], 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        $googlemeet = $DB->get_record('googlemeet', ['id' => $cm->instance], '*', MUST_EXIST);

        return recording_link::search($googlemeet, $context, $params['sessionid'], $params['query']);
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'videos' => new external_multiple_structure(new external_single_structure([
                'driveid' => new external_value(PARAM_ALPHANUMEXT, 'Google Drive file id'),
                'name' => new external_value(PARAM_TEXT, 'File name'),
                'created' => new external_value(PARAM_TEXT, 'When Drive saved it, formatted'),
                'duration' => new external_value(PARAM_TEXT, 'Duration, empty while Drive processes it'),
                'selectable' => new external_value(PARAM_BOOL, 'Whether it can be linked'),
                'note' => new external_value(PARAM_TEXT, 'Why it cannot'),
            ])),
            'message' => new external_value(PARAM_TEXT, 'What the search found, or what is wrong with the address'),
        ]);
    }
}
