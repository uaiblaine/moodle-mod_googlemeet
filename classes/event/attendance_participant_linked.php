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

namespace mod_googlemeet\event;

/**
 * A teacher linked a Google Meet participant of a session to a Moodle user on attendance.php.
 *
 * Triggered by {@see \mod_googlemeet\local\attendance\service::link_manually()}.
 *
 * objectid is the googlemeet_attendance row at the time of the link; a later fetch of the session
 * rewrites its rows, so other['sessionid'] (googlemeet_events.id) is what still names the session.
 * relateduserid is the student linked to the participant.
 *
 * @property-read array $other {
 *      - int sessionid: the session (googlemeet_events.id) of the attendance row.
 * }
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attendance_participant_linked extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'googlemeet_attendance';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_attendance_participant_linked', 'mod_googlemeet');
    }

    /**
     * Non-localised description.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' linked the Google Meet participant with attendance id "
            . "'$this->objectid' to the user with id '$this->relateduserid' in the session with id "
            . "'{$this->other['sessionid']}' of the Google Meet activity with course module id '$this->contextinstanceid'.";
    }

    /**
     * Attendance page of the session.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/googlemeet/attendance.php', [
            'id' => $this->contextinstanceid,
            'session' => $this->other['sessionid'],
        ]);
    }

    /**
     * Validate the custom data.
     *
     * @return void
     * @throws \coding_exception When other['sessionid'] is not set or relateduserid is missing
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['sessionid'])) {
            throw new \coding_exception('The \'sessionid\' value must be set in other.');
        }
        if (empty($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
    }

    /**
     * Restore mapping of objectid: attendance rows are restored without an id mapping.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'googlemeet_attendance', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Restore mapping of the other fields.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['sessionid' => ['db' => 'googlemeet_events', 'restore' => 'googlemeet_event']];
    }
}
