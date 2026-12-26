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
 * Google Meet task - Auto-sync recordings N hours after a session ends, with retries.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_googlemeet\task;

defined('MOODLE_INTERNAL') || die();

use mod_googlemeet\client;
use mod_googlemeet\helper;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\log_text;
use mod_googlemeet\local\organiser_exception;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\schedule;
use mod_googlemeet\local\sync_log;

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');

/**
 * For each googlemeet activity that has autosynchours > 0, find events that are due for
 * an auto-sync attempt (either the first attempt or a scheduled retry), then run
 * the Drive sync impersonating the activity creator via their stored refresh token.
 *
 * Retry policy is controlled by site config:
 *   - googlemeet/maxsyncattempts (int, default 3, min 1)
 *   - googlemeet/syncretryinterval (int seconds, default 10800, min 60)
 *
 * Per-attempt outcome is decided per session by classify_outcome(): 'success', 'pending', 'retry',
 * 'permanent' or 'infra_failure'. Attempts bound only the runs that could have found the recording; a
 * Google outage or a lost link is waited for until the session is too old (MAX_SESSION_AGE).
 */
class process_autosync extends \core\task\scheduled_task {
    /**
     * @var int Seconds after a session ends during which a recording Meet has not saved to Drive yet keeps the
     *     session open without spending an attempt; later it is an ordinary retry, so a recording stuck in
     *     ENDED cannot keep a session open for ever.
     */
    public const PENDING_GRACE = DAYSECS;

    /**
     * @var int Seconds after a session became due during which auto-sync tries it. An older one is closed unseen:
     *     switching auto-sync on must not go through every past session, and an outage cannot keep one open for ever.
     */
    public const MAX_SESSION_AGE = 14 * DAYSECS;

    /** @var string Problem: the organiser's Google link is missing or no longer works. */
    private const PROBLEM_NOTLINKED = 'notlinked';

    /** @var string Problem: Google kept failing. */
    private const PROBLEM_OUTAGE = 'outage';

    /** @var string Start of the sync log message of a run an organiser problem stopped. */
    private const LOG_PROBLEM = 'organiser problem: ';

    /**
     * Name of the task, shown on the scheduled tasks page.
     *
     * @return string
     */
    public function get_name() {
        return get_string('process_autosync_task', 'mod_googlemeet');
    }

    /**
     * Execute the task.
     */
    public function execute() {
        // Guard against overlapping cron runs picking up the same pending events.
        // If another run already holds the lock, skip this tick rather than wait.
        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_googlemeet_autosync');
        $lock = $lockfactory->get_lock('process_autosync', 0);
        if (!$lock) {
            mtrace('mod_googlemeet autosync: another run holds the lock; skipping this tick.');
            return;
        }

        try {
            $this->run_due_events();
        } finally {
            $lock->release();
        }
    }

    /**
     * Find and process all events that are due for an auto-sync attempt.
     *
     * Split out from execute() so the cron lock acquired there always wraps the work
     * and is released in a finally block.
     */
    private function run_due_events(): void {
        global $DB;

        $now = time();
        $max = (int) get_config('googlemeet', 'maxsyncattempts');
        if ($max < 1) {
            $max = 1;
        }
        $interval = (int) get_config('googlemeet', 'syncretryinterval');
        if ($interval < 60) {
            $interval = 60;
        }

        // An event is open while autosynced = 0. Its first attempt waits autosynchours after the
        // session ends; later attempts wait for nextsyncattempt (0 = no cooldown). An activity still waiting for
        // its room and its organiser had no meeting to look for.
        $sql = "SELECT ge.id AS eventid,
                       ge.googlemeetid,
                       ge.eventdate,
                       ge.duration,
                       ge.syncattempts,
                       ge.nextsyncattempt,
                       ge.noticesent,
                       gm.autosynchours,
                       gm.creatoremail
                  FROM {googlemeet_events} ge
                  JOIN {googlemeet} gm ON gm.id = ge.googlemeetid
                 WHERE gm.autosynchours > 0
                   AND (gm.url <> '' OR gm.creatoremail <> '')
                   AND ge.autosynced = 0
                   AND ge.syncattempts < :maxattempts
                   AND ge.nextsyncattempt <= :nowcooldown
                   AND (
                        (ge.syncattempts = 0
                            AND (ge.eventdate + ge.duration + (gm.autosynchours * 3600)) <= :now1)
                     OR ge.syncattempts > 0
                   )
              ORDER BY ge.googlemeetid, ge.eventdate";

        $rows = $DB->get_records_sql($sql, [
            'maxattempts' => $max,
            'nowcooldown' => $now,
            'now1' => $now,
        ]);

        if (empty($rows)) {
            return;
        }

        $rows = $this->close_old_events($this->close_cancelled_events($rows, $now), $now);
        if (empty($rows)) {
            return;
        }

        // Group events by activity so we run syncrecordings() once per activity per task tick.
        $byactivity = [];
        foreach ($rows as $row) {
            $byactivity[$row->googlemeetid]['creatoremail'] = $row->creatoremail;
            $byactivity[$row->googlemeetid]['events'][] = $row;
        }

        foreach ($byactivity as $googlemeetid => $info) {
            $this->process_activity((int) $googlemeetid, $info['creatoremail'], $info['events'], $now, $max, $interval);
        }
    }

    /**
     * Close due events whose session date is now marked as cancelled.
     *
     * Cancelled sessions intentionally remain in googlemeet_events so the activity can show
     * them in its schedule, but auto-sync should not import accidental short recordings for them.
     *
     * @param \stdClass[] $rows Due event rows.
     * @param int $now Current timestamp.
     * @return \stdClass[] Due rows that still need Drive sync.
     */
    private function close_cancelled_events(array $rows, int $now): array {
        $cancelledbyactivity = [];
        $remaining = [];

        foreach ($rows as $row) {
            $googlemeetid = (int)$row->googlemeetid;
            if (!array_key_exists($googlemeetid, $cancelledbyactivity)) {
                $cancelledbyactivity[$googlemeetid] = schedule::get_cancelled($googlemeetid);
            }

            if (schedule::is_cancelled((int)$row->eventdate, $cancelledbyactivity[$googlemeetid]) !== false) {
                $this->close_event((int)$row->eventid, (int)$row->syncattempts + 1, $now);
                mtrace("mod_googlemeet autosync: event #{$row->eventid} is cancelled; closed without sync.");
                continue;
            }

            $remaining[] = $row;
        }

        return $remaining;
    }

    /**
     * Close due events too old to be tried: no attempt, and no notice to anybody.
     *
     * @param \stdClass[] $rows Due event rows.
     * @param int $now Current timestamp.
     * @return \stdClass[] Due rows that still need Drive sync.
     */
    private function close_old_events(array $rows, int $now): array {
        $remaining = [];
        foreach ($rows as $row) {
            if ($now <= self::last_try($row)) {
                $remaining[] = $row;
                continue;
            }
            $this->close_event((int)$row->eventid, (int)$row->syncattempts, $now);
            mtrace("mod_googlemeet autosync: event #{$row->eventid} is too old; closed without sync.");
        }
        return $remaining;
    }

    /**
     * Until when auto-sync tries a session, counted from its first due time so that no autosynchours is too long.
     *
     * @param \stdClass $row Due event row (eventdate, duration, autosynchours).
     * @return int
     */
    private static function last_try(\stdClass $row): int {
        return (int)$row->eventdate + (int)$row->duration + (int)$row->autosynchours * HOURSECS + self::MAX_SESSION_AGE;
    }

    /**
     * The Google client the sync runs with, built while the creator is impersonated.
     *
     * @return client
     */
    protected function make_client(): client {
        return new client();
    }

    /**
     * Sync one activity impersonating its creator, then resolve the outcome for each
     * due event of this activity (success or permanent: close; pending: keep open without spending
     * an attempt; retry: schedule, or close once maxsyncattempts is reached; infra_failure: keep
     * open, retry in 6 hours at least, or close once the session is too old).
     *
     * @param int $googlemeetid
     * @param string $creatoremail
     * @param \stdClass[] $events Due event rows for this activity
     * @param int $now
     * @param int $max Max attempts per event
     * @param int $interval Seconds between retries
     */
    private function process_activity(
        int $googlemeetid,
        string $creatoremail,
        array $events,
        int $now,
        int $max,
        int $interval
    ): void {
        global $DB;

        $googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid]);
        if (!$googlemeet) {
            // Activity gone; close all stale pointers immediately (no point retrying).
            foreach ($events as $ev) {
                $this->close_event((int) $ev->eventid, (int) $ev->syncattempts + 1, $now);
            }
            return;
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_googlemeet');
        $lock = $lockfactory->get_lock('sync_' . $googlemeetid, 5);
        if (!$lock) {
            mtrace("mod_googlemeet autosync: activity #{$googlemeetid} is already syncing; skipping this tick.");
            return;
        }

        try {
            mtrace("mod_googlemeet autosync: activity #{$googlemeetid} (" . log_text::one_line($googlemeet->name) . ") "
                . count($events) . " event(s) due.");

            // Inputs for classify_outcome(). An organiser problem is permanent until somebody acts; a missing
            // or refused Google link is not, core drops the link on any failed exchange, an outage included.
            $loggedin = false;
            $exception = null;
            $stats = null;

            // The recorded creator, or the single active owner of the e-mail while none is recorded.
            $creator = creator::resolve($googlemeet);
            // What Moodle alone can tell comes first: nothing is asked of Google for an organiser who may not sync.
            $problem = creator::problem($googlemeet, $creator);
            if ($problem !== '') {
                mtrace("  organiser problem: {$problem}.");
            } else {
                // Impersonate so core\oauth2\client resolves the refresh token for this user; the
                // impersonation helper also isolates the OAuth token kept in the shared cron $SESSION.
                $impersonation = \mod_googlemeet\local\impersonation::begin($creator);

                try {
                    $client = $this->make_client();
                    $hadtoken = $DB->record_exists('oauth2_refresh_token', [
                        'userid' => $creator->id,
                        'issuerid' => (int)get_config('googlemeet', 'issuerid'),
                    ]);
                    if (!$client->enabled || !$client->check_login()) {
                        mtrace("  creator {$creator->username} is not logged-in to Google "
                            . "(token missing/revoked).");
                        if ($hadtoken) {
                            self::notify_auth_failure($creatoremail, 'oauth_token_expired');
                        }
                    } else {
                        $loggedin = true;
                        $stats = $client->syncrecordings($googlemeet, true);
                        if (is_array($stats)) {
                            mtrace("  sync ran: inserted={$stats['inserted']} "
                                . "updated={$stats['updated']} "
                                . "trashed={$stats['trashed']} restored={$stats['restored']} "
                                . "found={$stats['found']}.");
                        }
                    }
                } catch (organiser_exception $e) {
                    $problem = $e->problem;
                    mtrace("  organiser problem: {$problem}.");
                } catch (\Throwable $e) {
                    $exception = $e;
                    mtrace("  sync threw: " . log_text::one_line($e->getMessage()));
                    if ($e instanceof \moodle_exception && $e->errorcode === 'servicenotenabled') {
                        self::notify_auth_failure($creatoremail, 'drive_api_disabled');
                    }
                } finally {
                    \mod_googlemeet\local\impersonation::end($impersonation);
                }
            }

            // Google out of reach: this run says nothing about whether the recordings exist.
            $unreachable = '';
            if ($problem === '' && $exception === null && !$loggedin) {
                $unreachable = self::PROBLEM_NOTLINKED;
            } else if (($exception !== null && helper::is_infrastructure_error($exception)) || !empty($stats['meetoutage'])) {
                $unreachable = self::PROBLEM_OUTAGE;
            }

            // Resolve the outcome of each due event on what is stored for that session, not on what
            // this run inserted: a recording of another session closes nothing here.
            $recorded = self::sessions_with_class_recording($googlemeetid, array_map('intval', array_column($events, 'eventid')));
            $pending = is_array($stats) ? array_flip(array_map('intval', (array)($stats['pending'] ?? []))) : [];
            // The counters feed log_activity_outcome().
            $counts = ['success' => 0, 'permanent' => 0, 'infra_failure' => 0, 'pending' => 0, 'retry' => 0, 'exhausted' => 0];
            // One notice names an organiser problem for all the sessions of the run, unless the last run did.
            $toldproblem = $problem !== '' && self::last_problem($googlemeetid) === $problem;
            foreach (array_reverse($events) as $ev) {
                $newattempts = (int) $ev->syncattempts + 1;
                $sessionend = (int)$ev->eventdate + (int)$ev->duration;
                $outcome = $this->classify_outcome(
                    $problem !== '',
                    $unreachable !== '',
                    isset($recorded[(int)$ev->eventid]),
                    isset($pending[(int)$ev->eventid]) && $now <= $sessionend + self::PENDING_GRACE
                );

                if ($outcome === 'success' || $outcome === 'permanent') {
                    $counts[$outcome]++;
                    $this->close_event((int) $ev->eventid, $newattempts, $now);
                    mtrace("  event #{$ev->eventid}: closed (outcome={$outcome}, attempts={$newattempts}).");
                    if ($outcome === 'permanent' && !$toldproblem) {
                        $toldproblem = true;
                        self::announce($googlemeet, $ev, $newattempts, $problem, $now);
                    }
                    continue;
                }

                if ($outcome === 'infra_failure') {
                    $counts['infra_failure']++;
                    $next = $now + max($interval, 6 * 3600);
                    if ($next > self::last_try($ev)) {
                        // The next run would find it too old: it is closed here, where the reason is known.
                        $this->close_event((int)$ev->eventid, (int)$ev->syncattempts, $now);
                        mtrace("  event #{$ev->eventid}: infra failure for too long; giving up.");
                        self::announce($googlemeet, $ev, (int)$ev->syncattempts, $unreachable, $now);
                        continue;
                    }
                    $DB->execute(
                        "UPDATE {googlemeet_events}
                            SET nextsyncattempt = :next
                          WHERE id = :id",
                        ['next' => $next, 'id' => $ev->eventid]
                    );
                    mtrace("  event #{$ev->eventid}: infra failure; kept OPEN, retry at "
                        . userdate($next) . ".");
                    continue;
                }

                if ($outcome === 'pending') {
                    // Meet holds a recording of this session that Drive does not have yet: wait for it
                    // without spending an attempt.
                    $counts['pending']++;
                    $next = $now + $interval;
                    $DB->execute(
                        "UPDATE {googlemeet_events}
                            SET nextsyncattempt = :next
                          WHERE id = :id",
                        ['next' => $next, 'id' => $ev->eventid]
                    );
                    mtrace("  event #{$ev->eventid}: Meet recording not in Drive yet; kept OPEN, retry at "
                        . userdate($next) . ".");
                    continue;
                }

                // The remaining outcome is 'retry'.
                if ($newattempts >= $max) {
                    $counts['exhausted']++;
                    $this->close_event((int) $ev->eventid, $newattempts, $now);
                    mtrace("  event #{$ev->eventid}: max attempts reached ({$newattempts}/{$max}); giving up.");
                    self::announce($googlemeet, $ev, $newattempts, '', $now);
                    continue;
                }

                $counts['retry']++;
                $next = $now + $interval;
                $DB->execute(
                    "UPDATE {googlemeet_events}
                        SET syncattempts = :attempts,
                            nextsyncattempt = :next
                      WHERE id = :id",
                    ['attempts' => $newattempts, 'next' => $next, 'id' => $ev->eventid]
                );
                mtrace("  event #{$ev->eventid}: scheduled retry #{$newattempts} at "
                    . userdate($next) . ".");
            }

            self::log_activity_outcome($googlemeetid, $counts, $stats, $exception, $problem, $unreachable);
        } finally {
            $lock->release();
        }
    }

    /**
     * Decide what to do with one session after a sync attempt.
     *
     * Policy: retry recoverable content-timing failures until maxsyncattempts is exhausted,
     * close without further retries on success or a permanent identity error, and keep
     * infrastructure failures and recordings Google is still saving open without consuming attempts.
     *   - pending       → the Meet meeting record holds a recording of this session that Drive does
     *                     not have yet (within PENDING_GRACE of the session end); retry later without
     *                     consuming an attempt. It comes before success: the one stored may be a first,
     *                     short part of the class.
     *   - success       → an active class recording of this session is stored (whichever run
     *                     stored it); the event is done.
     *   - permanent     → an organiser problem ({@see creator::problem()}, or another Google account)
     *                     that retrying cannot fix, so stop.
     *   - infra_failure → Google out of reach, or the organiser's link missing or refused; keep the event
     *                     open and retry later without consuming its bounded attempts.
     *   - retry         → anything else: no recording of this session yet (Google may still be
     *                     processing it), or the sync threw a non-infrastructure error. The attempt cap
     *                     in process_activity() bounds these retries.
     *
     * @param bool $problem True when an organiser problem kept the sync from running.
     * @param bool $unreachable True when Google could not be asked, or answered with a failure of its own.
     * @param bool $recorded True when an active class recording with sessionid = this session is stored.
     * @param bool $pending True when the sync reported this session pending and the grace has not run out.
     * @return string One of 'success', 'permanent', 'infra_failure', 'pending', 'retry'.
     */
    private function classify_outcome(
        bool $problem,
        bool $unreachable,
        bool $recorded,
        bool $pending
    ): string {
        if ($pending) {
            return 'pending';
        }
        if ($recorded) {
            return 'success';
        }
        if ($problem) {
            return 'permanent';
        }
        return $unreachable ? 'infra_failure' : 'retry';
    }

    /**
     * The sessions among $eventids that have an active class recording assigned to them.
     *
     * Another video of the meeting (a test before the class, a clip) says nothing about the class recording.
     *
     * @param int $googlemeetid Activity id.
     * @param int[] $eventids googlemeet_events ids.
     * @return array Event id => true.
     */
    private static function sessions_with_class_recording(int $googlemeetid, array $eventids): array {
        global $DB;

        if (!$eventids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($eventids, SQL_PARAMS_NAMED);
        $params['googlemeetid'] = $googlemeetid;
        $params['deleted'] = 0;
        $params['placement'] = recording_locator::PLACEMENT_MAIN;
        $ids = $DB->get_fieldset_select(
            'googlemeet_recordings',
            'DISTINCT sessionid',
            "googlemeetid = :googlemeetid AND deleted = :deleted AND placement = :placement AND sessionid $insql",
            $params
        );
        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Close an event: bump syncattempts and set autosynced = $now (no further retries).
     *
     * @param int $eventid
     * @param int $newattempts
     * @param int $now
     */
    private function close_event(int $eventid, int $newattempts, int $now): void {
        global $DB;
        $DB->execute(
            "UPDATE {googlemeet_events}
                SET autosynced = :now,
                    syncattempts = :attempts
              WHERE id = :id",
            ['now' => $now, 'attempts' => $newattempts, 'id' => $eventid]
        );
    }

    /**
     * Tell the teachers once that a session has no recording, or why it could not be looked for.
     *
     * A manual sync can reopen a session already told about; a session moved to a later date is another one.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $event Due event row.
     * @param int $attempts Attempts made.
     * @param string $problem Why the sync could not look, '' when it looked and found nothing.
     * @param int $now Current timestamp.
     * @return void
     */
    private static function announce(\stdClass $googlemeet, \stdClass $event, int $attempts, string $problem, int $now): void {
        global $DB;

        if ((int)$event->noticesent > (int)$event->eventdate) {
            mtrace("  event #{$event->eventid}: the teachers were told before.");
            return;
        }
        $DB->set_field('googlemeet_events', 'noticesent', $now, ['id' => $event->eventid]);
        try {
            $alerted = self::notify_no_recording($googlemeet, $event, $attempts, $problem);
            mtrace("  event #{$event->eventid}: no-recording alert sent to {$alerted} user(s).");
        } catch (\Throwable $e) {
            // A failed alert must not stop the run or the sync log of this activity.
            mtrace("  event #{$event->eventid}: no-recording alert failed: " . log_text::one_line($e->getMessage()));
        }
    }

    /**
     * The organiser problem that stopped the previous automatic run of an activity.
     *
     * @param int $googlemeetid Activity id.
     * @return string '' when that run had none.
     */
    private static function last_problem(int $googlemeetid): string {
        $message = (string)(sync_log::latest($googlemeetid, sync_log::KIND_AUTO)->message ?? '');
        return str_starts_with($message, self::LOG_PROBLEM) ? substr($message, strlen(self::LOG_PROBLEM)) : '';
    }

    /**
     * What a problem is, for the teachers.
     *
     * @param string $problem A creator::PROBLEM_* or self::PROBLEM_* reason.
     * @return string
     */
    private static function problem_text(string $problem): string {
        return match ($problem) {
            creator::PROBLEM_NONE => get_string('syncproblem_noorganiser', 'googlemeet'),
            creator::PROBLEM_GONE => get_string('syncproblem_gone', 'googlemeet'),
            creator::PROBLEM_LEFT => get_string('syncproblem_left', 'googlemeet'),
            creator::PROBLEM_GROUP => get_string('syncproblem_group', 'googlemeet'),
            creator::PROBLEM_CAPABILITY => get_string('syncproblem_nocapability', 'googlemeet'),
            creator::PROBLEM_ACCOUNT => get_string('syncproblem_otheraccount', 'googlemeet'),
            self::PROBLEM_NOTLINKED => get_string('syncproblem_notlinked', 'googlemeet'),
            default => get_string('syncproblem_outage', 'googlemeet'),
        };
    }

    /**
     * Alert the activity's teachers that auto-sync gave up on a session without a recording.
     *
     * Recipients are the users enrolled (active) in the course who can sync recordings
     * (mod/googlemeet:syncgoogledrive, i.e. editing teachers) and may enter the activity, and its organiser while
     * they may organise it; site admins only when nobody qualifies. {@see self::announce()} sends it once per session.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $event Event row (eventid or id, eventdate).
     * @param int $attempts Attempts made.
     * @param string $problem Why the sync could not look, '' when it looked and found nothing.
     * @return int Number of recipients.
     */
    public static function notify_no_recording(
        \stdClass $googlemeet,
        \stdClass $event,
        int $attempts,
        string $problem = ''
    ): int {
        global $DB;

        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return 0;
        }
        $context = \context_module::instance($cm->id);
        $recipients = [];
        $groupid = group_fence::group_of($googlemeet);
        foreach (get_enrolled_users($context, 'mod/googlemeet:syncgoogledrive', 0, 'u.*', null, 0, 0, true) as $user) {
            if (empty($user->suspended) && empty($user->deleted) && group_fence::allows($groupid, $context, (int)$user->id)) {
                $recipients[$user->id] = $user;
            }
        }
        $organiser = creator::resolve($googlemeet);
        if ($organiser && creator::problem($googlemeet, $organiser) === '') {
            // Who holds the room of their group may have no other right to sync.
            $recipients[$organiser->id] ??= $organiser;
        }
        if (!$recipients) {
            $recipients = get_admins();
        }

        $course = $DB->get_record('course', ['id' => $cm->course], 'id, fullname', IGNORE_MISSING);
        $url = new \moodle_url('/mod/googlemeet/view.php', ['id' => $cm->id]);
        $isclosed = group_fence::is_closed($googlemeet);
        $sent = 0;
        foreach ($recipients as $user) {
            $previouslang = null;
            if (!empty($user->lang) && get_string_manager()->translation_exists($user->lang, false)) {
                $previouslang = force_current_language($user->lang);
            }
            try {
                $a = (object)[
                    'name' => format_string($googlemeet->name, true, ['context' => $context, 'escape' => false]),
                    'course' => $course ? format_string(
                        $course->fullname,
                        true,
                        ['context' => \context_course::instance($course->id), 'escape' => false]
                    ) : '',
                    'date' => \mod_googlemeet\local\recording_format::short_date(
                        (int)$event->eventdate,
                        'strftimedmyhm',
                        $user->timezone ?? 99
                    ),
                    'attempts' => $attempts,
                    'problem' => match (true) {
                        $problem === '' => '',
                        $problem === creator::PROBLEM_GROUP && $isclosed => get_string('group_closed', 'googlemeet'),
                        default => self::problem_text($problem),
                    },
                    'url' => $url->out(false),
                ];
                $subject = $problem !== '' ? get_string('autosyncproblem_subject', 'googlemeet', $a)
                    : get_string('autosyncfailed_subject', 'googlemeet', $a);
                $message = new \core\message\message();
                $message->component = 'mod_googlemeet';
                $message->name = 'autosyncfailed';
                $message->userfrom = \core_user::get_noreply_user();
                $message->userto = $user;
                $message->subject = $subject;
                $message->fullmessage = $problem !== '' ? get_string('autosyncproblem_body', 'googlemeet', $a)
                    : get_string('autosyncfailed_body', 'googlemeet', $a);
                $message->fullmessageformat = FORMAT_PLAIN;
                $message->fullmessagehtml = text_to_html(s($message->fullmessage), false, false, true);
                $message->smallmessage = $subject;
                $message->notification = 1;
                $message->contexturl = $url->out(false);
                $message->contexturlname = $a->name;
                $message->courseid = $cm->course;
                $message->customdata = \mod_googlemeet\local\reminders::app_customdata(
                    (int)$cm->id,
                    (int)$cm->course,
                    $url
                );
                if (message_send($message) !== false) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                mtrace('  no-recording alert failed for user ' . $user->id . ': ' . log_text::one_line($e->getMessage()));
            } finally {
                if ($previouslang !== null) {
                    force_current_language($previouslang);
                }
            }
        }
        return $sent;
    }

    /**
     * Print a structured summary line and write a sync log row for one activity of this run.
     *
     * Status precedence: exhausted (gave up on a session) > error (a permanent or infra_failure
     * event) > retry (a retry or pending event) > success.
     *
     * @param int $googlemeetid
     * @param array $counts Outcome => number of events.
     * @param array|null $stats Sync counters when the sync ran.
     * @param \Throwable|null $exception
     * @param string $problem Organiser problem that kept the sync from running, '' for none.
     * @param string $unreachable Why Google could not be asked, '' when it was.
     * @return void
     */
    private static function log_activity_outcome(
        int $googlemeetid,
        array $counts,
        ?array $stats,
        ?\Throwable $exception,
        string $problem,
        string $unreachable
    ): void {
        if ($counts['exhausted'] > 0) {
            $status = sync_log::STATUS_EXHAUSTED;
        } else if ($counts['permanent'] > 0 || $counts['infra_failure'] > 0) {
            $status = sync_log::STATUS_ERROR;
        } else if ($counts['retry'] > 0 || $counts['pending'] > 0) {
            $status = sync_log::STATUS_RETRY;
        } else {
            $status = sync_log::STATUS_SUCCESS;
        }

        if ($exception !== null) {
            $reason = $exception->getMessage();
        } else if ($problem !== '') {
            $reason = self::LOG_PROBLEM . $problem;
        } else if ($unreachable === self::PROBLEM_NOTLINKED) {
            $reason = 'creator not linked to Google (token missing/revoked)';
        } else if ($status === sync_log::STATUS_SUCCESS) {
            $reason = '';
        } else if ($unreachable !== '') {
            $reason = 'Google Meet did not answer';
        } else if ($counts['pending'] > 0 && $counts['retry'] + $counts['exhausted'] === 0) {
            $reason = 'Meet recording not saved to Drive yet';
        } else {
            $reason = 'no recording of the session found yet';
        }

        $parts = [];
        foreach ($counts as $outcome => $n) {
            $parts[] = "{$outcome}={$n}";
        }
        $line = "mod_googlemeet autosync: activity={$googlemeetid} result={$status} " . implode(' ', $parts);
        if (is_array($stats)) {
            $line .= " found=" . (int)($stats['found'] ?? 0) . " inserted=" . (int)($stats['inserted'] ?? 0);
        }
        if ($reason !== '') {
            $line .= ' detail="' . str_replace('"', "'", log_text::one_line($reason)) . '"';
        }
        mtrace($line);

        try {
            $logid = sync_log::start($googlemeetid, sync_log::KIND_AUTO, sync_log::STATUS_RUNNING);
            sync_log::finish($logid, $status, ($stats ?? []) + ['events' => $counts], $reason);
        } catch (\Throwable $e) {
            // Logging must never break the autosync itself.
            mtrace("mod_googlemeet autosync: could not write the sync log: " . log_text::one_line($e->getMessage()));
        }
    }

    /**
     * Notify support that autosync is blocked by an auth/API infrastructure issue.
     *
     * Throttled site-wide through the googlemeet/lastauthalert config: at most one email a day,
     * whichever account or reason triggers it.
     *
     * @param string $creatoremail Google/Moodle account affected.
     * @param string $reason Machine-readable reason: 'oauth_token_expired' or 'drive_api_disabled'.
     */
    private static function notify_auth_failure(string $creatoremail, string $reason): void {
        $now = time();
        $lastalert = (int)get_config('googlemeet', 'lastauthalert');
        if ($lastalert > 0 && ($now - $lastalert) < DAYSECS) {
            return;
        }

        $a = (object)[
            'reason' => $reason,
            'account' => $creatoremail,
            'action' => get_string($reason === 'drive_api_disabled'
                ? 'autosync_authalert_action_api' : 'autosync_authalert_action_token', 'googlemeet'),
        ];

        email_to_user(
            \core_user::get_support_user(),
            \core_user::get_noreply_user(),
            get_string('autosync_authalert_subject', 'googlemeet', $a),
            get_string('autosync_authalert_body', 'googlemeet', $a)
        );
        set_config('lastauthalert', $now, 'googlemeet');
    }
}
