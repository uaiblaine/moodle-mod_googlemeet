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
 * A teacher renamed a recording, changed whether students see it or where it is listed.
 *
 * Triggered by the mod_googlemeet_recording_edit_name, mod_googlemeet_showhide_recording and
 * mod_googlemeet_set_recording_placement web services, the only writers of those fields outside the
 * Drive sync.
 *
 * @property-read array $other {
 *      - string field: the field that changed, "name", "visible" or "placement".
 * }
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_updated extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'googlemeet_recordings';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_recording_updated', 'mod_googlemeet');
    }

    /**
     * Non-localised description.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' changed the {$this->other['field']} of the recording with id "
            . "'$this->objectid' in the Google Meet activity with course module id '$this->contextinstanceid'.";
    }

    /**
     * Activity URL.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/googlemeet/view.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Validate the custom data.
     *
     * @return void
     * @throws \coding_exception When other['field'] is missing or not "name", "visible" or "placement"
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['field']) || !in_array($this->other['field'], ['name', 'visible', 'placement'], true)) {
            throw new \coding_exception('The \'field\' value must be set in other to "name", "visible" or "placement".');
        }
    }

    /**
     * Restore mapping of objectid.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'googlemeet_recordings', 'restore' => 'googlemeet_recording'];
    }

    /**
     * Restore mapping of the other fields: none of them is an id.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return [];
    }
}
