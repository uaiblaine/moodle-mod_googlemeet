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

use completion_info;
use context_module;
use stdClass;

/**
 * Recording listing, counts, the Drive sync entry point, display names, lesson titles and the
 * lookup of one recording the current user may open.
 *
 * Also holds the course-module-viewed event and completion helper that view.php and the
 * mobile view call.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recordings {
    /** @var int Seconds after a recording was made during which its notes and transcript are still looked for. */
    public const LATE_DOCUMENTS_AGE = 14 * DAYSECS;

    /** @var int[] Seconds before each look for the documents of a new recording that came without them. */
    private const LATE_DOCUMENTS_DELAYS = [3 * HOURSECS, 12 * HOURSECS, 36 * HOURSECS];

    /** @var int Recordings of one activity whose late documents are looked for in one run. */
    private const LATE_DOCUMENTS_LIMIT = 50;

    /**
     * List recordings with their display, AI and status fields for the templates.
     *
     * Unreviewed AI content is dropped for users who may not see it ({@see \mod_googlemeet\local\ai_review}),
     * so the list snippet, search, topic chips and topic practice built from this list never expose it.
     *
     * @param array $params Field conditions on googlemeet_recordings, e.g. ['googlemeetid' => 5]; 'deleted' defaults to 0.
     * @param bool $includeai Include AI analysis data.
     * @param string $order Sort order: 'DESC' for newest first, 'ASC' for oldest first.
     * @param int $limit Maximum number of recordings to return (0 for all).
     * @param int $offset Number of recordings to skip.
     * @return stdClass[] List of recordings.
     * @throws \dml_exception
     * @throws \coding_exception
     */
    public static function list_recordings($params, $includeai = false, $order = 'DESC', $limit = 0, $offset = 0) {
        global $DB;

        // Validate order parameter.
        $order = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';
        if (!array_key_exists('deleted', $params)) {
            $params['deleted'] = 0;
        }

        $recordings = $DB->get_records(
            'googlemeet_recordings',
            $params,
            'createdtime ' . $order,
            'id,googlemeetid,name,createdtime,duration,webviewlink,visible,placement,source,sessionid,recordingstart,recordingend',
            $offset,
            $limit
        );

        // Get all recording IDs for batch AI query.
        $recordingids = array_keys($recordings);

        // Fetch AI analysis data if enabled and there are recordings.
        $aidata = [];
        if ($includeai && !empty($recordingids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($recordingids, SQL_PARAMS_NAMED);
            $sql = "SELECT recordingid, summary, keypoints, topics, status, error, aimodel, timemodified, retrycount, nextretry,
                           reviewed
                    FROM {googlemeet_ai_analysis}
                    WHERE recordingid $insql";
            $airecords = $DB->get_records_sql($sql, $inparams);
            foreach ($airecords as $ai) {
                $aidata[$ai->recordingid] = $ai;
            }
        }

        // Per activity instance: whether the current user may see unreviewed AI content.
        $canseeunreviewed = [];

        $formattedrecordings = [];
        foreach ($recordings as $recording) {
            $recording->webviewlink = recording_media::drive_url($recording->webviewlink);
            $recording->originalname = $recording->name;
            $recording->displayname = self::display_name((string)$recording->name);
            $recording->createdtimeformatted = userdate($recording->createdtime);
            $recording->createddateshort = recording_format::short_date((int)$recording->createdtime, 'strftimedmy');
            $recording->isnew = recording_format::recording_is_new((int)$recording->createdtime, time(), 7);
            $recording->dategroup = recording_format::recording_date_group((int)$recording->createdtime);

            $ai = $aidata[$recording->id] ?? null;
            $status = $ai->status ?? null;
            $flags = recording_format::ai_status_flags($status);
            foreach ($flags as $key => $value) {
                $recording->$key = $value;
            }

            // The hasai flag means a completed analysis with some content.
            $hascontent = $ai && $status === 'completed'
                && (trim((string)$ai->summary) !== '' || ($ai->keypoints ?? '') !== '' || ($ai->topics ?? '') !== '');
            // Unreviewed content is dropped for students; teachers keep it with a "pending review" flag.
            $recording->aipendingreview = false;
            if ($hascontent && \mod_googlemeet\local\ai_review::is_pending_review($ai)) {
                $gmid = (int)$recording->googlemeetid;
                if (!array_key_exists($gmid, $canseeunreviewed)) {
                    $canseeunreviewed[$gmid] = \mod_googlemeet\local\ai_review::can_see_unreviewed($gmid);
                }
                $hascontent = $canseeunreviewed[$gmid];
                $recording->aipendingreview = $hascontent;
            }
            // Teachers see a stuck analysis as such (not as an endless "in progress").
            $recording->aistatusisstuck = false;
            if ($ai && \mod_googlemeet\ai_service::is_stuck($ai)) {
                $gmid = (int)$recording->googlemeetid;
                if (!array_key_exists($gmid, $canseeunreviewed)) {
                    $canseeunreviewed[$gmid] = \mod_googlemeet\local\ai_review::can_see_unreviewed($gmid);
                }
                if ($canseeunreviewed[$gmid]) {
                    $recording->aistatusisstuck = true;
                    $recording->aistatusisprocessing = false;
                }
            }
            if ($hascontent) {
                $recording->hasai = true;
                $recording->aisummary = $ai->summary;
                $recording->aisummarypreview = recording_format::truncate_summary((string)$ai->summary, 200);
                $recording->aikeypoints = json_decode($ai->keypoints ?? '') ?: [];
                $recording->aikeypointscount = count($recording->aikeypoints);
                $recording->aikeypointslabel = recording_format::keypoints_label($recording->aikeypointscount);
                $recording->aitopics = json_decode($ai->topics ?? '') ?: [];
                $tp = recording_search::topic_preview($recording->aitopics, 3);
                $recording->aitopicsvisible = $tp['visible'];
                $recording->aitopicsoverflow = $tp['overflow'];
                $recording->aimodel = $ai->aimodel;
                $recording->aidate = recording_format::short_date((int)$ai->timemodified, 'strftimedmy');
            } else {
                $recording->hasai = false;
                $recording->aisummary = '';
                $recording->aisummarypreview = '';
                $recording->aikeypoints = [];
                $recording->aikeypointscount = 0;
                $recording->aikeypointslabel = '';
                $recording->aitopics = [];
                $recording->aitopicsvisible = [];
                $recording->aitopicsoverflow = 0;
                $recording->aimodel = '';
                $recording->aidate = '';
            }

            $formattedrecordings[] = $recording;
        }

        return $formattedrecordings;
    }

    /**
     * Counts the total number of recordings for a Google Meet instance.
     *
     * @param array $params Field conditions on googlemeet_recordings; 'deleted' defaults to 0.
     * @return int Total number of recordings.
     * @throws \dml_exception
     */
    public static function count_recordings($params) {
        global $DB;
        if (!array_key_exists('deleted', $params)) {
            $params['deleted'] = 0;
        }
        return $DB->count_records('googlemeet_recordings', $params);
    }

    /**
     * Synchronizes Google Drive recordings with the database.
     *
     * New Drive files are inserted, and trashed rows that reappear are restored when the sync itself had
     * trashed them ({@see recording_cleanup::sync_may_restore()}). An active row the
     * search did not return is moved to the trash only when $gonefilter confirms its Drive file is
     * gone (deleted or in the Drive trash): absence from a search is not a fact about the file, and a
     * change in how recordings are searched must not empty an activity. Each new row gets its
     * placement ({@see recording_locator::placement()}); an extra starts hidden from students, and so does a
     * file found only by a name the organiser never saved (->unvouched). A row
     * whose session or recorded span this sync fills gets its placement recomputed, unless a teacher
     * placed it. The current user must pass {@see creator::may_sync()}.
     *
     * @param int $googlemeetid the googlemeet ID
     * @param array $files Drive recording objects (recordingId, name, createdTime, duration, webViewLink, optional
     *     notestext/notesdocid, transcripttext/transcriptfileid, and the lookup fields source, sessionid,
     *     conferencerecord, recordingstart, recordingend); entries with ->unprocessed set are neither inserted nor
     *     restored. The lookup fields of an existing row are refreshed by {@see self::lookup_fields_update()}.
     * @param bool $deferenrichment Queue one process_recording_enrichment task for the new and restored recordings
     *     instead of queuing AI analysis and new-recording notifications here.
     * @param callable|null $gonefilter Receives the Drive ids of active rows missing from $files and returns those
     *     whose file is gone ({@see \mod_googlemeet\client::drive_files_gone()}); null trashes nothing.
     * @return array 'recordings' list, 'stats' (inserted, updated (rows given notes or lookup fields), trashed,
     *     restored counts, and 'missing': active rows the search did not return but kept), 'newrecordingids' and
     *     'restoredrecordingids'.
     * @throws \dml_exception
     * @throws \required_capability_exception
     * @throws \moodle_exception
     */
    public static function sync_recordings($googlemeetid, $files, bool $deferenrichment = false, ?callable $gonefilter = null) {
        global $DB, $USER;

        $cm = get_coursemodule_from_instance('googlemeet', $googlemeetid, 0, false, MUST_EXIST);
        $context = context_module::instance($cm->id);
        creator::require_may_sync((object)['id' => $googlemeetid], $context, (int)$USER->id);

        $googlemeetrecordings = $DB->get_records('googlemeet_recordings', ['googlemeetid' => $googlemeetid]);

        // Scheduled sessions and the shortest class recording, for the placement rule.
        $sessions = self::sessions_by_id((int)$googlemeetid);
        $extraminutes = recording_locator::extra_minutes();

        // Lookup maps keyed by the Drive recording id.
        $recordingsbyid = [];
        foreach ($googlemeetrecordings as $rec) {
            $recordingsbyid[$rec->recordingid] = $rec;
        }

        $fileidsmap = [];
        $filesbyid = [];
        foreach ($files as $file) {
            if (isset($file->recordingId)) {
                $fileidsmap[$file->recordingId] = true;
                $filesbyid[$file->recordingId] = $file;
            }
        }

        $insertrecordings = [];
        $restorerecordings = [];
        $trashrecordings = [];

        foreach ($files as $file) {
            if (isset($file->unprocessed) || empty($file->recordingId)) {
                continue;
            }
            if (!isset($recordingsbyid[$file->recordingId])) {
                $insertrecordings[] = $file;
                continue;
            }
            if (recording_cleanup::sync_may_restore($recordingsbyid[$file->recordingId])) {
                $restorerecordings[] = $file;
            }
        }

        // No 'deleted' counter: a recording gone from Drive is trashed, never hard-deleted, here.
        $stats = [
            'inserted' => 0,
            'updated' => 0,
            'trashed' => 0,
            'restored' => 0,
            'missing' => 0,
        ];

        // Drive id => row id of active rows the search did not return.
        $missing = [];
        // A file made before the activity changed organiser is of another account: this one never sees it, gone or not.
        $organisersince = (int)$DB->get_field('googlemeet', 'organisersince', ['id' => $googlemeetid]);
        $notseen = 0;
        $updatednotes = 0;
        foreach ($googlemeetrecordings as $googlemeetrecording) {
            if (!isset($fileidsmap[$googlemeetrecording->recordingid])) {
                if (!empty($googlemeetrecording->deleted)) {
                    continue;
                }
                if ((int)$googlemeetrecording->createdtime < $organisersince) {
                    $notseen++;
                    continue;
                }
                // Not returned by the search: trashed below only if Drive confirms the file is gone.
                $missing[$googlemeetrecording->recordingid] = $googlemeetrecording->id;
                continue;
            }

            if (!empty($googlemeetrecording->deleted)) {
                continue;
            }

            // Backfill notes for an active recording that just received them (Gemini notes are often
            // published after the recording first synced), and the session and recorded times a later
            // source found. The Drive metadata of an active row is not updated.
            $incoming = $filesbyid[$googlemeetrecording->recordingid] ?? null;
            if (!$incoming || isset($incoming->unprocessed)) {
                continue;
            }
            $update = self::lookup_fields_update($googlemeetrecording, $incoming);
            $update += self::placement_update($googlemeetrecording, $update, $sessions, $extraminutes);
            if (empty($googlemeetrecording->notestext) && !empty($incoming->notestext)) {
                $update += recording_notes::new_content($incoming->notestext, $incoming->notesdocid ?? null);
            }
            if (empty($googlemeetrecording->transcripttext) && !empty($incoming->transcripttext)) {
                $update['transcripttext'] = $incoming->transcripttext;
                $update['transcriptfileid'] = $incoming->transcriptfileid ?? null;
            }
            // Documents Meet named after the recording was stored: the enrichment task reads them.
            foreach (['notesdocid' => 'notestext', 'transcriptfileid' => 'transcripttext'] as $docfield => $textfield) {
                if (
                    empty($googlemeetrecording->$textfield) && empty($googlemeetrecording->$docfield)
                        && !empty($incoming->$docfield) && !isset($update[$docfield])
                ) {
                    $update[$docfield] = $incoming->$docfield;
                }
            }
            $update = erased_texts::drop((int)$googlemeetrecording->id, $update);
            if ($update) {
                $DB->update_record('googlemeet_recordings', (object)($update + [
                    'id' => $googlemeetrecording->id,
                    'timemodified' => time(),
                ]));
                $updatednotes++;
                if (($update['placement'] ?? '') === recording_locator::PLACEMENT_MAIN) {
                    \mod_googlemeet\ai_service::queue_automatically([(int)$googlemeetrecording->id]);
                }
            }
        }
        $stats['updated'] = $updatednotes;

        if ($missing) {
            $gone = $gonefilter !== null ? array_flip(($gonefilter)(array_map('strval', array_keys($missing)))) : [];
            foreach ($missing as $driveid => $rowid) {
                if (isset($gone[(string)$driveid])) {
                    $trashrecordings[] = $rowid;
                }
            }
        }
        $stats['missing'] = count($missing) - count($trashrecordings) + $notseen;

        if ($trashrecordings) {
            [$insql, $inparams] = $DB->get_in_or_equal($trashrecordings, SQL_PARAMS_NAMED);
            $now = time();
            $params = $inparams + [
                'deleted' => 1,
                'timedeleted' => $now,
                'trashreason' => \mod_googlemeet\local\recording_cleanup::TRASH_SYNC,
                'timemodified' => $now,
            ];
            $DB->execute("UPDATE {googlemeet_recordings}
                             SET deleted = :deleted,
                                 timedeleted = :timedeleted,
                                 trashreason = :trashreason,
                                 timemodified = :timemodified
                           WHERE id $insql AND deleted = 0", $params);
            $stats['trashed'] = count($trashrecordings);
        }

        if ($restorerecordings) {
            $restoredrecordingids = [];
            foreach ($restorerecordings as $restorerecording) {
                // Read again: Drive was asked about other files since, time enough for a teacher to delete it.
                $existing = $DB->get_record(
                    'googlemeet_recordings',
                    ['id' => $recordingsbyid[$restorerecording->recordingId]->id]
                );
                if (!$existing || !recording_cleanup::sync_may_restore($existing)) {
                    continue;
                }
                $restoredrecordingids[] = (int)$existing->id;
                $update = (object)[
                    'id' => $existing->id,
                    'name' => $restorerecording->name,
                    'createdtime' => $restorerecording->createdTime,
                    'duration' => $restorerecording->duration,
                    'durationseconds' => recording_format::recording_duration_to_seconds($restorerecording->duration) ?: null,
                    'webviewlink' => $restorerecording->webViewLink,
                    'deleted' => 0,
                    'timedeleted' => 0,
                    'trashreason' => '',
                    'timemodified' => time(),
                ];
                if (empty($existing->notestext) && !empty($restorerecording->notestext)) {
                    $notes = recording_notes::new_content($restorerecording->notestext, $restorerecording->notesdocid ?? null);
                    foreach ($notes as $field => $value) {
                        $update->$field = $value;
                    }
                }
                $lookup = self::lookup_fields_update($existing, $restorerecording);
                $lookup += self::placement_update($existing, $lookup, $sessions, $extraminutes);
                foreach ($lookup as $field => $value) {
                    $update->$field = $value;
                }
                $DB->update_record('googlemeet_recordings', (object)erased_texts::drop((int)$existing->id, (array)$update));
            }
            $stats['restored'] = count($restoredrecordingids);
        } else {
            $restoredrecordingids = [];
        }

        $newrecordingids = [];
        if ($insertrecordings) {
            foreach ($insertrecordings as $insertrecording) {
                $recording = self::row_from_file((int)$googlemeetid, $insertrecording, $sessions, $extraminutes);
                $newrecordingids[] = $DB->insert_record('googlemeet_recordings', $recording);
            }
            $stats['inserted'] = count($insertrecordings);

            if (!$deferenrichment && $DB->record_exists('googlemeet_recording_subs', ['googlemeetid' => $googlemeetid])) {
                $task = new \mod_googlemeet\task\notify_new_recordings();
                $task->set_custom_data([
                    'googlemeetid' => $googlemeetid,
                    'newcount' => $stats['inserted'],
                    'recordingids' => $newrecordingids,
                ]);
                \core\task\manager::queue_adhoc_task($task);
            }
        }

        if (!$deferenrichment) {
            \mod_googlemeet\ai_service::queue_automatically(array_merge($newrecordingids, $restoredrecordingids));
        }

        if ($deferenrichment) {
            $enrichmentids = array_values(array_unique(array_merge(
                $newrecordingids,
                $restoredrecordingids,
                array_keys(self::missing_documents((int)$googlemeetid))
            )));
            if (!empty($enrichmentids)) {
                $task = new \mod_googlemeet\task\process_recording_enrichment();
                $task->set_custom_data([
                    'googlemeetid' => $googlemeetid,
                    'recordingids' => $enrichmentids,
                    // Only inserts are announced to the subscribers, as without $deferenrichment.
                    'newrecordingids' => $newrecordingids,
                    'restoredrecordingids' => $restoredrecordingids,
                ]);
                \core\task\manager::queue_adhoc_task($task, true);
            }
        }

        // Update lastsync even when nothing changed.
        $DB->set_field('googlemeet', 'lastsync', time(), ['id' => $googlemeetid]);

        return [
            'recordings' => self::list_recordings(['googlemeetid' => $googlemeetid]),
            'stats' => $stats,
            'newrecordingids' => $newrecordingids,
            'restoredrecordingids' => $restoredrecordingids,
        ];
    }

    /**
     * The row of a Drive file that enters an activity, found by a sync or linked by hand.
     *
     * An extra (outside the schedule or too short) and a file nobody vouched for start hidden from students. A
     * file whose texts were erased in any recording of it enters with that mark and without its texts.
     *
     * @param int $googlemeetid Activity id.
     * @param stdClass $file Fields of {@see self::sync_recordings()}'s $files.
     * @param array $sessions Sessions of the activity keyed by id ({@see self::sessions_by_id()}).
     * @param int $extraminutes Shortest class recording in minutes.
     * @return stdClass Every field but the id.
     */
    public static function row_from_file(int $googlemeetid, stdClass $file, array $sessions, int $extraminutes): stdClass {
        $row = (object)[
            'googlemeetid' => $googlemeetid,
            'recordingid' => $file->recordingId,
            // Drive has no limit on a name; the column does, and one long name would stop the whole sync.
            'name' => \core_text::substr((string)$file->name, 0, 255),
            'createdtime' => $file->createdTime,
            'duration' => $file->duration,
            'durationseconds' => recording_format::recording_duration_to_seconds($file->duration) ?: null,
            'webviewlink' => $file->webViewLink,
            'deleted' => 0,
            'timedeleted' => 0,
            'trashreason' => '',
            'timemodified' => time(),
            'source' => (string)($file->source ?? '') ?: recording_locator::SOURCE_DRIVESEARCH,
            'sessionid' => (int)($file->sessionid ?? 0) ?: null,
            'conferencerecord' => (string)($file->conferencerecord ?? '') ?: null,
            'recordingstart' => (int)($file->recordingstart ?? 0),
            'recordingend' => (int)($file->recordingend ?? 0),
        ];
        $row->placement = recording_locator::placement_of($row, $sessions, $extraminutes);
        $row->visible = $row->placement === recording_locator::PLACEMENT_EXTRA || !empty($file->unvouched) ? 0 : 1;

        // A document id without its text (one Meet named, which a deferred sync has not read) is for the enrichment task.
        $erased = erased_texts::is_file_erased((string)$file->recordingId);
        foreach (['transcripttext', 'transcriptfileid', 'notestext', 'notesdocid'] as $field) {
            $row->$field = $erased || empty($file->$field) ? null : $file->$field;
        }
        if ($erased) {
            $row->transcriptfileid = \mod_googlemeet\privacy\provider::TEXT_ERASED;
            $row->notesdocid = \mod_googlemeet\privacy\provider::TEXT_ERASED;
        }
        return $row;
    }

    /**
     * Recent active recordings of an activity that still lack their Gemini notes or their transcript.
     *
     * One whose texts were erased lacks nothing ({@see erased_texts}).
     *
     * @param int $googlemeetid Activity id.
     * @return stdClass[] Row id => id, recordingid, source, lacksnotes and lackstranscript (0 or 1), newest first.
     */
    public static function missing_documents(int $googlemeetid): array {
        global $DB;

        $nonotes = '(notestext IS NULL OR ' . $DB->sql_isempty('googlemeet_recordings', 'notestext', true, true) . ')';
        $notranscript = '(transcripttext IS NULL OR '
            . $DB->sql_isempty('googlemeet_recordings', 'transcripttext', true, true) . ')';
        return $DB->get_records_select(
            'googlemeet_recordings',
            "googlemeetid = :googlemeetid AND deleted = 0 AND createdtime > :since AND ($nonotes OR $notranscript)
                AND " . erased_texts::not_erased_sql(),
            ['googlemeetid' => $googlemeetid, 'since' => time() - self::LATE_DOCUMENTS_AGE],
            'createdtime DESC, id DESC',
            "id, recordingid, source, CASE WHEN $nonotes THEN 1 ELSE 0 END AS lacksnotes,
                CASE WHEN $notranscript THEN 1 ELSE 0 END AS lackstranscript",
            0,
            self::LATE_DOCUMENTS_LIMIT
        );
    }

    /**
     * Queue a later look for documents Google had not published when the recording was stored.
     *
     * No other sync may come: the session is closed, and it can be the last one or have no auto-sync.
     *
     * @param int $googlemeetid Activity id.
     * @param int $round 1 for the first look; past the last one nothing is queued.
     * @return bool Whether a look is queued.
     */
    public static function queue_late_documents(int $googlemeetid, int $round): bool {
        $delay = self::LATE_DOCUMENTS_DELAYS[$round - 1] ?? 0;
        if (!$delay || !self::missing_documents($googlemeetid)) {
            return false;
        }
        $task = new \mod_googlemeet\task\process_recording_enrichment();
        $task->set_custom_data(['googlemeetid' => $googlemeetid, 'lateround' => $round]);
        $task->set_next_run_time(time() + $delay);
        \core\task\manager::queue_adhoc_task($task, true);
        return true;
    }

    /**
     * The lookup fields of an existing row that an incoming file changes.
     *
     * A Meet REST API match is authoritative: it sets the session and recorded times whatever an
     * earlier source stored. Any other source only fills fields that are still empty. A row a teacher
     * linked by hand or placed by hand is never rewritten, and no field is ever blanked.
     *
     * @param stdClass $existing Stored googlemeet_recordings row.
     * @param stdClass $incoming Drive file of the sync (source, sessionid, conferencerecord, recordingstart,
     *     recordingend).
     * @return array Field => new value, empty when nothing changes.
     */
    public static function lookup_fields_update(stdClass $existing, stdClass $incoming): array {
        if (($existing->source ?? '') === recording_locator::SOURCE_MANUAL || !empty($existing->placementmanual)) {
            return [];
        }
        $source = (string)($incoming->source ?? '') ?: recording_locator::SOURCE_DRIVESEARCH;
        $authoritative = $source === recording_locator::SOURCE_MEETAPI;
        $values = [
            'source' => $source,
            'sessionid' => (int)($incoming->sessionid ?? 0),
            'conferencerecord' => (string)($incoming->conferencerecord ?? ''),
            'recordingstart' => (int)($incoming->recordingstart ?? 0),
            'recordingend' => (int)($incoming->recordingend ?? 0),
        ];
        $changes = [];
        foreach ($values as $field => $value) {
            if ($value === 0 || $value === '') {
                continue;
            }
            $current = $existing->$field ?? null;
            // The source column is never empty (default drivesearch): only a Meet match changes it.
            $empty = $field !== 'source' && empty($current);
            if (($authoritative || $empty) && (string)$current !== (string)$value) {
                $changes[$field] = $value;
            }
        }
        return $changes;
    }

    /**
     * The placement change a lookup-field update implies for an existing row.
     *
     * The placement is recomputed only when the update fills the session or the recorded span, and
     * never on a row a teacher placed by hand. Visibility is left as it is: only a row the sync
     * inserts as an extra starts hidden.
     *
     * @param stdClass $existing Stored googlemeet_recordings row.
     * @param array $update Lookup fields about to be written ({@see self::lookup_fields_update()}).
     * @param array $sessions Sessions of the activity keyed by id ({@see self::sessions_by_id()}).
     * @param int $extraminutes Shortest class recording in minutes.
     * @return array ['placement' => string] when it changes, else empty.
     */
    public static function placement_update(stdClass $existing, array $update, array $sessions, int $extraminutes): array {
        if (!empty($existing->placementmanual)) {
            return [];
        }
        if (!array_intersect_key($update, array_flip(['sessionid', 'recordingstart', 'recordingend']))) {
            return [];
        }
        $merged = (object)($update + (array)$existing);
        $placement = recording_locator::placement_of($merged, $sessions, $extraminutes);
        if ($placement === (string)($existing->placement ?? recording_locator::PLACEMENT_MAIN)) {
            return [];
        }
        return ['placement' => $placement];
    }

    /**
     * Scheduled sessions of an activity keyed by id.
     *
     * @param int $googlemeetid Activity id.
     * @return array Session id => ['start' => int, 'end' => int].
     */
    public static function sessions_by_id(int $googlemeetid): array {
        global $DB;
        $sessions = [];
        $records = $DB->get_records('googlemeet_events', ['googlemeetid' => $googlemeetid], '', 'id, eventdate, duration');
        foreach ($records as $record) {
            $sessions[(int)$record->id] = [
                'start' => (int)$record->eventdate,
                'end' => (int)$record->eventdate + (int)$record->duration,
            ];
        }
        return $sessions;
    }

    /**
     * Build a shorter human-readable recording name for presentation only.
     *
     * Google Drive Meet recordings commonly end with a generated date/time block and
     * the literal "Recording" marker. Keep the stored name intact and only strip the
     * generated suffixes when the remaining title is non-empty.
     *
     * @param string $name Stored Drive recording name.
     * @return string Display name.
     */
    public static function display_name(string $name): string {
        $original = $name;
        $display = trim($name);

        if ($display === '') {
            return $original;
        }

        // Only strip real file extensions: a generic .\w{2,10} would eat legitimate
        // endings like "Tema 3.10".
        $display = preg_replace('/\.(?:mp4|m4v|webm|mkv|mov|avi|pdf|docx?|xlsx?|pptx?|txt)\s*$/iu', '', $display);
        $display = preg_replace('/\s+-\s+Recording\s*$/iu', '', $display);
        $display = preg_replace(
            '/(?:^\s*-?\s*|\s+-\s+)\d{4}[\/-]\d{1,2}[\/-]\d{1,2}\s+\d{1,2}:\d{2}(?::\d{2})?' .
                '(?:\s+(?:[A-Z]{2,8}|(?:UTC|GMT)[+-]?\d{1,2}(?::?\d{2})?|[+-]\d{2}:?\d{2}))?\s*$/u',
            '',
            $display
        );

        $display = trim($display);

        return $display !== '' ? $display : $original;
    }

    /**
     * Choose a distinguishable lesson title for each recording (presentation only).
     *
     * Meet recordings are usually named after the meeting, so every lesson of an activity
     * ends up with the same title. When a recording's display name is "generic" (equal to
     * one of the activity names, or shared by several recordings of the activity) and the
     * AI analysis produced topics, the first topic becomes the title and the meeting name
     * moves to a subtitle. If two topic-based titles still collide, the second topic is
     * appended. Stored names are never changed (they drive the Drive sync filters).
     *
     * @param array $items Map id => ['name' => string, 'topics' => string[]].
     * @param string[] $genericnames Names that are generic for this activity (activity name, Meet name).
     * @return array Map id => ['title' => string, 'subtitle' => string, 'hassubtitle' => bool].
     */
    public static function assign_lesson_titles(array $items, array $genericnames): array {
        $generic = [];
        foreach ($genericnames as $genericname) {
            $genericname = trim((string)$genericname);
            if ($genericname !== '') {
                $generic[recording_format::fold(self::display_name($genericname))] = true;
            }
        }

        $displaynames = [];
        $namecounts = [];
        foreach ($items as $id => $item) {
            $display = self::display_name((string)($item['name'] ?? ''));
            $displaynames[$id] = $display;
            $key = recording_format::fold($display);
            $namecounts[$key] = ($namecounts[$key] ?? 0) + 1;
        }

        $result = [];
        $topictitles = [];
        foreach ($items as $id => $item) {
            $display = $displaynames[$id];
            $key = recording_format::fold($display);
            $topics = array_values(array_filter(array_map(static function ($topic) {
                return trim((string)$topic);
            }, (array)($item['topics'] ?? [])), static function ($topic) {
                return $topic !== '';
            }));
            $isgeneric = isset($generic[$key]) || $namecounts[$key] > 1;
            if (!$isgeneric || empty($topics)) {
                $result[$id] = ['title' => $display, 'subtitle' => '', 'hassubtitle' => false, 'topics' => $topics];
                continue;
            }
            $result[$id] = ['title' => $topics[0], 'subtitle' => $display, 'hassubtitle' => true, 'topics' => $topics];
            $topictitles[recording_format::fold($topics[0])][] = $id;
        }

        // Disambiguate lessons whose first topic is the same by adding their second topic.
        foreach ($topictitles as $ids) {
            if (count($ids) < 2) {
                continue;
            }
            foreach ($ids as $id) {
                $topics = $result[$id]['topics'];
                if (isset($topics[1])) {
                    $result[$id]['title'] = $topics[0] . ' · ' . $topics[1];
                }
            }
        }
        foreach ($result as $id => $entry) {
            unset($result[$id]['topics']);
        }

        return $result;
    }

    /**
     * Lesson titles for every recording of an activity, cached per request.
     *
     * @param stdClass $googlemeet Activity record (name, originalname, id).
     * @param bool $includehidden Whether hidden recordings take part (teacher view).
     * @return array Map recording id => ['title', 'subtitle', 'hassubtitle'].
     * @throws \dml_exception
     * @throws \coding_exception
     */
    public static function get_lesson_titles(stdClass $googlemeet, bool $includehidden): array {
        global $DB;
        // Topics of an unreviewed analysis must not become a student-visible lesson title.
        $canseeunreviewed = !\mod_googlemeet\local\ai_review::is_required()
            || \mod_googlemeet\local\ai_review::can_see_unreviewed((int)$googlemeet->id);
        // Request cache (purged between PHPUnit tests, unlike a static array).
        $cache = \cache::make_from_params(\cache_store::MODE_REQUEST, 'mod_googlemeet', 'lessontitles');
        $cachekey = (int)$googlemeet->id . '_' . (int)$includehidden . '_' . (int)$canseeunreviewed;
        $cached = $cache->get($cachekey);
        if ($cached !== false) {
            return $cached;
        }

        $params = ['googlemeetid' => (int)$googlemeet->id, 'deleted' => 0];
        $visiblewhere = '';
        if (!$includehidden) {
            $visiblewhere = 'AND r.visible = 1';
        }
        $rows = $DB->get_records_sql(
            "SELECT r.id, r.name, a.topics, a.reviewed
               FROM {googlemeet_recordings} r
          LEFT JOIN {googlemeet_ai_analysis} a ON a.recordingid = r.id AND a.status = 'completed'
              WHERE r.googlemeetid = :googlemeetid AND r.deleted = :deleted {$visiblewhere}",
            $params
        );
        $items = [];
        foreach ($rows as $row) {
            $topics = ($canseeunreviewed || !empty($row->reviewed)) ? (json_decode((string)$row->topics) ?: []) : [];
            $items[$row->id] = ['name' => (string)$row->name, 'topics' => $topics];
        }

        $titles = self::assign_lesson_titles(
            $items,
            [(string)($googlemeet->name ?? ''), (string)($googlemeet->originalname ?? '')]
        );
        $cache->set($cachekey, $titles);
        return $titles;
    }

    /**
     * Returns a recording the current user may open, or false.
     *
     * Trashed recordings, recordings of another activity and hidden recordings (for
     * users without editrecording) are all reported identically as "not available".
     *
     * @param object $googlemeet Activity record.
     * @param context_module $context Activity context.
     * @param int $recordingid Recording id.
     * @param int|null $userid User who asks, the current one when null.
     * @return object|false
     */
    public static function get_accessible_recording($googlemeet, $context, int $recordingid, ?int $userid = null) {
        global $DB;

        $recording = $DB->get_record(
            'googlemeet_recordings',
            ['id' => $recordingid, 'googlemeetid' => $googlemeet->id, 'deleted' => 0]
        );
        if (!$recording) {
            return false;
        }
        if (empty($recording->visible) && !has_capability('mod/googlemeet:editrecording', $context, $userid)) {
            return false;
        }
        return $recording;
    }

    /**
     * Mark the activity completed (if required) and trigger the course_module_viewed event.
     *
     * @param  stdClass $googlemeet googlemeet object
     * @param  stdClass $course     course object
     * @param  stdClass $cm         course module object
     * @param  stdClass $context    context object
     * @since Moodle 3.0
     * @return void
     * @throws \coding_exception
     */
    public static function view($googlemeet, $course, $cm, $context) {

        // Trigger course_module_viewed event.
        $params = [
            'context' => $context,
            'objectid' => $googlemeet->id,
        ];

        $event = \mod_googlemeet\event\course_module_viewed::create($params);
        $event->add_record_snapshot('course_modules', $cm);
        $event->add_record_snapshot('course', $course);
        $event->add_record_snapshot('googlemeet', $googlemeet);
        $event->trigger();

        // Completion.
        $completion = new completion_info($course);
        $completion->set_module_viewed($cm);
    }
}
