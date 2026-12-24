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

use mod_googlemeet\local\recording_sharing;

/**
 * Adhoc task: share or unshare recording files on Google Drive with the organiser's account.
 *
 * Queued by {@see recording_sharing::queue()}. It throws, so that core runs it again later, only when Google
 * or the organiser's link may answer next time.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class update_recording_sharing extends \core\task\adhoc_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_update_recording_sharing', 'mod_googlemeet');
    }

    /**
     * Execute.
     *
     * @return void
     */
    public function execute(): void {
        $data = (object)$this->get_custom_data();
        if (!empty($data->files)) {
            recording_sharing::run($data);
        }
    }
}
