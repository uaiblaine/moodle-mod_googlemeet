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

namespace mod_googlemeet\form;

use mod_googlemeet\local\meeting_rules_form;
use mod_googlemeet\local\room_settings as settings;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form of {@see \mod_googlemeet\local\room_settings}. Custom data: googlemeet (activity record) and cmid.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class room_settings extends \moodleform {
    /**
     * Form elements.
     *
     * @return void
     */
    protected function definition(): void {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        meeting_rules_form::add($mform, $this->_customdata['googlemeet']);
        if ($mform->elementExists('headermeetingrules')) {
            $mform->setExpanded('headermeetingrules', true);
        }
        $this->add_action_buttons();
    }

    /**
     * What the save would refuse.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return string[] Field => error.
     */
    public function validation($data, $files): array {
        return parent::validation($data, $files) + settings::denied($this->_customdata['googlemeet'], $data);
    }
}
