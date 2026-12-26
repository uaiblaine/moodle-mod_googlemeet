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
use mod_googlemeet\helper;
use mod_googlemeet\task\calendar_delete_event;
use mod_googlemeet\task\calendar_update_event;
use stdClass;

/**
 * Keep the Google Calendar event of an activity in step with Moodle edits and deletions.
 *
 * The event is created on the room creator's primary calendar when the activity is added. Edits
 * (name, date, times, recurrence) are pushed with events.patch and deleting the activity removes
 * the event with events.delete. Both run in adhoc tasks with the creator's stored token so saving
 * the form never waits on (or fails because of) Google. Failures are logged (sync log + mtrace)
 * and the teacher who made the change gets a notice; nothing Google refused is retried automatically.
 *
 * A change made directly in Google Calendar to the summary, times or recurrence is overwritten by
 * the next Moodle edit of any synced field: the patch always sends all of them.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calendar_sync {
    /** @var string Calendar the events live on (same as creation). */
    public const CALENDAR_ID = 'primary';

    /** @var int Seconds a patch waits for another one of the same activity. */
    private const LOCK_TIMEOUT = 30;

    /** @var int Seconds the link of an activity is kept for a recycle bin whose items never expire. */
    private const KEEP_FOREVER = 10 * YEARSECS;

    /**
     * @var array Parameter of every change of an event: Google notifies nobody. Its default e-mails the guests who do not
     *     use Google Calendar at each change, and Moodle has reminders of its own.
     */
    public const SILENT = ['sendUpdates' => 'none'];

    /** @var callable|null Test seam: fn(stdClass $user): ?object returning a rest-like service with call(). */
    private static $servicefactory = null;

    /**
     * Override how the authenticated REST service is built (PHPUnit only).
     *
     * @param callable|null $factory fn(stdClass $user): ?object, null restores the default.
     * @return void
     */
    public static function set_service_factory(?callable $factory): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('calendar_sync::set_service_factory() is for unit tests only.');
        }
        self::$servicefactory = $factory;
    }

    /**
     * Turn the stored "eventid" into a Calendar API event id.
     *
     * add_instance() stores the `eid` parameter of the event htmlLink, which is base64url of
     * "<eventId> <calendarEmail>". A value not in that form is taken as the event id itself. Either
     * way the recurring-instance suffix is stripped ({@see series_id()}).
     *
     * @param string|null $stored Value of googlemeet.eventid.
     * @return string Event id, '' when none.
     */
    public static function decode_event_id(?string $stored): string {
        $stored = trim((string)$stored);
        if ($stored === '') {
            return '';
        }
        $b64 = strtr($stored, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode($b64, true);
        if ($decoded !== false && preg_match('/^([A-Za-z0-9_]+) \S+$/', $decoded, $m)) {
            return self::series_id($m[1]);
        }
        return self::series_id($stored);
    }

    /**
     * Id of the recurring series for an instance id ("<id>_20260302T173000Z" or "<id>_20260302").
     *
     * Google's own ids only use base32hex characters, so an underscore can only start the instance
     * suffix that htmlLink carries for recurring events; patching or deleting that id would act on
     * the first session only instead of the series.
     *
     * @param string $eventid
     * @return string
     */
    public static function series_id(string $eventid): string {
        return preg_replace('/_\d{8}(T\d{6}Z?)?$/', '', $eventid);
    }

    /**
     * Normalise the days field (form array, JSON string or decoded object) to ['Mon' => 1, ...].
     *
     * @param mixed $days
     * @return array Day keys in Sun..Sat order.
     */
    public static function normalise_days($days): array {
        if (is_string($days)) {
            $days = json_decode($days, true);
        }
        $days = (array)($days ?? []);
        $ordered = [];
        foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $day) {
            if (!empty($days[$day])) {
                $ordered[$day] = 1;
            }
        }
        return $ordered;
    }

    /**
     * Build the Calendar event resource (summary, start, end, recurrence) for an activity.
     *
     * The days and times are the ones of Moodle's own sessions ({@see schedule::session_days()}), as wall-clock time in
     * the schedule's timezone and with that same timeZone, so Google never re-interprets them in another zone. The
     * RRULE UNTIL is the end of the last day in that timezone, expressed in UTC as RFC 5545 requires. The occurrences
     * Moodle leaves out (holiday periods, cancelled dates) are an EXDATE of date-times with that timezone, the form RFC
     * 5545 gives for a timed series and the Calendar API refers to; each one names an occurrence of the rule, as the API
     * asks. A single session has no rule to leave a date out of.
     *
     * @param stdClass $googlemeet Activity data (form object or DB record).
     * @param string $timezone Timezone of the schedule, e.g. Europe/Madrid.
     * @param stdClass[] $holidays Holiday periods ({@see schedule::get_holidays()}).
     * @param stdClass[] $cancelled Cancelled dates ({@see schedule::get_cancelled()}).
     * @return array Event resource; 'recurrence' is [] for a single session.
     */
    public static function build_event_body(
        stdClass $googlemeet,
        string $timezone,
        array $holidays = [],
        array $cancelled = []
    ): array {
        $days = schedule::session_days($googlemeet, $timezone);
        // Wall-clock arithmetic, so it is done where no clock changes.
        $wall = static fn(string $day, int $minutes): string =>
            gmdate('Y-m-d\TH:i:s', strtotime($day . ' 00:00 UTC') + $minutes * MINSECS);
        $start = (int)$googlemeet->starthour * 60 + (int)$googlemeet->startminute;
        $end = (int)$googlemeet->endhour * 60 + (int)$googlemeet->endminute;
        if ($end <= $start) {
            $end = $start + 60;
        }

        $recurrence = [];
        if (!empty($googlemeet->addmultiply)) {
            $byday = [];
            $map = ['Sun' => 'SU', 'Mon' => 'MO', 'Tue' => 'TU', 'Wed' => 'WE', 'Thu' => 'TH', 'Fri' => 'FR', 'Sat' => 'SA'];
            foreach (array_keys(self::normalise_days($googlemeet->days ?? [])) as $day) {
                $byday[] = $map[$day];
            }
            $interval = max(1, (int)($googlemeet->period ?? 1));
            $lastday = schedule_zone::day((int)($googlemeet->eventenddate ?? 0) ?: (int)$googlemeet->eventdate, $timezone);
            $until = gmdate('Ymd\THis\Z', schedule_zone::at($lastday, 23, 59, $timezone) + 59);
            $rule = 'RRULE:FREQ=WEEKLY;INTERVAL=' . $interval . ';UNTIL=' . $until;
            if ($byday) {
                $rule .= ';BYDAY=' . implode(',', $byday);
            }
            if ($interval > 1 && schedule::week_starts_on_sunday()) {
                // Which week is the second one depends on where a week starts, and the rule's default is Monday.
                $rule .= ';WKST=SU';
            }
            $recurrence = [$rule];

            $isleftout = static function (string $day) use ($googlemeet, $timezone, $holidays, $cancelled): bool {
                $at = schedule_zone::at($day, (int)$googlemeet->starthour, (int)$googlemeet->startminute, $timezone);
                return schedule::is_holiday($at, $holidays) || schedule::is_cancelled($at, $cancelled) !== false;
            };
            $excluded = array_filter($days, $isleftout);
            if ($excluded) {
                $times = array_map(
                    static fn(string $day): string => str_replace(['-', ':'], '', $wall($day, $start)),
                    array_values($excluded)
                );
                $recurrence[] = 'EXDATE;TZID=' . $timezone . ':' . implode(',', $times);
            }
        }

        return [
            'summary' => (string)$googlemeet->name,
            'start' => ['dateTime' => $wall($days[0], $start), 'timeZone' => $timezone],
            'end' => ['dateTime' => $wall($days[0], $end), 'timeZone' => $timezone],
            'recurrence' => $recurrence,
        ];
    }

    /**
     * The Calendar event resource of a stored activity, with its stored holidays and cancelled dates.
     *
     * @param stdClass $googlemeet Activity record whose timezone is recorded ({@see schedule_zone::ensure()}).
     * @return array {@see self::build_event_body()}
     */
    public static function current_body(stdClass $googlemeet): array {
        return self::build_event_body(
            $googlemeet,
            schedule_zone::of($googlemeet),
            schedule::get_holidays($googlemeet->id),
            schedule::get_cancelled($googlemeet->id)
        );
    }

    /**
     * The Calendar event resource of an activity being created, whose holidays and cancelled dates are only in the form.
     *
     * @param stdClass $googlemeet Form data with its timezone set.
     * @return array {@see self::build_event_body()}
     */
    public static function form_body(stdClass $googlemeet): array {
        return self::build_event_body(
            $googlemeet,
            schedule_zone::of($googlemeet),
            schedule::holidays_from_form($googlemeet),
            schedule::cancelled_from_form($googlemeet)
        );
    }

    /**
     * Whether an edit changed something the Calendar event mirrors: what would be sent before and after it differs.
     *
     * @param array $before {@see self::current_body()} before the edit.
     * @param array $after The same after it.
     * @return bool
     */
    public static function needs_patch(array $before, array $after): bool {
        return $before !== $after;
    }

    /**
     * Whether another activity references the same Google event (duplicated/restored activity).
     *
     * @param string $storedeventid googlemeet.eventid value.
     * @param int $excludeid Activity to ignore.
     * @return bool
     */
    public static function is_event_shared(string $storedeventid, int $excludeid): bool {
        global $DB;
        if ($storedeventid === '') {
            return false;
        }
        return $DB->record_exists_select(
            'googlemeet',
            'eventid = :eventid AND id <> :id',
            ['eventid' => $storedeventid, 'id' => $excludeid]
        );
    }

    /**
     * Whether another activity (any course) still uses the same Google event or the same Meet room.
     *
     * Restored, duplicated and copied activities keep the Meet URL but drop the eventid, so
     * comparing eventids alone misses them; the URL / meeting code is what they share.
     *
     * @param string $storedeventid googlemeet.eventid value ('' when unknown).
     * @param string $url Meet URL of the activity ('' when unknown).
     * @param int $excludeid Activity to ignore.
     * @return bool
     */
    public static function is_room_shared(string $storedeventid, string $url, int $excludeid): bool {
        global $DB;
        if (self::is_event_shared($storedeventid, $excludeid)) {
            return true;
        }
        $code = client::extract_meeting_code($url);
        if ($code === null || $code === '') {
            return false;
        }
        $like = $DB->sql_like('url', ':code', false);
        return $DB->record_exists_select(
            'googlemeet',
            "id <> :id AND {$like}",
            ['id' => $excludeid, 'code' => '%' . $DB->sql_like_escape($code) . '%']
        );
    }

    /**
     * How the activity is being deleted, from the call stack.
     *
     * Only an explicit deletion of the activity may remove the Google event: the format actions
     * deletion ({@see \core_courseformat\local\cmactions::delete()}, which course/mod.php and the
     * asynchronous course_delete_modules task call directly on 5.2+) or the deprecated
     * course_delete_module() wrapper over it. Course deletion, "delete existing content" restores
     * and any other path return 'course' / 'other' and leave Google alone: the same room is very
     * often still used by next year's copy of the course. Course deletion wins when both frames are
     * in the stack. The generic method name `delete` is matched together with its class.
     *
     * @return string 'activity', 'course' or 'other'.
     */
    public static function deletion_context(): string {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $functions = array_column($frames, 'function');
        if (array_intersect(['remove_course_contents', 'delete_course'], $functions)) {
            return 'course';
        }
        if (in_array('course_delete_module', $functions, true)) {
            return 'activity';
        }
        foreach ($frames as $frame) {
            if (
                ($frame['function'] ?? '') === 'delete'
                    && isset($frame['class'])
                    && is_a($frame['class'], \core_courseformat\local\cmactions::class, true)
            ) {
                return 'activity';
            }
        }
        return 'other';
    }

    /**
     * Queue the events.patch for an edited activity.
     *
     * @param stdClass $googlemeet Activity record (needs id, eventid, creatoremail).
     * @param int $editorid User who saved the form (gets the failure notice).
     * @return bool True when a task was queued.
     */
    public static function queue_update(stdClass $googlemeet, int $editorid): bool {
        if (empty($googlemeet->eventid) || empty($googlemeet->creatoremail)) {
            return false;
        }
        $task = new calendar_update_event();
        $task->set_custom_data(['googlemeetid' => (int)$googlemeet->id, 'editorid' => $editorid]);
        $task->set_component('mod_googlemeet');
        // Two saves in a row by the same teacher collapse into one patch, since the task reads the current record when
        // it runs. A task already running may have read it before this save, so only a waiting one counts: core's own
        // duplicate check would take the running one and this save would never reach Google.
        foreach (\core\task\manager::get_adhoc_tasks(calendar_update_event::class, false, true) as $waiting) {
            if (
                (array)$waiting->get_custom_data() == (array)$task->get_custom_data()
                    && $waiting->get_attempts_available() > 0 && !$waiting->get_fail_delay()
            ) {
                return true;
            }
        }
        \core\task\manager::queue_adhoc_task($task);
        return true;
    }

    /**
     * Queue the events.delete for an activity that is being deleted.
     *
     * Safety rules (the event usually is a recurring series in the teacher's own calendar):
     *  - only when a teacher deletes this activity explicitly, never during course deletion or any
     *    other bulk path (see deletion_context());
     *  - never while another activity, in any course, shares the eventid or the Meet room (URL);
     *  - with the course recycle bin on, the task waits until the bin item expires and re-checks:
     *    restoring the activity from the bin brings back an activity with the same URL, which
     *    cancels the deletion. With a bin that never expires the event is never deleted.
     *
     * A deletion a recycle bin can undo leaves a task in every case, since the task is also the server's own record of
     * the link: {@see self::claim_deleted_link()} gives it back to the activity the bin restores. When the event must
     * not be deleted the task only keeps the link for as long as the bin keeps its item.
     *
     * Everything the task needs is copied into the custom data because the record is gone by
     * the time it runs. Runs inside web requests too, so it never prints (no mtrace) when skipping.
     *
     * @param stdClass $googlemeet Activity record (still present).
     * @param int $editorid User deleting the activity.
     * @param string|null $context deletion_context() override (tests).
     * @return bool True when a task was queued.
     */
    public static function queue_delete(stdClass $googlemeet, int $editorid, ?string $context = null): bool {
        if (empty($googlemeet->eventid) || empty($googlemeet->creatoremail)) {
            return false;
        }
        if (self::is_event_shared((string)$googlemeet->eventid, (int)$googlemeet->id)) {
            // Somebody else holds the event: there is nothing to delete, and nothing to give back.
            return false;
        }
        $context = $context ?? self::deletion_context();
        // A duplicate or a copy in another course may still use the same room.
        $delete = $context === 'activity'
            && !self::is_room_shared((string)$googlemeet->eventid, (string)($googlemeet->url ?? ''), (int)$googlemeet->id);
        $delay = $delete ? self::recyclebin_delay() : null;
        if ($delay === null) {
            $delete = false;
            $delay = self::link_lifetime($context);
            if ($delay === null) {
                return false;
            }
        }
        $task = new calendar_delete_event();
        $task->set_custom_data([
            'googlemeetid' => (int)$googlemeet->id,
            'eventid' => (string)$googlemeet->eventid,
            'url' => (string)($googlemeet->url ?? ''),
            'creatoremail' => (string)$googlemeet->creatoremail,
            'creatoruserid' => (int)($googlemeet->creatoruserid ?? 0),
            'name' => (string)$googlemeet->name,
            'course' => (int)$googlemeet->course,
            'editorid' => $editorid,
            'keep' => $delete ? 0 : 1,
        ]);
        $task->set_component('mod_googlemeet');
        if ($delay > 0) {
            $task->set_next_run_time(time() + $delay);
        }
        \core\task\manager::queue_adhoc_task($task, true);
        return $delete;
    }

    /**
     * Seconds the recycle bin that holds a deleted activity can still give it back.
     *
     * @param string $context {@see self::deletion_context()}: the course bin keeps an activity, the category bin a course.
     * @return int|null Null when no bin holds it.
     */
    private static function link_lifetime(string $context): ?int {
        $bin = match ($context) {
            'activity' => 'coursebin',
            'course' => 'categorybin',
            default => null,
        };
        if (
            $bin === null || !\core_component::get_component_directory('tool_recyclebin')
                || !get_config('tool_recyclebin', $bin . 'enable')
        ) {
            return null;
        }
        $expiry = (int)get_config('tool_recyclebin', $bin . 'expiry');
        return $expiry > 0 ? $expiry + DAYSECS : self::KEEP_FOREVER;
    }

    /**
     * Give a deleted activity's Google event back to the activity a recycle bin is restoring, and cancel its deletion.
     *
     * The event id is the one the server recorded in the task of {@see self::queue_delete()}, never the one the backup
     * file names, and it is given once: only for the activity and course of the record, while the original is gone and
     * no other activity holds the event. The organiser comes from the same record, since the event is in their calendar
     * and no other account can act on it.
     *
     * @param int $googlemeetid Id the activity had when it was deleted.
     * @param int $courseid Course it was deleted from, as the restore under way establishes it.
     * @return array|null Columns of googlemeet (eventid, creatoruserid, creatoremail), null when there is nothing to give back.
     */
    public static function claim_deleted_link(int $googlemeetid, int $courseid): ?array {
        global $DB;
        if ($googlemeetid <= 0 || $courseid <= 0 || $DB->record_exists('googlemeet', ['id' => $googlemeetid])) {
            return null;
        }
        $link = null;
        foreach (\core\task\manager::get_adhoc_tasks(calendar_delete_event::class, false, true) as $task) {
            $data = (array)$task->get_custom_data();
            if ((int)($data['googlemeetid'] ?? 0) !== $googlemeetid || (int)($data['course'] ?? 0) !== $courseid) {
                continue;
            }
            $held = (string)($data['eventid'] ?? '');
            if ($held !== '' && !self::is_event_shared($held, 0)) {
                $link = [
                    'eventid' => $held,
                    'creatoruserid' => (int)($data['creatoruserid'] ?? 0),
                    'creatoremail' => (string)($data['creatoremail'] ?? ''),
                ];
                \core\task\manager::delete_adhoc_task((int)$task->get_id());
            }
        }
        return $link;
    }

    /**
     * Seconds to wait before deleting the event so a recycle bin restore can still cancel it.
     *
     * @return int|null 0 when the course recycle bin is off, null when its items never expire.
     */
    public static function recyclebin_delay(): ?int {
        if (
            !\core_component::get_component_directory('tool_recyclebin')
                || !get_config('tool_recyclebin', 'coursebinenable')
        ) {
            return 0;
        }
        $expiry = (int)get_config('tool_recyclebin', 'coursebinexpiry');
        if ($expiry <= 0) {
            return null;
        }
        // One extra day so the bin cleanup (and a last-minute restore) has run first.
        return $expiry + DAYSECS;
    }

    /**
     * Take the lock of the Google event of an activity, held while Google is asked. The caller releases it in a finally.
     *
     * @param int $googlemeetid Activity id.
     * @param int $timeout Seconds to wait for it.
     * @return \core\lock\lock|null Null when it is taken.
     */
    public static function lock(int $googlemeetid, int $timeout): ?\core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory('mod_googlemeet');
        return $factory->get_lock('calendar_' . $googlemeetid, $timeout) ?: null;
    }

    /**
     * Run the patch for one activity (called by the adhoc task).
     *
     * One patch at a time per activity: the record is read under the lock, so the last patch sent is the one of the
     * last save, even when two tasks run on two nodes.
     *
     * @param int $googlemeetid
     * @param int $editorid
     * @return string Outcome: success, skipped or error.
     * @throws \moodle_exception When another patch of the activity is still running; cron runs the task again.
     */
    public static function apply_update(int $googlemeetid, int $editorid): string {
        $lock = self::lock($googlemeetid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            return self::apply_update_locked($googlemeetid, $editorid);
        } finally {
            $lock->release();
        }
    }

    /**
     * {@see self::apply_update()} under its lock.
     *
     * @param int $googlemeetid
     * @param int $editorid
     * @return string Outcome: success, skipped or error.
     */
    private static function apply_update_locked(int $googlemeetid, int $editorid): string {
        global $DB;

        schedule_zone::ensure($googlemeetid);
        $googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid]);
        if (!$googlemeet) {
            self::trace($googlemeetid, 'update', 'skipped', 'activity no longer exists');
            return 'skipped';
        }
        $eventid = self::decode_event_id($googlemeet->eventid ?? '');
        if ($eventid === '' || empty($googlemeet->creatoremail)) {
            self::trace($googlemeetid, 'update', 'skipped', 'no Google event linked');
            return 'skipped';
        }
        if (self::is_event_shared((string)$googlemeet->eventid, $googlemeetid)) {
            // Copies restored by older plugin versions kept the eventid: neither may drive the shared
            // event. Only traced, so the teacher is not notified on every save.
            self::trace($googlemeetid, 'update', 'skipped', get_string('calsync_reason_shared', 'googlemeet'));
            return 'skipped';
        }

        return self::with_creator(
            $googlemeet,
            sync_log::KIND_CALENDAR_UPDATE,
            $editorid,
            function ($service) use ($googlemeet, $eventid, $DB) {
                $body = self::current_body($googlemeet);
                helper::request(
                    $service,
                    'updateevent',
                    ['calendarid' => self::CALENDAR_ID, 'eventid' => $eventid] + self::SILENT,
                    json_encode($body)
                );
                // Drive names future recordings after the event summary. The sync trusts this name to find the
                // organiser's files, so it only takes one the organiser or an administrator saved.
                if ($googlemeet->name === $googlemeet->searchname) {
                    $DB->set_field('googlemeet', 'originalname', $googlemeet->name, ['id' => $googlemeet->id]);
                }
            }
        );
    }

    /**
     * Run the deletion of a deleted activity's event (called by the adhoc task).
     *
     * @param array $data Custom data captured by queue_delete().
     * @return string Outcome: success, skipped or error.
     */
    public static function apply_delete(array $data): string {
        $googlemeet = (object)[
            'id' => (int)($data['googlemeetid'] ?? 0),
            'eventid' => (string)($data['eventid'] ?? ''),
            'creatoremail' => (string)($data['creatoremail'] ?? ''),
            // An activity with no organiser id (0) makes creator::resolve() fall back to the e-mail.
            'creatoruserid' => (int)($data['creatoruserid'] ?? 0),
            'name' => (string)($data['name'] ?? ''),
            'course' => (int)($data['course'] ?? 0),
        ];
        $eventid = self::decode_event_id($googlemeet->eventid);
        if ($eventid === '' || $googlemeet->creatoremail === '') {
            self::trace($googlemeet->id, 'delete', 'skipped', 'no Google event linked');
            return 'skipped';
        }
        if (!empty($data['keep'])) {
            self::trace($googlemeet->id, 'delete', 'skipped', 'link kept for the recycle bin only');
            return 'skipped';
        }
        if (self::is_room_shared($googlemeet->eventid, (string)($data['url'] ?? ''), $googlemeet->id)) {
            // Re-checked at run time: a duplicate, a course copy or a recycle bin restore may now use it.
            self::trace($googlemeet->id, 'delete', 'skipped', 'event or room shared with another activity');
            return 'skipped';
        }

        return self::with_creator(
            $googlemeet,
            sync_log::KIND_CALENDAR_DELETE,
            (int)($data['editorid'] ?? 0),
            function ($service) use ($eventid) {
                try {
                    $params = ['calendarid' => self::CALENDAR_ID, 'eventid' => $eventid] + self::SILENT;
                    helper::request($service, 'deleteevent', $params);
                } catch (\Exception $e) {
                    // Already deleted by hand in Google: nothing left to do.
                    if (preg_match('/\b(404|410)\s*:/', $e->getMessage())) {
                        return;
                    }
                    throw $e;
                }
            }
        );
    }

    /**
     * Run $callback impersonating the room creator, with a REST service authenticated as them.
     *
     * @param stdClass $googlemeet Activity data (id, name, course, creatoremail, creatoruserid).
     * @param string $kind sync_log kind.
     * @param int $editorid User to notify on failure.
     * @param callable $callback fn(object $service, stdClass $creator): void, throws on failure.
     * @return string Outcome: success or error.
     */
    private static function with_creator(stdClass $googlemeet, string $kind, int $editorid, callable $callback): string {
        $creator = self::find_creator($googlemeet);
        if (!$creator) {
            self::finish(
                $googlemeet,
                $kind,
                'error',
                get_string('calsync_reason_nocreator', 'googlemeet', s($googlemeet->creatoremail)),
                $editorid
            );
            return 'error';
        }

        $impersonation = impersonation::begin($creator);
        try {
            $service = self::make_service($creator, (string)$googlemeet->creatoremail);
            if (!$service) {
                $reason = get_string('calsync_reason_notlinked', 'googlemeet', s($googlemeet->creatoremail));
            } else {
                $callback($service, $creator);
                $reason = null;
            }
        } catch (\Throwable $e) {
            $reason = $e->getMessage();
        } finally {
            impersonation::end($impersonation);
        }

        if ($reason !== null) {
            self::finish($googlemeet, $kind, 'error', $reason, $editorid);
            return 'error';
        }
        self::finish($googlemeet, $kind, 'success', '', 0);
        return 'success';
    }

    /**
     * Build the authenticated service for the (already impersonated) creator.
     *
     * @param stdClass $creator
     * @param string $creatoremail Organiser email the token must belong to.
     * @return object|null rest-like service, null when the creator has no usable Google link.
     * @throws \moodle_exception isnotcreatoremail when the linked Google account is another one (a
     *     404 from someone else's calendar must never be reported as "already deleted").
     */
    private static function make_service(stdClass $creator, string $creatoremail): ?object {
        if (self::$servicefactory !== null) {
            return (self::$servicefactory)($creator);
        }
        $client = new client();
        if (!$client->enabled || !$client->check_login()) {
            return null;
        }
        sync_manager::require_creator_account((string)$client->get_email(), $creatoremail);
        return $client->get_rest_service();
    }

    /**
     * Moodle user owning the Google account that created the room.
     *
     * The recorded creatoruserid; while none is recorded, the single active user with the
     * organiser e-mail ({@see creator::resolve()}). Never a guess among users sharing the e-mail.
     *
     * @param stdClass $googlemeet Activity data (id, creatoremail, creatoruserid).
     * @return stdClass|null
     */
    public static function find_creator(stdClass $googlemeet): ?stdClass {
        return creator::resolve($googlemeet);
    }

    /**
     * Record the outcome and notify the editor on failure.
     *
     * @param stdClass $googlemeet
     * @param string $kind
     * @param string $status success|error
     * @param string $reason Error text.
     * @param int $editorid
     * @return void
     */
    private static function finish(stdClass $googlemeet, string $kind, string $status, string $reason, int $editorid): void {
        $op = $kind === sync_log::KIND_CALENDAR_DELETE ? 'delete' : 'update';
        self::trace((int)$googlemeet->id, $op, $status, $reason);
        $logid = sync_log::start((int)$googlemeet->id, $kind, sync_log::STATUS_RUNNING);
        sync_log::finish($logid, $status === 'success' ? sync_log::STATUS_SUCCESS : sync_log::STATUS_ERROR, null, $reason);

        if ($status !== 'success' && $editorid > 0) {
            self::notify_editor($googlemeet, $op, $reason, $editorid);
        }
    }

    /**
     * Structured mtrace line.
     *
     * @param int $googlemeetid
     * @param string $op
     * @param string $result
     * @param string $detail
     * @return void
     */
    private static function trace(int $googlemeetid, string $op, string $result, string $detail = ''): void {
        mtrace("mod_googlemeet calsync: op={$op} activity={$googlemeetid} result={$result}"
            . ($detail !== '' ? ' detail="' . str_replace('"', "'", log_text::one_line($detail)) . '"' : ''));
    }

    /**
     * Tell the teacher who edited/deleted the activity that Google Calendar was not updated.
     *
     * @param stdClass $googlemeet
     * @param string $op update|delete
     * @param string $reason
     * @param int $editorid
     * @return void
     */
    private static function notify_editor(stdClass $googlemeet, string $op, string $reason, int $editorid): void {
        global $DB;
        $editor = $DB->get_record('user', ['id' => $editorid, 'deleted' => 0]);
        if (!$editor) {
            return;
        }
        $a = (object)['name' => format_string($googlemeet->name, true, ['escape' => false]), 'reason' => $reason];
        $message = new \core\message\message();
        $message->component = 'mod_googlemeet';
        $message->name = 'notification';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $editor;
        // Anything but a deletion is reported as a failed update, the operation every caller but delete runs.
        [$message->subject, $message->fullmessage] = match ($op) {
            'delete' => [
                get_string('calsync_failed_subject_delete', 'googlemeet', $a),
                get_string('calsync_failed_body_delete', 'googlemeet', $a),
            ],
            default => [
                get_string('calsync_failed_subject_update', 'googlemeet', $a),
                get_string('calsync_failed_body_update', 'googlemeet', $a),
            ],
        };
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = text_to_html($message->fullmessage, false, false, true);
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        if (!empty($googlemeet->course)) {
            $message->courseid = (int)$googlemeet->course;
        }
        try {
            message_send($message);
        } catch (\Throwable $e) {
            mtrace('mod_googlemeet calsync: could not notify user ' . $editorid . ': ' . log_text::one_line($e->getMessage()));
        }
    }
}
