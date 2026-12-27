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
 * Privacy Subsystem implementation for mod_googlemeet.
 *
 * @package     mod_googlemeet
 * @copyright   2020 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_googlemeet\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_googlemeet\local\google_account_links;
use mod_googlemeet\local\google_accounts;
use mod_googlemeet\local\meeting_guests;
use mod_googlemeet\local\participation\column_choice;
use mod_googlemeet\local\recording_format;

/**
 * Privacy provider for mod_googlemeet.
 */
class provider implements
        // This plugin does store personal user data.
    \core_privacy\local\metadata\provider,

        // This plugin is capable of determining which users have data within it.
    \core_privacy\local\request\core_userlist_provider,

        // This plugin is a core_user_data_provider.
    \core_privacy\local\request\plugin\provider,

        // This plugin stores user preferences (per recording: last jump, key points; site-wide: recordings layout, columns).
    \core_privacy\local\request\user_preference_provider {
    /** @var string Prefix of the per-recording "last jump" user preference. */
    const LASTJUMP_PREFIX = 'mod_googlemeet_lastjump_';

    /** @var string Prefix of the per-recording key points checklist preference. */
    const KEYPOINTS_PREFIX = 'mod_googlemeet_kp_';

    /** @var string The recordings layout preference (cards or list), written by view.php's rview parameter. */
    const RECORDINGSVIEW_PREFERENCE = 'mod_googlemeet_recordings_view';

    /**
     * @var string Kept in place of the transcript and notes document ids of a recording whose texts were erased:
     *     the sync fills empty texts from Google Drive, and never those of such a row.
     */
    const TEXT_ERASED = 'erased';

    /**
     * Return the fields which contain personal data.
     *
     * @param collection $collection a reference to the collection to use to store the metadata.
     * @return collection the updated collection of metadata items.
     */
    public static function get_metadata(collection $collection): collection {
        // Per-user notification dispatch log.
        $collection->add_database_table(
            'googlemeet_notify_done',
            [
                'eventid' => 'privacy:metadata:googlemeet_notify_done:eventid',
                'userid' => 'privacy:metadata:googlemeet_notify_done:userid',
                'kind' => 'privacy:metadata:googlemeet_notify_done:kind',
                'timesent' => 'privacy:metadata:googlemeet_notify_done:timesent',
            ],
            'privacy:metadata:googlemeet_notify_done'
        );

        $collection->add_database_table(
            'googlemeet_recording_subs',
            [
                'googlemeetid' => 'privacy:metadata:googlemeet_recording_subs:googlemeetid',
                'userid' => 'privacy:metadata:googlemeet_recording_subs:userid',
                'timecreated' => 'privacy:metadata:googlemeet_recording_subs:timecreated',
            ],
            'privacy:metadata:googlemeet_recording_subs'
        );

        $collection->add_database_table(
            'googlemeet_recording_progress',
            [
                'recordingid' => 'privacy:metadata:googlemeet_recording_progress:recordingid',
                'userid' => 'privacy:metadata:googlemeet_recording_progress:userid',
                'watchedseconds' => 'privacy:metadata:googlemeet_recording_progress:watchedseconds',
                'completed' => 'privacy:metadata:googlemeet_recording_progress:completed',
                'markedviewed' => 'privacy:metadata:googlemeet_recording_progress:markedviewed',
                'timecreated' => 'privacy:metadata:googlemeet_recording_progress:timecreated',
                'timemodified' => 'privacy:metadata:googlemeet_recording_progress:timemodified',
            ],
            'privacy:metadata:googlemeet_recording_progress'
        );

        // One row per student practice answer.
        $collection->add_database_table(
            'googlemeet_practice_attempts',
            [
                'googlemeetid' => 'privacy:metadata:googlemeet_practice_attempts:googlemeetid',
                'recordingid' => 'privacy:metadata:googlemeet_practice_attempts:recordingid',
                'questionid' => 'privacy:metadata:googlemeet_practice_attempts:questionid',
                'userid' => 'privacy:metadata:googlemeet_practice_attempts:userid',
                'correct' => 'privacy:metadata:googlemeet_practice_attempts:correct',
                'timecreated' => 'privacy:metadata:googlemeet_practice_attempts:timecreated',
            ],
            'privacy:metadata:googlemeet_practice_attempts'
        );

        // The plugin authenticates against Google using the per-user OAuth 2 tokens managed
        // by the core_oauth2 subsystem (see \core\oauth2\api::get_user_oauth_client). Those
        // tokens are personal data, but they are stored and managed by the subsystem, which
        // is responsible for exporting and deleting them.
        $collection->add_subsystem_link(
            'core_oauth2',
            [],
            'privacy:metadata:core_oauth2'
        );

        // The googlemeet table stores the email address of the Google account that created
        // the Meet room (creatoremail) and the Moodle user who owns it (creatoruserid), whose
        // Google token background tasks use. Both are activity properties the room needs to reach
        // Google, so they are not exported or erased per user; clearing creatoruserid alone would
        // also let creator::resolve() bind the email again. Declared here for transparency.
        $collection->add_database_table(
            'googlemeet',
            [
                'creatoremail' => 'privacy:metadata:googlemeet:creatoremail',
                'creatoruserid' => 'privacy:metadata:googlemeet:creatoruserid',
            ],
            'privacy:metadata:googlemeet'
        );

        // The googlemeet_ai_analysis table stores AI-generated material derived from the
        // recordings (summary, key points, topics, chapters and a transcript). The transcript may
        // incidentally contain the names or voices of session participants. That content is keyed
        // only to a recording, so it cannot be exported or deleted per user. Only reviewedby links a
        // row to a Moodle user. The summary, key points, topics and chapters are generated from the
        // participants' speech and may name them, so a context-wide deletion removes the whole
        // analysis (course reset, which is not an erasure request, keeps it as course content).
        $collection->add_database_table(
            'googlemeet_ai_analysis',
            [
                'summary' => 'privacy:metadata:googlemeet_ai_analysis:summary',
                'keypoints' => 'privacy:metadata:googlemeet_ai_analysis:keypoints',
                'topics' => 'privacy:metadata:googlemeet_ai_analysis:topics',
                'chapters' => 'privacy:metadata:googlemeet_ai_analysis:chapters',
                'transcript' => 'privacy:metadata:googlemeet_ai_analysis:transcript',
                'error' => 'privacy:metadata:googlemeet_ai_analysis:error',
                // The teacher who published the AI content to students (exported and anonymised per user).
                'reviewedby' => 'privacy:metadata:googlemeet_ai_analysis:reviewedby',
                'timereviewed' => 'privacy:metadata:googlemeet_ai_analysis:timereviewed',
            ],
            'privacy:metadata:googlemeet_ai_analysis'
        );

        // The googlemeet_recordings table stores, per recording, the Drive file/link identifiers,
        // the original Google Meet transcript text and the Gemini meeting notes. Both may contain the
        // names and speech of session participants. The table is keyed only to a recording (no userid
        // column), so this data is not associated with an individual Moodle user and cannot be
        // exported or deleted per user; it is declared here for transparency.
        $collection->add_database_table(
            'googlemeet_recordings',
            [
                'name' => 'privacy:metadata:googlemeet_recordings:name',
                'webviewlink' => 'privacy:metadata:googlemeet_recordings:webviewlink',
                'transcripttext' => 'privacy:metadata:googlemeet_recordings:transcripttext',
                'transcriptfileid' => 'privacy:metadata:googlemeet_recordings:transcriptfileid',
                'notestext' => 'privacy:metadata:googlemeet_recordings:notestext',
                'notesdocid' => 'privacy:metadata:googlemeet_recordings:notesdocid',
            ],
            'privacy:metadata:googlemeet_recordings'
        );

        // The operational log of Google syncs holds no user id, but its result text has carried the
        // organiser's e-mail (calendar errors name the account). sync_log::finish() masks e-mail
        // addresses before storing; rows expire after sync_log::RETENTION_DAYS and go with the context.
        $collection->add_database_table(
            'googlemeet_sync_log',
            [
                'message' => 'privacy:metadata:googlemeet_sync_log:message',
                'timequeued' => 'privacy:metadata:googlemeet_sync_log:timequeued',
            ],
            'privacy:metadata:googlemeet_sync_log'
        );

        // Recording transcripts and, as a last-resort fallback, the full recording video are
        // sent to the Google Gemini API for analysis, with the recording's name and duration. These may
        // contain personal data such as the names and voices of session participants.
        $collection->add_external_location_link(
            'google_gemini',
            [
                'duration' => 'privacy:metadata:google_gemini:duration',
                'title' => 'privacy:metadata:google_gemini:title',
                'transcript' => 'privacy:metadata:google_gemini:transcript',
                'video' => 'privacy:metadata:google_gemini:video',
            ],
            'privacy:metadata:google_gemini'
        );

        // On behalf of the authenticated user, the plugin reads recordings, transcripts and notes from
        // Google Drive (sharing recordings by link when makerecordingspublic is on) and creates, updates
        // and deletes the Google Calendar events that carry the Meet room.
        $collection->add_external_location_link(
            'google_drive',
            [
                'linksharing' => 'privacy:metadata:google_drive:linksharing',
                'query' => 'privacy:metadata:google_drive:query',
                'userid' => 'privacy:metadata:google_drive:userid',
            ],
            'privacy:metadata:google_drive'
        );

        $collection->add_external_location_link(
            'google_calendar',
            [
                'guest' => 'privacy:metadata:google_calendar:guest',
                'userid' => 'privacy:metadata:google_calendar:userid',
            ],
            'privacy:metadata:google_calendar'
        );

        $collection->add_database_table(
            meeting_guests::GUESTS,
            [
                'userid' => 'privacy:metadata:googlemeet_guests:userid',
                'addresshash' => 'privacy:metadata:googlemeet_guests:addresshash',
                'timecreated' => 'privacy:metadata:googlemeet_guests:timecreated',
            ],
            'privacy:metadata:googlemeet_guests'
        );
        $collection->add_database_table(
            meeting_guests::LISTS,
            [
                'creatoruserid' => 'privacy:metadata:googlemeet_guestlists:creatoruserid',
                'creatoremail' => 'privacy:metadata:googlemeet_guestlists:creatoremail',
            ],
            'privacy:metadata:googlemeet_guestlists'
        );

        // The one table of the user context: an account tells who somebody is in every activity of the site.
        $collection->add_database_table(
            google_accounts::TABLE,
            [
                'userid' => 'privacy:metadata:googlemeet_account:userid',
                'googleid' => 'privacy:metadata:googlemeet_account:googleid',
                'email' => 'privacy:metadata:googlemeet_account:email',
                'source' => 'privacy:metadata:googlemeet_account:source',
                'issuerid' => 'privacy:metadata:googlemeet_account:issuerid',
                'linkedloginid' => 'privacy:metadata:googlemeet_account:linkedloginid',
                'timecreated' => 'privacy:metadata:googlemeet_account:timecreated',
                'timemodified' => 'privacy:metadata:googlemeet_account:timemodified',
                'timeremoved' => 'privacy:metadata:googlemeet_account:timeremoved',
            ],
            'privacy:metadata:googlemeet_account'
        );

        $collection->add_user_preference(
            self::LASTJUMP_PREFIX . '<recordingid>',
            'privacy:metadata:preference:lastjump'
        );
        $collection->add_user_preference(
            self::KEYPOINTS_PREFIX . '<recordingid>',
            'privacy:metadata:preference:keypoints'
        );
        $collection->add_user_preference(
            self::RECORDINGSVIEW_PREFERENCE,
            'privacy:metadata:preference:recordingsview'
        );
        $collection->add_user_preference(
            column_choice::PREFERENCE,
            'privacy:metadata:preference:participationcolumns'
        );

        // Attendance read from the Google Meet REST API.
        \mod_googlemeet\local\attendance\privacy::add_metadata($collection);

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * @param   int           $userid       The user to search.
     * @return  contextlist   $contextlist  The list of contexts used in this plugin.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {

        $sql = "SELECT c.id
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel1
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname1
            INNER JOIN {googlemeet} g ON g.id = cm.instance
            INNER JOIN {googlemeet_events} ge ON ge.googlemeetid = g.id
            INNER JOIN {googlemeet_notify_done} gnd ON gnd.eventid = ge.id
                 WHERE gnd.userid = :userid1
                 UNION
                SELECT c.id
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel2
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname2
            INNER JOIN {googlemeet} g ON g.id = cm.instance
            INNER JOIN {googlemeet_recording_subs} grs ON grs.googlemeetid = g.id
                 WHERE grs.userid = :userid2
                 UNION
                SELECT c.id
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel3
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname3
            INNER JOIN {googlemeet} g ON g.id = cm.instance
            INNER JOIN {googlemeet_recordings} gr ON gr.googlemeetid = g.id
            INNER JOIN {googlemeet_recording_progress} grp ON grp.recordingid = gr.id
                 WHERE grp.userid = :userid3
                 UNION
                SELECT c.id
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel4
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname4
            INNER JOIN {googlemeet_practice_attempts} gpa ON gpa.googlemeetid = cm.instance
                 WHERE gpa.userid = :userid4
                 UNION
                SELECT c.id
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel5
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname5
            INNER JOIN {googlemeet_recordings} gr5 ON gr5.googlemeetid = cm.instance
            INNER JOIN {googlemeet_ai_analysis} gaa ON gaa.recordingid = gr5.id
                 WHERE gaa.reviewedby = :userid5
                 UNION
                SELECT c.id
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel6
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname6
            INNER JOIN {googlemeet_guestlists} gl ON gl.googlemeetid = cm.instance
            INNER JOIN {googlemeet_guests} gg ON gg.listid = gl.id
                 WHERE gg.userid = :userid6";

        $params = [
            'modname1' => 'googlemeet',
            'contextlevel1' => CONTEXT_MODULE,
            'userid1' => $userid,
            'modname2' => 'googlemeet',
            'contextlevel2' => CONTEXT_MODULE,
            'userid2' => $userid,
            'modname3' => 'googlemeet',
            'contextlevel3' => CONTEXT_MODULE,
            'userid3' => $userid,
            'modname4' => 'googlemeet',
            'contextlevel4' => CONTEXT_MODULE,
            'userid4' => $userid,
            'modname6' => 'googlemeet',
            'contextlevel6' => CONTEXT_MODULE,
            'userid6' => $userid,
            'modname5' => 'googlemeet',
            'contextlevel5' => CONTEXT_MODULE,
            'userid5' => $userid,
        ];

        $contextlist = new contextlist();
        $contextlist->add_from_sql($sql, $params);
        self::add_preference_contexts($contextlist, $userid);
        \mod_googlemeet\local\attendance\privacy::add_contexts($contextlist, $userid);
        $contextlist->add_from_sql(
            "SELECT c.id
               FROM {context} c
               JOIN {" . google_accounts::TABLE . "} a ON a.userid = c.instanceid AND c.contextlevel = :contextlevel
              WHERE a.userid = :userid",
            ['contextlevel' => CONTEXT_USER, 'userid' => $userid]
        );

        return $contextlist;
    }

    /**
     * Add the contexts of the recordings the user has a preference for.
     *
     * A preference can be all somebody has there: a jump to a chapter is stored before any viewing time.
     *
     * @param contextlist $contextlist Context list.
     * @param int $userid User id.
     * @return void
     */
    private static function add_preference_contexts(contextlist $contextlist, int $userid): void {
        global $DB;

        $recordingids = [];
        foreach ([self::LASTJUMP_PREFIX, self::KEYPOINTS_PREFIX] as $prefix) {
            $names = $DB->get_fieldset_select(
                'user_preferences',
                'name',
                'userid = :userid AND ' . $DB->sql_like('name', ':prefix'),
                ['userid' => $userid, 'prefix' => $DB->sql_like_escape($prefix) . '%']
            );
            foreach ($names as $name) {
                $recordingids[(int)substr($name, strlen($prefix))] = true;
            }
        }
        if (!$recordingids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($recordingids), SQL_PARAMS_NAMED);
        $contextlist->add_from_sql(
            "SELECT c.id
               FROM {context} c
               JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
               JOIN {googlemeet_recordings} gr ON gr.googlemeetid = cm.instance
              WHERE gr.id $insql",
            ['contextlevel' => CONTEXT_MODULE, 'modname' => 'googlemeet'] + $params
        );
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist The userlist containing the list of users who have data in this context/plugin combination.
     */
    public static function get_users_in_context(userlist $userlist) {
        global $DB;

        $context = $userlist->get_context();

        if ($context instanceof \context_user) {
            $sql = "SELECT userid FROM {" . google_accounts::TABLE . "} WHERE userid = :userid";
            $userlist->add_from_sql('userid', $sql, ['userid' => $context->instanceid]);
            return;
        }
        if (!$context instanceof \context_module) {
            return;
        }

        // Fetch all event notifications done.
        $sql = "SELECT gnd.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                  JOIN {googlemeet} g ON g.id = cm.instance
                  JOIN {googlemeet_events} ge ON ge.googlemeetid = g.id
                  JOIN {googlemeet_notify_done} gnd ON gnd.eventid = ge.id
                 WHERE cm.id = :cmid";

        $params = [
            'cmid' => $context->instanceid,
            'modulename' => 'googlemeet',
        ];

        $userlist->add_from_sql('userid', $sql, $params);

        $sql = "SELECT grs.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                  JOIN {googlemeet} g ON g.id = cm.instance
                  JOIN {googlemeet_recording_subs} grs ON grs.googlemeetid = g.id
                 WHERE cm.id = :cmid";

        $userlist->add_from_sql('userid', $sql, $params);

        $sql = "SELECT grp.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                  JOIN {googlemeet} g ON g.id = cm.instance
                  JOIN {googlemeet_recordings} gr ON gr.googlemeetid = g.id
                  JOIN {googlemeet_recording_progress} grp ON grp.recordingid = gr.id
                 WHERE cm.id = :cmid";

        $userlist->add_from_sql('userid', $sql, $params);

        $sql = "SELECT gpa.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                  JOIN {googlemeet_practice_attempts} gpa ON gpa.googlemeetid = cm.instance
                 WHERE cm.id = :cmid";

        $userlist->add_from_sql('userid', $sql, $params);

        // People invited to the meeting.
        $sql = "SELECT gg.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                  JOIN {googlemeet_guestlists} gl ON gl.googlemeetid = cm.instance
                  JOIN {googlemeet_guests} gg ON gg.listid = gl.id
                 WHERE cm.id = :cmid AND gg.userid > 0";

        $userlist->add_from_sql('userid', $sql, $params);

        // Teachers who published AI content.
        $sql = "SELECT gaa.reviewedby
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                  JOIN {googlemeet_recordings} gr ON gr.googlemeetid = cm.instance
                  JOIN {googlemeet_ai_analysis} gaa ON gaa.recordingid = gr.id
                 WHERE cm.id = :cmid AND gaa.reviewedby > 0";

        $userlist->add_from_sql('reviewedby', $sql, $params);

        // Preferences about its recordings, which can be all somebody has there.
        foreach ([self::LASTJUMP_PREFIX, self::KEYPOINTS_PREFIX] as $prefix) {
            $sql = "SELECT up.userid
                      FROM {course_modules} cm
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                      JOIN {googlemeet_recordings} gr ON gr.googlemeetid = cm.instance
                      JOIN {user_preferences} up ON up.name = " . $DB->sql_concat(':prefix', $DB->sql_cast_to_char('gr.id')) . "
                     WHERE cm.id = :cmid";
            $userlist->add_from_sql('userid', $sql, $params + ['prefix' => $prefix]);
        }

        \mod_googlemeet\local\attendance\privacy::add_users($userlist);
    }

    /**
     * Export all user data for the specified user, in the specified contexts, using the supplied exporter instance.
     *
     * @param approved_contextlist $contextlist The approved contexts to export information for.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        if (!count($contextlist)) {
            return;
        }

        $user = $contextlist->get_user();

        [$contextsql, $contextparams] = $DB->get_in_or_equal($contextlist->get_contextids(), SQL_PARAMS_NAMED);

        // All reminders of a context go into the one root file, beside the activity's own data:
        // export_data() replaces the file of a (context, subcontext) pair, so one call per row would
        // keep only the last reminder.
        $sql = "SELECT gnd.id,
                       cm.id AS cmid,
                       gnd.kind,
                       gnd.timesent,
                       ge.eventdate
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname
            INNER JOIN {googlemeet} g ON g.id = cm.instance
            INNER JOIN {googlemeet_events} ge ON ge.googlemeetid = g.id
            INNER JOIN {googlemeet_notify_done} gnd ON gnd.eventid = ge.id
                 WHERE c.id {$contextsql}
                   AND gnd.userid = :userid
              ORDER BY cm.id, ge.eventdate, gnd.kind, gnd.id";

        $params = [
            'modname' => 'googlemeet',
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $user->id,
        ] + $contextparams;

        $reminders = [];
        $notifications = $DB->get_recordset_sql($sql, $params);
        foreach ($notifications as $notification) {
            $reminders[(int)$notification->cmid][] = [
                'session' => \core_privacy\local\request\transform::datetime($notification->eventdate),
                'kind' => self::reminder_kind_name((int)$notification->kind),
                'timesent' => \core_privacy\local\request\transform::datetime($notification->timesent),
            ];
        }
        $notifications->close();

        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_user && (int)$context->instanceid === (int)$user->id) {
                self::export_google_accounts($context);
            }
            if (!$context instanceof \context_module) {
                continue;
            }
            $contextdata = helper::get_context_data($context, $user);
            if (isset($reminders[(int)$context->instanceid])) {
                $contextdata->reminders = $reminders[(int)$context->instanceid];
            }
            writer::with_context($context)->export_data([], $contextdata);
        }

        $sql = "SELECT gg.id, cm.id AS cmid, gg.timecreated
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname
            INNER JOIN {googlemeet_guestlists} gl ON gl.googlemeetid = cm.instance
            INNER JOIN {googlemeet_guests} gg ON gg.listid = gl.id
                 WHERE c.id {$contextsql}
                   AND gg.userid = :userid
              ORDER BY gg.id";
        foreach ($DB->get_records_sql($sql, $params) as $guest) {
            writer::with_context(\context_module::instance($guest->cmid))->export_data(
                [get_string('meetingguests', 'googlemeet')],
                (object)['timecreated' => \core_privacy\local\request\transform::datetime($guest->timecreated)]
            );
        }

        $sql = "SELECT cm.id AS cmid,
                       grs.timecreated
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname
            INNER JOIN {googlemeet} g ON g.id = cm.instance
            INNER JOIN {googlemeet_recording_subs} grs ON grs.googlemeetid = g.id
                 WHERE c.id {$contextsql}
                   AND grs.userid = :userid
              ORDER BY cm.id";

        $subscriptions = $DB->get_recordset_sql($sql, $params);

        foreach ($subscriptions as $subscription) {
            $subscriptiondata = [
                'timecreated' => \core_privacy\local\request\transform::datetime($subscription->timecreated),
            ];

            $context = \context_module::instance($subscription->cmid);
            writer::with_context($context)->export_data(
                [get_string('recordingnotificationsubscription', 'googlemeet')],
                (object)$subscriptiondata
            );
        }

        $subscriptions->close();

        $sql = "SELECT cm.id AS cmid,
                       gr.id AS recordingid,
                       gr.name AS recordingname,
                       grp.watchedseconds,
                       grp.completed,
                       grp.markedviewed,
                       grp.timecreated,
                       grp.timemodified
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname
            INNER JOIN {googlemeet} g ON g.id = cm.instance
            INNER JOIN {googlemeet_recordings} gr ON gr.googlemeetid = g.id
            INNER JOIN {googlemeet_recording_progress} grp ON grp.recordingid = gr.id
                 WHERE c.id {$contextsql}
                   AND grp.userid = :userid
              ORDER BY cm.id, gr.createdtime";

        $progressrecords = $DB->get_recordset_sql($sql, $params);

        foreach ($progressrecords as $progress) {
            $progressdata = [
                'recordingid' => (int)$progress->recordingid,
                'recordingname' => $progress->recordingname,
                'watchedseconds' => (int)$progress->watchedseconds,
                'completed' => (bool)$progress->completed,
                'markedviewed' => (bool)$progress->markedviewed,
                'timecreated' => \core_privacy\local\request\transform::datetime($progress->timecreated),
                'timemodified' => \core_privacy\local\request\transform::datetime($progress->timemodified),
            ];

            $context = \context_module::instance($progress->cmid);
            writer::with_context($context)->export_related_data(
                [get_string('recordingprogress', 'googlemeet')],
                'recording_' . $progress->recordingid,
                (object)$progressdata
            );
        }

        $progressrecords->close();

        // Practice attempts, one export file per recording.
        $sql = "SELECT gpa.id,
                       cm.id AS cmid,
                       gpa.recordingid,
                       gr.name AS recordingname,
                       gpa.questionid,
                       gpa.correct,
                       gpa.timecreated
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname
            INNER JOIN {googlemeet_practice_attempts} gpa ON gpa.googlemeetid = cm.instance
             LEFT JOIN {googlemeet_recordings} gr ON gr.id = gpa.recordingid
                 WHERE c.id {$contextsql}
                   AND gpa.userid = :userid
              ORDER BY cm.id, gpa.recordingid, gpa.id";

        $attempts = $DB->get_recordset_sql($sql, $params);
        $grouped = [];
        foreach ($attempts as $attempt) {
            $key = $attempt->cmid . ':' . $attempt->recordingid;
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'cmid' => (int)$attempt->cmid,
                    'recordingid' => (int)$attempt->recordingid,
                    'recordingname' => (string)$attempt->recordingname,
                    'attempts' => [],
                ];
            }
            $grouped[$key]['attempts'][] = [
                'questionid' => (int)$attempt->questionid,
                'correct' => \core_privacy\local\request\transform::yesno($attempt->correct),
                'timecreated' => \core_privacy\local\request\transform::datetime($attempt->timecreated),
            ];
        }
        $attempts->close();

        foreach ($grouped as $group) {
            $context = \context_module::instance($group['cmid']);
            writer::with_context($context)->export_related_data(
                [get_string('privacy:practiceattempts', 'googlemeet')],
                'recording_' . $group['recordingid'],
                (object)[
                    'recordingid' => $group['recordingid'],
                    'recordingname' => $group['recordingname'],
                    'attempts' => $group['attempts'],
                ]
            );
        }

        // AI summaries this user (a teacher) published to students.
        $sql = "SELECT gaa.id,
                       cm.id AS cmid,
                       gr.id AS recordingid,
                       gr.name AS recordingname,
                       gaa.timereviewed
                  FROM {context} c
            INNER JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
            INNER JOIN {modules} m ON m.id = cm.module AND m.name = :modname
            INNER JOIN {googlemeet_recordings} gr ON gr.googlemeetid = cm.instance
            INNER JOIN {googlemeet_ai_analysis} gaa ON gaa.recordingid = gr.id
                 WHERE c.id {$contextsql}
                   AND gaa.reviewedby = :userid
              ORDER BY cm.id, gr.id";
        $reviews = $DB->get_recordset_sql($sql, $params);
        foreach ($reviews as $review) {
            writer::with_context(\context_module::instance($review->cmid))->export_related_data(
                [get_string('privacy:aireviews', 'googlemeet')],
                'recording_' . $review->recordingid,
                (object)[
                    'recordingid' => (int)$review->recordingid,
                    'recordingname' => $review->recordingname,
                    'timereviewed' => \core_privacy\local\request\transform::datetime($review->timereviewed),
                ]
            );
        }
        $reviews->close();

        \mod_googlemeet\local\attendance\privacy::export((int)$user->id, $contextlist->get_contextids());
    }

    /**
     * Export the Google accounts of a user, the ones they removed included.
     *
     * @param \context_user $context Context of the user.
     * @return void
     */
    private static function export_google_accounts(\context_user $context): void {
        global $DB;

        $accounts = [];
        foreach ($DB->get_records(google_accounts::TABLE, ['userid' => $context->instanceid], 'timecreated, id') as $row) {
            $accounts[] = [
                'googleid' => $row->googleid,
                'email' => $row->email,
                'source' => $row->source,
                'timecreated' => \core_privacy\local\request\transform::datetime($row->timecreated),
                'timemodified' => \core_privacy\local\request\transform::datetime($row->timemodified),
                'timeremoved' => $row->timeremoved ? \core_privacy\local\request\transform::datetime($row->timeremoved) : '',
            ];
        }
        if ($accounts) {
            writer::with_context($context)->export_data(
                [get_string('googleaccount_title', 'googlemeet')],
                (object)['accounts' => $accounts]
            );
        }
    }

    /**
     * Name of a reminder kind as the activity settings call it.
     *
     * @param int $kind reminders::KIND_*.
     * @return string
     */
    protected static function reminder_kind_name(int $kind): string {
        return match ($kind) {
            \mod_googlemeet\local\reminders::KIND_MINUTES => get_string('minutesbefore', 'googlemeet'),
            \mod_googlemeet\local\reminders::KIND_HOURS => get_string('notifyhoursbefore', 'googlemeet'),
            default => (string)$kind,
        };
    }

    /**
     * Delete all personal data for all users in the specified context.
     *
     * @param context $context Context to delete data from.
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;

        if ($context->contextlevel == CONTEXT_USER) {
            google_account_links::erase([(int)$context->instanceid]);
            return;
        }
        if ($context->contextlevel != CONTEXT_MODULE) {
            return;
        }

        $cm = get_coursemodule_from_id('googlemeet', $context->instanceid);
        if (!$cm) {
            return;
        }

        $DB->delete_records_select(
            'googlemeet_notify_done',
            "eventid IN (SELECT id FROM {googlemeet_events} WHERE googlemeetid = :googlemeetid)",
            [
                'googlemeetid' => $cm->instance,
            ]
        );
        $DB->delete_records('googlemeet_recording_subs', ['googlemeetid' => $cm->instance]);
        $DB->delete_records('googlemeet_practice_attempts', ['googlemeetid' => $cm->instance]);
        $DB->delete_records(\mod_googlemeet\local\sync_log::TABLE, ['googlemeetid' => $cm->instance]);

        $recordingids = $DB->get_fieldset_select('googlemeet_recordings', 'id', 'googlemeetid = ?', [$cm->instance]);
        if (!empty($recordingids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($recordingids, SQL_PARAMS_NAMED);
            $DB->delete_records_select('googlemeet_recording_progress', "recordingid $insql", $inparams);
            // The analyses are generated from the participants' speech: an erasure removes them whole.
            $DB->delete_records_select('googlemeet_ai_analysis', "recordingid $insql", $inparams);
            \mod_googlemeet\local\recording_cleanup::delete_preferences(array_map('intval', $recordingids));
        }

        // The files stay in the organiser's Drive, so the row says that their texts are not to be read again. A
        // recording deleted for good says it too: the organiser may link its file by hand again.
        $DB->execute(
            "UPDATE {googlemeet_recordings}
                SET transcripttext = NULL, transcriptfileid = :transcripterased, notestext = NULL, notesdocid = :noteserased
              WHERE googlemeetid = :googlemeetid",
            ['transcripterased' => self::TEXT_ERASED, 'noteserased' => self::TEXT_ERASED, 'googlemeetid' => $cm->instance]
        );
        // Every attendance row, the unmatched participants (userid 0) included.
        self::delete_attendance([(int)$cm->instance]);
        meeting_guests::erase([(int)$cm->instance]);
    }

    /**
     * Delete the attendance of some activities, as the last step of a deletion.
     *
     * It alone waits for a lock, which can stay taken: everything else is deleted before, and every activity
     * is tried before the failure is thrown, which is how the privacy manager learns that the request is not done.
     *
     * @param int[] $googlemeetids Activity ids.
     * @param int[]|null $userids Users, or null for everyone.
     * @return void
     * @throws \moodle_exception attendance_busy when some attendance is still there.
     */
    private static function delete_attendance(array $googlemeetids, ?array $userids = null): void {
        $failure = null;
        foreach ($googlemeetids as $googlemeetid) {
            try {
                \mod_googlemeet\local\attendance\privacy::delete($googlemeetid, $userids);
            } catch (\moodle_exception $e) {
                $failure = $failure ?? $e;
            }
        }
        if ($failure) {
            throw $failure;
        }
    }

    /**
     * Delete all user data for the specified user, in the specified contexts.
     *
     * @param approved_contextlist $contextlist a list of contexts approved for deletion.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        $userid = $contextlist->get_user()->id;
        $instanceids = [];
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_user && (int)$context->instanceid === (int)$userid) {
                google_account_links::erase([(int)$userid]);
            }
            if (!$context instanceof \context_module) {
                continue;
            }
            $instanceid = $DB->get_field('course_modules', 'instance', ['id' => $context->instanceid]);
            if (!$instanceid) {
                continue;
            }
            $instanceids[] = (int)$instanceid;

            $DB->delete_records_select(
                'googlemeet_notify_done',
                "userid = :userid AND eventid IN (SELECT id FROM {googlemeet_events} WHERE googlemeetid = :googlemeetid)",
                [
                    'userid' => $userid,
                    'googlemeetid' => $instanceid,
                ]
            );
            $DB->delete_records('googlemeet_recording_subs', ['googlemeetid' => $instanceid, 'userid' => $userid]);
            $DB->delete_records('googlemeet_practice_attempts', ['googlemeetid' => $instanceid, 'userid' => $userid]);
            $DB->delete_records_select(
                'googlemeet_recording_progress',
                "userid = :userid AND recordingid IN (SELECT id FROM {googlemeet_recordings} WHERE googlemeetid = :googlemeetid)",
                [
                    'userid' => $userid,
                    'googlemeetid' => $instanceid,
                ]
            );
            self::delete_recording_preferences($instanceid, [$userid]);
            self::anonymise_reviewer($instanceid, [$userid]);
        }
        self::delete_attendance($instanceids, [(int)$userid]);
        meeting_guests::erase($instanceids, [(int)$userid]);
    }

    /**
     * Forget who published the AI content (the content and its reviewed state stay).
     *
     * @param int $googlemeetid Instance id.
     * @param int[] $userids Users.
     */
    protected static function anonymise_reviewer(int $googlemeetid, array $userids): void {
        global $DB;

        if (empty($userids)) {
            return;
        }
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'ru');
        $DB->execute(
            "UPDATE {googlemeet_ai_analysis}
                         SET reviewedby = 0
                       WHERE reviewedby {$usql}
                         AND recordingid IN (SELECT id FROM {googlemeet_recordings} WHERE googlemeetid = :rgmid)",
            $uparams + ['rgmid' => $googlemeetid]
        );
    }

    /**
     * Delete the per-recording user preferences (last jump, key points checklist) of the given users.
     *
     * @param int $googlemeetid Instance id.
     * @param int[] $userids Users.
     */
    protected static function delete_recording_preferences(int $googlemeetid, array $userids): void {
        global $DB;

        $recordingids = $DB->get_fieldset_select('googlemeet_recordings', 'id', 'googlemeetid = ?', [$googlemeetid]);
        if (empty($recordingids) || empty($userids)) {
            return;
        }
        $names = [];
        foreach ($recordingids as $recordingid) {
            $names[] = self::LASTJUMP_PREFIX . $recordingid;
            $names[] = self::KEYPOINTS_PREFIX . $recordingid;
        }
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'pu');
        [$nsql, $nparams] = $DB->get_in_or_equal($names, SQL_PARAMS_NAMED, 'pn');
        $DB->delete_records_select('user_preferences', "userid $usql AND name $nsql", $uparams + $nparams);
        foreach ($userids as $userid) {
            // Invalidate the preference cache of live sessions (and of $user objects already loaded).
            mark_user_preferences_changed($userid);
        }
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved context and user information to delete information for.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        $context = $userlist->get_context();

        if ($context instanceof \context_user) {
            // The accounts there are the ones of its own person, whoever else is on the list.
            google_account_links::erase(array_intersect([(int)$context->instanceid], $userlist->get_userids()));
            return;
        }
        if (!$context instanceof \context_module) {
            return;
        }

        $cm = get_coursemodule_from_id('googlemeet', $context->instanceid);

        if (!$cm) {
            // Only googlemeet module will be handled.
            return;
        }

        [$usersql, $userparams] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);

        $select = "eventid IN (SELECT id FROM {googlemeet_events} WHERE googlemeetid = :googlemeetid) AND userid $usersql";
        $params = ['googlemeetid' => $cm->instance] + $userparams;
        $DB->delete_records_select('googlemeet_notify_done', $select, $params);

        $select = "googlemeetid = :googlemeetid AND userid $usersql";
        $DB->delete_records_select('googlemeet_recording_subs', $select, $params);
        $DB->delete_records_select('googlemeet_practice_attempts', $select, $params);

        $select = "recordingid IN (SELECT id FROM {googlemeet_recordings} WHERE googlemeetid = :googlemeetid)
                   AND userid $usersql";
        $DB->delete_records_select('googlemeet_recording_progress', $select, $params);

        self::delete_recording_preferences((int)$cm->instance, $userlist->get_userids());
        self::anonymise_reviewer((int)$cm->instance, $userlist->get_userids());
        self::delete_attendance([(int)$cm->instance], $userlist->get_userids());
        meeting_guests::erase([(int)$cm->instance], array_map('intval', $userlist->get_userids()));
    }

    /**
     * Export the user preferences stored by this plugin.
     *
     * @param int $userid The user whose preferences are exported.
     */
    public static function export_user_preferences(int $userid) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/googlemeet/lib.php');

        $preferences = $DB->get_records_select(
            'user_preferences',
            'userid = :userid AND ' . $DB->sql_like('name', ':prefix'),
            ['userid' => $userid, 'prefix' => $DB->sql_like_escape(self::LASTJUMP_PREFIX) . '%'],
            'name',
            'id, name, value'
        );
        \mod_googlemeet\local\attendance\privacy::export_preferences($userid);
        $recordingsview = get_user_preferences(self::RECORDINGSVIEW_PREFERENCE, null, $userid);
        if ($recordingsview !== null) {
            writer::export_user_preference(
                'mod_googlemeet',
                self::RECORDINGSVIEW_PREFERENCE,
                $recordingsview,
                get_string('privacy:metadata:preference:recordingsview', 'mod_googlemeet')
            );
        }
        $columns = get_user_preferences(column_choice::PREFERENCE, null, $userid);
        if ($columns !== null) {
            writer::export_user_preference(
                'mod_googlemeet',
                column_choice::PREFERENCE,
                $columns,
                get_string('privacy:metadata:preference:participationcolumns', 'mod_googlemeet')
            );
        }
        $kppreferences = $DB->get_records_select(
            'user_preferences',
            'userid = :userid AND ' . $DB->sql_like('name', ':prefix'),
            ['userid' => $userid, 'prefix' => $DB->sql_like_escape(self::KEYPOINTS_PREFIX) . '%'],
            'name',
            'id, name, value'
        );
        foreach ($kppreferences as $preference) {
            $recordingid = (int)substr($preference->name, strlen(self::KEYPOINTS_PREFIX));
            $recordingname = $DB->get_field('googlemeet_recordings', 'name', ['id' => $recordingid]);
            $bits = (string)substr((string)strstr((string)$preference->value, ':'), 1);
            writer::export_user_preference(
                'mod_googlemeet',
                $preference->name,
                $bits === '' ? '' : substr_count($bits, '1') . '/' . strlen($bits),
                get_string('privacy:metadata:preference:keypoints', 'mod_googlemeet') .
                    ($recordingname !== false ? ' (' . format_string($recordingname) . ')' : '')
            );
        }
        foreach ($preferences as $preference) {
            $recordingid = (int)substr($preference->name, strlen(self::LASTJUMP_PREFIX));
            $recordingname = $DB->get_field('googlemeet_recordings', 'name', ['id' => $recordingid]);
            writer::export_user_preference(
                'mod_googlemeet',
                $preference->name,
                recording_format::format_seconds_timestamp((int)$preference->value),
                get_string('privacy:metadata:preference:lastjump', 'mod_googlemeet') .
                    ($recordingname !== false ? ' (' . format_string($recordingname) . ')' : '')
            );
        }
    }
}
