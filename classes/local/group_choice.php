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
 * Which group an activity may be given, when it is saved.
 *
 * What is recorded in an activity belongs to who took part in it, so the group stays once something was. And a room has
 * the people of one group: two activities for different people never share one, whoever saved them. The form shows
 * what {@see self::denied()} says, and the save asks it again.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_choice {
    /** @var string[] Fields of the choice. A save that leaves one out leaves it as it is. */
    public const FIELDS = ['groupid', 'guestallgroups'];

    /** @var array What an activity without a room has in the fields that say where its room and recordings come from. */
    public const NO_ROOM = [
        'url' => '',
        'creatoremail' => '',
        'creatoruserid' => 0,
        'recordingfilter' => null,
        'organisersince' => 0,
    ];

    /**
     * The groups the current user may give an activity to.
     *
     * All the groups of the course that take part in activities, for who sees all groups; else their own. Read from the
     * tables: core's lists leave out groups by who may see their members.
     *
     * @param \context $context Context of the activity, or of the course for a new one.
     * @param int $courseid Course id.
     * @return \stdClass[] Group id => group (id, name, visibility).
     */
    public static function usable(\context $context, int $courseid): array {
        global $DB, $USER;
        $where = 'g.courseid = :courseid AND g.participation = 1';
        $params = ['courseid' => $courseid];
        if (!has_capability('moodle/site:accessallgroups', $context)) {
            $where .= ' AND EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.groupid = g.id AND gm.userid = :userid)';
            $params['userid'] = (int)$USER->id;
        }
        return $DB->get_records_sql(
            "SELECT g.id, g.name, g.visibility FROM {groups} g WHERE $where ORDER BY g.name, g.id",
            $params
        );
    }

    /**
     * What the form offers. The group the activity has is always there, or a save that leaves it alone would lose it.
     *
     * @param \context $context Context of the activity, or of the course for a new one.
     * @param int $courseid Course id.
     * @param \stdClass|null $stored Activity record, null for a new one.
     * @return string[] Group id => label, as HTML. Only "everybody" when there is nothing to choose.
     */
    public static function options(\context $context, int $courseid, ?\stdClass $stored): array {
        global $DB;
        $options = [group_fence::EVERYBODY => get_string('group_everybody', 'googlemeet')];
        $groupid = $stored ? group_fence::group_of($stored) : group_fence::EVERYBODY;
        if ($stored && group_fence::is_closed($stored)) {
            $options[$groupid] = get_string('group_gone', 'googlemeet');
        }
        $groups = self::usable($context, $courseid);
        if (!isset($options[$groupid]) && !isset($groups[$groupid])) {
            $groups[$groupid] = $DB->get_record('groups', ['id' => $groupid], 'id, name', MUST_EXIST);
        }
        foreach ($groups as $group) {
            $options[(int)$group->id] = format_string($group->name, true, ['context' => $context]);
        }
        return $options;
    }

    /**
     * Whether something of the people of an activity is recorded in it already.
     *
     * A recording or an attendance counts even in the trash or erased: it was there. A class that began counts while the
     * activity has a room of its own, for its recording may still come.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return bool
     */
    public static function has_history(\stdClass $googlemeet): bool {
        global $DB;
        $of = ['googlemeetid' => $googlemeet->id];
        return $DB->record_exists('googlemeet_recordings', $of)
            || $DB->record_exists('googlemeet_attendance', $of)
            || (room_creation::need($googlemeet) === '' && $DB->record_exists_select(
                'googlemeet_events',
                'googlemeetid = :googlemeetid AND eventdate <= :now',
                $of + ['now' => time()]
            ));
    }

    /**
     * Whether a save gives another group to a copy that still has the room of its original.
     *
     * The room is of the people of the original: the copy is left without one, as if it was still to be created.
     *
     * @param \stdClass $stored Activity record before the save.
     * @param array $posted Fields being saved.
     * @return bool
     */
    public static function starts_over(\stdClass $stored, array $posted): bool {
        return self::group_after($stored, $posted) !== group_fence::group_of($stored)
            && room_creation::need($stored) === room_creation::NEED_COPY
            && self::room_after($stored, $posted) === self::room($stored->url);
    }

    /**
     * What a save may not do, as the current user.
     *
     * @param \stdClass|null $stored Activity record before the save, null for a new one.
     * @param array $posted Fields being saved; one that is absent is unchanged.
     * @param int $courseid Course id.
     * @return string[] Field => why, as plain text. Empty when the save may go on.
     */
    public static function denied(?\stdClass $stored, array $posted, int $courseid): array {
        $context = $stored
            ? \context_module::instance(get_coursemodule_from_instance('googlemeet', $stored->id, $courseid, false, MUST_EXIST)->id)
            : \context_course::instance($courseid);
        $before = $stored ? group_fence::group_of($stored) : group_fence::EVERYBODY;
        $after = self::group_after($stored, $posted);
        $changes = $after !== $before;

        if (
            $stored && array_key_exists('guestallgroups', $posted)
                && !empty($posted['guestallgroups']) !== !empty($stored->guestallgroups) && !creator::may_change_source($stored)
        ) {
            return ['guestallgroups' => get_string('meetingrules_changedenied', 'googlemeet')];
        }
        if ($changes) {
            $isclosed = $stored && group_fence::is_closed($stored);
            if (
                ($after !== group_fence::EVERYBODY && !isset(self::usable($context, $courseid)[$after]))
                    || ($isclosed && !has_capability('moodle/site:accessallgroups', $context))
            ) {
                return ['groupid' => get_string('group_notyours', 'googlemeet')];
            }
            if ($stored && !$isclosed && self::has_history($stored)) {
                return ['groupid' => get_string('group_frozen', 'googlemeet')];
            }
            if ($stored && self::starts_over($stored, $posted)) {
                return [];
            }
            if ($stored && !self::organiser_may($stored, $posted, $after)) {
                return ['groupid' => get_string('group_organiser', 'googlemeet')];
            }
        }
        $room = self::room_after($stored, $posted);
        $newroom = $room !== self::room($stored->url ?? '');
        if (($changes || $newroom) && self::has_others($room, (int)($stored->id ?? 0), $after)) {
            return [$newroom ? 'url' : 'groupid' => get_string('group_roomshared', 'googlemeet')];
        }
        return [];
    }

    /**
     * The group an activity has after a save.
     *
     * @param \stdClass|null $stored Activity record before the save, null for a new one.
     * @param array $posted Fields being saved.
     * @return int
     */
    private static function group_after(?\stdClass $stored, array $posted): int {
        return (int)($posted['groupid'] ?? ($stored ? group_fence::group_of($stored) : group_fence::EVERYBODY));
    }

    /**
     * The room an activity has after a save: one that is not an address is no change.
     *
     * @param \stdClass|null $stored Activity record before the save, null for a new one.
     * @param array $posted Fields being saved.
     * @return string '' for none.
     */
    private static function room_after(?\stdClass $stored, array $posted): string {
        return self::room($posted['url'] ?? '') ?: self::room($stored->url ?? '');
    }

    /**
     * A room address as the activity stores it.
     *
     * @param string|null $url Address.
     * @return string '' when it is none.
     */
    private static function room(?string $url): string {
        return (string)room_entry::clear_url($url);
    }

    /**
     * Whether whoever organises the activity after a save could do so for another group.
     *
     * The room, and the recordings of its classes, are in their Google account: with somebody who may not enter, the group
     * would get neither, nor could anybody else create a room for it.
     *
     * @param \stdClass $stored Activity record before the save.
     * @param array $posted Fields being saved.
     * @param int $groupid The new group.
     * @return bool
     */
    private static function organiser_may(\stdClass $stored, array $posted, int $groupid): bool {
        global $USER;
        $email = (string)($posted['creatoremail'] ?? '');
        $isnew = trim($email) !== '' && !creator::same_email($email, (string)$stored->creatoremail);
        $after = (object)[
            'id' => $stored->id,
            'groupid' => $groupid,
            'creatoremail' => $isnew ? $email : $stored->creatoremail,
            'creatoruserid' => $isnew ? creator::userid_for_email($email, creator::linked_email(), (int)$USER->id)
                : $stored->creatoruserid,
        ];
        // One who left the course, or is gone, keeps nobody from changing the group: that is said elsewhere.
        $problem = creator::problem($after, creator::resolve($after));
        return !in_array($problem, [creator::PROBLEM_GROUP, creator::PROBLEM_CAPABILITY], true);
    }

    /**
     * Whether a room is the one of an activity for other people.
     *
     * @param string $room Address, as stored.
     * @param int $googlemeetid The activity asking, 0 for a new one.
     * @param int $groupid Its group.
     * @return bool
     */
    public static function has_others(string $room, int $googlemeetid, int $groupid): bool {
        global $DB;
        $code = (string)\mod_googlemeet\client::extract_meeting_code($room);
        return $code !== '' && $DB->record_exists_select(
            'googlemeet',
            'id <> :id AND groupid <> :groupid AND ' . $DB->sql_like('url', ':code', false),
            ['id' => $googlemeetid, 'groupid' => $groupid, 'code' => '%' . $DB->sql_like_escape($code) . '%']
        );
    }
}
