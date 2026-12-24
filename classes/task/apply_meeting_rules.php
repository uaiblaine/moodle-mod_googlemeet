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

use mod_googlemeet\local\meeting_rules;

/**
 * Adhoc task: write the meeting rules of an activity to its Google Meet room, or put a room that was left back.
 *
 * Custom data: googlemeetid alone for the first, whose rules are read when it runs; for the second also url,
 * creatoruserid, creatoremail and undo, since the activity may be gone ({@see meeting_rules::release()}). It throws,
 * and cron runs it again, only while Google is out of reach.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class apply_meeting_rules extends \core\task\adhoc_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_apply_meeting_rules', 'mod_googlemeet');
    }

    /**
     * Execute.
     *
     * @return void
     */
    public function execute() {
        meeting_rules::run($this->get_custom_data());
    }
}
