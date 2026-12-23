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

namespace mod_googlemeet\local;

use stdClass;

/**
 * What a class recording is: the one rule behind every counter, list, report and completion rule.
 *
 * A class recording students can see is not in the trash, is not one of the other videos of the
 * meeting (placement extra) and is visible. Whoever edits recordings also works with the class
 * recordings hidden from students, so each form of the rule takes $withhidden for that reader; a
 * number that says something about students (completion, the viewing report, notices) never passes it.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class class_recordings {
    /**
     * The rule as field conditions, for $DB calls and {@see recordings::list_recordings()}.
     *
     * @param int $googlemeetid Activity id.
     * @param bool $withhidden Also the class recordings hidden from students.
     * @return array Field => value.
     */
    public static function conditions(int $googlemeetid, bool $withhidden = false): array {
        $conditions = [
            'googlemeetid' => $googlemeetid,
            'deleted' => 0,
            'placement' => recording_locator::PLACEMENT_MAIN,
        ];
        return $withhidden ? $conditions : $conditions + ['visible' => 1];
    }

    /**
     * The rule as an SQL condition without parameters.
     *
     * @param string $alias Alias of {googlemeet_recordings} in the statement.
     * @param bool $withhidden Also the class recordings hidden from students.
     * @return string
     */
    public static function sql(string $alias, bool $withhidden = false): string {
        $sql = "{$alias}.deleted = 0 AND {$alias}.placement = '" . recording_locator::PLACEMENT_MAIN . "'";
        return $withhidden ? $sql : $sql . " AND {$alias}.visible = 1";
    }

    /**
     * The rule on one row.
     *
     * @param stdClass $recording Row with deleted, placement and visible.
     * @param bool $withhidden Also a class recording hidden from students.
     * @return bool
     */
    public static function is_class(stdClass $recording, bool $withhidden = false): bool {
        return empty($recording->deleted) && $recording->placement === recording_locator::PLACEMENT_MAIN
            && ($withhidden || !empty($recording->visible));
    }
}
