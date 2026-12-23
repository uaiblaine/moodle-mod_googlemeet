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

namespace mod_googlemeet;

/**
 * Question service that loses the race for the activity's category.
 *
 * Its first lookup finds no category; before it acts on that, another task creates the category.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_service_racing_double extends question_service {
    /** @var \stdClass|null The category the other task created. */
    public ?\stdClass $winner = null;

    /**
     * Let the other task create the category right after the lookup that missed it.
     *
     * @param \context_module $context Module context.
     * @param string $idnumber Expected idnumber.
     * @return \stdClass|null
     */
    protected function adopt_stale_category(\context_module $context, string $idnumber): ?\stdClass {
        global $DB;
        if ($this->winner === null) {
            $cm = get_coursemodule_from_id('googlemeet', $context->instanceid, 0, false, MUST_EXIST);
            $googlemeet = $DB->get_record('googlemeet', ['id' => $cm->instance], '*', MUST_EXIST);
            $this->winner = (new question_service())->get_category($googlemeet, $cm, $context, true);
        }
        return null;
    }
}
