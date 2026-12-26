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

use mod_googlemeet\client;
use mod_googlemeet\task\sync_recordings_task;
use stdClass;

/**
 * Manual "Sync with Google Drive" run in the background.
 *
 * The button only queues an adhoc task ({@see sync_recordings_task}, one per activity at a time) and
 * the page polls get_status() through a web service. The task runs the Drive sync as the teacher who
 * asked for it, under the per-activity lock `sync_<id>` shared with autosync and recording enrichment.
 * The task starts on the next cron run, so the UI may wait up to one cron interval.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_manager {
    /** @var int A queued/running row older than this no longer blocks a new request (lost task, dead cron). */
    public const STALE_SECONDS = 2 * HOURSECS;

    /** @var callable|null Test seam: fn(stdClass $googlemeet, stdClass $user): array stats. */
    private static $runner = null;

    /**
     * Override the Drive sync call (PHPUnit only).
     *
     * @param callable|null $runner fn(stdClass $googlemeet, stdClass $user): array, null restores the default.
     * @return void
     */
    public static function set_runner(?callable $runner): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('sync_manager::set_runner() is for unit tests only.');
        }
        self::$runner = $runner;
    }

    /**
     * The manual sync currently queued or running for an activity, if any.
     *
     * @param int $googlemeetid
     * @param int|null $now
     * @return stdClass|null sync_log row.
     */
    public static function get_active(int $googlemeetid, ?int $now = null): ?stdClass {
        $now = $now ?? time();
        $row = sync_log::latest($googlemeetid, sync_log::KIND_MANUAL);
        if (!$row || !in_array($row->status, [sync_log::STATUS_QUEUED, sync_log::STATUS_RUNNING], true)) {
            return null;
        }
        if ((int)$row->timequeued < $now - self::STALE_SECONDS) {
            return null;
        }
        return $row;
    }

    /**
     * Whether a user may ask for a manual sync and follow its status.
     *
     * The sync panel belongs to the recordings editing UI (mod/googlemeet:editrecording), and the task
     * runs recordings::sync_recordings() as this user ({@see creator::may_sync()}). Who holds the room of their
     * group edits no recording, and syncs.
     *
     * @param stdClass $googlemeet Activity record (id, groupid).
     * @param \context_module $context Module context.
     * @param int|null $userid User (defaults to the current user).
     * @return bool
     */
    public static function can_request(stdClass $googlemeet, \context_module $context, ?int $userid = null): bool {
        global $USER;
        $userid = $userid ?? (int)$USER->id;
        return creator::may_sync($googlemeet, $context, $userid)
            && (has_capability('mod/googlemeet:editrecording', $context, $userid)
                || creator::holds_room($googlemeet, $context, $userid));
    }

    /**
     * Throw unless the current user passes {@see self::can_request()}.
     *
     * @param stdClass $googlemeet Activity record (id, groupid).
     * @param \context_module $context Module context.
     * @return void
     * @throws \required_capability_exception
     */
    public static function require_can_request(stdClass $googlemeet, \context_module $context): void {
        global $USER;
        if (!self::can_request($googlemeet, $context)) {
            creator::require_may_sync($googlemeet, $context, (int)$USER->id);
            throw new \required_capability_exception($context, 'mod/googlemeet:editrecording', 'nopermissions', '');
        }
    }

    /**
     * Queue a manual sync unless one is already queued/running for this activity.
     *
     * The user must pass {@see creator::may_sync()}, which the task's Drive sync requires: checked here so the
     * request fails at once instead of a queued task failing later.
     *
     * @param stdClass $googlemeet Activity record.
     * @param int $userid Teacher whose Google token is used.
     * @return bool True when a new task was queued, false when one was already pending or the queue
     *     lock was not obtained within 5 seconds.
     * @throws \required_capability_exception When the user may not sync the activity.
     */
    public static function request(stdClass $googlemeet, int $userid): bool {
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        creator::require_may_sync($googlemeet, \context_module::instance($cm->id), $userid);

        // Serialise concurrent clicks (two tabs, double click) on the check-then-insert.
        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_googlemeet');
        $lock = $lockfactory->get_lock('syncqueue_' . $googlemeet->id, 5);
        if (!$lock) {
            return false;
        }
        try {
            $active = self::get_active((int)$googlemeet->id);
            if ($active) {
                return false;
            }
            $stale = sync_log::latest((int)$googlemeet->id, sync_log::KIND_MANUAL);
            if ($stale && in_array($stale->status, [sync_log::STATUS_QUEUED, sync_log::STATUS_RUNNING], true)) {
                sync_log::finish(
                    (int)$stale->id,
                    sync_log::STATUS_ERROR,
                    null,
                    get_string('sync_status_stale', 'googlemeet')
                );
            }

            $logid = sync_log::start((int)$googlemeet->id, sync_log::KIND_MANUAL, sync_log::STATUS_QUEUED);
            $task = new sync_recordings_task();
            $task->set_component('mod_googlemeet');
            $task->set_custom_data([
                'googlemeetid' => (int)$googlemeet->id,
                'userid' => $userid,
                'logid' => $logid,
            ]);
            \core\task\manager::queue_adhoc_task($task);
            \mod_googlemeet\event\sync_requested::create(['context' => \context_module::instance($cm->id)])->trigger();
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Run a queued manual sync (adhoc task body).
     *
     * @param int $googlemeetid
     * @param int $userid
     * @param int $logid
     * @return string Final status (success|error).
     * @throws \moodle_exception When another sync holds the activity lock (the task is retried).
     */
    public static function run(int $googlemeetid, int $userid, int $logid): string {
        global $DB;

        $googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid]);
        if (!$googlemeet) {
            mtrace("mod_googlemeet sync: activity={$googlemeetid} result=skipped detail=\"activity deleted\"");
            return sync_log::STATUS_ERROR;
        }
        if (!$logid || !$DB->record_exists(sync_log::TABLE, ['id' => $logid])) {
            $logid = sync_log::start($googlemeetid, sync_log::KIND_MANUAL, sync_log::STATUS_QUEUED);
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_googlemeet');
        $lock = $lockfactory->get_lock('sync_' . $googlemeetid, 5);
        if (!$lock) {
            // Autosync (or another manual run) is busy with this activity: let the task API retry us.
            mtrace("mod_googlemeet sync: activity={$googlemeetid} result=deferred detail=\"activity lock busy\"");
            throw new \moodle_exception('sync_already_running', 'googlemeet');
        }

        $start = microtime(true);
        sync_log::mark_running($logid);
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0]);
        $impersonation = null;
        $status = sync_log::STATUS_ERROR;
        $stats = null;
        // Exception text for the task log, which only administrators read.
        $detail = null;
        try {
            if (!$user) {
                throw new \moodle_exception('sync_status_nouser', 'googlemeet');
            }
            $impersonation = impersonation::begin($user);
            $stats = self::$runner !== null ? (self::$runner)($googlemeet, $user) : self::default_runner($googlemeet);
            $stats = is_array($stats) ? $stats : [];
            $status = sync_log::STATUS_SUCCESS;
            $message = self::build_message($stats);
        } catch (\Throwable $e) {
            $detail = $e->getMessage();
            $message = self::error_message($e);
        } finally {
            if ($impersonation !== null) {
                impersonation::end($impersonation);
            }
            $lock->release();
        }

        sync_log::finish($logid, $status, $stats, $message);
        $elapsed = round(microtime(true) - $start, 1);
        $counters = $stats ? ' ' . http_build_query($stats, '', ' ') : '';
        $logdetail = $status !== sync_log::STATUS_SUCCESS ? ' detail="' . log_text::one_line($detail ?? $message) . '"' : '';
        mtrace("mod_googlemeet sync: kind=manual activity={$googlemeetid} user={$userid} result={$status}"
            . "{$counters} seconds={$elapsed}" . $logdetail);
        return $status;
    }

    /**
     * The real Drive sync, as the already-impersonated teacher.
     *
     * @param stdClass $googlemeet
     * @return array Stats.
     */
    private static function default_runner(stdClass $googlemeet): array {
        $client = new client();
        if (!$client->enabled || !$client->check_login()) {
            throw new \moodle_exception('sync_status_notlinked', 'googlemeet');
        }
        // The sync lists the Drive of the linked account and trashes whatever is missing from it:
        // only the room organiser's account may run it (the button is hidden for others, this also
        // covers the web service and stale forms).
        $client->require_organiser($googlemeet);
        schedule::reset_exhausted_autosync_events((int)$googlemeet->id);
        return $client->syncrecordings($googlemeet, true, true) ?: [];
    }

    /**
     * Throw unless the linked Google account is the organiser's (creatoremail).
     *
     * @param string $linkedemail Email of the Google account linked by the requesting user.
     * @param string $creatoremail Organiser email of the activity.
     * @return void
     * @throws \moodle_exception isnotcreatoremail
     */
    public static function require_creator_account(string $linkedemail, string $creatoremail): void {
        $linked = \core_text::strtolower(trim($linkedemail));
        if ($creatoremail === '' || $linked !== \core_text::strtolower(trim($creatoremail))) {
            throw new \moodle_exception('isnotcreatoremail', 'googlemeet');
        }
    }

    /**
     * Text stored for a failed run, which get_status() returns to the teacher.
     *
     * The plugin's own errors carry a message written for the teacher. Anything else (a Google
     * error body, an HTML page, a database error) is replaced by a stable generic message and its
     * detail goes to the developer debugging output; the 'message' field is PARAM_TEXT, so tag-like
     * text there would also make the polling web service fail as a whole.
     *
     * @param \Throwable $e Exception of the run.
     * @return string
     */
    private static function error_message(\Throwable $e): string {
        $known = ['isnotcreatoremail', 'sync_status_notlinked', 'sync_status_nouser'];
        if ($e instanceof organiser_exception) {
            return $e->getMessage();
        }
        if ($e instanceof \moodle_exception && $e->module === 'googlemeet' && in_array($e->errorcode, $known, true)) {
            return $e->getMessage();
        }
        debugging('mod_googlemeet manual sync failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        return get_string('sync_status_failed', 'googlemeet');
    }

    /**
     * User-facing result text.
     *
     * A recording Google has not saved or finished yet is announced whatever else the sync did.
     *
     * @param array $stats Result of {@see client::syncrecordings()}.
     * @param bool $deferred Whether the texts and permissions of new or restored recordings are left to a
     *     background task, which the message then says.
     * @return string
     */
    public static function build_message(array $stats, bool $deferred = true): string {
        $pending = count($stats['pending'] ?? []) + (int)($stats['preparing'] ?? 0);
        $pendingtext = $pending > 0 ? get_string('sync_recordings_pending', 'googlemeet', $pending) : '';
        $parts = [];
        $map = ['inserted' => 'sync_new_recordings', 'updated' => 'sync_updated_recordings',
            'trashed' => 'sync_trashed_recordings', 'restored' => 'sync_restored_recordings'];
        foreach ($map as $key => $string) {
            if ((int)($stats[$key] ?? 0) > 0) {
                $parts[] = get_string($string, 'googlemeet', (int)$stats[$key]);
            }
        }
        if (!$parts) {
            $found = (int)($stats['found'] ?? 0);
            if ($found > 0) {
                $message = get_string('sync_no_changes', 'googlemeet', $found);
                return $pendingtext === '' ? $message : "{$message}. {$pendingtext}";
            }
            return $pendingtext === '' ? get_string('sync_no_recordings_found', 'googlemeet') : $pendingtext;
        }
        $message = implode('. ', $parts) . '.';
        if ($deferred && ((int)($stats['inserted'] ?? 0) > 0 || (int)($stats['restored'] ?? 0) > 0)) {
            $message .= ' ' . get_string('sync_enrichment_queued', 'googlemeet');
        }
        return $pendingtext === '' ? $message : "{$message} {$pendingtext}";
    }

    /**
     * Status for the polling UI / web service.
     *
     * A queued or running row older than STALE_SECONDS is reported as an error.
     *
     * @param stdClass $googlemeet Activity record.
     * @return array Shape of {@see \mod_googlemeet\external\get_sync_status::execute_returns()}.
     */
    public static function get_status(stdClass $googlemeet): array {
        global $DB;

        $row = sync_log::latest((int)$googlemeet->id, sync_log::KIND_MANUAL);
        $status = $row ? (string)$row->status : 'none';
        if (
            $row && in_array($status, [sync_log::STATUS_QUEUED, sync_log::STATUS_RUNNING], true)
                && !self::get_active((int)$googlemeet->id)
        ) {
            $status = sync_log::STATUS_ERROR;
            $row->message = get_string('sync_status_stale', 'googlemeet');
        }
        $stats = $row && $row->stats ? (json_decode($row->stats, true) ?: []) : [];

        switch ($status) {
            case sync_log::STATUS_QUEUED:
                $message = get_string('sync_status_queued', 'googlemeet');
                break;
            case sync_log::STATUS_RUNNING:
                $message = get_string('sync_status_running', 'googlemeet');
                break;
            case 'none':
                $message = '';
                break;
            default:
                // The 'message' return is PARAM_TEXT: a stored text with tags would fail the whole call.
                $message = clean_param((string)$row->message, PARAM_TEXT);
        }

        $lastsync = (int)$DB->get_field('googlemeet', 'lastsync', ['id' => $googlemeet->id]);
        return [
            'status' => $status,
            'active' => in_array($status, [sync_log::STATUS_QUEUED, sync_log::STATUS_RUNNING], true),
            'message' => $message,
            'timequeued' => $row ? (int)$row->timequeued : 0,
            'timefinished' => $row ? (int)$row->timefinished : 0,
            'lastsync' => $lastsync ? userdate($lastsync, get_string('timedate', 'googlemeet'))
                : get_string('never', 'googlemeet'),
            'haschanges' => ((int)($stats['inserted'] ?? 0) + (int)($stats['restored'] ?? 0)
                + (int)($stats['trashed'] ?? 0)) > 0,
        ];
    }
}
