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

/**
 * Output hook of the task tests: core's $CFG->mtrace_wrapper takes a function name, never a closure.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Hand a line a task printed to the callable in $GLOBALS['mod_googlemeet_test_on_mtrace'].
 *
 * It lets a test act in the middle of a task, where another request would.
 *
 * @param string $line Line printed.
 * @return void
 */
function mod_googlemeet_test_mtrace(string $line): void {
    ($GLOBALS['mod_googlemeet_test_on_mtrace'])($line);
}
