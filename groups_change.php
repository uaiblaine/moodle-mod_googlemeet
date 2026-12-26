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
 * Apply a change of an activity to the activities of the other groups: which change, and then what it does in each of them.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_googlemeet\local\group_changes;
use mod_googlemeet\local\view_page;
use mod_googlemeet\output\group_change;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$key = optional_param('change', '', PARAM_ALPHANUMEXT);

$cm = get_coursemodule_from_id('googlemeet', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$googlemeet = $DB->get_record('googlemeet', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/googlemeet:view', $context);
if (!group_changes::may_give($context)) {
    redirect(
        new moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id]),
        get_string('groupset_change_denied', 'googlemeet'),
        null,
        \core\output\notification::NOTIFY_WARNING
    );
}

$title = get_string('groupset_change', 'googlemeet');
$PAGE->set_url(group_change::url($context, $key));
$PAGE->set_context($context);
$PAGE->set_title($course->shortname . ': ' . $googlemeet->name . ': ' . $title);
$PAGE->set_heading($course->fullname);
$PAGE->set_activity_record($googlemeet);
$PAGE->activityheader->disable();
$PAGE->set_secondary_active_tab('mod_googlemeet_groups');
$PAGE->navbar->add(get_string('groupset', 'googlemeet'), new moodle_url('/mod/googlemeet/groups.php', ['id' => $cm->id]));
$PAGE->navbar->add($title, $key === '' ? null : group_change::url($context));

view_page::handle_group_change_action($googlemeet, $context, $key);

$change = $key === '' ? null : group_change::change_context($googlemeet, $context, $key);
if ($key !== '' && !$change) {
    redirect(
        group_change::url($context),
        get_string('groupset_change_over', 'googlemeet'),
        null,
        \core\output\notification::NOTIFY_INFO
    );
}
echo $OUTPUT->header();
echo $OUTPUT->heading($title);
if ($change) {
    echo $OUTPUT->render_from_template('mod_googlemeet/group_change', $change);
} else {
    $list = group_change::list_context($googlemeet, $context);
    echo $OUTPUT->render_from_template('mod_googlemeet/group_change_list', $list);
}
echo $OUTPUT->footer();
