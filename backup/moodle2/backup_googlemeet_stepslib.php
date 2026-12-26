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
 * Backup steps for mod_googlemeet are defined here.
 *
 * @package     mod_googlemeet
 * @subpackage  backup-moodle2
 * @copyright   2020 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Define the complete structure for backup, with file and id annotations.
 */
class backup_googlemeet_activity_structure_step extends backup_activity_structure_step {
    /**
     * Defines the structure of the resulting xml file.
     *
     * @return backup_nested_element The structure wrapped by the common 'activity' element.
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        $googlemeet = new backup_nested_element('googlemeet', ['id'], [
            'name',
            'originalname',
            'url',
            'creatoremail',
            'creatoruserid',
            'intro',
            'introformat',
            'lastsync',
            'eventdate',
            'starthour',
            'startminute',
            'endhour',
            'endminute',
            'addmultiply',
            'days',
            'period',
            'eventenddate',
            'notify',
            'minutesbefore',
            'timemodified',
            'eventid',
            'maxupcomingevents',
            'maxrecordings',
            'recordingsorder',
            'recordingfilter',
            'autosynchours',
            'notifyhoursbefore',
            'completionrecordings',
            'completionwatchpercent',
            'completionpractice',
            'attendanceenabled',
            'sessionwindowbefore',
            'sessionwindowafter',
            'timezone',
            // Which name the organiser stands for: restore keeps it only with the organiser.
            'searchname',
            'organisersince',
            'groupid',
            'guestallgroups',
            'groupset',
        ]);

        $events = new backup_nested_element('events');
        // Include the auto-sync bookkeeping so a restored activity does not treat already-synced
        // events as never synced (which would re-trigger auto-sync against old sessions).
        $event = new backup_nested_element('event', ['id'], [
            'eventdate',
            'duration',
            'timemodified',
            'autosynced',
            'syncattempts',
            'nextsyncattempt',
        ]);

        // The recording transcript and Gemini meeting notes are participant-derived personal data, so
        // they are only included when the backup carries user information.
        $recordingfields = [
            'recordingid',
            'name',
            'createdtime',
            'duration',
            'webviewlink',
            'visible',
            'timemodified',
            // How and for which session the recording was found; restore remaps sessionid.
            'source',
            'sessionid',
            'conferencerecord',
            'recordingstart',
            'recordingend',
            'placement',
            'placementmanual',
            'timelinked',
            // Names nobody: without it the copy would read the erased texts from Google Drive again.
            'textserased',
        ];
        if ($userinfo) {
            $recordingfields[] = 'transcripttext';
            $recordingfields[] = 'transcriptfileid';
            $recordingfields[] = 'notestext';
            $recordingfields[] = 'notesdocid';
            $recordingfields[] = 'notesreviewed';
        }

        $recordings = new backup_nested_element('recordings');
        $recording = new backup_nested_element('recording', ['id'], $recordingfields);

        // What a person trashed or deleted for good, as the file and the date only: the sync of the copy searches
        // the same Drive, and would import it. An element of its own, so that nothing in it can show a recording.
        $recordingdeletions = new backup_nested_element('recordingdeletions');
        $recordingdeletion = new backup_nested_element(
            'recordingdeletion',
            ['id'],
            ['recordingid', 'timedeleted', 'textserased', 'unlinked']
        );

        $recordingsubs = new backup_nested_element('recordingsubs');
        $recordingsub = new backup_nested_element('recordingsub', ['id'], [
            'userid',
            'timecreated',
        ]);

        $recordingprogresses = new backup_nested_element('recordingprogresses');
        $recordingprogress = new backup_nested_element('recordingprogress', ['id'], [
            'userid',
            'watchedseconds',
            'completed',
            'markedviewed',
            'timecreated',
            'timemodified',
        ]);

        // Practice attempts (user data). Recording and question ids are remapped on restore.
        $practiceattempts = new backup_nested_element('practiceattempts');
        $practiceattempt = new backup_nested_element('practiceattempt', ['id'], [
            'recordingid',
            'questionid',
            'userid',
            'correct',
            'timecreated',
        ]);

        // The AI summary, key points, topics and chapters are course content (they also feed the
        // readable lesson titles), so they are always backed up: a duplicated activity or a course
        // copy keeps them. The AI transcript is participant-derived personal data and only travels
        // with user information.
        $aifields = [
            'summary',
            'keypoints',
            'topics',
            'chapters',
            'language',
            'status',
            'aimodel',
            'retrycount',
            'nextretry',
            'timecreated',
            'timemodified',
            // Teacher review state. It travels without user data too, so pending
            // content stays pending in the copy; reviewedby is only annotated with user data.
            'reviewed',
            'timereviewed',
            'reviewedby',
        ];
        if ($userinfo) {
            $aifields[] = 'transcript';
            // Error texts can hold exception details: only in full backups. Restore keeps completed
            // analyses only, so a restored row carries no error either way.
            $aifields[] = 'error';
        }
        $aianalysis = new backup_nested_element('aianalysis', ['id'], $aifields);

        // Attendance read from Google Meet (user data), nested in its session.
        $attendances = new backup_nested_element('attendances');
        $attendance = new backup_nested_element('attendance', ['id'], [
            'userid',
            'email',
            'displayname',
            'googleuserid',
            'participanttype',
            'matchedby',
            'timejoined',
            'timeleft',
            'durationseconds',
            'sessions',
            'spans',
            'isstaff',
            'timecreated',
            'timemodified',
        ]);

        $holidays = new backup_nested_element('holidays');
        $holiday = new backup_nested_element('holiday', ['id'], [
            'name',
            'startdate',
            'enddate',
            'timemodified',
        ]);

        $cancelleddates = new backup_nested_element('cancelleddates');
        $cancelleddate = new backup_nested_element('cancelleddate', ['id'], [
            'cancelleddate',
            'reason',
            'timemodified',
        ]);

        // What was chosen, not what the room had before: only an activity that gets its room back uses it.
        $meetingrules = new backup_nested_element('meetingrules');
        $meetingrule = new backup_nested_element('meetingrule', ['id'], ['rule', 'choice']);

        // Build the tree in the order needed for restore.
        $googlemeet->add_child($events);
        $events->add_child($event);

        $googlemeet->add_child($recordings);
        $recordings->add_child($recording);
        $recording->add_child($aianalysis);
        $googlemeet->add_child($recordingdeletions);
        $recordingdeletions->add_child($recordingdeletion);
        if ($userinfo) {
            $recording->add_child($recordingprogresses);
            $recordingprogresses->add_child($recordingprogress);
            $googlemeet->add_child($recordingsubs);
            $recordingsubs->add_child($recordingsub);
            // After the recordings, so their ids are mapped when attempts are restored.
            $googlemeet->add_child($practiceattempts);
            $practiceattempts->add_child($practiceattempt);
            $event->add_child($attendances);
            $attendances->add_child($attendance);
        }

        $googlemeet->add_child($holidays);
        $holidays->add_child($holiday);

        $googlemeet->add_child($cancelleddates);
        $cancelleddates->add_child($cancelleddate);

        $googlemeet->add_child($meetingrules);
        $meetingrules->add_child($meetingrule);

        // Define the source tables for the elements.
        $googlemeet->set_source_table('googlemeet', ['id' => backup::VAR_ACTIVITYID]);

        $event->set_source_table('googlemeet_events', ['googlemeetid' => backup::VAR_PARENTID]);

        $meetingrule->set_source_sql(
            'SELECT id, rule, choice
               FROM {' . \mod_googlemeet\local\meeting_rules::TABLE . '}
              WHERE googlemeetid = ? AND choice IN (?, ?)',
            [
                backup::VAR_PARENTID,
                backup_helper::is_sqlparam(\mod_googlemeet\local\meeting_rules::ON),
                backup_helper::is_sqlparam(\mod_googlemeet\local\meeting_rules::OFF),
            ]
        );

        $recording->set_source_sql(
            'SELECT r.*, CASE WHEN ' . \mod_googlemeet\local\erased_texts::not_erased_sql('r.') . ' THEN 0 ELSE 1 END AS textserased
               FROM {googlemeet_recordings} r
              WHERE r.googlemeetid = ?
                AND r.deleted = 0',
            [backup::VAR_PARENTID]
        );

        $recordingdeletion->set_source_sql(
            'SELECT id, recordingid, timedeleted,
                    CASE WHEN ' . \mod_googlemeet\local\erased_texts::not_erased_sql() . ' THEN 0 ELSE 1 END AS textserased,
                    CASE WHEN trashreason = ? AND timelinked > 0 THEN 1 ELSE 0 END AS unlinked
               FROM {googlemeet_recordings}
              WHERE googlemeetid = ?
                AND deleted = 1
                AND trashreason <> ?',
            [
                backup_helper::is_sqlparam(\mod_googlemeet\local\recording_cleanup::TRASH_PURGED),
                backup::VAR_PARENTID,
                backup_helper::is_sqlparam(\mod_googlemeet\local\recording_cleanup::TRASH_SYNC),
            ]
        );

        $aianalysis->set_source_table('googlemeet_ai_analysis', ['recordingid' => backup::VAR_PARENTID]);
        if ($userinfo) {
            $recordingprogress->set_source_table('googlemeet_recording_progress', ['recordingid' => backup::VAR_PARENTID]);
            $recordingsub->set_source_table('googlemeet_recording_subs', ['googlemeetid' => backup::VAR_PARENTID]);
            $practiceattempt->set_source_table(
                'googlemeet_practice_attempts',
                ['googlemeetid' => backup::VAR_PARENTID],
                'id ASC'
            );
            $attendance->set_source_table('googlemeet_attendance', ['eventid' => backup::VAR_PARENTID], 'id ASC');
        }

        $holiday->set_source_table('googlemeet_holidays', ['googlemeetid' => backup::VAR_PARENTID]);

        $cancelleddate->set_source_table('googlemeet_cancelled', ['googlemeetid' => backup::VAR_PARENTID]);

        // Define id annotations.
        if ($userinfo) {
            // The organiser travels with the users; the restore maps it, or stores 0 when unmapped.
            $googlemeet->annotate_ids('user', 'creatoruserid');
            $recordingprogress->annotate_ids('user', 'userid');
            $recordingsub->annotate_ids('user', 'userid');
            $practiceattempt->annotate_ids('user', 'userid');
            $aianalysis->annotate_ids('user', 'reviewedby');
            $attendance->annotate_ids('user', 'userid');
        }

        // Core annotates the groups of a course, not the ones only an activity names.
        $googlemeet->annotate_ids('group', 'groupid');

        // Define file annotations.
        $googlemeet->annotate_files('mod_googlemeet', 'intro', null); // This file area hasn't itemid.
        $googlemeet->annotate_files('mod_googlemeet', 'attachment', null); // Teacher attachments, itemid 0.
        $recording->annotate_files('mod_googlemeet', 'recordingmaterial', null);

        return $this->prepare_activity_structure($googlemeet);
    }
}
