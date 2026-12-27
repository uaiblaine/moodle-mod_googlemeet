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

namespace mod_googlemeet\local\participation;

/**
 * Addresses of the participation page.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class page_url {
    /**
     * An address of the page.
     *
     * @param \stdClass|\cm_info $cm Course-module.
     * @param array $params Parameters besides the id, from {@see criteria::params()}.
     * @return \moodle_url
     */
    public static function of(\stdClass|\cm_info $cm, array $params = []): \moodle_url {
        return new \moodle_url('/mod/googlemeet/participation.php', ['id' => $cm->id] + $params);
    }

    /**
     * Where the old viewing report (report.php) is now, with what its address asked.
     *
     * @param \stdClass|\cm_info $cm Course-module.
     * @param int $groupid Group id, 0 for all.
     * @param bool $inactive Only the students with no activity of late.
     * @param string $download Data format of the file, '' for the page.
     * @return \moodle_url
     */
    public static function of_old_report(\stdClass|\cm_info $cm, int $groupid, bool $inactive, string $download): \moodle_url {
        $criteria = new criteria(['group' => (string)$groupid, 'attention' => $inactive ? 'inactive' : '']);
        return self::of($cm, $criteria->params() + ($download === '' ? [] : ['download' => $download]));
    }
}
