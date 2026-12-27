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

use mod_googlemeet\local\access_list;
use mod_googlemeet\local\group_fence;

/**
 * Rows of the teacher attendance view and its export.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report {
    /** @var string Row of a matched participant. */
    public const ROW_PRESENT = 'present';
    /** @var string Participant not matched to a student. */
    public const ROW_UNMATCHED = 'unmatched';
    /** @var string Student who did not attend. */
    public const ROW_ABSENT = 'absent';

    /** @var string[] Whoever holds one of these in the activity runs the class rather than attends it. */
    public const STAFF_CAPABILITIES = ['mod/googlemeet:viewreports', 'moodle/grade:edit'];

    /**
     * Users a viewer may see in the attendance of this activity, or null when the viewer is not fenced.
     *
     * Mirrors {@see \mod_googlemeet\local\report_builder::is_fenced()}: the activity does not support
     * group mode (FEATURE_GROUPS is false, so the course module never carries its own mode), hence the
     * COURSE group mode decides, forced or not. In SEPARATEGROUPS a viewer without
     * moodle/site:accessallgroups only sees the members of their own course groups; a viewer in no
     * group sees nobody (an empty array).
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $viewerid User looking at the attendance.
     * @return array|null User id => true, or null when every user may be seen.
     */
    public static function fenced_userids(\stdClass $googlemeet, int $viewerid): ?array {
        global $DB;

        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $course = get_course($cm->course);
        if (
            (int)$course->groupmode !== SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', \context_module::instance($cm->id), $viewerid)
        ) {
            return null;
        }
        $groupids = array_keys(groups_get_all_groups($course->id, $viewerid, 0, 'g.id'));
        if (!$groupids) {
            return [];
        }
        // Plain membership, as report_builder::get_students() reads it through get_enrolled_users(): not
        // groups_get_groups_members(), which applies group visibility for the current user, not the viewer.
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $groupids));
        $userids = $DB->get_fieldset_sql("SELECT DISTINCT userid FROM {groups_members} WHERE groupid $insql", $params);
        return array_fill_keys(array_map('intval', $userids), true);
    }

    /**
     * Users a viewer may link a Meet participant to: who can be one, inside the viewer's fence, and the organiser.
     *
     * The staff of a class are shown to every viewer ({@see self::staff_rows()}), so an organiser whom somebody unlinked
     * by mistake can be linked again by whoever could unlink them.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $viewerid User doing the linking.
     * @return \stdClass[] id => user, as {@see service::get_matchable()}.
     */
    public static function link_candidates(\stdClass $googlemeet, int $viewerid): array {
        $matchable = service::get_matchable($googlemeet);
        $fence = self::fenced_userids($googlemeet, $viewerid);
        return $fence === null ? $matchable
            : array_intersect_key($matchable, $fence + [self::organiser_id($googlemeet) => true]);
    }

    /**
     * Students a viewer may link who are not expected ({@see self::let_in()}): never absent, but one may have visited.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $viewerid User doing the linking.
     * @return \stdClass[] id => user, as {@see service::get_candidates()}.
     */
    public static function link_visitors(\stdClass $googlemeet, int $viewerid): array {
        $candidates = self::link_candidates($googlemeet, $viewerid);
        $organiser = [self::organiser_id($googlemeet) => true];
        return array_diff_key($candidates, self::let_in($googlemeet, $candidates), self::staff($googlemeet), $organiser);
    }

    /**
     * Whether a viewer may set the Moodle user of one attendance row of a session.
     *
     * The row must be one the viewer is shown ({@see self::session_rows()}, {@see self::staff_rows()})
     * and the user, unless 0 (unlink), one of the viewer's {@see self::link_candidates()}: a fenced
     * teacher can neither unlink a participant of another group nor link anybody to a student outside
     * their groups; a row of another activity or session is never shown. The capability
     * (mod/googlemeet:manageattendance) is checked by the caller.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $eventid Session id.
     * @param int $attendanceid Attendance row id.
     * @param int $userid User to link (0 to unlink).
     * @param int $viewerid User doing the linking.
     * @return bool
     */
    public static function can_link(\stdClass $googlemeet, int $eventid, int $attendanceid, int $userid, int $viewerid): bool {
        $shown = array_merge(
            array_column(self::session_rows($googlemeet, $eventid, null, $viewerid), 'attendanceid'),
            array_column(self::staff_rows($googlemeet, $eventid, $viewerid), 'attendanceid')
        );
        if (!$attendanceid || !in_array($attendanceid, $shown, true)) {
            return false;
        }
        return $userid === 0 || isset(self::link_candidates($googlemeet, $viewerid)[$userid]);
    }

    /**
     * Build the rows of one session a viewer may see: present students, unmatched participants, absent students.
     *
     * Absent are the ones who could have come ({@see self::let_in()}), as the group and the restrictions are today.
     * Whoever came is present, let in by them or not.
     *
     * Staff ({@see self::staff()}) are never among them, present or absent: their rows are
     * {@see self::staff_rows()}. A viewer fenced to their own groups ({@see self::fenced_userids()})
     * only gets the present and absent rows of those groups' members. Unmatched participants belong
     * to no group yet: such a viewer only gets them with mod/googlemeet:manageattendance, which they
     * need in order to link them; a viewer who can only read the report does not see who else joined.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $eventid Session id.
     * @param \stdClass[]|null $candidates Students (defaults to service::get_candidates()).
     * @param int|null $viewerid User the rows are built for (defaults to the current user).
     * @return array[] Each: kind, userid, attendanceid, name, email, meetname, timejoined, timeleft,
     *                 durationseconds, sessions, matchedby, participanttype.
     */
    public static function session_rows(
        \stdClass $googlemeet,
        int $eventid,
        ?array $candidates = null,
        ?int $viewerid = null
    ): array {
        global $USER;

        $viewerid = $viewerid ?? (int)$USER->id;
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $candidates = self::let_in($googlemeet, $candidates ?? service::get_candidates($googlemeet));
        $attendance = service::get_attendance((int)$googlemeet->id, $eventid);
        $staff = self::staff_of_rows($googlemeet, $attendance);
        $present = [];
        $unmatched = [];
        $seen = [];
        foreach ($attendance as $row) {
            if ($row->userid && isset($staff[$row->userid])) {
                continue;
            }
            $item = [
                'kind' => $row->userid ? self::ROW_PRESENT : self::ROW_UNMATCHED,
                'userid' => (int)$row->userid,
                'attendanceid' => (int)$row->id,
                'name' => $row->userid && isset($row->firstname) ? fullname($row) : (string)$row->displayname,
                'email' => $row->userid ? (string)($row->useremail ?? '') : (string)($row->email ?? ''),
                'meetname' => (string)$row->displayname,
                'timejoined' => (int)$row->timejoined,
                'timeleft' => (int)$row->timeleft,
                'durationseconds' => (int)$row->durationseconds,
                'sessions' => (int)$row->sessions,
                'matchedby' => (string)$row->matchedby,
                'participanttype' => (string)$row->participanttype,
            ];
            if ($row->userid) {
                $seen[(int)$row->userid] = true;
                $present[] = $item;
            } else {
                $unmatched[] = $item;
            }
        }

        $absent = [];
        foreach ($candidates as $user) {
            if (isset($seen[(int)$user->id]) || isset($staff[$user->id])) {
                continue;
            }
            $absent[] = [
                'kind' => self::ROW_ABSENT,
                'userid' => (int)$user->id,
                'attendanceid' => 0,
                'name' => fullname($user),
                'email' => (string)$user->email,
                'meetname' => '',
                'timejoined' => 0,
                'timeleft' => 0,
                'durationseconds' => 0,
                'sessions' => 0,
                'matchedby' => '',
                'participanttype' => '',
            ];
        }
        \core_collator::asort_array_of_arrays_by_key($absent, 'name');

        $rows = array_merge($present, $unmatched, array_values($absent));
        $fence = self::fenced_userids($googlemeet, $viewerid);
        if ($fence === null) {
            return $rows;
        }
        $seeunmatched = self::sees_unmatched($cm, $viewerid);
        return array_values(array_filter($rows, static function (array $row) use ($fence, $seeunmatched): bool {
            return self::in_fence($row['userid'], $fence, $seeunmatched);
        }));
    }

    /**
     * The staff of the activity: enrolled users who hold one of {@see self::STAFF_CAPABILITIES} in its module.
     *
     * They run the class rather than attend it (teachers, non-editing teachers, enrolled managers, a
     * moderator role that grades without reading the reports), so the attendance lists them in a section
     * of their own ({@see self::staff_rows()}) and never among the students. Without $onlyactive a
     * suspended enrolment still counts, so that a row already read for such a user never lands among
     * the students.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param bool $onlyactive Only users whose enrolment is active.
     * @return \stdClass[] id => user (id, email and name fields).
     */
    public static function staff(\stdClass $googlemeet, bool $onlyactive = false): array {
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $fields = 'u.id, u.email, ' . implode(', ', array_map(
            static fn($f) => 'u.' . $f,
            \core_user\fields::get_name_fields()
        ));
        return get_enrolled_users(
            \context_module::instance($cm->id),
            self::STAFF_CAPABILITIES,
            0,
            $fields,
            null,
            0,
            0,
            $onlyactive
        );
    }

    /**
     * The staff who can be absent: their enrolment is active and they are expected ({@see self::let_in()}).
     *
     * @param \stdClass $googlemeet Activity record.
     * @return \stdClass[] As {@see self::staff()}.
     */
    protected static function expected_staff(\stdClass $googlemeet): array {
        return self::let_in($googlemeet, self::staff($googlemeet, true));
    }

    /**
     * The users who are expected: in the group of the activity ({@see group_fence::only_members()}), and not kept out by
     * its restrictions ({@see access_list::narrow()}).
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass[] $users id => user.
     * @return \stdClass[]
     */
    protected static function let_in(\stdClass $googlemeet, array $users): array {
        return access_list::narrow(
            get_fast_modinfo($googlemeet->course)->get_instance_of('googlemeet', $googlemeet->id),
            group_fence::only_members($googlemeet, $users)
        );
    }

    /**
     * The staff, and whoever among the users of these attendance rows ran the class and left it since.
     *
     * Somebody no longer enrolled still counts as staff when they are the activity's organiser or
     * hold one of {@see self::STAFF_CAPABILITIES} in it. This is the answer of today: what it was when a session was
     * read is kept in the row (googlemeet_attendance.isstaff), and is not asked here.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass[] $rows Attendance rows (userid).
     * @return \stdClass[] As {@see self::staff()}.
     */
    public static function staff_of_rows(\stdClass $googlemeet, array $rows): array {
        global $DB;

        $staff = self::staff($googlemeet);
        $userids = array_unique(array_map(static fn(\stdClass $row): int => (int)$row->userid, $rows));
        $others = array_filter($userids, static fn(int $userid): bool => $userid && !isset($staff[$userid]));
        if (!$others) {
            return $staff;
        }
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $others = array_diff($others, array_map('intval', array_keys(get_enrolled_users($context, '', 0, 'u.id'))));
        $organiserid = (int)($googlemeet->creatoruserid ?? 0);
        $left = array_filter($others, static fn(int $userid): bool => $userid === $organiserid
            || has_any_capability(self::STAFF_CAPABILITIES, $context, $userid));
        if (!$left) {
            return $staff;
        }
        $fields = 'id, email, ' . implode(', ', \core_user\fields::get_name_fields());
        return $staff + $DB->get_records_list('user', 'id', $left, '', $fields);
    }

    /**
     * The staff section of one session: the present staff and, for a viewer holding
     * mod/googlemeet:viewstaffattendance, the absent ones; the organiser first, then by name.
     *
     * No group fence applies: staff rows follow that capability, not the viewer's groups. Lateness is
     * counted in whole minutes from the session's scheduled start, 0 when on time.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $eventid Session id.
     * @param int|null $viewerid User the rows are built for (defaults to the current user).
     * @return array[] The keys of {@see self::session_rows()} plus roles (role names in the course),
     *                 organiser (bool) and minuteslate (null for an absent row).
     */
    public static function staff_rows(\stdClass $googlemeet, int $eventid, ?int $viewerid = null): array {
        global $DB, $USER;

        $viewerid = $viewerid ?? (int)$USER->id;
        $attendance = service::get_attendance((int)$googlemeet->id, $eventid);
        $staff = self::staff_of_rows($googlemeet, $attendance);
        if (!$staff) {
            return [];
        }
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $start = (int)$DB->get_field('googlemeet_events', 'eventdate', ['id' => $eventid, 'googlemeetid' => $googlemeet->id]);
        $roles = self::role_names($context, array_keys($staff));
        $organiserid = self::organiser_id($googlemeet);

        $rows = [];
        foreach ($attendance as $row) {
            if (!$row->userid || !isset($staff[$row->userid])) {
                continue;
            }
            $userid = (int)$row->userid;
            if (isset($rows[$userid])) {
                // Another account of the same person: its minutes are the ones the first does not hold.
                $rows[$userid]['timejoined'] = min($rows[$userid]['timejoined'], (int)$row->timejoined);
                $rows[$userid]['timeleft'] = max($rows[$userid]['timeleft'], (int)$row->timeleft);
                $rows[$userid]['durationseconds'] += (int)$row->durationseconds;
                $rows[$userid]['sessions'] += (int)$row->sessions;
                $rows[$userid]['minuteslate'] = self::minutes_late($rows[$userid]['timejoined'], $start);
                continue;
            }
            $rows[$userid] = [
                'kind' => self::ROW_PRESENT,
                'userid' => $userid,
                'attendanceid' => (int)$row->id,
                'name' => fullname($staff[$userid]),
                'email' => (string)$staff[$userid]->email,
                'roles' => $roles[$userid] ?? '',
                'organiser' => $userid === $organiserid,
                'meetname' => (string)$row->displayname,
                'timejoined' => (int)$row->timejoined,
                'timeleft' => (int)$row->timeleft,
                'durationseconds' => (int)$row->durationseconds,
                'sessions' => (int)$row->sessions,
                'matchedby' => (string)$row->matchedby,
                'participanttype' => (string)$row->participanttype,
                'minuteslate' => self::minutes_late((int)$row->timejoined, $start),
            ];
        }
        if (has_capability('mod/googlemeet:viewstaffattendance', $context, $viewerid)) {
            foreach (self::expected_staff($googlemeet) as $user) {
                $userid = (int)$user->id;
                if (isset($rows[$userid])) {
                    continue;
                }
                $rows[$userid] = [
                    'kind' => self::ROW_ABSENT,
                    'userid' => $userid,
                    'attendanceid' => 0,
                    'name' => fullname($user),
                    'email' => (string)$user->email,
                    'roles' => $roles[$userid] ?? '',
                    'organiser' => $userid === $organiserid,
                    'meetname' => '',
                    'timejoined' => 0,
                    'timeleft' => 0,
                    'durationseconds' => 0,
                    'sessions' => 0,
                    'matchedby' => '',
                    'participanttype' => '',
                    'minuteslate' => null,
                ];
            }
        }
        return self::organiser_first($rows);
    }

    /**
     * Per-staff summary over the activity's sessions whose attendance was read, for a viewer holding
     * mod/googlemeet:viewstaffattendance (empty for anyone else).
     *
     * A session is held when attendance read from Google is stored for it and it started by $now: one
     * emptied by a course reset or an erasure is not, one whose last new read failed still is. A
     * staff member attended it when its attendance has their row. Minutes add up the time in each
     * attended session; the average lateness is over the attended sessions only. Somebody whom the restrictions
     * of the activity keep out is listed for what they attended, and not at all when they attended nothing.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $now Sessions starting after this are left out.
     * @param int $viewerid User looking at the attendance.
     * @return array[] Each: userid, name, roles, organiser, attended, held, minutes, avglate (null
     *                 when nothing was attended); the organiser first, then by name.
     */
    public static function staff_summary(\stdClass $googlemeet, int $now, int $viewerid): array {
        global $DB;

        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        if (!has_capability('mod/googlemeet:viewstaffattendance', $context, $viewerid)) {
            return [];
        }
        $staff = self::staff($googlemeet, true);
        if (!$staff) {
            return [];
        }
        $held = $DB->get_records_sql_menu(
            "SELECT ge.id, ge.eventdate
               FROM {googlemeet_events} ge
               JOIN {googlemeet_attendance_sync} s ON s.eventid = ge.id
              WHERE ge.googlemeetid = :googlemeetid AND ge.eventdate <= :now
                    AND EXISTS (SELECT 1 FROM {googlemeet_attendance} a WHERE a.eventid = ge.id AND a.matchedby <> :erased)",
            ['googlemeetid' => (int)$googlemeet->id, 'erased' => service::MATCH_ERASED, 'now' => $now]
        );
        $stats = array_fill_keys(array_keys($staff), ['attended' => 0, 'seconds' => 0, 'late' => 0]);
        if ($held) {
            [$usql, $uparams] = $DB->get_in_or_equal(array_keys($staff), SQL_PARAMS_NAMED);
            $rs = $DB->get_recordset_sql(
                "SELECT a.id, a.userid, a.eventid, a.timejoined, a.durationseconds
                   FROM {googlemeet_attendance} a
                  WHERE a.googlemeetid = :googlemeetid AND a.userid $usql",
                $uparams + ['googlemeetid' => (int)$googlemeet->id]
            );
            $joined = [];
            foreach ($rs as $row) {
                if (!isset($held[$row->eventid])) {
                    continue;
                }
                $userid = (int)$row->userid;
                $eventid = (int)$row->eventid;
                $stats[$userid]['seconds'] += (int)$row->durationseconds;
                // Two accounts of one person in a session are one attendance, from the first join.
                $joined[$userid][$eventid] = min($joined[$userid][$eventid] ?? PHP_INT_MAX, (int)$row->timejoined);
            }
            $rs->close();
            foreach ($joined as $userid => $sessions) {
                $stats[$userid]['attended'] = count($sessions);
                foreach ($sessions as $eventid => $first) {
                    $stats[$userid]['late'] += self::minutes_late($first, (int)$held[$eventid]);
                }
            }
        }

        $roles = self::role_names($context, array_keys($staff));
        $organiserid = self::organiser_id($googlemeet);
        $expected = self::let_in($googlemeet, $staff);
        $summary = [];
        foreach ($staff as $user) {
            $userid = (int)$user->id;
            $stat = $stats[$userid];
            if (!$stat['attended'] && !isset($expected[$userid])) {
                continue;
            }
            $summary[$userid] = [
                'userid' => $userid,
                'name' => fullname($user),
                'roles' => $roles[$userid] ?? '',
                'organiser' => $userid === $organiserid,
                'attended' => $stat['attended'],
                'held' => count($held),
                'minutes' => (int)round($stat['seconds'] / MINSECS),
                'avglate' => $stat['attended'] ? round($stat['late'] / $stat['attended'], 1) : null,
            ];
        }
        return self::organiser_first($summary);
    }

    /**
     * Whole minutes between the scheduled start and the first join, 0 when on time or early.
     *
     * @param int $timejoined First join.
     * @param int $start Scheduled start of the session.
     * @return int
     */
    public static function minutes_late(int $timejoined, int $start): int {
        return $timejoined > $start ? intdiv($timejoined - $start, MINSECS) : 0;
    }

    /**
     * Id of the activity's organiser ({@see \mod_googlemeet\local\creator::resolve()}), 0 when there is none.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return int
     */
    protected static function organiser_id(\stdClass $googlemeet): int {
        $organiser = \mod_googlemeet\local\creator::resolve($googlemeet);
        return $organiser ? (int)$organiser->id : 0;
    }

    /**
     * Rows sorted by name with the organiser's row moved first.
     *
     * @param array[] $rows Rows with name and organiser keys.
     * @return array[] The rows, reindexed.
     */
    protected static function organiser_first(array $rows): array {
        \core_collator::asort_array_of_arrays_by_key($rows, 'name');
        $first = array_filter($rows, static fn(array $row): bool => $row['organiser']);
        $others = array_filter($rows, static fn(array $row): bool => !$row['organiser']);
        return array_merge(array_values($first), array_values($others));
    }

    /**
     * Names of the roles each user holds in the module and its parent contexts, as plain text.
     *
     * role_get_names() returns format_string() output (HTML-escaped); the callers want the plain
     * spelling, which Mustache and the export escape once themselves.
     *
     * @param \context $context Module context.
     * @param int[] $userids Users.
     * @return string[] userid => "Role, Role".
     */
    protected static function role_names(\context $context, array $userids): array {
        if (!$userids) {
            return [];
        }
        $names = role_get_names($context, ROLENAME_ALIAS, true);
        $out = [];
        foreach (get_users_roles($context, $userids) as $userid => $assignments) {
            $list = [];
            foreach ($assignments as $assignment) {
                if (isset($names[$assignment->roleid])) {
                    $list[(int)$assignment->roleid] = html_entity_decode(
                        $names[$assignment->roleid],
                        ENT_QUOTES | ENT_HTML5,
                        'UTF-8'
                    );
                }
            }
            $out[(int)$userid] = implode(', ', $list);
        }
        return $out;
    }

    /**
     * Past sessions of the activity for a viewer, with match counts over the participants that viewer is shown.
     *
     * The list itself is not fenced: sessions belong to the activity, not to a group, so every viewer
     * of the report lists (and may open) every session. The stored counts of a session
     * (googlemeet_attendance_sync participants and matched) cover everybody who joined, so for a
     * viewer fenced to their own groups both are recounted from the attendance rows with the
     * predicate {@see self::session_rows()} filters its rows by ({@see self::in_fence()}), plus the
     * staff rows, which no group fences ({@see self::staff_rows()}).
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $now Sessions starting after this are left out.
     * @param int $viewerid User looking at the attendance.
     * @return \stdClass[] id => session, as {@see service::get_sessions()}.
     */
    public static function sessions(\stdClass $googlemeet, int $now, int $viewerid): array {
        global $DB;

        $sessions = service::get_sessions((int)$googlemeet->id, $now);
        $fence = self::fenced_userids($googlemeet, $viewerid);
        if ($fence === null || !$sessions) {
            return $sessions;
        }
        foreach ($sessions as $session) {
            $session->participants = 0;
            $session->matched = 0;
        }
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        $seeunmatched = self::sees_unmatched($cm, $viewerid);
        $rows = $DB->get_records_select(
            'googlemeet_attendance',
            'googlemeetid = :googlemeetid AND matchedby <> :erased',
            ['googlemeetid' => $googlemeet->id, 'erased' => service::MATCH_ERASED],
            '',
            'id, eventid, userid'
        );
        $staff = self::staff_of_rows($googlemeet, $rows);
        foreach ($rows as $row) {
            $userid = (int)$row->userid;
            if (!isset($sessions[$row->eventid])) {
                continue;
            }
            if (!isset($staff[$userid]) && !self::in_fence($userid, $fence, $seeunmatched)) {
                continue;
            }
            $sessions[$row->eventid]->participants++;
            if ($userid) {
                $sessions[$row->eventid]->matched++;
            }
        }
        return $sessions;
    }

    /**
     * Whether a fenced viewer is shown the unmatched participants: only to link them, so only with
     * mod/googlemeet:manageattendance.
     *
     * @param \stdClass|\cm_info $cm Course-module of the activity.
     * @param int $viewerid User looking at the attendance.
     * @return bool
     */
    protected static function sees_unmatched($cm, int $viewerid): bool {
        return has_capability('mod/googlemeet:manageattendance', \context_module::instance($cm->id), $viewerid);
    }

    /**
     * Whether a fenced viewer is shown an attendance row or a student: the one predicate behind both the
     * rows ({@see self::session_rows()}) and the counts ({@see self::sessions()}) of such a viewer.
     *
     * @param int $userid Matched or absent user; 0 for an unmatched participant.
     * @param array $fence User id => true, from {@see self::fenced_userids()}.
     * @param bool $seeunmatched Result of {@see self::sees_unmatched()} for the viewer.
     * @return bool
     */
    protected static function in_fence(int $userid, array $fence, bool $seeunmatched): bool {
        return $userid === 0 ? $seeunmatched : isset($fence[$userid]);
    }

    /**
     * Label of a fetch status ('none' when the session was never queued).
     *
     * @param string|null $status Status.
     * @return string
     */
    public static function status_label(?string $status): string {
        return match ($status) {
            service::STATUS_PENDING => get_string('attendance_status_pending', 'googlemeet'),
            service::STATUS_DONE => get_string('attendance_status_done', 'googlemeet'),
            service::STATUS_NODATA => get_string('attendance_status_nodata', 'googlemeet'),
            service::STATUS_SCOPE => get_string('attendance_status_scope', 'googlemeet'),
            service::STATUS_ERROR => get_string('attendance_status_error', 'googlemeet'),
            default => get_string('attendance_status_none', 'googlemeet'),
        };
    }

    /**
     * Label of a report row kind, safe in HTML and in an export.
     *
     * @param string $kind self::ROW_* value.
     * @return string The localised label; an unknown value cleaned to PARAM_ALPHANUMEXT.
     */
    public static function kind_label(string $kind): string {
        return match ($kind) {
            self::ROW_PRESENT => get_string('attendance_kind_present', 'googlemeet'),
            self::ROW_UNMATCHED => get_string('attendance_kind_unmatched', 'googlemeet'),
            self::ROW_ABSENT => get_string('attendance_kind_absent', 'googlemeet'),
            default => clean_param($kind, PARAM_ALPHANUMEXT),
        };
    }

    /**
     * Label of how a participant joined Meet (googlemeet_attendance.participanttype), safe in HTML.
     *
     * @param string $type signedin, anonymous or phone.
     * @return string The localised label; an unknown value cleaned to PARAM_ALPHANUMEXT.
     */
    public static function participanttype_label(string $type): string {
        return match ($type) {
            'signedin' => get_string('attendance_type_signedin', 'googlemeet'),
            'anonymous' => get_string('attendance_type_anonymous', 'googlemeet'),
            'phone' => get_string('attendance_type_phone', 'googlemeet'),
            default => clean_param($type, PARAM_ALPHANUMEXT),
        };
    }

    /**
     * Label of how a participant was matched to a user ({@see service} sets the values), safe in HTML.
     *
     * @param string $matchedby Match method; '' when the row was never matched.
     * @return string The localised label; '' for ''; an unknown value cleaned to PARAM_ALPHANUMEXT.
     */
    public static function matchedby_label(string $matchedby): string {
        return match ($matchedby) {
            '' => '',
            'email' => get_string('attendance_matchedby_email', 'googlemeet'),
            'googleuser' => get_string('attendance_matchedby_googleuser', 'googlemeet'),
            'name' => get_string('attendance_matchedby_name', 'googlemeet'),
            service::MATCH_ORGANISER => get_string('attendance_matchedby_organiser', 'googlemeet'),
            service::MATCH_ACCOUNT => get_string('attendance_matchedby_account', 'googlemeet'),
            service::MATCH_MANUAL => get_string('attendance_matchedby_manual', 'googlemeet'),
            service::MATCH_UNLINKED => get_string('attendance_matchedby_unlinked', 'googlemeet'),
            default => clean_param($matchedby, PARAM_ALPHANUMEXT),
        };
    }

    /**
     * Whether the current user is shown the e-mail of other people here: the site lists it among the
     * identity fields (showuseridentity) and they hold moodle/site:viewuseridentity.
     *
     * @param \context $context Module context.
     * @return bool
     */
    public static function shows_email(\context $context): bool {
        return in_array('email', \core_user\fields::get_identity_fields($context), true);
    }

    /**
     * Neutralise spreadsheet formulas in exported text (a Meet display name is chosen by the participant).
     *
     * @param string $value
     * @return string
     */
    public static function safe_cell(string $value): string {
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            return "'" . $value;
        }
        return $value;
    }

    /**
     * Export columns and rows.
     *
     * The e-mail column is only included for whom {@see self::shows_email()} allows it. The role
     * column holds the course roles of a staff row ({@see self::staff_rows()}) and is empty for a
     * student or unmatched row; which staff rows are exported is the caller's choice (staff_rows()
     * already leaves the absent staff out for a viewer without mod/googlemeet:viewstaffattendance).
     *
     * @param array[] $rows Rows from staff_rows() and session_rows(), with their clicks when known ({@see clicks::add()}).
     * @param \context|null $context Module context (null: no e-mail column).
     * @return array ['columns' => [...], 'rows' => [[...], ...]]
     */
    public static function export_table(array $rows, ?\context $context = null): array {
        $showemail = $context && self::shows_email($context);
        $showclicks = clicks::any($rows);
        $columns = [
            'name' => get_string('attendance_col_name', 'googlemeet'),
            'email' => get_string('email'),
            'role' => get_string('attendance_col_role', 'googlemeet'),
            'status' => get_string('attendance_col_status', 'googlemeet'),
            'meetname' => get_string('attendance_col_meetname', 'googlemeet'),
            'clicked' => get_string('attendance_col_clicked', 'googlemeet'),
            'joined' => get_string('attendance_col_joined', 'googlemeet'),
            'left' => get_string('attendance_col_left', 'googlemeet'),
            'minutes' => get_string('attendance_col_minutes', 'googlemeet'),
            'sessions' => get_string('attendance_col_sessions', 'googlemeet'),
        ];
        if (!$showemail) {
            unset($columns['email']);
        }
        if (!$showclicks) {
            unset($columns['clicked']);
        }
        $out = [];
        foreach ($rows as $row) {
            $line = [
                self::safe_cell((string)$row['name']),
                self::safe_cell((string)$row['email']),
                self::safe_cell((string)($row['roles'] ?? '')),
                self::kind_label((string)$row['kind']),
                self::safe_cell((string)$row['meetname']),
                !empty($row['clicked']) ? userdate($row['clicked'], '%Y-%m-%d %H:%M') : '',
                $row['timejoined'] ? userdate($row['timejoined'], '%Y-%m-%d %H:%M') : '',
                $row['timeleft'] ? userdate($row['timeleft'], '%Y-%m-%d %H:%M') : '',
                (int)round($row['durationseconds'] / 60),
                $row['sessions'],
            ];
            if (!$showemail) {
                unset($line[1]);
            }
            if (!$showclicks) {
                unset($line[5]);
            }
            $out[] = array_values($line);
        }
        return ['columns' => $columns, 'rows' => $out];
    }
}
