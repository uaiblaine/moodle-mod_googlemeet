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

namespace mod_googlemeet\local\attendance;

use mod_googlemeet\local\creator;
use mod_googlemeet\local\google_accounts;
use mod_googlemeet\local\recording_format;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\schedule;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');

/**
 * Fetches, matches and stores real attendance of the live sessions.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class service {
    /** @var string Waiting for the first fetch. */
    public const STATUS_PENDING = 'pending';
    /** @var string Participants stored. */
    public const STATUS_DONE = 'done';

    /** @var string matchedby of a participant a teacher linked by hand. */
    public const MATCH_MANUAL = 'manual';

    /** @var string matchedby of a participant a teacher unlinked: stays unmatched on re-fetch. */
    public const MATCH_UNLINKED = 'unlinked';
    /** @var string Match method: the account that reads the meeting, its organiser's. */
    public const MATCH_ORGANISER = 'organiser';
    /** @var string Match method: a Google account the person proved to be theirs ({@see google_accounts}). */
    public const MATCH_ACCOUNT = 'account';
    /** @var string matchedby of the empty row an erased participant leaves ({@see privacy::delete()}); never listed or counted. */
    public const MATCH_ERASED = 'erased';
    /** @var string Google returned no conference for the session (yet). */
    public const STATUS_NODATA = 'nodata';
    /** @var string The organiser's token lacks the Meet scope: the teacher must link Google again. */
    public const STATUS_SCOPE = 'scope';
    /** @var string Any other failure. */
    public const STATUS_ERROR = 'error';

    /** @var int Attempts per session before giving up (the teacher can ask again). */
    public const MAX_ATTEMPTS = 4;
    /** @var int Seconds between attempts. */
    public const RETRY_INTERVAL = 2 * HOURSECS;
    /** @var int Seconds after the scheduled end before the first fetch. */
    public const FETCH_DELAY = 30 * MINSECS;
    /** @var int Sessions that ended earlier than this are not queued automatically. */
    public const LOOKBACK = 7 * DAYSECS;
    /** @var int Seconds after the start of a session from which Google, which keeps a meeting for 30 days, may lack one of it. */
    public const MEETINGS_KEPT = 29 * DAYSECS;
    /** @var int Default days the passes of each person are kept (googlemeet/attendancepassdays). */
    public const DEFAULT_PASS_DAYS = 180;
    /** @var string Message of a session read again when Google no longer has all of its meetings. */
    public const MESSAGE_KEPT = 'Google no longer has every meeting of this session: the attendance read before was kept.';
    /** @var int Seconds a write waits for the activity's lock, which is never held during a call to Google. */
    public const LOCK_TIMEOUT = 10;
    /** @var int Seconds two joins may overlap and still be one person whose connection dropped and came back. */
    protected const REJOIN_OVERLAP = MINSECS;

    /**
     * Run a write of an activity's attendance alone.
     *
     * One lock per activity covers every writer of its attendance and fetch state: linking, unlinking,
     * a new read asked by a teacher, the outcome of a read, course reset and erasure. Not reentrant.
     *
     * @param int $googlemeetid Activity id.
     * @param callable $write The write; decides from what it reads itself.
     * @return mixed What $write returns.
     * @throws \moodle_exception attendance_busy when the lock stays taken.
     */
    public static function with_lock(int $googlemeetid, callable $write) {
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_attendance')
            ->get_lock('activity_' . $googlemeetid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('attendance_busy', 'googlemeet');
        }
        try {
            return $write();
        } finally {
            $lock->release();
        }
    }

    /**
     * Create pending fetch rows for sessions of opted-in activities that ended recently.
     *
     * @param int $now Current time.
     * @return int Rows created.
     */
    public static function queue_due_sessions(int $now): int {
        global $DB;

        if (!scope::site_enabled()) {
            return 0;
        }
        $sql = "SELECT ge.id, ge.googlemeetid, ge.eventdate, ge.duration
                  FROM {googlemeet_events} ge
                  JOIN {googlemeet} gm ON gm.id = ge.googlemeetid
             LEFT JOIN {googlemeet_attendance_sync} s ON s.eventid = ge.id
                 WHERE gm.attendanceenabled = 1
                   AND gm.url <> ''
                   AND s.id IS NULL
                   AND ge.eventdate <= :startlatest
                   AND ge.eventdate + ge.duration <= :latest
                   AND ge.eventdate + ge.duration >= :earliest";
        // The plain eventdate bound is implied by the end bound (durations are never negative) and
        // lets the googlemeet_events eventdate index narrow the scan.
        $rows = $DB->get_records_sql($sql, [
            'startlatest' => $now - self::FETCH_DELAY,
            'latest' => $now - self::FETCH_DELAY,
            'earliest' => $now - self::LOOKBACK,
        ]);

        $bygooglemeet = [];
        foreach ($rows as $row) {
            $bygooglemeet[(int)$row->googlemeetid][] = $row;
        }
        $created = 0;
        foreach ($bygooglemeet as $gid => $due) {
            $cancelled = schedule::get_cancelled($gid);
            $due = array_filter($due, static fn($row) => schedule::is_cancelled((int)$row->eventdate, $cancelled) === false);
            if (!$due) {
                continue;
            }
            try {
                $created += self::with_lock($gid, static function () use ($DB, $gid, $due, $now): int {
                    $created = 0;
                    foreach ($due as $row) {
                        // A teacher may have asked for this session since the query above.
                        if ($DB->record_exists('googlemeet_attendance_sync', ['eventid' => $row->id])) {
                            continue;
                        }
                        $DB->insert_record('googlemeet_attendance_sync', (object)[
                            'googlemeetid' => $gid,
                            'eventid' => (int)$row->id,
                            'status' => self::STATUS_PENDING,
                            'attempts' => 0,
                            'nextattempt' => 0,
                            'timemodified' => $now,
                        ]);
                        $created++;
                    }
                    return $created;
                });
            } catch (\moodle_exception $e) {
                if ($e->errorcode !== 'attendance_busy') {
                    throw $e;
                }
                // Somebody is writing this activity's attendance: the next run queues its sessions.
                continue;
            }
        }
        return $created;
    }

    /**
     * Fetch rows due now, grouped by activity id.
     *
     * A session already read is due only when its row names a next attempt: it is read once more for the passes it
     * lacks ({@see self::complete()}).
     *
     * @param int $now Current time.
     * @return array googlemeetid => sync rows (with eventdate and duration).
     */
    public static function get_due(int $now): array {
        global $DB;

        $sql = "SELECT s.*, ge.eventdate, ge.duration
                  FROM {googlemeet_attendance_sync} s
                  JOIN {googlemeet_events} ge ON ge.id = s.eventid
                  JOIN {googlemeet} gm ON gm.id = s.googlemeetid
                 WHERE gm.attendanceenabled = 1
                   AND (s.status <> :done OR s.nextattempt > 0)
                   AND s.attempts < :max
                   AND s.nextattempt <= :now
              ORDER BY s.googlemeetid, ge.eventdate";
        $grouped = [];
        $params = ['done' => self::STATUS_DONE, 'max' => self::MAX_ATTEMPTS, 'now' => $now];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $grouped[(int)$row->googlemeetid][] = $row;
        }
        return $grouped;
    }

    /**
     * Fetch, match and store the attendance of one session, recording the outcome.
     *
     * Google is asked without the activity's lock; the answer is matched and stored under it, from the
     * decisions stored by then ({@see self::conclude()}).
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $sync Sync row joined with eventdate and duration.
     * @param source $source Attendance source.
     * @param int|null $now Current time.
     * @return string Resulting status.
     * @throws \moodle_exception attendance_busy: nothing was stored and the session is still due.
     */
    public static function process(\stdClass $googlemeet, \stdClass $sync, source $source, ?int $now = null): string {
        $now = $now ?? time();

        $meetingcode = \mod_googlemeet\client::extract_meeting_code((string)($googlemeet->url ?? ''));
        if ($meetingcode === null) {
            return self::conclude($googlemeet, $sync, self::STATUS_ERROR, 'No valid Meet room URL.', $now, null, true);
        }

        try {
            $start = (int)$sync->eventdate;
            [, $after] = recording_locator::windows($googlemeet);
            $end = $start + (int)$sync->duration;
            // From before the window: a conference still running from an earlier class may cover this one.
            $conferences = $source->list_conferences(
                $meetingcode,
                $start - conference_shares::CONFERENCE_MAX,
                $end + $after
            );
            $sessions = conference_shares::room_sessions($googlemeet, $meetingcode, (int)$sync->eventid, $start, $end);
            $shares = conference_shares::of($conferences, $sessions, (int)$sync->eventid, $now);
            if (!$shares) {
                return self::conclude($googlemeet, $sync, self::STATUS_NODATA, null, $now);
            }
            if (in_array(true, array_column($shares, 'open'), true) && (int)$sync->attempts + 1 < self::MAX_ATTEMPTS) {
                // The people in the room have not left: their minutes, and whether the conference goes on
                // over the next class, are known when it ends.
                return self::conclude($googlemeet, $sync, self::STATUS_PENDING, 'The meeting is still running.', $now);
            }
            $lists = [];
            foreach ($shares as $share) {
                $lists[] = conference_shares::clip($source->list_participants($share['name']), $share);
            }
            $participants = self::aggregate($lists, $now);
        } catch (scope_exception $e) {
            return self::conclude($googlemeet, $sync, self::STATUS_SCOPE, $e->debuginfo ?? $e->getMessage(), $now);
        } catch (\Throwable $e) {
            return self::conclude($googlemeet, $sync, self::STATUS_ERROR, $e->getMessage(), $now);
        }
        $read = ['conferences' => count($shares), 'participants' => $participants, 'account' => $source->account()];
        return self::conclude($googlemeet, $sync, self::STATUS_DONE, null, $now, $read);
    }

    /**
     * Record how an attempt ended and, when it read the session, store its participants.
     *
     * The state is read again under the lock. When it is no longer the one the attempt started from (a
     * new read was asked, the session was emptied by a reset or an erasure, the session or the opt-in
     * is gone) the attempt is dropped: it would undo what somebody did meanwhile. The counts change only with a
     * read: attendance stored before a failed one stays, and so do its counts. So it does before a read that no longer
     * finds every meeting of an old session ({@see self::lacks_meetings()}).
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $sync Sync row the attempt started from.
     * @param string $status Status of the attempt.
     * @param string|null $message Error message.
     * @param int $now Current time.
     * @param array|null $read What was read: 'conferences' (count), 'participants' ({@see self::aggregate()}) and
     *                         'account' ({@see source::account()}).
     * @param bool $final Do not retry.
     * @return string The status stored now.
     * @throws \moodle_exception attendance_busy: nothing was stored.
     */
    public static function conclude(
        \stdClass $googlemeet,
        \stdClass $sync,
        string $status,
        ?string $message,
        int $now,
        ?array $read = null,
        bool $final = false
    ): string {
        return self::with_lock((int)$googlemeet->id, static function () use (
            $googlemeet,
            $sync,
            $status,
            $message,
            $now,
            $read,
            $final
        ): string {
            global $DB;

            $current = $DB->get_record('googlemeet_attendance_sync', ['id' => $sync->id]);
            if (!$current) {
                return $status;
            }
            if ($current->status !== $sync->status || (int)$current->timemodified !== (int)$sync->timemodified) {
                return $current->status;
            }
            if (!$DB->get_field('googlemeet', 'attendanceenabled', ['id' => $googlemeet->id])) {
                return $current->status;
            }
            if ($current->status === self::STATUS_DONE) {
                return self::complete($googlemeet, $current, $read, $now);
            }
            if (
                in_array($status, [self::STATUS_DONE, self::STATUS_NODATA], true)
                    && self::lacks_meetings($sync, (int)$current->conferences, (int)($read['conferences'] ?? 0), $now)
            ) {
                $read = null;
                $status = self::STATUS_DONE;
                $message = self::MESSAGE_KEPT;
            }
            $counts = [];
            if ($read !== null) {
                try {
                    $participants = self::match($googlemeet, $read['participants'], null, $read['account']);
                    self::store($googlemeet, (int)$sync->eventid, $participants, $now);
                    $counts = ['conferences' => $read['conferences']];
                } catch (\Throwable $e) {
                    $status = self::STATUS_ERROR;
                    $message = $e->getMessage();
                }
            }
            $attempts = (int)$current->attempts + 1;
            $DB->update_record('googlemeet_attendance_sync', (object)($counts + [
                'id' => $current->id,
                'status' => $status,
                'attempts' => $final ? max($attempts, self::MAX_ATTEMPTS) : $attempts,
                'nextattempt' => $status === self::STATUS_DONE ? 0 : $now + self::RETRY_INTERVAL,
                'message' => $message === null ? null : \core_text::substr($message, 0, 1000),
                'timemodified' => self::later_than((int)$current->timemodified, $now),
            ]));
            return $status;
        });
    }

    /**
     * Whether a read of an old session found fewer meetings than the one its attendance comes from.
     *
     * Google deletes each meeting 30 days after it ended, so a session of two loses one before the other. Storing such
     * a read would delete whoever was only in the meeting that is gone. A session whose count is not known (restored
     * from a backup) is taken for one that lost some.
     *
     * @param \stdClass $sync Sync row joined with eventdate.
     * @param int $before Meetings of the read stored, 0 when not known.
     * @param int $found Meetings of this read.
     * @param int $now Current time.
     * @return bool False for a session with no attendance to lose.
     */
    private static function lacks_meetings(\stdClass $sync, int $before, int $found, int $now): bool {
        global $DB;

        if ($now < (int)$sync->eventdate + self::MEETINGS_KEPT || ($before > 0 && $found >= $before)) {
            return false;
        }
        return $DB->record_exists_select(
            'googlemeet_attendance',
            'eventid = :eventid AND matchedby <> :erased',
            ['eventid' => (int)$sync->eventid, 'erased' => self::MATCH_ERASED]
        );
    }

    /**
     * End an attempt to complete a session already read, under the activity's lock.
     *
     * Nobody asked for it, so it changes nothing anybody sees: the session stays read, whoever was matched stays
     * matched (a new match would lose who left the course since) and only what no read had kept is filled in.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $current The sync row stored.
     * @param array|null $read What was read ({@see self::conclude()}), null when it failed.
     * @param int $now Current time.
     * @return string {@see self::STATUS_DONE}
     */
    private static function complete(\stdClass $googlemeet, \stdClass $current, ?array $read, int $now): string {
        global $DB;

        $next = $now + self::RETRY_INTERVAL;
        if ($read !== null) {
            try {
                self::fill_passes($googlemeet, (int)$current->eventid, $read['participants']);
                $next = 0;
            } catch (\Throwable $e) {
                mtrace('mod_googlemeet attendance: session #' . (int)$current->eventid . ' was not completed: ' .
                    \mod_googlemeet\local\log_text::one_line($e->getMessage()));
            }
        }
        $DB->update_record('googlemeet_attendance_sync', (object)[
            'id' => $current->id,
            'attempts' => (int)$current->attempts + 1,
            'nextattempt' => $next,
            // Enough to tell the state changed; the page shows this time as the one of the last read.
            'timemodified' => (int)$current->timemodified + 1,
        ]);
        return self::STATUS_DONE;
    }

    /**
     * Fill in the passes, and who ran the class, that the stored rows of a session lack.
     *
     * Only for a participant whose first join and last leave are the ones stored: otherwise the row and its passes
     * would tell two stories.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $eventid Session id.
     * @param array[] $participants Participants as {@see self::aggregate()} returns them.
     * @return void
     */
    private static function fill_passes(\stdClass $googlemeet, int $eventid, array $participants): void {
        global $DB;

        $rows = $DB->get_records('googlemeet_attendance', ['eventid' => $eventid], 'id');
        $same = static fn(array $p): string => self::person_key($p) . '|' . (int)$p['timejoined'] . '|' . (int)$p['timeleft'];
        $lacking = [];
        foreach ($rows as $row) {
            if ($row->spans === null) {
                $lacking[$same((array)$row)][] = (int)$row->id;
            }
        }
        $changes = [];
        foreach ($participants as $p) {
            $key = $same($p);
            if (!empty($lacking[$key])) {
                $changes[array_shift($lacking[$key])]['spans'] = passes::encode($p['intervals']);
            }
        }
        $ran = report::staff_of_rows($googlemeet, $rows);
        foreach ($rows as $row) {
            if ($row->userid && $row->isstaff === null) {
                $changes[(int)$row->id]['isstaff'] = (int)isset($ran[$row->userid]);
            }
        }
        foreach ($changes as $id => $change) {
            $DB->update_record('googlemeet_attendance', (object)(['id' => $id] + $change));
        }
    }

    /**
     * Days the passes of each person are kept (0 = always).
     *
     * @return int
     */
    public static function pass_days(): int {
        $value = get_config('googlemeet', 'attendancepassdays');
        return is_number($value) && (int)$value >= 0 ? (int)$value : self::DEFAULT_PASS_DAYS;
    }

    /**
     * Empty the passes older than the site keeps them; the first join, the last leave and the total stay.
     *
     * Their age is counted from the read, a time that nothing moves: a course reset moves the class and its times.
     *
     * An activity whose attendance somebody is writing waits for the next run.
     *
     * @param int $now Current time.
     * @return int Activities emptied.
     */
    public static function forget_passes(int $now): int {
        global $DB;

        $days = self::pass_days();
        if (!$days) {
            return 0;
        }
        $old = 'spans IS NOT NULL AND timecreated < :cutoff';
        $params = ['cutoff' => $now - $days * DAYSECS];
        $emptied = 0;
        foreach ($DB->get_fieldset_select('googlemeet_attendance', 'DISTINCT googlemeetid', $old, $params) as $googlemeetid) {
            try {
                self::with_lock((int)$googlemeetid, static fn() => $DB->set_field_select(
                    'googlemeet_attendance',
                    'spans',
                    null,
                    "googlemeetid = :googlemeetid AND $old",
                    ['googlemeetid' => (int)$googlemeetid] + $params
                ));
                $emptied++;
            } catch (\moodle_exception $e) {
                if ($e->errorcode !== 'attendance_busy') {
                    throw $e;
                }
            }
        }
        return $emptied;
    }

    /**
     * A change time that always differs from the one stored, since {@see self::conclude()} tells a
     * changed state by it: two changes can happen within one second.
     *
     * @param int $stored Time stored now.
     * @param int $now Current time.
     * @return int
     */
    private static function later_than(int $stored, int $now): int {
        return max($now, $stored + 1);
    }

    /**
     * Ask for a new fetch of a session on the next cron run (teacher action).
     *
     * @param int $googlemeetid Activity id.
     * @param int $eventid Session id.
     * @return void
     * @throws \moodle_exception attendance_busy.
     */
    public static function request_refetch(int $googlemeetid, int $eventid): void {
        self::with_lock($googlemeetid, static function () use ($googlemeetid, $eventid): void {
            self::requeue($googlemeetid, $eventid);
        });
    }

    /**
     * Queue a session for a read with all its attempts, under the activity's lock.
     *
     * @param int $googlemeetid Activity id.
     * @param int $eventid Session id.
     * @return void
     */
    private static function requeue(int $googlemeetid, int $eventid): void {
        global $DB;

        $row = $DB->get_record('googlemeet_attendance_sync', ['eventid' => $eventid, 'googlemeetid' => $googlemeetid]);
        if ($row) {
            $DB->update_record('googlemeet_attendance_sync', (object)[
                'id' => $row->id,
                'status' => self::STATUS_PENDING,
                'attempts' => 0,
                'nextattempt' => 0,
                'message' => null,
                'timemodified' => self::later_than((int)$row->timemodified, time()),
            ]);
            return;
        }
        if ($DB->record_exists('googlemeet_events', ['id' => $eventid, 'googlemeetid' => $googlemeetid])) {
            $DB->insert_record('googlemeet_attendance_sync', (object)[
                'googlemeetid' => $googlemeetid,
                'eventid' => $eventid,
                'status' => self::STATUS_PENDING,
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * Bring back the sessions of an activity that could not be read for lack of Google's permission,
     * now that its organiser linked Google again.
     *
     * Sessions that ended within {@see self::LOOKBACK} are read again. An older one is closed as an
     * error a teacher can still ask to read again: linking again is no longer what it needs.
     *
     * @param int $googlemeetid Activity id.
     * @param int $now Current time.
     * @return void
     * @throws \moodle_exception attendance_busy.
     */
    public static function retry_without_permission(int $googlemeetid, int $now): void {
        self::with_lock($googlemeetid, static function () use ($googlemeetid, $now): void {
            global $DB;

            $rows = $DB->get_records_sql(
                "SELECT s.id, s.eventid, s.timemodified, ge.eventdate, ge.duration
                   FROM {googlemeet_attendance_sync} s
              LEFT JOIN {googlemeet_events} ge ON ge.id = s.eventid
                  WHERE s.googlemeetid = :googlemeetid AND s.status = :scope",
                ['googlemeetid' => $googlemeetid, 'scope' => self::STATUS_SCOPE]
            );
            foreach ($rows as $row) {
                if ((int)$row->eventdate + (int)$row->duration >= $now - self::LOOKBACK) {
                    self::requeue($googlemeetid, (int)$row->eventid);
                    continue;
                }
                $DB->update_record('googlemeet_attendance_sync', (object)[
                    'id' => $row->id,
                    'status' => self::STATUS_ERROR,
                    'attempts' => self::MAX_ATTEMPTS,
                    'message' => 'Google was not linked with access to Meet when this session was due: read it again.',
                    'timemodified' => self::later_than((int)$row->timemodified, $now),
                ]);
            }
        });
    }

    /**
     * Store again the counts of an activity's sessions, from the attendance they hold now.
     *
     * Called under the activity's lock after every change of its attendance rows.
     *
     * @param int $googlemeetid Activity id.
     * @param int $eventid Only this session, 0 for all.
     * @return void
     */
    public static function recount(int $googlemeetid, int $eventid = 0): void {
        global $DB;

        $only = $eventid ? ['eventid' => $eventid] : [];
        $counts = $DB->get_records_sql(
            "SELECT a.eventid, COUNT(1) AS participants, SUM(CASE WHEN a.userid > 0 THEN 1 ELSE 0 END) AS matched
               FROM {googlemeet_attendance} a
              WHERE a.googlemeetid = :googlemeetid AND a.matchedby <> :erased" . ($eventid ? ' AND a.eventid = :eventid' : '') . "
           GROUP BY a.eventid",
            ['googlemeetid' => $googlemeetid, 'erased' => self::MATCH_ERASED] + $only
        );
        foreach ($DB->get_records('googlemeet_attendance_sync', ['googlemeetid' => $googlemeetid] + $only) as $sync) {
            $participants = (int)($counts[$sync->eventid]->participants ?? 0);
            $matched = (int)($counts[$sync->eventid]->matched ?? 0);
            if ((int)$sync->participants !== $participants || (int)$sync->matched !== $matched) {
                $DB->update_record('googlemeet_attendance_sync', (object)['id' => $sync->id, 'participants' => $participants,
                    'matched' => $matched]);
            }
        }
    }

    /**
     * Merge the participants of several conferences: one entry per person, sessions combined.
     *
     * A Google id is one person. Nothing but the name identifies an anonymous or phone participant, so
     * two with one name are one person who came back, unless both were in the room at the same time
     * or neither gave a name.
     *
     * @param array[] $lists Participant lists as returned by source::list_participants().
     * @param int $now Used as the end of sessions that are still open.
     * @return array[] Each: type, displayname, googleuserid, email, timejoined, timeleft, durationseconds, sessions
     *     and intervals ([[start, end], ...]).
     */
    public static function aggregate(array $lists, int $now): array {
        $people = [];
        foreach ($lists as $list) {
            foreach ($list as $p) {
                $type = (string)($p['type'] ?? 'signedin');
                $googleuserid = (string)($p['googleuserid'] ?? '');
                $displayname = trim((string)($p['displayname'] ?? ''));
                $intervals = [];
                foreach ((array)($p['sessions'] ?? []) as $session) {
                    $start = (int)($session[0] ?? 0);
                    $end = (int)($session[1] ?? 0);
                    if ($start <= 0) {
                        continue;
                    }
                    if ($end <= 0 || $end < $start) {
                        $end = max($start, $now);
                    }
                    $intervals[] = [$start, $end];
                }
                $name = self::normalise_name($displayname);
                $key = 'g:' . $googleuserid;
                if ($googleuserid === '') {
                    $key = $type . ':' . $name;
                    $twin = 0;
                    while (
                        isset($people[$key . ':' . $twin])
                            && ($name === '' || self::overlap($people[$key . ':' . $twin]['intervals'], $intervals))
                    ) {
                        $twin++;
                    }
                    $key .= ':' . $twin;
                }
                if (!isset($people[$key])) {
                    $people[$key] = [
                        'type' => $type,
                        'displayname' => $displayname,
                        'googleuserid' => $googleuserid,
                        'email' => (string)($p['email'] ?? ''),
                        'intervals' => [],
                    ];
                }
                $people[$key]['intervals'] = array_merge($people[$key]['intervals'], $intervals);
            }
        }

        $result = [];
        foreach ($people as $person) {
            $intervals = $person['intervals'];
            $person['sessions'] = count($intervals);
            $person['timejoined'] = 0;
            $person['timeleft'] = 0;
            $person['durationseconds'] = self::union_seconds($intervals);
            if ($intervals) {
                $person['timejoined'] = min(array_column($intervals, 0));
                $person['timeleft'] = max(array_column($intervals, 1));
            }
            $result[] = $person;
        }
        return $result;
    }

    /**
     * Whether two sets of intervals show two people in the room at once, not one who dropped and came back.
     *
     * @param array $a [[start, end], ...].
     * @param array $b [[start, end], ...].
     * @return bool
     */
    private static function overlap(array $a, array $b): bool {
        foreach ($a as [$start, $end]) {
            foreach ($b as [$otherstart, $otherend]) {
                if (min($end, $otherend) - max($start, $otherstart) > self::REJOIN_OVERLAP) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Seconds covered by a set of possibly overlapping intervals (two devices count once).
     *
     * @param array $intervals [[start, end], ...].
     * @return int
     */
    public static function union_seconds(array $intervals): int {
        usort($intervals, static fn($a, $b) => $a[0] <=> $b[0]);
        $total = 0;
        $curstart = null;
        $curend = null;
        foreach ($intervals as [$start, $end]) {
            if ($curstart === null) {
                [$curstart, $curend] = [$start, $end];
            } else if ($start <= $curend) {
                $curend = max($curend, $end);
            } else {
                $total += $curend - $curstart;
                [$curstart, $curend] = [$start, $end];
            }
        }
        if ($curstart !== null) {
            $total += $curend - $curstart;
        }
        return $total;
    }

    /**
     * Normalise a person name for matching: lower case, accents folded (those of {@see recording_format::fold()}
     * plus grave accents, ç and ï; others are kept), punctuation removed.
     *
     * @param string $name Name.
     * @return string
     */
    public static function normalise_name(string $name): string {
        $name = recording_format::fold($name);
        $name = strtr($name, ['à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'ç' => 'c', 'ï' => 'i']);
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * Users that can be matched: users enrolled in the course who can view the activity.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return \stdClass[] id => user (id, email, name fields).
     */
    public static function get_candidates(\stdClass $googlemeet): array {
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $fields = 'u.id, u.email, ' . implode(', ', array_map(
            static fn($f) => 'u.' . $f,
            \core_user\fields::get_name_fields()
        ));
        return get_enrolled_users($context, 'mod/googlemeet:view', 0, $fields, null, 0, 0, true);
    }

    /**
     * Users a participant can be: the candidates, and the organiser although they are not enrolled.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return \stdClass[] id => user, as {@see self::get_candidates()}.
     */
    public static function get_matchable(\stdClass $googlemeet): array {
        $organiser = creator::resolve($googlemeet);
        if (!$organiser) {
            return self::get_candidates($googlemeet);
        }
        $fields = array_flip(['id', 'email', ...\core_user\fields::get_name_fields()]);
        return self::get_candidates($googlemeet) + [(int)$organiser->id => (object)array_intersect_key((array)$organiser, $fields)];
    }

    /**
     * Assign a Moodle user to each participant: what a teacher decided about the Google account, then
     * the organiser by the account that read the meeting, then whoever proved the account is theirs, then the
     * e-mail, then a remembered e-mail match of the Google id, then the name.
     *
     * A teacher's latest decision about an account ({@see self::remembered_google_ids()}) is the end of
     * it, "not this student" and a link to somebody who left included: no other rule is asked. A name only
     * matches when exactly one candidate fits. {@see meet_api_source} returns no e-mail addresses; e-mail is
     * matched first for sources that provide it. The account that reads is the organiser's, which the task
     * checks before it asks: whoever joined with it is them, whatever they are called there and enrolled or not.
     * An account proved by somebody who does not take part here (a parent, somebody who left, another account of the
     * same person in Moodle) is left to the teacher.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param array[] $participants Aggregated participants.
     * @param \stdClass[]|null $candidates Users (defaults to get_matchable()).
     * @param string $account Google id of the account that read the meeting ({@see source::account()}).
     * @return array[] Participants with userid and matchedby.
     */
    public static function match(
        \stdClass $googlemeet,
        array $participants,
        ?array $candidates = null,
        string $account = ''
    ): array {
        $candidates = $candidates ?? self::get_matchable($googlemeet);
        $organiser = $account === '' ? null : creator::resolve($googlemeet);
        $owners = google_accounts::owners(array_column($participants, 'googleuserid'));
        $byemail = [];
        foreach ($candidates as $user) {
            if (!empty($user->email)) {
                $byemail[\core_text::strtolower(trim($user->email))] = (int)$user->id;
            }
        }
        $names = self::name_variants($candidates);

        $byid = self::remembered_google_ids($googlemeet, $participants, $candidates);
        $named = self::name_decisions($googlemeet, $participants);

        foreach ($participants as &$p) {
            $p['userid'] = 0;
            $p['matchedby'] = '';
            $remembered = $byid[(string)($p['googleuserid'] ?? '')] ?? null;
            if ($remembered && $remembered['decided']) {
                $p['userid'] = $remembered['userid'];
                $p['matchedby'] = $remembered['userid'] ? 'googleuser' : '';
                continue;
            }
            if ($organiser && (string)($p['googleuserid'] ?? '') === $account) {
                $p['userid'] = (int)$organiser->id;
                $p['matchedby'] = self::MATCH_ORGANISER;
                continue;
            }
            $owner = $owners[(string)($p['googleuserid'] ?? '')] ?? 0;
            if ($owner) {
                // Somebody else's account is not tried by its name: a namesake in the class would take the presence.
                $here = isset($candidates[$owner]);
                $p['userid'] = $here ? $owner : 0;
                $p['matchedby'] = $here ? self::MATCH_ACCOUNT : '';
                continue;
            }
            $email = \core_text::strtolower(trim((string)($p['email'] ?? '')));
            if ($email !== '' && isset($byemail[$email])) {
                $p['userid'] = $byemail[$email];
                $p['matchedby'] = 'email';
                continue;
            }
            if ($remembered && $remembered['userid']) {
                $p['userid'] = $remembered['userid'];
                $p['matchedby'] = 'googleuser';
                continue;
            }
            if ($p['type'] === 'phone') {
                continue;
            }
            $userid = self::match_name((string)$p['displayname'], $names);
            if ($userid && ($named[self::person_key($p)] ?? $userid) === $userid) {
                $p['userid'] = $userid;
                $p['matchedby'] = 'name';
            }
        }
        unset($p);
        return $participants;
    }

    /**
     * The user each signed-in participant's Google id was last tied to in this activity.
     *
     * The latest decision of a teacher on a Google id wins (a link or an unlink), read by its
     * timemodified, which {@see self::store()} keeps from the moment the decision was taken; an
     * e-mail match, whatever its time, is remembered only while no teacher decided. An unlink as the latest
     * decision ties the id to nobody, so undoing a pairing stops later fetches from matching it again; so
     * does a latest decision for a user who is no longer a candidate (an older decision is never revived).
     * Name matches are never remembered: a wrong guess must not become permanent. Only this activity's rows
     * count, as {@see self::link_manually()} keeps one student per Google id within the activity.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param array[] $participants Aggregated participants.
     * @param \stdClass[] $candidates id => user, as {@see self::get_candidates()}.
     * @return array[] Google id => ['userid' => int (0 for nobody), 'decided' => bool (by a teacher)].
     */
    protected static function remembered_google_ids(\stdClass $googlemeet, array $participants, array $candidates): array {
        global $DB;

        $googleids = array_values(array_unique(array_filter(array_column($participants, 'googleuserid'))));
        if (!$googleids || !$candidates) {
            return [];
        }
        [$gsql, $gparams] = $DB->get_in_or_equal($googleids, SQL_PARAMS_NAMED, 'g');
        [$msql, $mparams] = $DB->get_in_or_equal(
            [self::MATCH_MANUAL, self::MATCH_UNLINKED, 'email'],
            SQL_PARAMS_NAMED,
            'm'
        );
        $rows = $DB->get_records_sql(
            "SELECT a.id, a.googleuserid, a.userid, a.matchedby
               FROM {googlemeet_attendance} a
              WHERE a.googlemeetid = :googlemeetid AND a.googleuserid $gsql AND a.matchedby $msql
           ORDER BY CASE WHEN a.matchedby = 'email' THEN 1 ELSE 0 END, a.timemodified DESC, a.id DESC",
            $gparams + $mparams + ['googlemeetid' => (int)$googlemeet->id]
        );
        $decided = [];
        $byid = [];
        foreach ($rows as $row) {
            if (isset($decided[$row->googleuserid])) {
                continue;
            }
            $decided[$row->googleuserid] = true;
            $byid[$row->googleuserid] = [
                'userid' => isset($candidates[$row->userid]) ? (int)$row->userid : 0,
                'decided' => $row->matchedby !== 'email',
            ];
        }
        return $byid;
    }

    /**
     * Whom a teacher last said each name is, among the participants without a Google account.
     *
     * Nothing but the kind of participant and the name identifies them, so the decision is remembered for
     * both together in this activity ({@see self::person_key()}). It only stops a name match: a name said
     * to be nobody ("not this student") or somebody else (moved to another student) is left for the teacher
     * to pair, rather than a stranger counted as the student the name fits. It never makes a match, since a
     * name anybody can type is no proof that the next one is the same person. The latest decision wins, so
     * a link by hand to the student the name fits lifts an earlier refusal.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param array[] $participants Aggregated participants.
     * @return int[] Person key => user id, 0 for "not this student".
     */
    private static function name_decisions(\stdClass $googlemeet, array $participants): array {
        global $DB;

        if (!array_filter($participants, static fn(array $p): bool => ($p['googleuserid'] ?? '') === '')) {
            return [];
        }
        [$msql, $params] = $DB->get_in_or_equal([self::MATCH_MANUAL, self::MATCH_UNLINKED], SQL_PARAMS_NAMED);
        $rows = $DB->get_records_select(
            'googlemeet_attendance',
            "googlemeetid = :googlemeetid AND googleuserid IS NULL AND matchedby $msql",
            ['googlemeetid' => (int)$googlemeet->id] + $params,
            'timemodified, id',
            'id, googleuserid, participanttype, displayname, userid'
        );
        $named = [];
        foreach ($rows as $row) {
            $named[self::person_key((array)$row)] = (int)$row->userid;
        }
        return $named;
    }

    /**
     * The normalised names each candidate may be shown by in Meet.
     *
     * Meet shows the name of the Google account, or the one typed by somebody without an account: the
     * legal name, with or without the middle one, or the alternate name of the profile. People write those
     * additional names themselves, so one counts only when nobody's own "first last" begins with it: "Ana
     * Ruiz" stays Ana Ruiz Pérez's, and "João Pedro" could be any of the João Pedros. The alternate name
     * alone needs two words.
     *
     * @param \stdClass[] $candidates Users, as {@see self::get_candidates()}.
     * @return array[] userid => variants, "first last" leading, as {@see self::match_name()} reads them.
     */
    public static function name_variants(array $candidates): array {
        $people = [];
        $beginnings = [];
        foreach ($candidates as $user) {
            $person = [];
            foreach (['firstname', 'middlename', 'lastname', 'alternatename'] as $field) {
                $person[$field] = self::normalise_name((string)($user->$field ?? ''));
            }
            $people[(int)$user->id] = $person;
            $beginning = '';
            foreach (explode(' ', trim($person['firstname'] . ' ' . $person['lastname'])) as $word) {
                $beginning = trim($beginning . ' ' . $word);
                $beginnings[$beginning] = true;
            }
        }

        $names = [];
        foreach ($candidates as $user) {
            $userid = (int)$user->id;
            [
                'firstname' => $first,
                'middlename' => $middle,
                'lastname' => $last,
                'alternatename' => $alternate,
            ] = $people[$userid];
            $additional = [];
            if ($middle !== '') {
                $additional[] = trim($first . ' ' . $middle . ' ' . $last);
            }
            if ($alternate !== '' && $last !== '') {
                $additional[] = $alternate . ' ' . $last;
            }
            if (str_contains($alternate, ' ')) {
                $additional[] = $alternate;
            }
            $names[$userid] = array_unique(array_filter([
                trim($first . ' ' . $last),
                trim($last . ' ' . $first),
                self::normalise_name(fullname($user)),
                ...array_filter($additional, static fn(string $name): bool => !isset($beginnings[$name])),
            ])) + ['first' => $first];
        }
        return $names;
    }

    /**
     * Unique candidate whose name equals the display name, or whose "first name + surnames" starts
     * with it covering the whole first name and at least one surname ("Ana Ruiz" for Ana Ruiz Pérez,
     * never "María José" alone for María José Ruiz). 0 when none or ambiguous.
     *
     * @param string $displayname Meet display name.
     * @param array $names userid => normalised name variants (+ 'first' => normalised first name).
     * @return int
     */
    public static function match_name(string $displayname, array $names): int {
        $needle = self::normalise_name($displayname);
        if ($needle === '') {
            return 0;
        }
        $exact = [];
        $prefix = [];
        $words = count(explode(' ', $needle));
        foreach ($names as $userid => $variants) {
            $first = (string)($variants['first'] ?? '');
            unset($variants['first']);
            foreach ($variants as $variant) {
                if ($variant === $needle) {
                    $exact[$userid] = true;
                }
            }
            if ($first === '' || $words < 2) {
                continue;
            }
            $firstwords = count(explode(' ', $first));
            $firstlast = reset($variants);
            if (
                $words > $firstwords && str_starts_with($needle . ' ', $first . ' ')
                && str_starts_with($firstlast . ' ', $needle . ' ')
            ) {
                $prefix[$userid] = true;
            }
        }
        if (count($exact) === 1) {
            return (int)array_key_first($exact);
        }
        if (!$exact && count($prefix) === 1) {
            return (int)array_key_first($prefix);
        }
        return 0;
    }

    /**
     * Store the attendance of a session: one row per participant, over the rows it already had.
     *
     * Under the activity's lock. A teacher's decision from a previous fetch (manual link or unlink) wins
     * over automatic matching for the same person of this session ({@see self::person_key()}) and keeps
     * the time it was taken: that time orders the decisions {@see self::remembered_google_ids()}
     * follows, so a re-fetch of an older session never makes its decision the latest one. A person
     * already stored keeps their row, so that a page opened before the fetch still acts on it.
     *
     * A student who joined with two accounts has a row for each, which a teacher can undo one by one;
     * the time both were in the room is counted in the first only, so the rows add up to the time the
     * student was there. Each row keeps the passes of its own account ({@see passes}). An erased person
     * ({@see privacy::delete()}) is not stored again.
     *
     * Who ran the class is recorded with it, once: later nobody can tell a teacher who left or changed role from
     * a student.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $eventid Session id.
     * @param array[] $participants Matched participants.
     * @param int $now Current time.
     * @return void
     */
    public static function store(\stdClass $googlemeet, int $eventid, array $participants, int $now): void {
        global $DB;

        $erased = [];
        $olds = [];
        foreach ($DB->get_records('googlemeet_attendance', ['eventid' => $eventid], 'id') as $old) {
            if ($old->matchedby === self::MATCH_ERASED) {
                $erased[$old->googleuserid] = true;
            } else {
                $olds[self::person_key((array)$old)][] = $old;
            }
        }
        $namesakes = [];
        foreach ($participants as $i => $p) {
            $key = self::person_key($p);
            if (isset($erased[privacy::erased_id($key)])) {
                unset($participants[$i]);
                continue;
            }
            $namesakes[$key] = ($namesakes[$key] ?? 0) + 1;
        }

        $rows = [];
        foreach ($participants as $p) {
            $key = self::person_key($p);
            $old = self::take_stored($olds, $key, (int)$p['timejoined'], $namesakes[$key]);
            $row = (object)[
                'googlemeetid' => (int)$googlemeet->id,
                'eventid' => $eventid,
                'userid' => (int)($p['userid'] ?? 0),
                'email' => ($p['email'] ?? '') !== '' ? \core_text::substr((string)$p['email'], 0, 255) : null,
                'displayname' => \core_text::substr((string)$p['displayname'], 0, 255),
                'googleuserid' => ($p['googleuserid'] ?? '') !== '' ? \core_text::substr((string)$p['googleuserid'], 0, 100) : null,
                'participanttype' => (string)$p['type'],
                'matchedby' => (string)($p['matchedby'] ?? ''),
                'timejoined' => (int)$p['timejoined'],
                'timeleft' => (int)$p['timeleft'],
                'durationseconds' => (int)$p['durationseconds'],
                'sessions' => (int)$p['sessions'],
                'spans' => passes::encode($p['intervals'] ?? []),
                'isstaff' => null,
                'timecreated' => $now,
                'timemodified' => $now,
            ];
            $decided = false;
            if ($old) {
                $row->id = $old->id;
                $row->timecreated = $old->timecreated;
                $decided = in_array($old->matchedby, [self::MATCH_MANUAL, self::MATCH_UNLINKED], true);
                if ($decided) {
                    $row->userid = (int)$old->userid;
                    $row->matchedby = $old->matchedby;
                    $row->timemodified = $old->timemodified;
                }
                if ((int)$old->userid === $row->userid) {
                    $row->isstaff = $old->isstaff;
                }
            }
            $rows[] = ['row' => $row, 'intervals' => $p['intervals'] ?? [], 'rank' => $decided ? 0 : 1];
        }

        $ran = report::staff_of_rows($googlemeet, array_column($rows, 'row'));
        foreach ($rows as ['row' => $row]) {
            $row->isstaff ??= $row->userid ? (int)isset($ran[$row->userid]) : null;
        }

        // The account a teacher linked comes first among a student's accounts, then the one that joined first.
        usort(
            $rows,
            static fn(array $a, array $b): int => [$a['rank'], $a['row']->timejoined] <=> [$b['rank'], $b['row']->timejoined]
        );
        $counted = [];
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($rows as ['row' => $row, 'intervals' => $intervals]) {
                if ($row->userid && $intervals) {
                    $before = $counted[$row->userid] ?? [];
                    $counted[$row->userid] = array_merge($before, $intervals);
                    $row->durationseconds = self::union_seconds($counted[$row->userid]) - self::union_seconds($before);
                }
                if (isset($row->id)) {
                    $DB->update_record('googlemeet_attendance', $row);
                } else {
                    $DB->insert_record('googlemeet_attendance', $row);
                }
            }
            $gone = array_map(static fn(\stdClass $old): int => (int)$old->id, array_merge([], ...array_values($olds)));
            $DB->delete_records_list('googlemeet_attendance', 'id', $gone);
            self::recount((int)$googlemeet->id, $eventid);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /**
     * Take the stored row of a participant out of the session's stored rows.
     *
     * People without a Google id can share a key: the first join, which a later read repeats, tells
     * them apart. When it changed, the row is still theirs if nobody else could own it.
     *
     * @param array $olds Stored rows left, by {@see self::person_key()}.
     * @param string $key Key of the participant.
     * @param int $timejoined First join of the participant.
     * @param int $namesakes Participants of this read with that key.
     * @return \stdClass|null The row, null when this person had none.
     */
    private static function take_stored(array &$olds, string $key, int $timejoined, int $namesakes): ?\stdClass {
        foreach ($olds[$key] ?? [] as $i => $old) {
            if ((int)$old->timejoined === $timejoined || ($namesakes === 1 && count($olds[$key]) === 1)) {
                unset($olds[$key][$i]);
                return $old;
            }
        }
        return null;
    }

    /**
     * The activities whose attendance has a Google account nobody was matched to.
     *
     * @param string $googleid Id of the account as Meet writes it.
     * @return \stdClass[] Activity records; none while the site or the activity takes no attendance.
     */
    public static function activities_without(string $googleid): array {
        global $DB;

        if (!scope::site_enabled()) {
            return [];
        }
        return $DB->get_records_sql(
            "SELECT gm.*
               FROM {googlemeet} gm
               JOIN {course_modules} cm ON cm.instance = gm.id AND cm.deletioninprogress = 0
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE gm.attendanceenabled = 1
                    AND EXISTS (SELECT 1
                                  FROM {googlemeet_attendance} a
                                 WHERE a.googlemeetid = gm.id AND a.googleuserid = :googleid AND a.userid = 0
                                       AND a.matchedby = :nobody)
           ORDER BY gm.id",
            ['modname' => 'googlemeet', 'googleid' => $googleid, 'nobody' => '']
        );
    }

    /**
     * Look in the classes already read of an activity for a person whose Google account the site knows now.
     *
     * Only the rows nobody was matched to change, and only as {@see self::match()} says, so what a teacher decided about the
     * account in one class of the activity holds for all of them. Google is not asked again: a new read would match
     * everybody anew, and lose who left the course since.
     *
     * When the person is already in the class with another account, this one adds the time the other was out of the room,
     * as {@see self::store()} counts it. Where the passes are not known that time cannot be told, and the row is left to
     * the teacher.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param string $googleid Id of the account as Meet writes it.
     * @return int Rows that are its person's now.
     * @throws \moodle_exception attendance_busy.
     */
    public static function recognise(\stdClass $googlemeet, string $googleid): int {
        return self::with_lock((int)$googlemeet->id, static function () use ($googlemeet, $googleid): int {
            global $DB;

            $rows = array_values($DB->get_records('googlemeet_attendance', ['googlemeetid' => $googlemeet->id,
                'googleuserid' => $googleid, 'userid' => 0, 'matchedby' => ''], 'id'));
            $matched = self::match($googlemeet, array_map(static fn(\stdClass $row): array => [
                'type' => $row->participanttype,
                'displayname' => (string)$row->displayname,
                'googleuserid' => $row->googleuserid,
                'email' => (string)$row->email,
            ], $rows));
            $changed = 0;
            foreach ($rows as $i => $row) {
                // By the account only: one that two people claim falls to the name, which was asked when the class was read.
                if ($matched[$i]['matchedby'] !== self::MATCH_ACCOUNT) {
                    continue;
                }
                $userid = (int)$matched[$i]['userid'];
                $seconds = self::seconds_added($row, $userid);
                if ($seconds === null) {
                    continue;
                }
                $row->userid = $userid;
                $row->matchedby = self::MATCH_ACCOUNT;
                $row->isstaff = (int)isset(report::staff_of_rows($googlemeet, [$row])[$userid]);
                $row->durationseconds = $seconds;
                $row->timemodified = time();
                $DB->update_record('googlemeet_attendance', $row);
                $changed++;
            }
            if ($changed) {
                self::recount((int)$googlemeet->id);
            }
            return $changed;
        });
    }

    /**
     * The time in the class a row adds to what the person's other rows of the session already count.
     *
     * @param \stdClass $row Attendance row.
     * @param int $userid The person.
     * @return int|null Null when the person has another row there and the passes of one of them are not known.
     */
    private static function seconds_added(\stdClass $row, int $userid): ?int {
        global $DB;

        $counted = [];
        $others = $DB->get_records('googlemeet_attendance', ['eventid' => $row->eventid, 'userid' => $userid], 'id');
        if (!$others) {
            return (int)$row->durationseconds;
        }
        foreach ($others as $other) {
            $passes = passes::decode($other->spans, (int)$other->timejoined);
            if ($passes === null) {
                return null;
            }
            $counted = array_merge($counted, $passes);
        }
        $passes = passes::decode($row->spans, (int)$row->timejoined);
        return $passes === null ? null
            : self::union_seconds(array_merge($counted, $passes)) - self::union_seconds($counted);
    }

    /**
     * Identity key of a participant across fetches.
     *
     * @param array $p Participant or attendance row.
     * @return string
     */
    public static function person_key(array $p): string {
        $gid = (string)($p['googleuserid'] ?? '');
        if ($gid !== '') {
            return 'g:' . $gid;
        }
        return ($p['participanttype'] ?? $p['type'] ?? '') . ':' . self::normalise_name((string)($p['displayname'] ?? ''));
    }

    /**
     * Link an unmatched participant to a student, or unlink a participant (teacher action).
     *
     * A signed-in participant's Google id is remembered ({@see self::remembered_google_ids()}), so
     * the same person is matched automatically in later sessions; an anonymous or phone participant
     * has no stable id and is linked for this session only, while an unlink or a move is remembered for
     * the name ({@see self::name_decisions()}). A Google id stands for one student of
     * the activity: linking it while a manual link or an e-mail match of another session ties it to
     * another student is refused, naming that student and the session, until that link is undone.
     *
     * Linking a participant who already has a student moves them: the first match is undone and the new
     * one made at once. Every call logs attendance_participant_linked or attendance_participant_unlinked;
     * a move logs both.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $attendanceid Attendance row id.
     * @param int $userid User to link (0 to unlink).
     * @param int|null $viewerid Teacher doing it: {@see report::can_link()} is asked for them under the
     *     activity's lock, and a refusal names the student the Google account is tied to only when that
     *     student is inside the teacher's group fence ({@see report::link_candidates()}).
     * @param int|null $from User the teacher was shown for the participant (0 for none): refused when it is no
     *     longer the one stored, or this decision would undo one they never saw. Null when nobody was shown it.
     * @return void
     * @throws \moodle_exception attendance_busy, invaliduser, attendance_link_changed, attendance_link_duplicate,
     *     attendance_link_taken or attendance_link_taken_other.
     */
    public static function link_manually(
        \stdClass $googlemeet,
        int $attendanceid,
        int $userid,
        ?int $viewerid = null,
        ?int $from = null
    ): void {
        [$row, $previous] = self::with_lock(
            (int)$googlemeet->id,
            static fn(): array => self::decide_link($googlemeet, $attendanceid, $userid, $viewerid, $from)
        );

        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $data = [
            'context' => \context_module::instance($cm->id),
            'objectid' => (int)$row->id,
            'other' => ['sessionid' => (int)$row->eventid],
        ];
        if (!$userid || ($previous && $previous !== $userid)) {
            \mod_googlemeet\event\attendance_participant_unlinked::create(
                $data + ($previous ? ['relateduserid' => $previous] : [])
            )->trigger();
        }
        if ($userid) {
            \mod_googlemeet\event\attendance_participant_linked::create($data + ['relateduserid' => $userid])->trigger();
        }
    }

    /**
     * Check and store a link or unlink, under the activity's lock ({@see self::link_manually()}).
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $attendanceid Attendance row id.
     * @param int $userid User to link (0 to unlink).
     * @param int|null $viewerid Teacher doing it, null for none to check.
     * @param int|null $from User the teacher was shown for the participant, null for none to check.
     * @return array The changed row and the user it held before (0 for none).
     * @throws \moodle_exception As {@see self::link_manually()}.
     */
    private static function decide_link(
        \stdClass $googlemeet,
        int $attendanceid,
        int $userid,
        ?int $viewerid,
        ?int $from
    ): array {
        global $DB;

        $row = $DB->get_record(
            'googlemeet_attendance',
            ['id' => $attendanceid, 'googlemeetid' => $googlemeet->id],
            '*',
            MUST_EXIST
        );
        if ($row->matchedby === self::MATCH_ERASED || ($userid && !isset(self::get_matchable($googlemeet)[$userid]))) {
            throw new \moodle_exception('invaliduser');
        }
        if ($viewerid !== null && !report::can_link($googlemeet, (int)$row->eventid, $attendanceid, $userid, $viewerid)) {
            throw new \moodle_exception('invaliduser');
        }
        if ($from !== null && (int)$row->userid !== $from) {
            throw new \moodle_exception('attendance_link_changed', 'googlemeet');
        }
        if (
            $userid && $DB->record_exists_select(
                'googlemeet_attendance',
                'eventid = ? AND userid = ? AND id <> ?',
                [$row->eventid, $userid, $row->id]
            )
        ) {
            throw new \moodle_exception('attendance_link_duplicate', 'googlemeet');
        }
        if ($userid && (string)$row->googleuserid !== '') {
            $other = self::tied_student($googlemeet, (string)$row->googleuserid, $userid, (int)$row->id);
            if ($other) {
                if ($viewerid !== null && !isset(report::link_candidates($googlemeet, $viewerid)[(int)$other->id])) {
                    // A student outside the teacher's groups is not named to them.
                    throw new \moodle_exception('attendance_link_taken_other', 'googlemeet');
                }
                // The message is shown as HTML by the notification after the redirect.
                throw new \moodle_exception('attendance_link_taken', 'googlemeet', '', (object)[
                    'student' => s(fullname($other)),
                    'session' => userdate($other->sessiondate, get_string('strftimedatetimeshort', 'langconfig')),
                ]);
            }
        }
        $previous = (int)$row->userid;
        $row->userid = $userid;
        // The 'unlinked' value remembers the teacher's decision: later fetches keep it unmatched.
        $row->matchedby = $userid ? self::MATCH_MANUAL : self::MATCH_UNLINKED;
        $row->timemodified = time();
        if ($userid !== $previous) {
            // The day of the link is the closest to the class that can be asked.
            $row->isstaff = $userid ? (int)isset(report::staff_of_rows($googlemeet, [$row])[$userid]) : null;
        }
        $DB->update_record('googlemeet_attendance', $row);
        self::recount((int)$googlemeet->id, (int)$row->eventid);
        if ($previous && $previous !== $userid) {
            if ($DB->record_exists('googlemeet_attendance', ['eventid' => $row->eventid, 'userid' => $previous])) {
                // Another account of that student holds only the minutes this one did not: read them again.
                self::requeue((int)$googlemeet->id, (int)$row->eventid);
            }
        }
        return [$row, $previous];
    }

    /**
     * The other student a Google id is tied to in this activity, by the same rule the matcher follows.
     *
     * The latest decision of a teacher on the Google id in this activity counts, else its e-mail match
     * ({@see self::remembered_google_ids()}): a manual link or an e-mail match ties it to that student while they
     * are still a candidate; a later "unlinked" decision frees it. The row being linked is left out, since
     * its own decision is the one being replaced, and so is a row whose session is gone: nobody could undo it.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param string $googleuserid Meet signed-in user id.
     * @param int $userid Student about to be linked (a tie to them is no conflict).
     * @param int $attendanceid Row being linked.
     * @return \stdClass|null The user (id, name fields and sessiondate, the start of the session that ties
     *     them), or null when the id is free.
     */
    protected static function tied_student(
        \stdClass $googlemeet,
        string $googleuserid,
        int $userid,
        int $attendanceid
    ): ?\stdClass {
        global $DB;

        [$msql, $mparams] = $DB->get_in_or_equal(
            [self::MATCH_MANUAL, self::MATCH_UNLINKED, 'email'],
            SQL_PARAMS_NAMED,
            'm'
        );
        $latest = $DB->get_records_sql(
            "SELECT a.id, a.userid, ge.eventdate
               FROM {googlemeet_attendance} a
               JOIN {googlemeet_events} ge ON ge.id = a.eventid
              WHERE a.googlemeetid = :googlemeetid AND a.googleuserid = :googleuserid AND a.matchedby $msql
                    AND a.id <> :attendanceid
           ORDER BY CASE WHEN a.matchedby = 'email' THEN 1 ELSE 0 END, a.timemodified DESC, a.id DESC",
            $mparams + [
                'googlemeetid' => (int)$googlemeet->id,
                'googleuserid' => $googleuserid,
                'attendanceid' => $attendanceid,
            ],
            0,
            1
        );
        $decision = $latest ? reset($latest) : null;
        // An "unlinked" decision stores user 0, which is never a candidate: it ties nobody.
        if (
            !$decision || (int)$decision->userid === $userid
                || !isset(self::get_matchable($googlemeet)[(int)$decision->userid])
        ) {
            return null;
        }
        $fields = implode(', ', \core_user\fields::get_name_fields());
        $user = $DB->get_record('user', ['id' => (int)$decision->userid], 'id, ' . $fields);
        if (!$user) {
            return null;
        }
        $user->sessiondate = (int)$decision->eventdate;
        return $user;
    }

    /**
     * Sessions of an activity with their fetch state, newest first, for the teacher view.
     *
     * @param int $googlemeetid Activity id.
     * @param int $now Current time.
     * @return \stdClass[]
     */
    public static function get_sessions(int $googlemeetid, int $now): array {
        global $DB;

        return $DB->get_records_sql(
            "SELECT ge.id, ge.eventdate, ge.duration, s.status, s.attempts, s.participants,
                    s.matched, s.message, s.timemodified AS fetched
               FROM {googlemeet_events} ge
          LEFT JOIN {googlemeet_attendance_sync} s ON s.eventid = ge.id
              WHERE ge.googlemeetid = :googlemeetid AND ge.eventdate <= :now
           ORDER BY ge.eventdate DESC",
            ['googlemeetid' => $googlemeetid, 'now' => $now]
        );
    }

    /**
     * Attendance rows of a session, matched students first.
     *
     * @param int $googlemeetid Activity id.
     * @param int $eventid Session id.
     * @return \stdClass[]
     */
    public static function get_attendance(int $googlemeetid, int $eventid): array {
        global $DB;

        $fields = implode(', ', array_map(static fn($f) => 'u.' . $f, \core_user\fields::get_name_fields()));
        return $DB->get_records_sql(
            "SELECT a.*, u.email AS useremail, $fields
               FROM {googlemeet_attendance} a
          LEFT JOIN {user} u ON u.id = a.userid
              WHERE a.googlemeetid = :googlemeetid AND a.eventid = :eventid AND a.matchedby <> :erased
           ORDER BY CASE WHEN a.userid = 0 THEN 1 ELSE 0 END, u.lastname, u.firstname, a.displayname",
            ['googlemeetid' => $googlemeetid, 'eventid' => $eventid, 'erased' => self::MATCH_ERASED]
        );
    }

    /**
     * Delete all attendance data of an activity (instance deletion).
     *
     * @param int $googlemeetid Activity id.
     * @return void
     */
    public static function delete_for_activity(int $googlemeetid): void {
        global $DB;
        $DB->delete_records('googlemeet_attendance', ['googlemeetid' => $googlemeetid]);
        $DB->delete_records('googlemeet_attendance_sync', ['googlemeetid' => $googlemeetid]);
    }
}
