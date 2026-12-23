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

namespace mod_googlemeet\tests;

/**
 * File locks that are never waited for.
 *
 * The database lock factories grant a held lock again to the connection that holds it, so within one
 * test process only a file lock shows that a write asks for one.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class impatient_file_lock_factory extends \core\lock\file_lock_factory {
    /**
     * Get a lock now or not at all.
     *
     * @param string $resource Lock name.
     * @param int $timeout Ignored.
     * @param int $maxlifetime Ignored by file locks.
     * @return \core\lock\lock|bool
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        return parent::get_lock($resource, 0, $maxlifetime);
    }
}
