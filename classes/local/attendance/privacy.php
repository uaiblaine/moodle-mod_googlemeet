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

use core_privacy\local\metadata\collection;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy API parts of the attendance read from Google Meet, called from {@see \mod_googlemeet\privacy\provider}.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class privacy {
    /**
     * Declare the stored data.
     *
     * A participant no Moodle user matched is stored with userid 0 beside the name, e-mail and
     * Google id Google returned. Per-user requests read only the recorded userid, never an e-mail
     * match: Moodle e-mails need not be unique and change, the matcher already compared e-mails
     * when it stored the row, and a teacher may have unlinked that participant on purpose
     * ({@see service::match()}, {@see service::MATCH_UNLINKED}). Those rows go with the activity,
     * a course reset or a context-wide privacy deletion.
     *
     * @param collection $collection Collection.
     * @return void
     */
    public static function add_metadata(collection $collection): void {
        $collection->add_database_table('googlemeet_attendance', [
            'userid' => 'privacy:metadata:googlemeet_attendance:userid',
            'eventid' => 'privacy:metadata:googlemeet_attendance:eventid',
            'email' => 'privacy:metadata:googlemeet_attendance:email',
            'displayname' => 'privacy:metadata:googlemeet_attendance:displayname',
            'googleuserid' => 'privacy:metadata:googlemeet_attendance:googleuserid',
            'participanttype' => 'privacy:metadata:googlemeet_attendance:participanttype',
            'matchedby' => 'privacy:metadata:googlemeet_attendance:matchedby',
            'timejoined' => 'privacy:metadata:googlemeet_attendance:timejoined',
            'timeleft' => 'privacy:metadata:googlemeet_attendance:timeleft',
            'durationseconds' => 'privacy:metadata:googlemeet_attendance:durationseconds',
            'sessions' => 'privacy:metadata:googlemeet_attendance:sessions',
            'spans' => 'privacy:metadata:googlemeet_attendance:spans',
            'isstaff' => 'privacy:metadata:googlemeet_attendance:isstaff',
            'timecreated' => 'privacy:metadata:googlemeet_attendance:timecreated',
            'timemodified' => 'privacy:metadata:googlemeet_attendance:timemodified',
        ], 'privacy:metadata:googlemeet_attendance');
        $collection->add_external_location_link('googlemeet_meetapi', [
            'displayname' => 'privacy:metadata:googlemeet_meetapi:displayname',
        ], 'privacy:metadata:googlemeet_meetapi');
        $collection->add_user_preference(scope::PREF_GRANTED, 'privacy:metadata:preference:meetscope');
        $collection->add_user_preference(scope::PREF_SETTINGS, 'privacy:metadata:preference:settingsscope');
    }

    /**
     * Add the contexts where the user has attendance.
     *
     * @param contextlist $contextlist Context list.
     * @param int $userid User id.
     * @return void
     */
    public static function add_contexts(contextlist $contextlist, int $userid): void {
        $sql = "SELECT c.id
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {googlemeet_attendance} ga ON ga.googlemeetid = cm.instance
                 WHERE ga.userid = :userid";
        $contextlist->add_from_sql($sql, ['contextlevel' => CONTEXT_MODULE, 'modname' => 'googlemeet', 'userid' => $userid]);
    }

    /**
     * Add the users with attendance in a module context.
     *
     * @param userlist $userlist User list.
     * @return void
     */
    public static function add_users(userlist $userlist): void {
        $sql = "SELECT ga.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {googlemeet_attendance} ga ON ga.googlemeetid = cm.instance
                 WHERE cm.id = :cmid AND ga.userid > 0";
        $userlist->add_from_sql('userid', $sql, ['modname' => 'googlemeet', 'cmid' => $userlist->get_context()->instanceid]);
    }

    /**
     * Export the user's attendance in the approved contexts.
     *
     * @param int $userid User id.
     * @param int[] $contextids Approved context ids.
     * @return void
     */
    public static function export(int $userid, array $contextids): void {
        global $DB;

        if (!$contextids) {
            return;
        }
        [$csql, $cparams] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED);
        $sql = "SELECT ga.id, cm.id AS cmid, ge.eventdate, ga.displayname, ga.email, ga.googleuserid, ga.participanttype,
                       ga.matchedby, ga.timejoined, ga.timeleft, ga.durationseconds, ga.sessions, ga.spans, ga.isstaff,
                       ga.timecreated, ga.timemodified
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {googlemeet_attendance} ga ON ga.googlemeetid = cm.instance
             LEFT JOIN {googlemeet_events} ge ON ge.id = ga.eventid
                 WHERE c.id {$csql} AND ga.userid = :userid
              ORDER BY cm.id, ga.timejoined";
        $grouped = [];
        foreach (
            $DB->get_records_sql($sql, ['contextlevel' => CONTEXT_MODULE, 'modname' => 'googlemeet',
                'userid' => $userid] + $cparams) as $row
        ) {
            $grouped[(int)$row->cmid][] = [
                'session' => $row->eventdate ? transform::datetime($row->eventdate) : '',
                'meetname' => $row->displayname,
                'email' => $row->email,
                'googleuserid' => $row->googleuserid,
                'participanttype' => report::participanttype_label((string)$row->participanttype),
                'matchedby' => report::matchedby_label((string)$row->matchedby),
                'timejoined' => transform::datetime($row->timejoined),
                'timeleft' => transform::datetime($row->timeleft),
                'durationseconds' => (int)$row->durationseconds,
                'sessions' => (int)$row->sessions,
                'spans' => array_map(
                    static fn(array $pass): array => array_map([transform::class, 'datetime'], $pass),
                    passes::decode($row->spans, (int)$row->timejoined) ?? []
                ),
                'isstaff' => $row->isstaff === null ? '' : transform::yesno((int)$row->isstaff),
                'timecreated' => transform::datetime($row->timecreated),
                'timemodified' => transform::datetime($row->timemodified),
            ];
        }
        foreach ($grouped as $cmid => $sessions) {
            writer::with_context(\context_module::instance($cmid))->export_data(
                [get_string('privacy:attendance', 'googlemeet')],
                (object)['sessions' => $sessions]
            );
        }
    }

    /**
     * Export when the Google Meet permissions were granted.
     *
     * @param int $userid User id.
     * @return void
     */
    public static function export_preferences(int $userid): void {
        $preferences = [
            scope::PREF_GRANTED => get_string('privacy:metadata:preference:meetscope', 'googlemeet'),
            scope::PREF_SETTINGS => get_string('privacy:metadata:preference:settingsscope', 'googlemeet'),
        ];
        foreach ($preferences as $name => $description) {
            $value = get_user_preferences($name, null, $userid);
            if ($value !== null) {
                $time = $value ? transform::datetime((int)$value) : '0';
                writer::export_user_preference('mod_googlemeet', $name, $time, $description);
            }
        }
    }

    /**
     * Delete attendance of an activity, optionally only for some users.
     *
     * An erased participant leaves an empty row ({@see service::MATCH_ERASED}): no user, name, e-mail,
     * Google id or time, only a keyed hash of what identified them in the session, so that a later read
     * of that session, which a teacher asks without knowing about the erasure, does not store them
     * again ({@see service::store()}). Those rows go with the activity only.
     *
     * For everyone, the unmatched participants (userid 0) go too, and the fetch state is marked
     * done and emptied, so the task does not read the deleted sessions from Google again; a teacher who
     * asks for one decides to have it back.
     *
     * @param int $googlemeetid Activity id.
     * @param int[]|null $userids Users, or null for everyone.
     * @return int Participants deleted.
     * @throws \moodle_exception attendance_busy when the activity's attendance stays locked.
     */
    public static function delete(int $googlemeetid, ?array $userids = null): int {
        return service::with_lock($googlemeetid, static function () use ($googlemeetid, $userids): int {
            global $DB;

            if ($userids === null) {
                $select = 'googlemeetid = :googlemeetid AND matchedby <> :erased';
                $params = ['googlemeetid' => $googlemeetid, 'erased' => service::MATCH_ERASED];
                $count = $DB->count_records_select('googlemeet_attendance', $select, $params);
                $DB->delete_records_select('googlemeet_attendance', $select, $params);
                $DB->execute(
                    "UPDATE {googlemeet_attendance_sync}
                        SET status = :done, participants = 0, matched = 0, message = NULL, nextattempt = 0
                      WHERE googlemeetid = :googlemeetid",
                    ['done' => service::STATUS_DONE, 'googlemeetid' => $googlemeetid]
                );
                return $count;
            }
            // Zero is every unmatched participant, never a user.
            $userids = array_filter(array_map('intval', $userids));
            if (!$userids) {
                return 0;
            }
            [$usql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            $rows = $DB->get_records_select(
                'googlemeet_attendance',
                "googlemeetid = :googlemeetid AND userid $usql",
                ['googlemeetid' => $googlemeetid] + $params
            );
            foreach ($rows as $row) {
                $DB->update_record('googlemeet_attendance', (object)[
                    'id' => $row->id,
                    'userid' => 0,
                    'email' => null,
                    'displayname' => null,
                    'googleuserid' => self::erased_id(service::person_key((array)$row)),
                    'participanttype' => 'signedin',
                    'matchedby' => service::MATCH_ERASED,
                    'timejoined' => 0,
                    'timeleft' => 0,
                    'durationseconds' => 0,
                    'sessions' => 0,
                    'spans' => null,
                    'isstaff' => null,
                    'timecreated' => 0,
                    'timemodified' => 0,
                ]);
            }
            service::recount($googlemeetid);
            return count($rows);
        });
    }

    /**
     * What an erased participant's row keeps in place of their Google id: a hash only this site can compute.
     *
     * @param string $personkey Identity in the session ({@see service::person_key()}).
     * @return string
     */
    public static function erased_id(string $personkey): string {
        return 'erased:' . hash_hmac('sha256', $personkey, get_site_identifier());
    }
}
