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
use mod_googlemeet\event\recording_updated;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recording_sharing;

/**
 * A teacher shows a recording as a class recording or moves it to the other videos of the meeting.
 *
 * The placement is marked as set by hand, so the sync never recomputes it
 * ({@see \mod_googlemeet\local\recordings::placement_update()}). A recording promoted to the class
 * recordings becomes visible to students; one moved to the other videos is hidden from them, as
 * every extra is until a teacher shows it. Visibility follows a change of placement only: asking for
 * the placement a recording already has keeps a teacher's own show or hide decision.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_recording_placement extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'coursemoduleid' => new external_value(PARAM_INT, 'Course module ID'),
            'recordingid' => new external_value(PARAM_INT, 'Recording ID (googlemeet_recordings.id) of that activity'),
            'placement' => new external_value(PARAM_ALPHA, 'main (class recording) or extra (other video of the meeting)'),
        ]);
    }

    /**
     * Set the placement of one recording of the activity.
     *
     * @param int $coursemoduleid Course module id.
     * @param int $recordingid Recording id.
     * @param string $placement main or extra.
     * @return array placement and visible after the change.
     * @throws \invalid_parameter_exception When the placement is neither main nor extra.
     * @throws \moodle_exception When the user is the guest or the recording is not an active one of this activity.
     */
    public static function execute(int $coursemoduleid, int $recordingid, string $placement): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'coursemoduleid' => $coursemoduleid,
            'recordingid' => $recordingid,
            'placement' => $placement,
        ]);

        $cm = get_coursemodule_from_id('googlemeet', $params['coursemoduleid'], 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        // The guest account is shared: a write under it says nothing about who made it. Checked
        // before the capability so the refusal names its reason (core never grants a guest a write
        // capability anyway).
        if (isguestuser()) {
            throw new \moodle_exception('guestsarenotallowed', 'error');
        }
        require_capability('mod/googlemeet:editrecording', $context);
        $placements = [recording_locator::PLACEMENT_MAIN, recording_locator::PLACEMENT_EXTRA];
        if (!in_array($params['placement'], $placements, true)) {
            throw new \invalid_parameter_exception('placement must be main or extra');
        }

        // Scope the recording to this activity (prevent IDOR).
        $recording = $DB->get_record(
            'googlemeet_recordings',
            ['id' => $params['recordingid'], 'googlemeetid' => $cm->instance, 'deleted' => 0],
            'id, visible, placement, placementmanual',
            IGNORE_MISSING
        );
        if (!$recording) {
            throw new \moodle_exception('recordingnotfound', 'googlemeet');
        }

        $current = (string)($recording->placement ?: recording_locator::PLACEMENT_MAIN);
        $visible = (int)$recording->visible;
        if ($params['placement'] !== $current) {
            $visible = $params['placement'] === recording_locator::PLACEMENT_MAIN ? 1 : 0;
        }
        $visiblechanged = (int)$recording->visible !== $visible;
        $DB->update_record('googlemeet_recordings', (object)[
            'id' => $recording->id,
            'placement' => $params['placement'],
            'placementmanual' => 1,
            'visible' => $visible,
            'timemodified' => time(),
        ]);
        recording_updated::create([
            'context' => $context,
            'objectid' => $recording->id,
            'other' => ['field' => 'placement'],
        ])->trigger();
        // A recording that became a class students see is analysed like one the sync brought in as a class.
        \mod_googlemeet\ai_service::queue_automatically([(int)$recording->id]);
        if ($visiblechanged) {
            recording_updated::create([
                'context' => $context,
                'objectid' => $recording->id,
                'other' => ['field' => 'visible'],
            ])->trigger();
            recording_sharing::queue_for_rows([(int)$recording->id]);
        }

        return ['placement' => $params['placement'], 'visible' => (bool)$visible];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'placement' => new external_value(PARAM_ALPHA, 'The placement now stored: main or extra'),
            'visible' => new external_value(PARAM_BOOL, 'Whether students now see the recording'),
        ]);
    }
}
