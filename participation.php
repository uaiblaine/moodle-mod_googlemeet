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
 * What each student did in the live classes and in the recordings: students, classes, questions and staff.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\participation\access;
use mod_googlemeet\local\participation\column_choice;
use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\facts;
use mod_googlemeet\local\participation\page_url;
use mod_googlemeet\local\participation\table;
use mod_googlemeet\output\participation_page;
use mod_googlemeet\output\participation_student_page;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);
$studentid = optional_param('student', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);
$criteria = criteria::from_request();

$cm = get_coursemodule_from_id('googlemeet', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$googlemeet = $DB->get_record('googlemeet', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
access::require_view($context);
if ($criteria->tab === 'staff') {
    require_capability('mod/googlemeet:viewstaffattendance', $context);
}

$title = get_string('participation_title', 'googlemeet');
// The place in the navigation is the page, whatever its tab and filters.
navigation_node::override_active_url(page_url::of($cm));
$PAGE->set_url(page_url::of($cm, $criteria->params() + ($studentid ? ['student' => $studentid] : [])));
$PAGE->set_context($context);
$PAGE->set_title($course->shortname . ': ' . $googlemeet->name . ': ' . $title);
$PAGE->set_heading($course->fullname);
$PAGE->set_activity_record($googlemeet);
$PAGE->activityheader->disable();
$PAGE->set_secondary_active_tab('mod_googlemeet_participation');

$facts = new facts($googlemeet, $cm, $context);
$tabs = [
    'students' => get_string('participation_tab_students', 'googlemeet'),
    'classes' => get_string('participation_tab_classes', 'googlemeet'),
    'questions' => get_string('participation_tab_questions', 'googlemeet'),
];
if ($facts->has_live() && has_capability('mod/googlemeet:viewstaffattendance', $context)) {
    $tabs['staff'] = get_string('participation_tab_staff', 'googlemeet');
}
$table = table::of($facts, $criteria);

if ($action === 'columns' && data_submitted()) {
    require_sesskey();
    // The button of the default columns posts reset; a box of a column this reader does not have is nobody's.
    $columns = optional_param('reset', 0, PARAM_BOOL) ? null
        : array_values(array_intersect(array_keys($table->columns()), optional_param_array('columns', [], PARAM_ALPHANUMEXT)));
    column_choice::set($criteria->tab, $columns);
    redirect(page_url::of($cm, $criteria->params()));
}

if ($download !== '') {
    $file = $table->file();
    \mod_googlemeet\event\participation_downloaded::create([
        'context' => $context,
        'other' => ['tab' => $criteria->tab, 'format' => $download, 'rows' => count($file['rows'])],
    ])->trigger();
    $filename = clean_filename(format_string($googlemeet->name) . '-' . $title . '-' . ($tabs[$criteria->tab] ?? $criteria->tab)
        . '-' . userdate(time(), '%Y%m%d'));
    \mod_googlemeet\local\table_export::download($filename, $download, $file['columns'], $file['rows']);
    die();
}

// One of the students the list is made of, or nobody: the answer is the same for a stranger and for another group.
$student = $studentid ? ($facts->students()[$studentid] ?? throw new moodle_exception('invaliduser')) : null;

$notices = [];
$loginpopup = '';
if (!$student && $criteria->tab === 'classes' && scope::site_enabled()) {
    if (empty($googlemeet->attendanceenabled)) {
        $editurl = new moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]);
        $notices[] = $OUTPUT->notification(
            get_string('attendance_activity_disabled', 'googlemeet', $editurl->out()),
            \core\output\notification::NOTIFY_INFO
        );
    }
    $notices[] = scope::relink_notice($googlemeet, $context);
    // The organiser without a Google link logs in here, and the callback reloads this page.
    if (scope::is_organiser($googlemeet, $USER)) {
        $client = new \mod_googlemeet\client();
        if ($client->enabled && !$client->check_login()) {
            $loginpopup = $client->print_login_popup();
        }
    }
}

if ($student) {
    // Core prints the text of a node with no address as it is.
    $PAGE->navbar->add(s(fullname($student)));
}
echo $OUTPUT->header();
if ($student) {
    echo $OUTPUT->render(new participation_student_page($facts, $criteria, $student));
} else {
    echo $OUTPUT->heading($title);
    echo $OUTPUT->render(new participation_page($table, $criteria, $cm, $tabs, array_filter($notices), $loginpopup));
}
echo $OUTPUT->footer();
