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
 * The settings form of an activity of $this->course, opened and sent as a browser does.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait settings_form {
    /**
     * The settings form as the current user gets it now.
     *
     * @param int $cmid Course module of the activity.
     * @param bool $isnew Whether it adds an activity instead of editing that one.
     * @return array The form, and the data it is opened with.
     */
    protected function settings_form(int $cmid, bool $isnew = false): array {
        global $CFG, $COURSE, $PAGE;
        require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $COURSE = $this->course;
        // Each form is of a page of its own.
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        $cm = null;
        if ($isnew) {
            [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'googlemeet', 1);
        } else {
            $cm = get_fast_modinfo($this->course->id)->get_cm($cmid);
            [, , , $data] = get_moduleinfo_data($cm, $this->course);
        }
        $data->return = 0;
        return [new \mod_googlemeet_mod_form($data, 1, $cm, $this->course), $data];
    }

    /**
     * Send the settings form: it is made again, as in a request, and checks what is posted.
     *
     * @param int $cmid Course module of the activity.
     * @param array $posted Fields the test is about, over the ones any form posts.
     * @param bool $isnew Whether it adds an activity.
     * @return array Fields with an error, and everything that was posted.
     */
    protected function submit(int $cmid, array $posted, bool $isnew = false): array {
        $posted += ['name' => 'Class', 'starthour' => 9, 'startminute' => 0, 'endhour' => 10, 'endminute' => 0,
            'eventdate' => $this->course->startdate + DAYSECS, 'availabilityconditionsjson' => '', 'completionunlocked' => 1,
            'modulename' => 'googlemeet', 'cmidnumber' => '', 'coursemodule' => $isnew ? 0 : $cmid,
            'instance' => $isnew ? 0 : (int)get_coursemodule_from_id('googlemeet', $cmid, 0, false, MUST_EXIST)->instance];
        return [array_keys($this->settings_form($cmid, $isnew)[0]->validation($posted, [])), $posted];
    }
}
