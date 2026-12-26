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

use context_module;
use mod_googlemeet\client;
use moodle_exception;
use moodle_url;
use stdClass;

/**
 * Request handling of view.php: the page header and the write actions (Google logout, Drive
 * sync, recording notification subscription) that run before it.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class view_page {
    /**
     * Print googlemeet header.
     * @param object $googlemeet
     * @param object $cm
     * @param object $course
     * @return void
     */
    public static function print_header($googlemeet, $cm, $course) {
        global $PAGE, $OUTPUT;

        $PAGE->set_title($course->shortname . ': ' . $googlemeet->name);
        $PAGE->set_heading($course->fullname);
        $PAGE->set_activity_record($googlemeet);
        echo $OUTPUT->header();
    }

    /**
     * The group the activity is for, or that it is gone.
     *
     * @param object $googlemeet the googlemeet instance record
     * @param context_module $context its context
     * @return string HTML, '' when the activity is for everybody or its group is not the viewer's to know
     */
    public static function group_line($googlemeet, context_module $context): string {
        global $OUTPUT;

        if (group_fence::is_closed($googlemeet)) {
            return $OUTPUT->notification(get_string('group_closed', 'googlemeet'), \core\output\notification::NOTIFY_WARNING);
        }
        $name = group_fence::name($googlemeet, $context);
        return $name === '' ? ''
            : $OUTPUT->render_from_template('mod_googlemeet/group_line', ['text' => get_string('group_line', 'googlemeet', $name)]);
    }

    /**
     * Handle the write actions triggered from the activity view (logout / sync).
     *
     * Both actions need mod/googlemeet:editrecording, or the room of the user's own group
     * ({@see creator::holds_room()}); without either the call does nothing. They need a valid sesskey. Sync
     * also needs a POST, so a GET to ?sync=1 is ignored even with a valid sesskey; it queues a background
     * sync and redirects to the view. Logout stays reachable by GET (sesskey protected) for the OAuth
     * account link and does not redirect: the page keeps rendering.
     *
     * @param object $googlemeet the googlemeet instance record
     * @param object $cm the course module record
     * @param object $course the course record
     * @return void
     */
    public static function handle_view_actions($googlemeet, $cm, $course) {
        $context = context_module::instance($cm->id);

        $userid = (int)$GLOBALS['USER']->id;
        if (!has_capability('mod/googlemeet:editrecording', $context) && !creator::holds_room($googlemeet, $context, $userid)) {
            return;
        }

        $client = new client();

        $logout = optional_param('logout', 0, PARAM_BOOL);
        if ($logout && confirm_sesskey()) {
            $client->logout();
        }

        $sync = optional_param('sync', 0, PARAM_BOOL);
        // Sync is a write: POST only, on top of the sesskey check.
        if ($sync && confirm_sesskey() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            // The queued task syncs as this user: fail now, not in cron.
            sync_manager::require_can_request($googlemeet, $context);
            // No-JS fallback of the async button. Only queue the background sync (the page polls its
            // status when JS is on); never run Google calls inside the request.
            $redirecturl = new moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id]);
            $queued = sync_manager::request($googlemeet, $userid);
            redirect(
                $redirecturl,
                get_string($queued ? 'sync_status_queued' : 'sync_already_running', 'googlemeet'),
                null,
                \core\output\notification::NOTIFY_INFO
            );
        }
    }

    /**
     * Handle the button that creates the room of an activity ({@see room_creation}).
     *
     * @param object $googlemeet the googlemeet instance record
     * @param object $cm the course module record
     * @param client|null $client Google client of the current user, made here by default
     * @return void
     */
    public static function handle_room_action($googlemeet, $cm, ?client $client = null) {
        if (!optional_param('createroom', 0, PARAM_BOOL)) {
            return;
        }
        require_sesskey();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new moodle_exception('invalidrequest', 'error');
        }
        $result = room_creation::REFUSED;
        if (room_creation::may_create($googlemeet, context_module::instance($cm->id))) {
            $client = $client ?? new client();
            // The session stays open while Google answers: a login Google refuses is forgotten in it.
            $result = room_creation::create((int)$googlemeet->id, $client);
            if ($result === room_creation::LOGIN && $client->check_login()) {
                $client->forget_login();
            }
        }
        $url = new moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id, 'room' => $result]);
        if ($result !== room_creation::CREATED) {
            $url->set_anchor('googlemeet-room-notice');
        }
        redirect($url);
    }

    /**
     * Handle the user's recording notification subscription toggle.
     *
     * @param object $googlemeet the googlemeet instance record
     * @param object $cm the course module record
     * @return void
     */
    public static function handle_subscription_action($googlemeet, $cm) {
        global $DB, $USER;

        $subscribe = optional_param('subscribe', -1, PARAM_INT);
        if ($subscribe === -1) {
            return;
        }

        $context = context_module::instance($cm->id);
        require_capability('mod/googlemeet:subscriberecordings', $context);
        require_sesskey();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new moodle_exception('invalidrequest', 'error');
        }

        if ($subscribe) {
            if (!$DB->record_exists('googlemeet_recording_subs', ['googlemeetid' => $googlemeet->id, 'userid' => $USER->id])) {
                self::add_subscription((int)$googlemeet->id, (int)$USER->id);
            }
        } else {
            $DB->delete_records('googlemeet_recording_subs', ['googlemeetid' => $googlemeet->id, 'userid' => $USER->id]);
        }

        redirect(new moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id]));
    }

    /**
     * Subscribe a user to the new-recording notifications of an activity.
     *
     * Two clicks sent at once both find no row and both come here; the unique index refuses the second insert, which
     * is then nothing to report.
     *
     * @param int $googlemeetid Activity instance id.
     * @param int $userid User id.
     * @return void
     * @throws \dml_exception When the row could not be written for another reason.
     */
    public static function add_subscription(int $googlemeetid, int $userid): void {
        global $DB;

        $record = new stdClass();
        $record->googlemeetid = $googlemeetid;
        $record->userid = $userid;
        $record->timecreated = time();
        try {
            $DB->insert_record('googlemeet_recording_subs', $record);
        } catch (\dml_write_exception $e) {
            if (!$DB->record_exists('googlemeet_recording_subs', ['googlemeetid' => $googlemeetid, 'userid' => $userid])) {
                throw $e;
            }
        }
    }
}
