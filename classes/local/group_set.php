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
 * The activities made together for the groups of a course.
 *
 * They have a random key in common, which says nothing and is shown nowhere. It joins activities of one course only: a
 * copy of the whole course is another set. Nothing assumes one activity for each group: a set may have two for the same
 * one, one for everybody, and one whose group is gone.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_set {
    /**
     * A key for a new set.
     *
     * @return string
     */
    public static function new_key(): string {
        return random_string(32);
    }

    /**
     * Whether a value is a key of a set.
     *
     * @param string|null $key Value, for instance the one a backup carries.
     * @return bool
     */
    public static function is_key(?string $key): bool {
        return preg_match('/^[a-z0-9]{32}$/iD', (string)$key) === 1;
    }

    /**
     * The activities of the set of an activity: itself only, while it is in none.
     *
     * @param stdClass $googlemeet Activity record.
     * @return stdClass[] Course module id => activity record, in the order of the course page.
     */
    public static function members(stdClass $googlemeet): array {
        global $DB;
        $where = self::is_key($googlemeet->groupset ?? null) ? 'g.groupset = :which' : 'g.id = :which';
        $records = $DB->get_records_sql(
            "SELECT cm.id AS cmid, g.*
               FROM {googlemeet} g
               JOIN {course_modules} cm ON cm.instance = g.id AND cm.course = g.course
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE g.course = :courseid AND $where AND cm.deletioninprogress = 0",
            [
                'modname' => 'googlemeet',
                'courseid' => $googlemeet->course,
                'which' => self::is_key($googlemeet->groupset ?? null) ? $googlemeet->groupset : $googlemeet->id,
            ]
        );
        $order = array_flip(array_keys(get_fast_modinfo($googlemeet->course)->get_cms()));
        $last = count($order);
        uksort($records, static fn(int $a, int $b): int => [$order[$a] ?? $last, $a] <=> [$order[$b] ?? $last, $b]);
        return $records;
    }

    /**
     * The groups that take part in activities and have none in the set of an activity.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass[]|null $members Its set ({@see self::members()}), read here by default.
     * @return stdClass[] Group id => group, by name.
     */
    public static function missing(stdClass $googlemeet, ?array $members = null): array {
        $courseid = (int)$googlemeet->course;
        $groups = group_choice::usable(\context_course::instance($courseid), $courseid);
        return array_diff_key($groups, array_flip(array_column($members ?? self::members($googlemeet), 'groupid')));
    }

    /**
     * Whether the current user sees the activities of a set side by side.
     *
     * Who does not see all groups has the activities of their own on the course page, one by one.
     *
     * @param \context_module $context Context of an activity.
     * @return bool
     */
    public static function may_open(\context_module $context): bool {
        return has_all_capabilities(['mod/googlemeet:view', 'moodle/site:accessallgroups'], $context);
    }

    /**
     * The activities of a set the current user may see beside each other.
     *
     * @param stdClass $googlemeet Activity record.
     * @return stdClass[] As {@see self::members()}, without the ones hidden from the user or closed to them.
     */
    public static function visible(stdClass $googlemeet): array {
        $cms = get_fast_modinfo($googlemeet->course)->get_cms();
        return array_filter(
            self::members($googlemeet),
            static fn(int $cmid): bool => !empty($cms[$cmid]->uservisible) && self::may_open(\context_module::instance($cmid)),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Whether the current user may add activities for the groups that have none.
     *
     * Asked in the activity, whose settings are copied, and in the course, where the new ones are made. Without a working
     * Google service nobody could ever create their rooms.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param \mod_googlemeet\client|null $client Google client, made here by default.
     * @return bool
     */
    public static function may_add(stdClass $googlemeet, \context_module $context, ?\mod_googlemeet\client $client = null): bool {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $coursecontext = \context_course::instance($googlemeet->course);
        return self::may_open($context)
            && has_capability('moodle/course:manageactivities', $context)
            && has_all_capabilities(['moodle/site:accessallgroups', 'moodle/course:manageactivities'], $coursecontext)
            && course_allowed_module(get_course($googlemeet->course), 'googlemeet')
            && ($client ?? new \mod_googlemeet\client())->enabled;
    }

    /**
     * Whether an activity has a page of groups to show: it is in a set, or its course has groups that take part.
     *
     * @param stdClass $googlemeet Activity record.
     * @return bool
     */
    public static function is_offered(stdClass $googlemeet): bool {
        global $DB;
        return self::is_key($googlemeet->groupset ?? null)
            || $DB->record_exists('groups', ['courseid' => $googlemeet->course, 'participation' => 1]);
    }

    /**
     * The key an activity of a backup is restored with.
     *
     * The activities that come together are a set of their own, wherever they go: the same course brought twice into another
     * one makes two. A copy of one activity alone belongs to none, and one back from the recycle bin takes its place again.
     *
     * @param string|null $key Key in the backup.
     * @param bool $isback Whether it comes back from the recycle bin.
     * @param bool $isalone Whether the backup is of this activity only.
     * @param string $restoreid Id of the restore, which no other one has.
     * @return string|null
     */
    public static function restored_key(?string $key, bool $isback, bool $isalone, string $restoreid): ?string {
        return match (true) {
            !self::is_key($key) => null,
            $isback => $key,
            $isalone => null,
            default => md5($key . $restoreid),
        };
    }
}
