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
use mod_googlemeet\local\ai_review;
use mod_googlemeet\local\recording_notes;

/**
 * Release the Meet notes of one recording to students, or withdraw them.
 *
 * The rule lives in {@see \mod_googlemeet\local\recording_notes}.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_recording_notes extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'coursemoduleid' => new external_value(PARAM_INT, 'Course module ID'),
            'recordingid' => new external_value(PARAM_INT, 'Recording ID (googlemeet_recordings.id) of that activity'),
            'release' => new external_value(PARAM_BOOL, 'True to release the notes to students, false to withdraw them'),
            'seen' => new external_value(PARAM_ALPHANUM, 'Version of the notes the teacher read; ignored when withdrawing'),
        ]);
    }

    /**
     * Release or withdraw the notes.
     *
     * @param int $coursemoduleid Course module id.
     * @param int $recordingid Recording id.
     * @param bool $release Release or withdraw.
     * @param string $seen Version check, see execute_parameters().
     * @return array released and changed, see execute_returns().
     * @throws \moodle_exception When the recording is not an active one of this activity.
     */
    public static function execute(int $coursemoduleid, int $recordingid, bool $release, string $seen): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'coursemoduleid' => $coursemoduleid,
            'recordingid' => $recordingid,
            'release' => $release,
            'seen' => $seen,
        ]);

        $cm = get_coursemodule_from_id('googlemeet', $params['coursemoduleid'], 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability(ai_review::CAPABILITY, $context);

        // Scope the recording to this activity (prevent IDOR).
        $scope = ['id' => $params['recordingid'], 'googlemeetid' => $cm->instance, 'deleted' => 0];
        if (!$DB->record_exists('googlemeet_recordings', $scope)) {
            throw new \moodle_exception('recordingnotfound', 'googlemeet');
        }
        return recording_notes::review($params['recordingid'], $context, $params['release'], $params['seen']);
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'released' => new external_value(PARAM_BOOL, 'Whether students can read the notes now'),
            'changed' => new external_value(PARAM_BOOL, 'The notes are not the ones the teacher read; reload and read them again'),
        ]);
    }
}
