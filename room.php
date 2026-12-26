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
 * The settings of the room of an activity, for the organiser who may not edit the activity.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_googlemeet\local\room_settings;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);

$cm = get_coursemodule_from_id('googlemeet', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$googlemeet = $DB->get_record('googlemeet', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/googlemeet:view', $context);

$viewurl = new moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id]);
if (!room_settings::may_open($googlemeet)) {
    redirect($viewurl, get_string('roomsettings_denied', 'googlemeet'), null, \core\output\notification::NOTIFY_WARNING);
}

$title = get_string('roomsettings', 'googlemeet');
$PAGE->set_url('/mod/googlemeet/room.php', ['id' => $cm->id]);
$PAGE->set_context($context);
$PAGE->set_title($course->shortname . ': ' . $googlemeet->name . ': ' . $title);
$PAGE->set_heading($course->fullname);
$PAGE->set_activity_record($googlemeet);
$PAGE->activityheader->disable();

$form = new \mod_googlemeet\form\room_settings(null, ['googlemeet' => $googlemeet, 'cmid' => (int)$cm->id]);
if ($form->is_cancelled()) {
    redirect($viewurl);
}
if ($data = $form->get_data()) {
    room_settings::save($googlemeet, $context, (array)$data);
    redirect($viewurl, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
$form->display();
echo $OUTPUT->footer();
