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
 * Somebody downloaded what each student did in the classes and the recordings.
 *
 * @property-read array $other {
 *      - string tab: which table (students, classes, questions, staff).
 *      - string format: data format of the file.
 *      - int rows: how many rows it had.
 * }
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class participation_downloaded extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_participation_downloaded', 'mod_googlemeet');
    }

    /**
     * Non-localised description.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' downloaded {$this->other['rows']} rows of the participation "
            . "({$this->other['tab']}, {$this->other['format']}) of the Google Meet activity with course module id "
            . "'$this->contextinstanceid'.";
    }

    /**
     * Page of the table.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url(
            '/mod/googlemeet/participation.php',
            ['id' => $this->contextinstanceid, 'tab' => $this->other['tab']]
        );
    }

    /**
     * Validate the custom data.
     *
     * @return void
     * @throws \coding_exception When something is missing from other.
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['tab', 'format', 'rows'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }

    /**
     * Restore mapping of the other fields: none of them is an id.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
