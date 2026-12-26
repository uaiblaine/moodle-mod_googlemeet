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

/**
 * The account a sync would run as may not run it: whose it is, or what its Moodle user may do, is wrong.
 *
 * Unlike a Google failure, trying again changes nothing until somebody acts.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class organiser_exception extends \moodle_exception {
    /** @var string One of the creator::PROBLEM_* reasons. */
    public string $problem;

    /**
     * Constructor.
     *
     * @param string $problem One of the creator::PROBLEM_* reasons.
     */
    public function __construct(string $problem) {
        $this->problem = $problem;
        parent::__construct(match ($problem) {
            // The code the callers of sync_manager::require_creator_account() know.
            creator::PROBLEM_ACCOUNT => 'isnotcreatoremail',
            creator::PROBLEM_NONE => 'syncproblem_noorganiser',
            creator::PROBLEM_LEFT => 'syncproblem_left',
            creator::PROBLEM_GROUP => 'syncproblem_group',
            creator::PROBLEM_CAPABILITY => 'syncproblem_nocapability',
            default => 'syncproblem_gone',
        }, 'googlemeet');
    }
}
