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

/**
 * The group an activity is for, and who that leaves out.
 *
 * Two questions, never one. {@see self::allows()}: may this person enter? Whoever sees all groups may. And
 * {@see self::only_members()}: who takes part? They do not, or every editing teacher would be absent from the
 * classes of every group.
 *
 * It is a rule of the plugin because an access restriction does not stop the teachers of the other groups: their role
 * ignores restrictions. Core asks it through {@see self::apply()} for pages, services, files and the calendar;
 * whatever makes a list of people, or writes to somebody, asks here.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_fence {
    /** @var int The activity is for everybody in the course. */
    public const EVERYBODY = 0;

    /** @var int The activity was for a group that did not come with it in a restore. */
    public const LOST = -1;

    /** @var \WeakMap|null Course information of a user => ids of the groups they are in, as keys. */
    private static ?\WeakMap $groupsof = null;

    /**
     * The group an activity is for.
     *
     * @param \stdClass $googlemeet Activity record, or a part of it that has the id.
     * @return int EVERYBODY, LOST, or a group id, whose group may be gone.
     */
    public static function group_of(\stdClass $googlemeet): int {
        global $DB;
        return (int)($googlemeet->groupid ?? $DB->get_field('googlemeet', 'groupid', ['id' => $googlemeet->id], MUST_EXIST));
    }

    /**
     * Whether a person may enter an activity for a group.
     *
     * A row in the group is not a way in: it stays when an enrolment is suspended, and a course open to guests
     * lets that person past the door of the course.
     *
     * @param int $groupid Group of the activity ({@see self::group_of()}).
     * @param \context_module $context Context of the activity.
     * @param int $userid User id; 0 is nobody, not the current user.
     * @return bool
     */
    public static function allows(int $groupid, \context_module $context, int $userid): bool {
        return $groupid === self::EVERYBODY
            || has_capability('moodle/site:accessallgroups', $context, $userid)
            || (self::is_member($groupid, $context, $userid) && self::has_place($context, $userid));
    }

    /**
     * Whether a person is in a group of the course of an activity.
     *
     * Read from the table: what core keeps of somebody's groups may leave out the ones with hidden members.
     *
     * @param int $groupid Group id.
     * @param \context_module $context Context of the activity.
     * @param int $userid User id.
     * @return bool
     */
    public static function is_member(int $groupid, \context_module $context, int $userid): bool {
        return $groupid > 0 && isset(self::read_groups((int)$context->get_course_context()->instanceid, $userid)[$groupid]);
    }

    /**
     * The people of a list who take part in an activity: all of them, or its group and the organiser who may enter it.
     *
     * @param \stdClass $googlemeet Activity record (id, course, creatoruserid).
     * @param \stdClass[] $users User id => user.
     * @return \stdClass[] In the same order.
     */
    public static function only_members(\stdClass $googlemeet, array $users): array {
        global $DB;

        $groupid = self::group_of($googlemeet);
        if ($groupid === self::EVERYBODY || !$users) {
            return $users;
        }
        $members = $DB->get_records_sql_menu(
            'SELECT DISTINCT gm.userid, 1 AS isin
               FROM {groups_members} gm
               JOIN {groups} g ON g.id = gm.groupid
              WHERE g.id = :groupid AND g.courseid = :courseid',
            ['groupid' => $groupid, 'courseid' => $googlemeet->course]
        );
        $organiserid = (int)($googlemeet->creatoruserid ?? 0);
        if (isset($users[$organiserid]) && !isset($members[$organiserid])) {
            $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, $googlemeet->course, false, MUST_EXIST);
            if (self::allows($groupid, \context_module::instance($cm->id), $organiserid)) {
                $members[$organiserid] = 1;
            }
        }
        return array_intersect_key($users, $members);
    }

    /**
     * Whether an activity is for a group that is gone: only who sees all groups enters, until they choose again.
     *
     * @param \stdClass $googlemeet Activity record (id, course).
     * @return bool
     */
    public static function is_closed(\stdClass $googlemeet): bool {
        global $DB;
        $groupid = self::group_of($googlemeet);
        return $groupid !== self::EVERYBODY
            && !$DB->record_exists('groups', ['id' => $groupid, 'courseid' => $googlemeet->course]);
    }

    /**
     * The name of the group of an activity, for a viewer who may know who is in it.
     *
     * @param \stdClass $googlemeet Activity record (id, course).
     * @param \context_module $context Its context.
     * @return string Plain text, '' for no group, one that is gone, or one the current user may not see.
     */
    public static function name(\stdClass $googlemeet, \context_module $context): string {
        global $DB;
        $groupid = self::group_of($googlemeet);
        $group = $groupid > 0 ? $DB->get_record('groups', ['id' => $groupid, 'courseid' => $googlemeet->course]) : null;
        return $group ? self::name_of($group, $context) : '';
    }

    /**
     * The name of a group of the course, for a viewer who may know who is in it.
     *
     * @param \stdClass $group Row of the group (id, name, visibility).
     * @param \context_module $context Context of an activity of its course.
     * @return string Plain text, '' for a group the current user may not see.
     */
    public static function name_of(\stdClass $group, \context_module $context): string {
        global $USER;
        $visible = match ((int)$group->visibility) {
            GROUPS_VISIBILITY_ALL => true,
            GROUPS_VISIBILITY_MEMBERS, GROUPS_VISIBILITY_OWN => self::is_member((int)$group->id, $context, (int)$USER->id),
            default => false,
        };
        return $visible || has_capability('moodle/course:viewhiddengroups', $context->get_course_context())
            ? format_string($group->name, true, ['context' => $context, 'escape' => false]) : '';
    }

    /**
     * Close an activity to whoever its group leaves out, in the course information core made for a user.
     *
     * It never opens what core closed. The restriction is set first: that call computes the access again, and gives it
     * to the roles that ignore restrictions, who are the ones to be kept out here.
     *
     * @param \cm_info $cm Course module, being built for the user of its course information.
     * @return void
     */
    public static function apply(\cm_info $cm): void {
        // Without the key the course cache is older than the group: ask, rather than take it for everybody's.
        $groupid = (int)($cm->customdata['groupid'] ?? self::group_of((object)['id' => $cm->instance]));
        if ($groupid === self::EVERYBODY) {
            return;
        }
        $context = $cm->context;
        $modinfo = $cm->get_modinfo();
        $userid = (int)$modinfo->get_user_id();
        if (has_capability('moodle/site:accessallgroups', $context, $userid)) {
            return;
        }
        // One read for all the activities of a course page.
        self::$groupsof ??= new \WeakMap();
        self::$groupsof[$modinfo] ??= self::read_groups((int)$cm->course, $userid);
        if (isset(self::$groupsof[$modinfo][$groupid]) && self::has_place($context, $userid)) {
            return;
        }
        $cm->set_available(false);
        $cm->set_user_visible(false);
        // Core still shows the name to a role that ignores restrictions; the description may name people.
        $cm->set_content('', true);
    }

    /**
     * Whether a person has an active place in the course, or may view it without one.
     *
     * @param \context_module $context Context of the activity.
     * @param int $userid User id.
     * @return bool
     */
    private static function has_place(\context_module $context, int $userid): bool {
        return is_enrolled($context, $userid, '', true) || has_capability('moodle/course:view', $context, $userid);
    }

    /**
     * The groups of a course somebody is in.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @return array Group id => anything.
     */
    private static function read_groups(int $courseid, int $userid): array {
        global $DB;
        return $DB->get_records_sql_menu(
            'SELECT g.id, g.courseid
               FROM {groups} g
              WHERE g.courseid = :courseid
                    AND EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.groupid = g.id AND gm.userid = :userid)',
            ['courseid' => $courseid, 'userid' => $userid]
        );
    }
}
