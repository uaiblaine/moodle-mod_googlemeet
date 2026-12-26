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
 * Opens a page of the plugin for the activity of a test, whose course module is $this->cm.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait page_request {
    /**
     * Open a page of the plugin as a request would.
     *
     * @param string $script Page.
     * @param array $posted What is sent, empty to open it.
     * @param array $address What the address says besides the activity.
     * @return string|null Its HTML, null when it sent the person elsewhere.
     */
    protected function open(string $script, array $posted = [], array $address = []): ?string {
        // The page runs in this method's scope and reads these as its globals.
        global $CFG, $DB, $OUTPUT, $PAGE, $SESSION, $SITE, $USER, $COURSE;
        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        [$_GET, $_POST] = [['id' => $this->cm->id] + $address, $posted];
        $_SERVER['REQUEST_METHOD'] = $posted ? 'POST' : 'GET';
        ob_start();
        try {
            require($CFG->dirroot . "/mod/googlemeet/$script");
            return ob_get_contents();
        } catch (\moodle_exception $e) {
            // Under PHPUnit, redirect() throws instead of sending a Location header.
            if ($e->errorcode !== 'redirecterrordetected') {
                throw $e;
            }
            return null;
        } finally {
            ob_end_clean();
            [$_GET, $_POST] = [[], []];
            unset($_SERVER['REQUEST_METHOD']);
        }
    }
}
