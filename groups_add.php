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
 * Add activities for the groups of a course that have none in the set of an activity.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_googlemeet\local\group_activities;
use mod_googlemeet\local\group_set;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);

$cm = get_coursemodule_from_id('googlemeet', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$googlemeet = $DB->get_record('googlemeet', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/googlemeet:view', $context);

$panelurl = new moodle_url('/mod/googlemeet/groups.php', ['id' => $cm->id]);
if (!group_set::may_add($googlemeet, $context)) {
    redirect(
        new moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id]),
        get_string('groupset_adddenied', 'googlemeet'),
        null,
        \core\output\notification::NOTIFY_WARNING
    );
}

$title = get_string('groupset_add_title', 'googlemeet');
$PAGE->set_url('/mod/googlemeet/groups_add.php', ['id' => $cm->id]);
$PAGE->set_context($context);
$PAGE->set_title($course->shortname . ': ' . $googlemeet->name . ': ' . $title);
$PAGE->set_heading($course->fullname);
$PAGE->set_activity_record($googlemeet);
$PAGE->activityheader->disable();
$PAGE->set_secondary_active_tab('mod_googlemeet_groups');
$PAGE->navbar->add(get_string('groupset', 'googlemeet'), $panelurl);
$PAGE->navbar->add($title);

if (!group_activities::is_copyable((string)$cm->availability)) {
    redirect($panelurl, get_string('groupset_notcopyable', 'googlemeet'), null, \core\output\notification::NOTIFY_ERROR);
}
$groups = group_set::missing($googlemeet);
$posted = (array)data_submitted();
$gone = group_activities::gone($googlemeet, $posted, $groups);
if ($gone && !array_filter(array_keys($groups), static fn(int $groupid): bool => !empty($posted["add_$groupid"]))) {
    group_activities::tell((object)['added' => [], 'skipped' => $gone, 'failed' => '']);
    redirect($panelurl);
}
if (!$groups) {
    redirect($panelurl, get_string('groupset_complete', 'googlemeet'), null, \core\output\notification::NOTIFY_INFO);
}
$form = new \mod_googlemeet\form\group_activities(null, [
    'googlemeet' => $googlemeet,
    'cmid' => (int)$cm->id,
    'availability' => $cm->availability,
    'groups' => $groups,
]);
if ($form->is_cancelled()) {
    redirect($panelurl);
}
if ($data = $form->get_data()) {
    $result = null;
    try {
        $result = group_activities::add($googlemeet, $form->rows((array)$data));
    } catch (moodle_exception $e) {
        // Nothing was added: the table is shown again as it was sent.
        \core\notification::error($e->getMessage());
    }
    if ($result) {
        $result->skipped = [...$gone, ...$result->skipped];
        group_activities::tell($result);
        redirect($panelurl);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
$form->display();
echo $OUTPUT->footer();
