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
use mod_googlemeet\output\group_change;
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
     * The group the activity is for, or that it is gone, with the way to the activities made with it.
     *
     * Who may add activities reads there how many groups have none, since nobody opens the page of the groups to look for it.
     *
     * @param object $googlemeet the googlemeet instance record
     * @param context_module $context its context
     * @return string HTML, '' when there is no group the viewer may know and no other activity to show them
     */
    public static function group_line($googlemeet, context_module $context): string {
        global $OUTPUT;

        $html = '';
        $name = group_fence::name($googlemeet, $context);
        $haspanel = group_set::may_open($context) && ($name !== '' || group_set::is_key($googlemeet->groupset));
        if ($name !== '' || $haspanel) {
            $members = $haspanel && group_set::may_add($googlemeet, $context) ? group_set::members($googlemeet) : [];
            $html = $OUTPUT->render_from_template('mod_googlemeet/group_line', [
                'text' => $name === '' ? '' : get_string('group_line', 'googlemeet', $name),
                'url' => $haspanel
                    ? (new moodle_url('/mod/googlemeet/groups.php', ['id' => $context->instanceid]))->out(false) : '',
                // One alone was not made for the groups.
                'missing' => count($members) > 1 ? count(group_set::missing($googlemeet, $members)) : 0,
            ]);
        }
        if (group_fence::is_closed($googlemeet)) {
            $html = $OUTPUT->notification(
                get_string('group_closed', 'googlemeet'),
                \core\output\notification::NOTIFY_WARNING
            ) . $html;
        }
        return $html;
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
        $result = room_creation::answer($googlemeet, context_module::instance($cm->id), $client);
        $url = new moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id, 'room' => $result]);
        if ($result !== room_creation::CREATED) {
            $url->set_anchor('googlemeet-room-notice');
        }
        redirect($url);
    }

    /**
     * Apply the change somebody sent from the page of the groups to the activities they ticked.
     *
     * @param object $googlemeet the googlemeet instance record the change is of
     * @param context_module $context its context
     * @param string $key the change
     * @return void
     */
    public static function handle_group_change_action($googlemeet, context_module $context, string $key): void {
        if (!optional_param('send', 0, PARAM_BOOL)) {
            return;
        }
        require_sesskey();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new moodle_exception('invalidrequest', 'error');
        }
        $seen = array_intersect_key(
            optional_param_array('seen', [], PARAM_ALPHANUM),
            array_filter(optional_param_array('apply', [], PARAM_BOOL))
        );
        if (!$seen) {
            redirect(
                group_change::url($context, $key),
                get_string('groupset_none', 'googlemeet'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        try {
            $results = group_changes::give($googlemeet, $key, $seen);
        } catch (moodle_exception $e) {
            // Nothing was changed.
            \core\notification::error($e->getMessage());
            redirect(group_change::url($context, $key));
        }
        group_change::tell($results);
        redirect(group_change::url($context));
    }

    /**
     * Handle the button that creates the room of one of the activities of a set ({@see \mod_googlemeet\output\group_panel}).
     *
     * @param object $googlemeet the activity whose page has the button
     * @param object $cm its course module record
     * @param client|null $client Google client of the current user, made here by default
     * @return void
     */
    public static function handle_set_room_action($googlemeet, $cm, ?client $client = null): void {
        if (!optional_param('createroom', 0, PARAM_BOOL)) {
            return;
        }
        require_sesskey();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new moodle_exception('invalidrequest', 'error');
        }
        $cmid = required_param('activity', PARAM_INT);
        $member = group_set::visible($googlemeet)[$cmid] ?? null;
        if (!$member) {
            throw new moodle_exception('invalidrequest', 'error');
        }
        redirect(new moodle_url('/mod/googlemeet/groups.php', [
            'id' => $cm->id,
            'activity' => $cmid,
            'room' => room_creation::answer($member, context_module::instance($cmid), $client),
        ], "googlemeet-group-$cmid"));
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
