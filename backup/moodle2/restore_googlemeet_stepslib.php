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
 * All the steps to restore mod_googlemeet are defined here.
 *
 * @package     mod_googlemeet
 * @subpackage  backup-moodle2
 * @copyright   2020 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Defines the structure step to restore one mod_googlemeet activity.
 */
class restore_googlemeet_activity_structure_step extends restore_activity_structure_step {
    /** @var bool Whether this restore includes user information. */
    protected $userinfo = false;

    /** @var string Timezone the dates of the activity are moved in. */
    protected $schedulezone = '';

    /** @var int Course whose recycle bin is restoring this activity, 0 for any other restore. */
    protected $bincourseid = 0;

    /** @var int[] Seconds each session was moved, by its id in the backup. */
    protected $sessionmoves = [];

    /** @var int[] End of each restored session that is over and was never synced, by its new id. */
    protected $oversessions = [];

    /** @var string[] Meeting rules of the backup, by the name of their form field. */
    protected $meetingrules = [];

    /** @var bool Whether the activity has no room: it had none when it was backed up, or the restore leaves it without. */
    protected $isroomless = false;

    /**
     * Defines the structure to be restored.
     *
     * @return restore_path_element[].
     */
    protected function define_structure() {
        $paths = [];
        $userinfo = $this->get_setting_value('userinfo');
        $this->userinfo = (bool) $userinfo;

        $paths[] = new restore_path_element('googlemeet', '/activity/googlemeet');

        $paths[] = new restore_path_element(
            'googlemeet_event',
            '/activity/googlemeet/events/event'
        );

        $paths[] = new restore_path_element(
            'googlemeet_recording',
            '/activity/googlemeet/recordings/recording'
        );

        $paths[] = new restore_path_element(
            'googlemeet_recordingdeletion',
            '/activity/googlemeet/recordingdeletions/recordingdeletion'
        );

        // AI analysis (summary, key points, topics, chapters) is course content, restored with or
        // without user info; process_googlemeet_aianalysis() decides what a copy without user info keeps.
        $paths[] = new restore_path_element(
            'googlemeet_aianalysis',
            '/activity/googlemeet/recordings/recording/aianalysis'
        );
        if ($userinfo) {
            $paths[] = new restore_path_element(
                'googlemeet_recordingprogress',
                '/activity/googlemeet/recordings/recording/recordingprogresses/recordingprogress'
            );
            $paths[] = new restore_path_element(
                'googlemeet_recordingsub',
                '/activity/googlemeet/recordingsubs/recordingsub'
            );
            $paths[] = new restore_path_element(
                'googlemeet_practiceattempt',
                '/activity/googlemeet/practiceattempts/practiceattempt'
            );
            $paths[] = new restore_path_element(
                'googlemeet_attendance',
                '/activity/googlemeet/events/event/attendances/attendance'
            );
        }

        $paths[] = new restore_path_element(
            'googlemeet_holiday',
            '/activity/googlemeet/holidays/holiday'
        );

        $paths[] = new restore_path_element(
            'googlemeet_cancelled',
            '/activity/googlemeet/cancelleddates/cancelleddate'
        );

        $paths[] = new restore_path_element(
            'googlemeet_meetingrule',
            '/activity/googlemeet/meetingrules/meetingrule'
        );

        return $this->prepare_activity_structure($paths);
    }

    /**
     * Process a googlemeet restore.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->course = $this->get_courseid();

        // Any changes to the list of dates that needs to be rolled should be same during course restore and course reset.
        // See MDL-9367. Reset moves these in googlemeet_reset_userdata() and the session, holiday and cancelled
        // dates in {@see \mod_googlemeet\local\schedule::shift_dates()}.
        // A timezone this site cannot compute in is no timezone: the activity then gets its organiser's when it is
        // first needed, and its dates are days of the server until then.
        $data->timezone = \mod_googlemeet\local\schedule_zone::is_valid($data->timezone ?? null) ? $data->timezone : null;
        $this->schedulezone = \mod_googlemeet\local\schedule_zone::of($data);
        $data->eventdate = $this->move_date($data->eventdate);
        $data->eventenddate = $this->move_date($data->eventenddate);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        // The copy must never act on the source activity's Google Calendar event: eventid is the
        // original's event (a later Calendar update or delete would hit it), so drop it. The Meet URL
        // is kept so the copy uses the same room; lastsync describes the original's Drive sync.
        // An activity coming back from the recycle bin is no copy: it gets the event the server recorded when it
        // was deleted, and never the one in the file.
        $this->bincourseid = $this->recycle_bin_course();
        $link = \mod_googlemeet\local\calendar_sync::claim_deleted_link((int)$oldid, $this->bincourseid);
        $data->eventid = null;
        $data->lastsync = null;
        // A backup can carry any text as the room: keep only what the activity form would store.
        $this->isroomless = trim((string)($data->url ?? '')) === '' && $link === null;
        $data->url = \mod_googlemeet\local\room_entry::clear_url($data->url ?? '') ?? '';
        // Cron acts as the creator with their Google token, and a backup can carry any user id or
        // e-mail (user mapping matches on values an .mbz can be edited to hold). So the restoring user
        // must be allowed to name the creator, as in the add form: a mapped creator (restore with
        // users) is kept only when it is the restorer or the restorer holds moodle/site:config.
        // Otherwise creatoremail is kept only when the restorer could have typed it: their own e-mail
        // (recorded as the creator) or, for an administrator, any e-mail (recorded as its single active
        // owner). Anything else is blanked and auto-sync switched off: the copy then acts as nobody
        // until its teacher links a Google account. Backups older than the column carry no id.
        // An activity that gets its event back gets the organiser recorded with it, whoever restores: nobody is
        // named anew, and the event is of no use to another account.
        $restorerid = (int)$this->get_task()->get_userid();
        $creatoruserid = (int)($data->creatoruserid ?? 0);
        $mappedid = $creatoruserid > 0 ? (int)$this->get_mappingid('user', $creatoruserid) : 0;
        $restorerisadmin = has_capability('moodle/site:config', \context_system::instance(), $restorerid);
        $data->creatoruserid = ($mappedid > 0 && ($mappedid === $restorerid || $restorerisadmin)) ? $mappedid : 0;
        if ($link !== null) {
            foreach ($link as $column => $value) {
                $data->$column = $value;
            }
        } else if ($data->creatoruserid === 0) {
            $email = trim((string)($data->creatoremail ?? ''));
            if ($email !== '' && \mod_googlemeet\local\creator::may_user_name_email($restorerid, $email)) {
                $own = (string)$DB->get_field('user', 'email', ['id' => $restorerid, 'deleted' => 0]);
                $data->creatoruserid = \mod_googlemeet\local\creator::same_email($email, $own)
                    ? $restorerid
                    : \mod_googlemeet\local\creator::userid_for_email($email, '', 0);
            } else if ($email !== '') {
                $data->creatoremail = '';
                $data->autosynchours = 0;
            }
        }
        // The name the organiser stands for comes with the organiser, by the same rule. A backup that does not say
        // which one it is (older than the field) gives none: what only the activity's name finds enters hidden
        // until the organiser saves the copy.
        $data->searchname = trim((string)($data->creatoremail ?? '')) !== '' ? ($data->searchname ?? null) : null;
        // The files of a former organiser are as invisible to the copy's; a date to come would hide all of them.
        $data->organisersince = min(max(0, (int)($data->organisersince ?? 0)), time());
        $data->groupid = $this->map_group((int)($data->groupid ?? 0));
        $data->guestallgroups = empty($data->guestallgroups) ? 0 : 1;
        $data->groupset = \mod_googlemeet\local\group_set::restored_key(
            isset($data->groupset) ? (string)$data->groupset : null,
            $this->bincourseid > 0,
            $this->task->get_info()->type === backup::TYPE_1ACTIVITY,
            $this->get_restoreid()
        );
        if (\mod_googlemeet\local\group_choice::has_others($data->url, 0, $data->groupid)) {
            // The room is of other people: the ones of the original, or, for an activity back from the recycle bin, whom it
            // was given to meanwhile. This one waits for a room of its own, with whoever creates it.
            $data->eventid = null;
            foreach (\mod_googlemeet\local\group_choice::NO_ROOM as $column => $value) {
                $data->$column = $value;
            }
            $data->searchname = null;
            $this->isroomless = true;
        }
        // A copy without user data (new course edition, duplicate) shares the Meet room of the
        // original; reading attendance must be switched on again deliberately by its teacher.
        if (!$this->userinfo) {
            $data->attendanceenabled = 0;
        }

        // Insert the googlemeet record.
        $newitemid = $DB->insert_record('googlemeet', $data);
        // Immediately after inserting "activity" record, call this.
        $this->apply_activity_instance($newitemid);
    }

    /**
     * The meeting rules of the backup, by rule.
     *
     * @return string[] Rule => choice.
     */
    private function waiting_rules(): array {
        $prefix = strlen(\mod_googlemeet\local\meeting_rules::FIELD);
        $rules = [];
        foreach ($this->meetingrules as $field => $choice) {
            $rules[substr($field, $prefix)] = $choice;
        }
        return array_intersect_key($rules, \mod_googlemeet\local\meeting_rules::RULES);
    }

    /**
     * The group an activity is restored with. One that cannot be told closes it: it never becomes everybody's.
     *
     * @param int $groupid Group in the backup.
     * @return int Group of the target course, or a constant of {@see \mod_googlemeet\local\group_fence}.
     */
    private function map_group(int $groupid): int {
        global $DB;
        if ($groupid === \mod_googlemeet\local\group_fence::EVERYBODY) {
            return $groupid;
        }
        $mapped = $groupid > 0 ? (int)$this->get_mappingid('group', $groupid) : 0;
        // A restore that brings no groups into the course they are in, a duplicate among them. An id of another site says nothing.
        if (!$mapped && $groupid > 0 && $this->task->is_samesite()) {
            $mapped = $groupid;
        }
        return $mapped > 0 && $DB->record_exists('groups', ['id' => $mapped, 'courseid' => $this->get_courseid()])
            ? $mapped : \mod_googlemeet\local\group_fence::LOST;
    }

    /**
     * The course whose recycle bin this restore empties, 0 when no bin is restoring.
     *
     * The recycle bin is the only one that restores in backup::MODE_AUTOMATED, read from core's record of the
     * controller and not from the backup file, which anybody who may restore can edit. A course bin restores an
     * activity into its own course; the category bin restores a deleted course as a new one, and then the course is
     * the deleted one.
     *
     * @return int
     */
    private function recycle_bin_course(): int {
        global $DB;
        $mode = $DB->get_field('backup_controllers', 'purpose', [
            'backupid' => $this->get_restoreid(),
            'operation' => backup::OPERATION_RESTORE,
        ]);
        if ($mode === false || (int)$mode !== backup::MODE_AUTOMATED || !$this->task->is_samesite()) {
            return 0;
        }
        if ((int)$this->task->get_target() !== backup::TARGET_NEW_COURSE) {
            return (int)$this->get_courseid();
        }
        $original = (int)$this->task->get_old_courseid();
        return $original > 0 && !$DB->record_exists('course', ['id' => $original]) ? $original : 0;
    }

    /**
     * Move a date of the schedule by the restore's offset, as calendar days, so a clock change moves no class.
     *
     * @param int|string|null $date Date in the backup.
     * @return int|string|null An empty date is returned as it is.
     */
    private function move_date($date) {
        return empty($date)
            ? $date
            : \mod_googlemeet\local\schedule_zone::shift(
                (int)$date,
                (int)$this->apply_date_offset($date) - (int)$date,
                $this->schedulezone
            );
    }

    /**
     * Process a event restore.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_event($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;

        $data->googlemeetid = $this->get_new_parentid('googlemeet');
        $olddate = (int)$data->eventdate;
        $data->eventdate = $this->move_date($data->eventdate);
        $this->sessionmoves[$oldid] = (int)$data->eventdate - $olddate;
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        // Auto-sync bookkeeping. Sessions already over keep the backed-up state, so a
        // restore does not re-trigger auto-sync against old sessions. Sessions that (after the date
        // offset of a course restore) are still to come have never been synced for this copy: reset
        // them, otherwise an "autosynced" flag copied from the original would block their sync.
        $end = (int)$data->eventdate + (int)($data->duration ?? 0);
        if ($end > time()) {
            $data->autosynced = 0;
            $data->syncattempts = 0;
            $data->nextsyncattempt = 0;
        }

        $newitemid = $DB->insert_record('googlemeet_events', $data);
        $this->set_mapping('googlemeet_event', $oldid, $newitemid);

        if ($end <= time() && empty($data->autosynced)) {
            $this->oversessions[(int)$newitemid] = $end;
        }
    }

    /**
     * Process a recording restore.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_recording($data) {
        global $DB, $CFG;

        $data = (object)$data;
        $oldid = $data->id;

        $data->googlemeetid = $this->get_new_parentid('googlemeet');
        $data->timemodified = $this->apply_date_offset($data->timemodified);
        // A backup can carry any text here: keep a Google Drive address and the values the plugin writes.
        $data->webviewlink = \mod_googlemeet\local\recording_media::drive_url($data->webviewlink ?? '');
        $data->visible = empty($data->visible) ? 0 : 1;
        $extra = \mod_googlemeet\local\recording_locator::PLACEMENT_EXTRA;
        $data->placement = ($data->placement ?? '') === $extra ? $extra : \mod_googlemeet\local\recording_locator::PLACEMENT_MAIN;
        // Not backed up: recompute durationseconds from the text duration (NULL when it cannot be parsed).
        require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
        $data->durationseconds = \mod_googlemeet\local\recording_format::recording_duration_to_seconds($data->duration ?? '')
            ?: null;

        // The session the recording belongs to is one of the events restored just before (the events
        // element precedes the recordings); a session that was not restored leaves the row without one.
        // Backups older than the column carry none, and the column defaults apply to the other lookup fields.
        // The recorded span is shown and judged beside its session, so it moves with it.
        if (!empty($data->sessionid)) {
            $move = $this->sessionmoves[$data->sessionid] ?? 0;
            foreach (['recordingstart', 'recordingend'] as $field) {
                if (!empty($data->$field)) {
                    $data->$field = (int)$data->$field + $move;
                }
            }
            $data->sessionid = (int)$this->get_mappingid('googlemeet_event', $data->sessionid) ?: null;
        } else {
            $data->sessionid = null;
        }

        // The backup may be older than the erasure, which only a row of the file on this site tells then.
        $texterased = !empty($data->textserased) || \mod_googlemeet\local\erased_texts::is_erased($data)
            || \mod_googlemeet\local\erased_texts::is_file_erased((string)($data->recordingid ?? ''));
        // Without user information, drop the participant-derived transcript and notes, also when the
        // backup carries them (made with user data, or by a version that always included them).
        if (!$this->userinfo) {
            unset($data->transcripttext);
            unset($data->transcriptfileid);
            unset($data->notestext);
            unset($data->notesdocid);
            unset($data->notesreviewed);
        }

        // What this site did to the file on Drive is never the backup's to say, nor that the sync trashed it, which
        // the sync undoes. Nor that Google Meet or the organiser led to it, or to a document not read yet: the next
        // sync asks Meet.
        unset($data->timeshared, $data->deleted, $data->timedeleted, $data->trashreason);
        $data->source = \mod_googlemeet\local\recording_locator::SOURCE_DRIVESEARCH;
        foreach (['transcripttext' => 'transcriptfileid', 'notestext' => 'notesdocid'] as $text => $document) {
            if (empty($data->$text)) {
                unset($data->$document);
            }
        }
        // Last, since the rule above drops the id of a document without a text, which is what the mark is.
        if ($texterased) {
            $data->transcripttext = null;
            $data->notestext = null;
            $data->transcriptfileid = \mod_googlemeet\privacy\provider::TEXT_ERASED;
            $data->notesdocid = \mod_googlemeet\privacy\provider::TEXT_ERASED;
        }

        $newitemid = $DB->insert_record('googlemeet_recordings', $data);
        $this->set_mapping('googlemeet_recording', $oldid, $newitemid);
    }

    /**
     * Keep out of the copy a file somebody deleted in the original.
     *
     * @param array $data The data in object form
     * @return void
     */
    protected function process_googlemeet_recordingdeletion($data) {
        $data = (object)$data;
        \mod_googlemeet\local\recording_cleanup::add_deletion(
            (int)$this->get_new_parentid('googlemeet'),
            (string)($data->recordingid ?? ''),
            (int)($data->timedeleted ?? 0),
            !empty($data->textserased),
            !empty($data->unlinked)
        );
    }

    /**
     * Keep a meeting rule of the backup until the activity is complete.
     *
     * @param array $data The data in object form
     * @return void
     */
    protected function process_googlemeet_meetingrule($data) {
        $data = (object)$data;
        $this->meetingrules[\mod_googlemeet\local\meeting_rules::FIELD . ($data->rule ?? '')] = (string)($data->choice ?? '');
    }

    /**
     * Process an AI analysis restore.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_aianalysis($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;

        $data->recordingid = $this->get_new_parentid('googlemeet_recording');
        if (
            empty($data->recordingid)
                || $DB->record_exists('googlemeet_ai_analysis', ['recordingid' => $data->recordingid])
        ) {
            return;
        }
        $data->timecreated = $this->apply_date_offset($data->timecreated);
        $data->timemodified = $this->apply_date_offset($data->timemodified);
        // Backups made before the AI review state existed hold content students could already see.
        if (!isset($data->reviewed)) {
            $data->reviewed = 1;
            $data->timereviewed = 0;
            $data->reviewedby = 0;
        }
        $data->timereviewed = empty($data->timereviewed) ? 0 : $this->apply_date_offset($data->timereviewed);
        $data->reviewedby = empty($data->reviewedby) ? 0 : (int)($this->get_mappingid('user', $data->reviewedby) ?: 0);

        // Made from what was said, so an erasure takes it too: this backup may be older.
        $recording = $DB->get_record(
            'googlemeet_recordings',
            ['id' => $data->recordingid],
            'id, transcriptfileid, notesdocid',
            MUST_EXIST
        );
        if (\mod_googlemeet\local\erased_texts::is_erased($recording)) {
            return;
        }

        // Only finished analyses are copied, with or without user information: a pending, processing
        // or failed one would make the copy queue its own (paid) AI run against the same Drive file.
        if (($data->status ?? '') !== 'completed') {
            return;
        }
        // The transcript is participant-derived personal data: never restore it without user
        // information (also strips it from backups made with user data).
        if (!$this->userinfo) {
            $data->transcript = null;
        }

        $newitemid = $DB->insert_record('googlemeet_ai_analysis', $data);
        $this->set_mapping('googlemeet_aianalysis', $oldid, $newitemid);
    }

    /**
     * Process a recording progress restore.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_recordingprogress($data) {
        global $DB;

        $data = (object)$data;
        $data->recordingid = $this->get_new_parentid('googlemeet_recording');
        $data->userid = $this->get_mappingid('user', $data->userid);
        $data->timecreated = $this->apply_date_offset($data->timecreated);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        if (empty($data->userid)) {
            return;
        }

        if (
            !$DB->record_exists(
                'googlemeet_recording_progress',
                ['recordingid' => $data->recordingid, 'userid' => $data->userid]
            )
        ) {
            $DB->insert_record('googlemeet_recording_progress', $data);
        }
    }

    /**
     * Process a recording subscription restore.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_recordingsub($data) {
        global $DB;

        $data = (object)$data;
        $data->googlemeetid = $this->get_new_parentid('googlemeet');
        $data->userid = $this->get_mappingid('user', $data->userid);
        $data->timecreated = $this->apply_date_offset($data->timecreated);

        if (empty($data->userid)) {
            return;
        }

        if (
            !$DB->record_exists(
                'googlemeet_recording_subs',
                ['googlemeetid' => $data->googlemeetid, 'userid' => $data->userid]
            )
        ) {
            $DB->insert_record('googlemeet_recording_subs', $data);
        }
    }

    /**
     * Process a practice attempt restore.
     *
     * Questions are created by the root task before any activity, so their mapping exists here.
     * Attempts whose user, recording (e.g. trashed, not backed up) or question cannot be mapped
     * are skipped.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_practiceattempt($data) {
        global $DB;

        $data = (object)$data;
        $data->googlemeetid = $this->get_new_parentid('googlemeet');
        $data->recordingid = (int)$this->get_mappingid('googlemeet_recording', $data->recordingid);
        $data->questionid = (int)$this->get_mappingid('question', $data->questionid);
        $data->userid = (int)$this->get_mappingid('user', $data->userid);
        $data->timecreated = $this->apply_date_offset($data->timecreated);

        if (empty($data->recordingid) || empty($data->questionid) || empty($data->userid)) {
            return;
        }
        $DB->insert_record('googlemeet_practice_attempts', $data);
    }

    /**
     * Process an attendance restore.
     *
     * Unmatched participants (userid 0) keep userid 0; rows of users that cannot be mapped are
     * skipped. after_execute() marks the session as fetched so the copy does not query Google again.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_attendance($data) {
        global $DB;

        $data = (object)$data;
        $data->googlemeetid = $this->get_new_parentid('googlemeet');
        $data->eventid = $this->get_new_parentid('googlemeet_event');
        if (!empty($data->userid)) {
            $data->userid = (int)$this->get_mappingid('user', $data->userid);
            if (empty($data->userid)) {
                return;
            }
        } else {
            $data->userid = 0;
        }
        // The passes are counted from the first join, so they move with it.
        $data->spans = \mod_googlemeet\local\attendance\passes::clean(
            $data->spans ?? null,
            (int)$data->timejoined,
            (int)$data->timeleft
        );
        $data->isstaff = $data->userid && is_numeric($data->isstaff ?? null) ? (int)(bool)$data->isstaff : null;
        $data->timejoined = $this->apply_date_offset($data->timejoined);
        $data->timeleft = $this->apply_date_offset($data->timeleft);
        // When it was read, whatever the dates of the copy: the term of its passes is counted from it.
        $data->timecreated = min((int)$data->timecreated, time());
        $data->timemodified = $this->apply_date_offset($data->timemodified);
        $DB->insert_record('googlemeet_attendance', $data);
    }

    /**
     * Mark every restored session with attendance as fetched, with the counts of its restored rows.
     *
     * The sync table is not backed up: participants and matched are counted from the attendance
     * rows the copy holds (rows of unmapped users were skipped), which is what the attendance page
     * then lists. conferences is not derivable from the rows and stays 0; nothing displays it.
     *
     * @return void
     */
    protected function restore_attendance_sync(): void {
        global $DB;

        $googlemeetid = $this->get_new_parentid('googlemeet');
        $counts = $DB->get_records_sql(
            "SELECT a.eventid,
                    COUNT(1) AS participants,
                    SUM(CASE WHEN a.userid > 0 THEN 1 ELSE 0 END) AS matched
               FROM {googlemeet_attendance} a
              WHERE a.googlemeetid = :googlemeetid AND a.matchedby <> :erased
                AND NOT EXISTS (SELECT 1 FROM {googlemeet_attendance_sync} s WHERE s.eventid = a.eventid)
           GROUP BY a.eventid",
            ['googlemeetid' => $googlemeetid, 'erased' => \mod_googlemeet\local\attendance\service::MATCH_ERASED]
        );
        foreach ($counts as $count) {
            $DB->insert_record('googlemeet_attendance_sync', (object)[
                'googlemeetid' => $googlemeetid,
                'eventid' => (int)$count->eventid,
                'status' => \mod_googlemeet\local\attendance\service::STATUS_DONE,
                'attempts' => 1,
                'participants' => (int)$count->participants,
                'matched' => (int)$count->matched,
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * Process a holiday restore.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_holiday($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;

        $data->googlemeetid = $this->get_new_parentid('googlemeet');
        $data->startdate = $this->move_date($data->startdate);
        $data->enddate = $this->move_date($data->enddate);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        $newitemid = $DB->insert_record('googlemeet_holidays', $data);
        $this->set_mapping('googlemeet_holiday', $oldid, $newitemid);
    }

    /**
     * Process a cancelled date restore.
     *
     * @param object $data The data in object form
     * @return void
     */
    protected function process_googlemeet_cancelled($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;

        $data->googlemeetid = $this->get_new_parentid('googlemeet');
        $data->cancelleddate = $this->move_date($data->cancelleddate);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        $newitemid = $DB->insert_record('googlemeet_cancelled', $data);
        $this->set_mapping('googlemeet_cancelled', $oldid, $newitemid);
    }

    /**
     * Defines post-execution actions.
     */
    protected function after_execute() {
        $this->restore_attendance_sync();
        // A session never synced and already over belongs to the original: the copy must neither look for its
        // recording nor tell its teachers that there is none. One back from the recycle bin goes on where it was.
        if (!$this->bincourseid) {
            foreach ($this->oversessions as $sessionid => $end) {
                \mod_googlemeet\local\schedule::close_session(
                    (int)$this->get_new_parentid('googlemeet'),
                    $sessionid,
                    $end,
                    time()
                );
            }
        }
        // Stored only for an activity that got its Google event back: a copy does not decide what the room does.
        if (!\mod_googlemeet\local\meeting_rules::denied(null, $this->meetingrules)) {
            \mod_googlemeet\local\meeting_rules::save((int)$this->get_new_parentid('googlemeet'), $this->meetingrules, true);
            if ($this->isroomless) {
                // They waited for a room, and go on waiting: whoever creates it is told them first.
                \mod_googlemeet\local\meeting_rules::wait(
                    (int)$this->get_new_parentid('googlemeet'),
                    $this->waiting_rules()
                );
            }
        }
        // The files may have been unshared when the original was deleted.
        \mod_googlemeet\local\recording_sharing::queue_for_activity((int)$this->get_new_parentid('googlemeet'));
        $this->add_related_files('mod_googlemeet', 'intro', null);
        $this->add_related_files('mod_googlemeet', 'attachment', null);
        $this->add_related_files('mod_googlemeet', 'recordingmaterial', 'googlemeet_recording');
    }

    /**
     * Re-bind the restored practice questions to the new activity and recordings, and tell Google of moved dates.
     *
     * Runs after the whole restore plan, i.e. once core has created the question categories and
     * moved them (with their tag instances) into this activity's new module context.
     */
    protected function after_restore() {
        global $DB;

        $context = context_module::instance($this->task->get_moduleid());
        // An activity back from the recycle bin with its Google event, in a course whose start date moved meanwhile.
        $googlemeet = $DB->get_record('googlemeet', ['id' => $this->task->get_activityid()]);
        if (!empty($googlemeet->eventid) && array_filter($this->sessionmoves)) {
            \mod_googlemeet\local\calendar_sync::queue_update($googlemeet, (int)$this->task->get_userid());
        }
        \mod_googlemeet\question_service::remap_restored_questions(
            $context,
            (int)$this->task->get_old_moduleid(),
            function (int $oldrecordingid) {
                return $this->get_mappingid('googlemeet_recording', $oldrecordingid);
            }
        );
    }
}
