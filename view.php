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
 * Prints an instance of mod_googlemeet.
 *
 * @package     mod_googlemeet
 * @copyright   2020 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_googlemeet\client;
use mod_googlemeet\local\materials;
use mod_googlemeet\local\recordings;
use mod_googlemeet\local\schedule;
use mod_googlemeet\local\view_page;
use mod_googlemeet\output\hero;
use mod_googlemeet\output\recording_hub;
use mod_googlemeet\output\recordings_list;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$config = get_config('googlemeet');

$id = optional_param('id', 0, PARAM_INT);
$g = optional_param('g', 0, PARAM_INT);
$recordingid = optional_param('recording', 0, PARAM_INT);

if ($id) {
    $cm = get_coursemodule_from_id('googlemeet', $id, 0, false, MUST_EXIST);
    $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
    $googlemeet = $DB->get_record('googlemeet', ['id' => $cm->instance], '*', MUST_EXIST);
} else if ($g) {
    $googlemeet = $DB->get_record('googlemeet', ['id' => $g], '*', MUST_EXIST);
    $course = $DB->get_record('course', ['id' => $googlemeet->course], '*', MUST_EXIST);
    $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, $course->id, false, MUST_EXIST);
} else {
    throw new moodle_exception('missingidandcmid', 'mod_googlemeet');
}

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/googlemeet:view', $context);

$pageparams = ['id' => $cm->id];
if ($recordingid > 0) {
    $pageparams['recording'] = $recordingid;
}
$PAGE->set_url('/mod/googlemeet/view.php', $pageparams);
$PAGE->set_context($context);

// Process the view write actions (logout / sync). The handler enforces who may, the sesskey check
// and (for sync) a POST request.
view_page::handle_view_actions($googlemeet, $cm, $course);
view_page::handle_room_action($googlemeet, $cm);
view_page::handle_subscription_action($googlemeet, $cm);

// The `rview` param (cards|list) saves the recordings view preference, then redirects to the same
// list state without it. No sesskey: it only sets the viewer's own preference and is idempotent.
$rview = optional_param('rview', '', PARAM_ALPHA);
if ($rview === 'cards' || $rview === 'list') {
    set_user_preference(\mod_googlemeet\privacy\provider::RECORDINGSVIEW_PREFERENCE, $rview);

    $redirectparams = ['id' => $cm->id];
    $rviewpage = optional_param('rpage', 0, PARAM_INT);
    $rvieworder = optional_param('rorder', '', PARAM_ALPHA);
    $rviewquery = optional_param('rq', '', PARAM_TEXT);
    $rviewtopic = optional_param('topic', '', PARAM_TEXT);
    if ($rviewpage > 0) {
        $redirectparams['rpage'] = $rviewpage;
    }
    if ($rvieworder !== '') {
        $redirectparams['rorder'] = $rvieworder;
    }
    if (trim($rviewquery) !== '') {
        $redirectparams['rq'] = $rviewquery;
    }
    if (trim($rviewtopic) !== '') {
        $redirectparams['topic'] = $rviewtopic;
    }
    if (optional_param('rpending', 0, PARAM_BOOL)) {
        $redirectparams['rpending'] = 1;
    }
    redirect(new moodle_url('/mod/googlemeet/view.php', $redirectparams));
}

// An empty or invalid stored Meet URL must not make the activity (recordings included) unusable:
// it only hides the join CTA, and an invalid one is reported to the users who can fix it.
$url = trim((string)$googlemeet->url);
$hasvalidmeeturl = \mod_googlemeet\local\room_entry::room_url($googlemeet) !== null;
$hasinvalidmeeturl = ($url !== '' && !$hasvalidmeeturl);
unset($url);

// Resolve the requested recording before any output so a stale or trashed link
// can redirect back to the activity instead of showing a raw error.
$recording = null;
if ($recordingid > 0) {
    $recording = recordings::get_accessible_recording($googlemeet, $context, $recordingid);
    if (!$recording) {
        redirect(
            new moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id]),
            get_string('recordingnotfound', 'googlemeet'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
}

// Completion and trigger events.
recordings::view($googlemeet, $course, $cm, $context);

if ($recording) {
    // Recording pages: the activity description (often a raw Meet link) belongs to the
    // activity landing page, not to every lesson. The lesson hub shows its own title.
    $PAGE->activityheader->set_description('');
    $PAGE->add_body_class('googlemeet-hub-page');
}

view_page::print_header($googlemeet, $cm, $course);
echo view_page::group_line($googlemeet, $context);

if ($hasinvalidmeeturl && has_capability('moodle/course:manageactivities', $context)) {
    echo $OUTPUT->notification(
        get_string(
            'invalidstoredurl_editor',
            'googlemeet',
            (new moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]))->out()
        ),
        \core\output\notification::NOTIFY_WARNING
    );
}
// A room still to be created, and how the last attempt ended.
$roomresult = optional_param('room', '', PARAM_ALPHA);
echo \mod_googlemeet\local\room_creation::notice($googlemeet, $context, $roomresult);
// Asks the organiser to link Google again when the Meet attendance scope is missing (other
// teachers only get an informative note).
echo \mod_googlemeet\local\attendance\scope::relink_notice($googlemeet, $context);
// Meeting rules that are not in force in the room, for who may change them.
echo \mod_googlemeet\local\meeting_rules::notice($googlemeet, $context);
// The activity header already shows the title and description: this page prints neither.

if ($recording) {
    recording_hub::print_recording_hub($googlemeet, $cm, $context, $recording);
    echo $OUTPUT->footer();
    exit;
}

$maxevents = $googlemeet->maxupcomingevents ?? 3;
$upcomingeventscontext = schedule::get_upcoming_events($googlemeet->id, $maxevents);
$scheduleeventscontext = schedule::get_upcoming_events($googlemeet->id, 0, true);
$herocontext = hero::get_classroom_hero_context(
    $googlemeet,
    $cm,
    $context,
    $upcomingeventscontext,
    $hasvalidmeeturl,
    $scheduleeventscontext
);
// The "Add to my calendar" links (.ics export and Google Calendar) for the live-class block.
$herocontext = array_merge(
    $herocontext,
    \mod_googlemeet\local\calendar_export::hero_context($googlemeet, (int)$cm->id, time())
);
echo $OUTPUT->render_from_template('mod_googlemeet/hero', $herocontext);

if (has_capability('mod/googlemeet:editrecording', $context)) {
    if ($googlemeet->eventid != null) {
        echo $OUTPUT->render_from_template('mod_googlemeet/event_details_link', [
            'url' => 'https://calendar.google.com/calendar/u/0/r/eventedit/' . $googlemeet->eventid,
        ]);
    }
}

// Teacher attachments: files the teacher provided for students to download.
materials::print_attachments($context);

// Get pagination and order parameters.
$recordingspage = optional_param('rpage', 0, PARAM_INT);
$recordingsorder = optional_param('rorder', null, PARAM_ALPHA);
$recordingquery = optional_param('rq', '', PARAM_TEXT);
$recordingtopic = optional_param('topic', '', PARAM_TEXT);
$recordingpending = optional_param('rpending', 0, PARAM_BOOL);

recordings_list::print_recordings(
    $googlemeet,
    $cm,
    $context,
    $recordingspage,
    $recordingsorder,
    $recordingquery,
    $recordingtopic,
    (bool)$recordingpending
);

echo $OUTPUT->footer();
