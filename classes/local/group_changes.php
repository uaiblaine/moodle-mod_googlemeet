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

use stdClass;

/**
 * Applying one change of an activity to the activities of the other groups of its set.
 *
 * Two activities may differ because a person wanted it so, and nothing stored says what they had in common. So nobody makes
 * them equal here: one named change is given at a time, to the activities somebody ticked after reading what happens in each.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_changes {
    /** @var string[][] Settings given together, as they are. */
    public const COLUMNS = [
        'reminders' => ['notify', 'minutesbefore', 'notifyhoursbefore'],
        'lists' => ['maxupcomingevents', 'maxrecordings', 'recordingsorder'],
        'search' => ['autosynchours', 'sessionwindowbefore', 'sessionwindowafter'],
    ];

    /** @var string[] Settings that go to a new activity and are never given to one that is there: core changes completion in bulk,
     *      attendance reads what people did, the guests are of the organiser, and the rest would make other classes. */
    public const NOT_GIVEN = ['completionrecordings', 'completionwatchpercent', 'completionpractice', 'attendanceenabled',
        'timezone', 'guestallgroups', 'addmultiply', 'period'];

    /** @var string The activity gets the change. */
    public const GIVES = 'gives';

    /** @var string The activity has it already. */
    public const SAME = 'same';

    /** @var string The activity cannot have it. */
    public const REFUSED = 'refused';

    /** @var string The activity, or the change, is not what was shown. */
    private const STALE = 'stale';

    /** @var string Something went wrong. */
    private const FAILED = 'failed';

    /**
     * Whether the current user may apply changes of an activity to others: who edits it and sees all groups.
     *
     * @param \context_module $context Context of the activity.
     * @return bool
     */
    public static function may_give(\context_module $context): bool {
        return group_set::may_open($context) && has_capability('moodle/course:manageactivities', $context);
    }

    /**
     * The other activities of the set of an activity that the current user may change.
     *
     * @param stdClass $source Activity record.
     * @return stdClass[] Course module id => activity record.
     */
    public static function targets(stdClass $source): array {
        return array_filter(
            group_set::visible($source),
            static fn(stdClass $member, int $cmid): bool => (int)$member->id !== (int)$source->id
                && has_capability('moodle/course:manageactivities', \context_module::instance($cmid)),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * The changes an activity can give: what it has and another one does not, or the other way round.
     *
     * @param activity_state $from The activity.
     * @param activity_state[] $others The others.
     * @return array[] Key of the change => kind and, for an exclusion period, first, last and name; for a class, day and reason;
     *     for a file, name.
     */
    public static function all(activity_state $from, array $others): array {
        $today = schedule_zone::day(\core\di::get(\core\clock::class)->time(), $from->timezone);
        $changes = [];
        $add = static function (string $kind, string $id, array $change = []) use (&$changes): void {
            $changes += [$kind . '-' . str_replace(['-', '/'], ['', '-'], $id) => ['kind' => $kind] + $change];
        };
        $period = static function (string $kind, array $holidays) use ($add, $today): void {
            foreach ($holidays as $days => $holiday) {
                [$first, $last] = explode('/', $days);
                if ($last >= $today) {
                    $add($kind, $days, ['first' => $first, 'last' => $last, 'name' => $holiday->name]);
                }
            }
        };
        if ($from->is_series()) {
            $period('period', $from->holidays);
        }
        foreach (array_intersect_key($from->cancelled, $from->classes) as $day => $cancelled) {
            $add('cancelled', $day, ['day' => $day, 'reason' => $cancelled->reason]);
        }
        if ($from->is_series()) {
            $add('until', '', ['day' => $from->until()]);
        }
        if (trim((string)$from->record->intro) !== '') {
            $add('intro', '');
        }
        foreach (array_keys($from->files) as $name) {
            $add('file', sha1($name), ['name' => (string)$name]);
        }
        foreach (array_keys(self::COLUMNS) as $kind) {
            $add($kind, '');
        }
        foreach ($others as $other) {
            if ($from->is_series()) {
                $period('periodout', array_diff_key($other->holidays, $from->holidays));
            }
            foreach (array_keys(array_diff_key($other->files, $from->files)) as $name) {
                $add('fileout', sha1($name), ['name' => (string)$name]);
            }
        }
        return $changes;
    }

    /**
     * The changes at least one other activity would get.
     *
     * @param activity_state $from The activity.
     * @param activity_state[] $others The others.
     * @return array[] As {@see self::all()}, with how many would get it: count.
     */
    public static function offered(activity_state $from, array $others): array {
        $offered = [];
        foreach (self::all($from, $others) as $key => $change) {
            $gives = array_filter(
                $others,
                static fn(activity_state $to): bool => self::plan($change, $from, $to)->state === self::GIVES
            );
            if ($gives) {
                $offered[$key] = $change + ['count' => count($gives)];
            }
        }
        return $offered;
    }

    /**
     * What a change does to an activity.
     *
     * @param array $change As {@see self::all()} gives it.
     * @param activity_state $from The activity it is of.
     * @param activity_state $to The other activity, as it is now.
     * @return stdClass state (a constant of this class), why (a string id, or text, for one that is refused), replaces
     *     (whether something the activity has of its own goes), enters, leaves and cancels (starts of classes to come), and what is
     *     to be written: holidays, cancelled and until, or nothing of them.
     */
    public static function plan(array $change, activity_state $from, activity_state $to): stdClass {
        $plan = (object)['state' => self::GIVES, 'why' => '', 'replaces' => false, 'enters' => [], 'leaves' => [], 'cancels' => []];
        $end = static function (string $state, string $why = '') use ($plan): stdClass {
            $plan->state = $state;
            $plan->why = $why;
            return $plan;
        };
        if ($to->isclosed) {
            return $end(self::REFUSED, 'closed');
        }
        $midnight = static fn(string $day): int => schedule_zone::at($day, 0, 0, $to->timezone);
        switch ($change['kind']) {
            case 'period':
            case 'periodout':
            case 'until':
                if (!$to->is_series()) {
                    return $end(self::REFUSED, 'single');
                }
                $schedule = (object)['holidays' => $to->holidays, 'until' => (int)$to->record->eventenddate];
                if ($change['kind'] === 'until') {
                    if ($to->until() === $change['day']) {
                        return $end(self::SAME);
                    }
                    $schedule->until = $midnight($change['day']);
                    $plan->replaces = true;
                } else {
                    $days = $change['first'] . '/' . $change['last'];
                    if ($change['kind'] === 'periodout') {
                        if (!isset($to->holidays[$days])) {
                            return $end(self::SAME);
                        }
                        unset($schedule->holidays[$days]);
                        $plan->replaces = true;
                    } else if ($to->excludes($change['first'], $change['last'])) {
                        return $end(self::SAME);
                    } else {
                        $schedule->holidays[$days] = (object)['name' => $change['name'], 'startdate' => $midnight($change['first']),
                            'enddate' => $midnight($change['last']), 'timezone' => $to->timezone];
                    }
                }
                return self::with_classes($plan, $to, $schedule);

            case 'cancelled':
                if (isset($to->cancelled[$change['day']])) {
                    return $end(self::SAME);
                }
                if (!isset($to->classes[$change['day']])) {
                    return $end(self::REFUSED, 'noclass');
                }
                $plan->cancelled = $to->cancelled + [$change['day'] => (object)['reason' => $change['reason'],
                    'cancelleddate' => $midnight($change['day']), 'timezone' => $to->timezone]];
                $plan->cancels = $to->classes[$change['day']];
                return $plan;

            case 'intro':
                $plan->replaces = trim((string)$to->record->intro) !== '';
                return $from->description() === $to->description() ? $end(self::SAME) : $plan;

            case 'file':
                $plan->replaces = isset($to->files[$change['name']]);
                return ($to->files[$change['name']] ?? '') === ($from->files[$change['name']] ?? '') ? $end(self::SAME) : $plan;

            case 'fileout':
                $plan->replaces = true;
                return isset($to->files[$change['name']]) ? $plan : $end(self::SAME);

            default:
                $plan->replaces = true;
                return self::columns($change['kind'], $from) === self::columns($change['kind'], $to) ? $end(self::SAME) : $plan;
        }
    }

    /**
     * The classes a series gains and loses with another schedule.
     *
     * @param stdClass $plan The plan, with nothing decided against it.
     * @param activity_state $to The activity.
     * @param stdClass $schedule holidays and until it is to have.
     * @return stdClass The plan.
     */
    private static function with_classes(stdClass $plan, activity_state $to, stdClass $schedule): stdClass {
        $now = \core\di::get(\core\clock::class)->time();
        $after = (object)(['eventenddate' => $schedule->until] + (array)$to->record);
        // What was wrong before is not the fault of this change.
        $wrong = array_diff_key(
            schedule_check::errors($after, $schedule->holidays, $to->coursestart),
            schedule_check::errors($to->record, $to->holidays, $to->coursestart)
        );
        if ($wrong) {
            $plan->state = self::REFUSED;
            $plan->why = reset($wrong);
            return $plan;
        }
        $starts = [];
        foreach (schedule::session_days($after, $to->timezone) as $day) {
            $start = schedule::start_on($day, $after);
            // A day that had its class gets no second one.
            if ($start > $now && !isset($to->begun[$day]) && !schedule::is_holiday($start, $schedule->holidays)) {
                $starts[] = $start;
            }
        }
        $stored = array_merge(...array_values($to->classes));
        $plan->enters = array_values(array_diff($starts, $stored));
        $plan->leaves = array_values(array_diff($stored, $starts));
        $plan->holidays = $schedule->holidays;
        $plan->until = $schedule->until;
        return $plan;
    }

    /**
     * The values of settings that are given together.
     *
     * @param string $kind Key of {@see self::COLUMNS}.
     * @param activity_state $state Activity.
     * @return array Column => value, as text, null when the activity has none of its own.
     */
    public static function columns(string $kind, activity_state $state): array {
        $values = [];
        foreach (self::COLUMNS[$kind] as $column) {
            $value = $state->record->$column ?? null;
            $values[$column] = $value === null ? null : (string)$value;
        }
        return $values;
    }

    /**
     * What somebody was shown: an activity is changed only while this is the same.
     *
     * @param array $change The change.
     * @param activity_state $from The activity it is of.
     * @param activity_state $to The other activity.
     * @return string
     */
    public static function seen(array $change, activity_state $from, activity_state $to): string {
        $value = match (true) {
            $change['kind'] === 'intro' => $from->description(),
            $change['kind'] === 'file' => $from->files[$change['name']] ?? '',
            isset(self::COLUMNS[$change['kind']]) => self::columns($change['kind'], $from),
            default => [],
        };
        // How many others would get it is no part of the change, nor is how one of them calls a period that is told by its days.
        $aside = ['count' => true] + ($change['kind'] === 'periodout' ? ['name' => true] : []);
        return sha1(json_encode([array_diff_key($change, $aside), $value]) . $to->fingerprint());
    }

    /**
     * Apply a change to activities, as the current user. Each one is saved by itself: one that fails stops none of the others.
     *
     * @param stdClass $source Record of the activity the change is of.
     * @param string $key The change ({@see self::all()}).
     * @param string[] $seen Course module id => what was shown ({@see self::seen()}).
     * @return string[][] gives, same, stale and failed => names of activities, as plain text.
     * @throws \moodle_exception When the user may not, or somebody else is changing the activities of the groups.
     */
    public static function give(stdClass $source, string $key, array $seen): array {
        global $DB;

        $courseid = (int)$source->course;
        $cm = get_coursemodule_from_instance('googlemeet', $source->id, $courseid, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        if (!self::may_give($context)) {
            throw new \required_capability_exception($context, 'moodle/course:manageactivities', 'nopermissions', '');
        }
        if ($DB->is_transaction_started()) {
            throw new \coding_exception('Each activity is saved by itself, which a transaction of the caller would undo.');
        }
        $lock = group_activities::lock($courseid);
        if (!$lock) {
            throw new \moodle_exception('groupset_change_busy', 'googlemeet');
        }
        $results = array_fill_keys([self::GIVES, self::SAME, self::STALE, self::FAILED], []);
        try {
            $names = array_map(
                static fn(\cm_info $info): string => $info->get_formatted_name(['escape' => false]),
                array_intersect_key(get_fast_modinfo($courseid)->get_cms(), self::targets($source))
            );
            \core_php_time_limit::raise();
            ignore_user_abort(true);
            schedule_zone::ensure((int)$source->id);
            // One the user may not change is not even named.
            foreach (array_intersect_key($seen, $names) as $cmid => $shown) {
                $results[self::give_one($source, $key, (int)$cmid, $shown)][] = $names[$cmid];
            }
        } finally {
            $lock->release();
        }
        return $results;
    }

    /**
     * Apply a change to one activity, under the lock of its schedule.
     *
     * @param stdClass $source Record of the activity the change is of.
     * @param string $key The change.
     * @param int $cmid Course module of the other activity.
     * @param string $shown What was shown of it.
     * @return string How it ended, a constant of this class.
     */
    private static function give_one(stdClass $source, string $key, int $cmid, string $shown): string {
        global $DB;
        $told = null;
        try {
            $target = self::targets($source)[$cmid] ?? null;
            if (!$target) {
                return self::STALE;
            }
            $lock = schedule::lock((int)$target->id);
        } catch (\moodle_exception $e) {
            return self::FAILED;
        }
        try {
            schedule_zone::ensure_locked((int)$target->id);
            $transaction = $DB->start_delegated_transaction();
            // What others did since the page was read, or since the lock was asked for, is read here.
            $fresh = $DB->get_record('googlemeet', ['id' => $source->id], '*', MUST_EXIST);
            $sourcecmid = (int)get_coursemodule_from_instance('googlemeet', $source->id, $source->course, false, MUST_EXIST)->id;
            $target = self::targets($fresh)[$cmid] ?? null;
            $states = $target ? activity_state::read([$sourcecmid => $fresh, $cmid => $target]) : [];
            $from = $states[$sourcecmid] ?? null;
            $change = $from ? self::all($from, [$states[$cmid]])[$key] ?? null : null;
            $plan = $change ? self::plan($change, $from, $states[$cmid]) : null;
            // What is to be taken out may be there no more.
            $isout = $from && str_contains($key, 'out-')
                && !isset(self::all($states[$cmid], [])[str_replace('out-', '-', $key)]);
            $result = match (true) {
                !$plan => $isout ? self::SAME : self::STALE,
                $plan->state === self::SAME => self::SAME,
                $plan->state !== self::GIVES || self::seen($change, $from, $states[$cmid]) !== $shown => self::STALE,
                default => self::GIVES,
            };
            if ($result === self::GIVES) {
                $told = self::write($change, $plan, $from, $states[$cmid]);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $DB->force_transaction_rollback();
            debugging("mod_googlemeet: change '$key' not applied to course module #$cmid: " . $e->getMessage(), DEBUG_DEVELOPER);
            $result = self::FAILED;
        } finally {
            $lock->release();
        }
        if ($result === self::GIVES) {
            // After the commit: a task that starts at once finds what it sends, and whoever follows the changes hears of this one.
            if ($told !== null) {
                schedule::queue_patch((int)$target->id, $told);
            }
            rebuild_course_cache((int)$source->course, true);
            $cm = get_coursemodule_from_id('googlemeet', $cmid, 0, false, MUST_EXIST);
            \core\event\course_module_updated::create_from_cm($cm, \context_module::instance($cmid))->trigger();
        }
        return $result;
    }

    /**
     * Write a change.
     *
     * @param array $change The change.
     * @param stdClass $plan What it does to the activity.
     * @param activity_state $from The activity it is of.
     * @param activity_state $to The other activity.
     * @return array|null For {@see schedule::queue_patch()}, null when the schedule is the same.
     */
    private static function write(array $change, stdClass $plan, activity_state $from, activity_state $to): ?array {
        global $DB;
        if (isset($plan->holidays) || isset($plan->cancelled)) {
            // The classes that were shown, and no others.
            return schedule::rewrite($to->record, $to->cmid, (object)[
                'holidays' => $plan->holidays ?? $to->holidays,
                'cancelled' => $plan->cancelled ?? $to->cancelled,
                'eventenddate' => $plan->until ?? $to->record->eventenddate,
                'enters' => $plan->enters,
                'leaves' => $plan->leaves,
            ]);
        }
        $fields = ['id' => $to->record->id, 'timemodified' => \core\di::get(\core\clock::class)->time()];
        switch ($change['kind']) {
            case 'intro':
                $fields += ['intro' => $from->record->intro, 'introformat' => $from->record->introformat];
                materials::replace_files($from->cmid, $to->cmid, 'intro');
                break;
            case 'file':
            case 'fileout':
                materials::replace_files($from->cmid, $to->cmid, 'attachment', $change['name']);
                break;
            default:
                $fields += self::columns($change['kind'], $from);
        }
        $DB->update_record('googlemeet', (object)$fields);
        return null;
    }
}
