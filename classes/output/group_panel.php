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

namespace mod_googlemeet\output;

use mod_googlemeet\client;
use mod_googlemeet\local\class_recordings;
use mod_googlemeet\local\group_changes;
use mod_googlemeet\local\group_criteria;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\group_set;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\recording_format;
use mod_googlemeet\local\room_creation;
use mod_googlemeet\local\schedule;
use mod_googlemeet\local\schedule_zone;
use stdClass;

/**
 * The activities of a set side by side: the group of each one, its next class, its room and its last recording.
 *
 * What the rows have in common is read once for all of them. Nothing is written, and nothing is asked of Google.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_panel {
    /**
     * Context of the template mod_googlemeet/group_panel.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param string $result How the last attempt to create a room ended ({@see room_creation::create()}), '' for none.
     * @param int $resultcmid Course module of the activity it was for.
     * @param client|null $client Google client of the viewer, made here by default.
     * @return array
     */
    public static function context(
        stdClass $googlemeet,
        \context_module $context,
        string $result = '',
        int $resultcmid = 0,
        ?client $client = null
    ): array {
        global $DB;

        $client = $client ?? new client();
        $shown = group_set::visible($googlemeet);
        $ids = array_map('intval', array_column($shown, 'id'));
        $groups = $DB->get_records('groups', ['courseid' => $googlemeet->course], '', 'id, name, visibility');
        $next = self::next_classes($shown);
        $recorded = self::last_recordings($ids);
        $organisers = self::organisers($shown);
        $needs = array_map(static fn(stdClass $member): string => room_creation::need($member), $shown);
        $roomless = array_intersect_key($shown, array_filter(
            $needs,
            static fn(string $need): bool => $need === room_creation::NEED_NONE
        ));
        $rules = meeting_rules::waiting(array_map('intval', array_column($roomless, 'id')));

        $creatable = [];
        foreach ($shown as $cmid => $member) {
            $creatable[$cmid] = $client->enabled && $needs[$cmid] === room_creation::NEED_NONE && isset($next[$member->id])
                && room_creation::may_create($member, \context_module::instance($cmid));
        }
        $isoffered = in_array(true, $creatable, true);
        $islogged = $isoffered && $client->check_login();
        $account = $islogged ? $client->get_email() : '';

        $rows = [];
        $hasclosed = false;
        foreach ($shown as $cmid => $member) {
            $id = (int)$member->id;
            $groupid = group_fence::group_of($member);
            $isclosed = $groupid !== group_fence::EVERYBODY && !isset($groups[$groupid]);
            $hasclosed = $hasclosed || $isclosed;
            $rows[] = [
                'cmid' => $cmid,
                'group' => self::group_name($member, $groups, $context),
                'chooseurl' => $isclosed && has_capability('moodle/course:manageactivities', \context_module::instance($cmid))
                    ? (new \moodle_url('/course/modedit.php', ['update' => $cmid, 'return' => 1]))->out(false) : '',
                'activity' => format_string($member->name, true, ['context' => $context, 'escape' => false]),
                'url' => (new \moodle_url('/mod/googlemeet/view.php', ['id' => $cmid]))->out(false),
                'nextclass' => isset($next[$id]) ? recording_format::short_date($next[$id], 'strftimedmyhm')
                    : get_string('groupset_noclass', 'googlemeet'),
                'isready' => $needs[$cmid] === '',
                'iscopy' => $needs[$cmid] === room_creation::NEED_COPY,
                'isroomless' => $needs[$cmid] === room_creation::NEED_NONE,
                'organiser' => $needs[$cmid] === '' && isset($organisers[(int)$member->creatoruserid])
                    ? get_string('groupset_organiser', 'googlemeet', $organisers[(int)$member->creatoruserid]) : '',
                'rules' => implode('; ', $rules[$id] ?? []),
                'cancreate' => $islogged && $creatable[$cmid],
                'error' => $cmid === $resultcmid && $needs[$cmid] !== '' ? room_creation::result_text($result, $islogged) : '',
                'created' => $cmid === $resultcmid && $needs[$cmid] === '' ? room_creation::created_text($member, $result) : '',
                'lastrecording' => isset($recorded[$id]) ? recording_format::short_date($recorded[$id], 'strftimedmy') : '',
            ];
        }

        $mayadd = group_set::may_add($googlemeet, $context, $client);
        $missing = self::missing($googlemeet, $context, $mayadd);
        return [
            'id' => $context->instanceid,
            'sesskey' => sesskey(),
            'formaction' => (new \moodle_url('/mod/googlemeet/groups.php'))->out(false),
            'rows' => $rows,
            'account' => $account === '' ? '' : get_string('groupset_account', 'googlemeet', $account),
            'loginpopup' => $isoffered && !$islogged ? $client->print_login_popup() : '',
            'hasmissing' => (bool)$missing,
            'missing' => $missing,
            'hasclosed' => $hasclosed,
            'criteria' => group_criteria::warning((int)$googlemeet->course),
            'changeurl' => group_changes::may_give($context) && group_changes::targets($googlemeet)
                ? group_change::url($context)->out(false) : '',
            'addurl' => $mayadd && $missing
                ? (new \moodle_url('/mod/googlemeet/groups_add.php', ['id' => $context->instanceid]))->out(false) : '',
        ];
    }

    /**
     * The group of an activity, as whoever sees all of them reads it.
     *
     * @param stdClass $member Activity record.
     * @param stdClass[] $groups Groups of the course, by id.
     * @param \context_module $context Context of an activity of the course.
     * @return string Plain text.
     */
    public static function group_name(stdClass $member, array $groups, \context_module $context): string {
        $groupid = group_fence::group_of($member);
        if ($groupid === group_fence::EVERYBODY) {
            return get_string('group_everybody', 'googlemeet');
        }
        if (!isset($groups[$groupid])) {
            return get_string('group_gone', 'googlemeet');
        }
        return group_fence::name_of($groups[$groupid], $context) ?: get_string('groupset_hidden', 'googlemeet');
    }

    /**
     * The first class of each activity that is neither over nor cancelled.
     *
     * @param stdClass[] $members Activity records.
     * @return int[] Activity id => when it starts.
     */
    private static function next_classes(array $members): array {
        global $DB;
        if (!$members) {
            return [];
        }
        $byid = array_column($members, null, 'id');
        [$insql, $params] = $DB->get_in_or_equal(array_keys($byid), SQL_PARAMS_NAMED);
        $cancelled = [];
        foreach ($DB->get_records_select('googlemeet_cancelled', "googlemeetid $insql", $params) as $date) {
            $date->timezone = schedule_zone::of($byid[$date->googlemeetid]);
            $cancelled[$date->googlemeetid][] = $date;
        }
        $next = [];
        $classes = $DB->get_recordset_select(
            'googlemeet_events',
            "googlemeetid $insql AND eventdate + duration > :now",
            $params + ['now' => \core\di::get(\core\clock::class)->time()],
            'eventdate, id',
            'id, googlemeetid, eventdate'
        );
        foreach ($classes as $class) {
            $id = (int)$class->googlemeetid;
            if (!isset($next[$id]) && schedule::is_cancelled((int)$class->eventdate, $cancelled[$id] ?? []) === false) {
                $next[$id] = (int)$class->eventdate;
            }
        }
        $classes->close();
        return $next;
    }

    /**
     * When the last class recording students can see is of.
     *
     * @param int[] $ids Activity ids.
     * @return int[] Activity id => time.
     */
    private static function last_recordings(array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        return array_map('intval', $DB->get_records_sql_menu(
            'SELECT r.googlemeetid, MAX(r.createdtime) AS lasttime
               FROM {googlemeet_recordings} r
              WHERE r.googlemeetid ' . $insql . ' AND ' . class_recordings::sql('r') . '
           GROUP BY r.googlemeetid',
            $params
        ));
    }

    /**
     * The names of the organisers.
     *
     * @param stdClass[] $members Activity records.
     * @return string[] User id => full name.
     */
    private static function organisers(array $members): array {
        global $DB;
        $ids = array_unique(array_filter(array_map('intval', array_column($members, 'creatoruserid'))));
        $fields = implode(',', ['id', ...\core_user\fields::get_name_fields()]);
        $users = $DB->get_records_list('user', 'id', $ids, '', $fields);
        return array_map(static fn(stdClass $user): string => fullname($user), $users);
    }

    /**
     * The groups without an activity in the set, with the ones they have outside it.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param bool $mayadd Whether the user may add activities, and so chooses among all the groups.
     * @return array[] group and elsewhere, as plain text.
     */
    private static function missing(stdClass $googlemeet, \context_module $context, bool $mayadd): array {
        global $DB;
        $missing = group_set::missing($googlemeet);
        if (!$missing) {
            return [];
        }
        $elsewhere = [];
        $modinfo = get_fast_modinfo($googlemeet->course);
        $cms = $modinfo->get_instances_of('googlemeet');
        foreach ($DB->get_records_list('googlemeet', 'groupid', array_keys($missing), 'id', 'id, groupid') as $other) {
            if (!empty($cms[$other->id]->uservisible)) {
                $elsewhere[$other->groupid][] = $cms[$other->id]->get_formatted_name(['escape' => false]);
            }
        }
        $list = [];
        foreach ($missing as $groupid => $group) {
            $name = group_fence::name_of($group, $context);
            if ($name === '' && $mayadd) {
                $name = format_string($group->name, true, ['context' => $context, 'escape' => false]);
            }
            if ($name !== '') {
                $list[] = [
                    'group' => $name,
                    'elsewhere' => empty($elsewhere[$groupid]) ? ''
                        : get_string('groupset_elsewhere', 'googlemeet', implode(', ', $elsewhere[$groupid])),
                ];
            }
        }
        return $list;
    }
}
