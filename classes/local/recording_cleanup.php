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

use mod_googlemeet\privacy\provider;
use mod_googlemeet\question_service;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');

/**
 * Central cascade delete of recordings and everything that hangs off them, the trash retention
 * purge, orphan detection for cli/cleanup_orphans.php and course reset.
 *
 * Every place that permanently removes recordings must go through purge_recordings(), or
 * delete_recordings() when their activity goes too, so no dependent row (AI analysis, progress,
 * practice attempts, material files, per-recording user preferences, tagged practice questions) is
 * left behind.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_cleanup {
    /** @var int Default trash retention in days when the setting was never saved. */
    public const DEFAULT_RETENTION_DAYS = 30;

    /** @var string trashreason of a recording a teacher moved to the trash (purged after the retention period). */
    public const TRASH_MANUAL = 'manual';

    /** @var string trashreason of a recording the Drive sync moved to the trash (never purged automatically). */
    public const TRASH_SYNC = 'sync';

    /**
     * @var string trashreason of a recording deleted for good. The row stays, emptied, only so that the sync knows the
     *     file and does not import it again: no list, count, restore, report or backup may show it.
     */
    public const TRASH_PURGED = 'purged';

    /** @var int Maximum recordings purged by one run of the retention task. */
    public const PURGE_BATCH = 500;

    /** @var int Chunk size for IN () lists. */
    protected const CHUNK = 500;

    /** @var string[] Per-recording user preference prefixes (followed by the recording id). */
    public const PREFERENCE_PREFIXES = ['mod_googlemeet_lastjump_', 'mod_googlemeet_kp_'];

    /**
     * Empty counters returned by the delete functions.
     *
     * @return array
     */
    public static function empty_stats(): array {
        return [
            'recordings' => 0,
            'analysis' => 0,
            'progress' => 0,
            'attempts' => 0,
            'files' => 0,
            'preferences' => 0,
            'questionsdeleted' => 0,
            'questionshidden' => 0,
        ];
    }

    /**
     * Whether the sync may bring a trashed recording back when it finds its file.
     *
     * Only what the sync itself trashed comes back. What a person trashed or deleted for good stays so
     * whatever Drive holds, and so does a row that does not say who trashed it.
     *
     * @param \stdClass $recording Row with deleted and trashreason.
     * @return bool
     */
    public static function sync_may_restore(\stdClass $recording): bool {
        return !empty($recording->deleted) && (string)$recording->trashreason === self::TRASH_SYNC;
    }

    /**
     * Whether a person may take a recording out of the trash or delete it for good.
     *
     * @param \stdClass|false $recording Row with deleted and trashreason, false when there is none.
     * @return bool
     */
    public static function is_in_trash($recording): bool {
        return $recording && !empty($recording->deleted) && (string)$recording->trashreason !== self::TRASH_PURGED;
    }

    /**
     * The trash of an activity as teachers see it, last trashed first: nothing deleted for good.
     *
     * @param int $googlemeetid Activity id.
     * @return \stdClass[] Rows with id, name, createdtime, timedeleted and trashreason.
     */
    public static function trashed_recordings(int $googlemeetid): array {
        global $DB;
        return $DB->get_records_select(
            'googlemeet_recordings',
            'googlemeetid = ? AND deleted = 1 AND trashreason <> ?',
            [$googlemeetid, self::TRASH_PURGED],
            'timedeleted DESC, createdtime DESC',
            'id, name, createdtime, timedeleted, trashreason'
        );
    }

    /**
     * Permanently delete recordings of an activity that stays, and all their dependents.
     *
     * The files stay on the organiser's Drive, so each row is emptied and kept as {@see self::TRASH_PURGED}:
     * without it the next sync would import the file as a new recording. It also keeps the mark of an erasure
     * ({@see erased_texts}), for the day the organiser links the file again. The caller is responsible for
     * checking that the recordings belong to the activity of $context.
     *
     * @param int[] $recordingids Recording ids.
     * @param \context_module|null $context Module context of the activity that owns them.
     * @param bool $unlinked A link made by hand is undone: the file was not this activity's, which says nothing
     *     about the other activities of the course ({@see self::keeps_file_from()}).
     * @return array Counters, see empty_stats().
     */
    public static function purge_recordings(array $recordingids, ?\context_module $context, bool $unlinked = false): array {
        global $DB;

        $recordingids = self::clean_ids($recordingids);
        // Emptied before the dependents go: whatever is still writing about the recording finds it deleted.
        $purged = 0;
        foreach (array_chunk($recordingids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $purged += $DB->count_records_select('googlemeet_recordings', "id $insql", $params);
            $now = time();
            // The Drive id stays, and timeshared until the file is unshared. timelinked is what tells an undone link.
            $DB->execute(
                "UPDATE {googlemeet_recordings}
                    SET deleted = 1, visible = 0, trashreason = :reason, timedeleted = :now1, timemodified = :now2,
                        name = '', createdtime = 0, duration = '', durationseconds = NULL, webviewlink = '',
                        transcripttext = NULL, notestext = NULL,
                        transcriptfileid = CASE WHEN transcriptfileid = :erased1 THEN transcriptfileid ELSE NULL END,
                        notesdocid = CASE WHEN notesdocid = :erased2 THEN notesdocid ELSE NULL END,
                        notesreviewed = 0, sessionid = NULL, conferencerecord = NULL, recordingstart = 0,
                        recordingend = 0, placementmanual = 0, timelinked = :unlinked
                  WHERE id $insql",
                $params + ['reason' => self::TRASH_PURGED, 'now1' => $now, 'now2' => $now,
                    'erased1' => provider::TEXT_ERASED, 'erased2' => provider::TEXT_ERASED,
                    'unlinked' => $unlinked ? $now : 0]
            );
        }
        $stats = self::delete_dependents($recordingids, $context, $context !== null);
        $stats['recordings'] = $purged;
        if ($recordingids) {
            recording_sharing::queue_for_rows($recordingids);
        }
        return $stats;
    }

    /**
     * Store that a file was deleted for good in an activity that never had it: the row {@see self::purge_recordings()}
     * leaves, for a copy of the activity it was deleted in.
     *
     * @param int $googlemeetid Activity id.
     * @param string $driveid Drive id; anything else is ignored, and so is a file the activity has a row of.
     * @param int $timedeleted When it was deleted.
     * @param bool $textserased The texts of the file were erased under the Privacy API.
     * @param bool $unlinked It was a link made by hand, undone.
     * @return void
     */
    public static function add_deletion(
        int $googlemeetid,
        string $driveid,
        int $timedeleted,
        bool $textserased = false,
        bool $unlinked = false
    ): void {
        global $DB;

        if (
            !preg_match('/^[\w-]{1,255}$/D', $driveid)
                || $DB->record_exists('googlemeet_recordings', ['googlemeetid' => $googlemeetid, 'recordingid' => $driveid])
        ) {
            return;
        }
        $now = time();
        $textserased = $textserased || erased_texts::is_file_erased($driveid);
        $DB->insert_record('googlemeet_recordings', (object)[
            'googlemeetid' => $googlemeetid,
            'recordingid' => $driveid,
            'name' => '',
            'duration' => '',
            'webviewlink' => '',
            'visible' => 0,
            'deleted' => 1,
            'trashreason' => self::TRASH_PURGED,
            'timedeleted' => max(0, min($now, $timedeleted)),
            'timemodified' => $now,
            'transcriptfileid' => $textserased ? provider::TEXT_ERASED : null,
            'notesdocid' => $textserased ? provider::TEXT_ERASED : null,
            'timelinked' => $unlinked ? $now : 0,
        ]);
    }

    /**
     * Whether a stored row makes its file belong to the row's activity, for another activity whose sync found it.
     *
     * What a person trashed or deleted for good keeps the file out of the other activities of the course too: they
     * have the same students. Another course may have it, and so may anybody when what was deleted is a link made
     * by hand: the organiser had chosen the wrong activity.
     *
     * @param \stdClass $row deleted, trashreason, timelinked and course (of its activity) of a stored row.
     * @param int $course Course of the activity asking.
     * @return bool
     */
    public static function keeps_file_from(\stdClass $row, int $course): bool {
        if (empty($row->deleted) || self::sync_may_restore($row)) {
            return true;
        }
        return !self::is_unlinked($row) && (int)$row->course === $course;
    }

    /**
     * Whether a row is what a link made by hand left when it was undone.
     *
     * @param \stdClass $row deleted, trashreason and timelinked of a stored row.
     * @return bool
     */
    public static function is_unlinked(\stdClass $row): bool {
        return !empty($row->deleted) && (string)$row->trashreason === self::TRASH_PURGED && (int)$row->timelinked > 0;
    }

    /**
     * Delete the rows of recordings whose activity goes too, and all their dependents.
     *
     * The caller is responsible for checking that the recordings belong to the activity of
     * $context. With a null context (the activity is already gone) material files are looked up
     * site-wide by recording id and the tagged questions are left alone.
     *
     * @param int[] $recordingids Recording ids.
     * @param \context_module|null $context Module context of the activity that owns them.
     * @param bool $includequestions Also delete (or hide when in use) the tagged practice questions.
     * @return array Counters, see empty_stats().
     */
    public static function delete_recordings(
        array $recordingids,
        ?\context_module $context,
        bool $includequestions = true
    ): array {
        global $DB;

        $recordingids = self::clean_ids($recordingids);
        // Without a module context the questions could only be found site-wide by tag, which could
        // reach shared banks or restored tags pointing at other sites' ids: leave them alone.
        $stats = self::delete_dependents($recordingids, $context, $includequestions && $context !== null);
        foreach (array_chunk($recordingids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            $stats['recordings'] += $DB->count_records_select('googlemeet_recordings', "id $insql", $params);
            $DB->delete_records_select('googlemeet_recordings', "id $insql", $params);
        }
        return $stats;
    }

    /**
     * Delete everything that depends on the given recordings, but not the recording rows.
     *
     * @param int[] $recordingids Recording ids.
     * @param \context_module|null $context Module context (null when the activity is gone).
     * @param bool $includequestions Also delete (or hide when in use) the tagged practice questions.
     * @return array Counters, see empty_stats().
     */
    public static function delete_dependents(
        array $recordingids,
        ?\context_module $context,
        bool $includequestions = true
    ): array {
        global $DB;

        $stats = self::empty_stats();
        $recordingids = self::clean_ids($recordingids);
        if (!$recordingids) {
            return $stats;
        }

        foreach (array_chunk($recordingids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            foreach (
                [
                'analysis' => 'googlemeet_ai_analysis',
                'progress' => 'googlemeet_recording_progress',
                'attempts' => 'googlemeet_practice_attempts',
                ] as $key => $table
            ) {
                $stats[$key] += $DB->count_records_select($table, "recordingid $insql", $params);
                $DB->delete_records_select($table, "recordingid $insql", $params);
            }
        }

        $stats['files'] = self::delete_material_files($recordingids, $context);
        $stats['preferences'] = self::delete_preferences($recordingids);

        if ($includequestions) {
            [$deleted, $hidden] = self::delete_questions($recordingids, $context);
            $stats['questionsdeleted'] = $deleted;
            $stats['questionshidden'] = $hidden;
        }

        return $stats;
    }

    /**
     * Delete the "recordingmaterial" files of the given recordings.
     *
     * @param int[] $recordingids Recording ids.
     * @param \context_module|null $context Module context, null to look them up site-wide.
     * @return int Number of real (non-directory) files deleted.
     */
    protected static function delete_material_files(array $recordingids, ?\context_module $context): int {
        global $DB;

        $fs = get_file_storage();
        $count = 0;
        foreach (array_chunk($recordingids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $params += ['component' => 'mod_googlemeet', 'filearea' => 'recordingmaterial'];
            $where = "component = :component AND filearea = :filearea AND itemid $insql";
            if ($context) {
                $where .= ' AND contextid = :contextid';
                $params['contextid'] = $context->id;
            }
            $files = $DB->get_records_select('files', $where, $params, '', 'id, filename');
            foreach ($files as $filerecord) {
                $file = $fs->get_file_by_id($filerecord->id);
                if (!$file) {
                    continue;
                }
                if ($filerecord->filename !== '.') {
                    $count++;
                }
                $file->delete();
            }
        }
        return $count;
    }

    /**
     * Delete the per-recording user preferences (last jump, key point checklist).
     *
     * @param int[] $recordingids Recording ids.
     * @return int Number of preference rows deleted.
     */
    public static function delete_preferences(array $recordingids): int {
        global $DB;

        $names = [];
        foreach ($recordingids as $recordingid) {
            foreach (self::PREFERENCE_PREFIXES as $prefix) {
                $names[] = $prefix . $recordingid;
            }
        }
        return self::delete_preferences_by_name($names);
    }

    /**
     * Delete user preference rows by exact name and invalidate the users' cached preferences.
     *
     * @param string[] $names Preference names.
     * @return int Rows deleted.
     */
    protected static function delete_preferences_by_name(array $names): int {
        global $DB;

        $count = 0;
        $userids = [];
        foreach (array_chunk(array_values(array_unique($names)), self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            $rows = $DB->get_records_select('user_preferences', "name $insql", $params, '', 'id, userid');
            if (!$rows) {
                continue;
            }
            foreach ($rows as $row) {
                $userids[(int)$row->userid] = true;
            }
            $count += count($rows);
            $DB->delete_records_select('user_preferences', "name $insql", $params);
        }
        foreach (array_keys($userids) as $userid) {
            mark_user_preferences_changed($userid);
        }
        return $count;
    }

    /**
     * Delete the practice questions tagged for the given recordings.
     *
     * Questions still used elsewhere (e.g. added to a quiz) are hidden by core instead of deleted;
     * the per-recording tag is then removed from them so they no longer count as orphans.
     *
     * @param int[] $recordingids Recording ids.
     * @param \context|null $context Restrict to questions in categories of this context (null: any).
     * @return int[] [deleted, hidden]
     */
    public static function delete_questions(array $recordingids, ?\context $context): array {
        global $DB;

        $deleted = 0;
        $hidden = 0;
        $tagnames = [];
        foreach (self::clean_ids($recordingids) as $recordingid) {
            $tagnames[] = \core_text::strtolower(question_service::tag_for_recording($recordingid));
        }

        foreach (array_chunk($tagnames, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'tag');
            $params += ['component' => 'core_question', 'itemtype' => 'question'];
            $contextsql = '';
            if ($context) {
                $contextsql = 'AND qc.contextid = :contextid';
                $params['contextid'] = $context->id;
            }
            $sql = "SELECT ti.id, ti.itemid AS questionid, t.name AS tagname
                      FROM {tag_instance} ti
                      JOIN {tag} t ON t.id = ti.tagid
                      JOIN {question_versions} qv ON qv.questionid = ti.itemid
                      JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                      JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                     WHERE ti.component = :component
                       AND ti.itemtype = :itemtype
                       AND t.name $insql
                       $contextsql";
            foreach ($DB->get_records_sql($sql, $params) as $row) {
                [$d, $h] = self::delete_question((int)$row->questionid, $row->tagname);
                $deleted += $d;
                $hidden += $h;
            }
        }

        return [$deleted, $hidden];
    }

    /**
     * Delete one question through the question bank API (hidden by core when in use).
     *
     * @param int $questionid Question id.
     * @param string $tagname Per-recording tag to drop when the question survives.
     * @return int[] [deleted, hidden]
     */
    protected static function delete_question(int $questionid, string $tagname): array {
        global $DB;

        if (!$DB->record_exists('question', ['id' => $questionid])) {
            return [0, 0];
        }
        question_delete_question($questionid);
        if (!$DB->record_exists('question', ['id' => $questionid])) {
            // Core's qbank_tagquestion observer of question_deleted removes only the tag instances in
            // the question's own context (questions allow tags in several contexts): drop any left.
            $DB->delete_records('tag_instance', ['component' => 'core_question', 'itemtype' => 'question',
                'itemid' => $questionid]);
            return [1, 0];
        }
        // In use: core marked it hidden. Unbind it from the (gone) recording.
        $tagid = $DB->get_field('tag', 'id', ['name' => \core_text::strtolower($tagname)]);
        if ($tagid) {
            $DB->delete_records('tag_instance', ['tagid' => $tagid, 'component' => 'core_question',
                'itemtype' => 'question', 'itemid' => $questionid]);
        }
        return [0, 1];
    }

    /**
     * Delete all recordings of one activity instance and their dependents.
     *
     * @param int $googlemeetid Activity instance id.
     * @param \context_module|null $context Module context (null when unknown).
     * @param bool $includequestions Also delete the tagged questions. Instance deletion passes
     *     false: core deletes the whole module question bank itself right after.
     * @return array Counters, see empty_stats().
     */
    public static function delete_instance_recordings(
        int $googlemeetid,
        ?\context_module $context,
        bool $includequestions = true
    ): array {
        global $DB;

        $ids = $DB->get_fieldset_select('googlemeet_recordings', 'id', 'googlemeetid = ?', [$googlemeetid]);
        return self::delete_recordings($ids, $context, $includequestions);
    }

    /**
     * Delete the user data of the given activity instances (course reset).
     *
     * Recordings, AI content and questions are kept; viewing progress, practice attempts,
     * recording subscriptions, notification bookkeeping, per-recording preferences and Meet
     * attendance go. The attendance comes last: it alone waits for a lock, which can stay taken.
     *
     * @param int[] $googlemeetids Activity instance ids.
     * @return array Counters keyed by kind; 'attendancebusy' counts the activities whose attendance is still there.
     */
    public static function delete_user_data(array $googlemeetids): array {
        global $DB;

        $stats = ['progress' => 0, 'attempts' => 0, 'subscriptions' => 0, 'preferences' => 0, 'notifications' => 0,
            'attendance' => 0, 'attendancebusy' => 0];
        $googlemeetids = self::clean_ids($googlemeetids);
        if (!$googlemeetids) {
            return $stats;
        }

        [$insql, $params] = $DB->get_in_or_equal($googlemeetids);
        $recordingids = $DB->get_fieldset_select('googlemeet_recordings', 'id', "googlemeetid $insql", $params);
        foreach (array_chunk(self::clean_ids($recordingids), self::CHUNK) as $chunk) {
            [$rinsql, $rparams] = $DB->get_in_or_equal($chunk);
            $stats['progress'] += $DB->count_records_select('googlemeet_recording_progress', "recordingid $rinsql", $rparams);
            $DB->delete_records_select('googlemeet_recording_progress', "recordingid $rinsql", $rparams);
        }
        $stats['preferences'] = self::delete_preferences(self::clean_ids($recordingids));

        $stats['attempts'] = $DB->count_records_select('googlemeet_practice_attempts', "googlemeetid $insql", $params);
        $DB->delete_records_select('googlemeet_practice_attempts', "googlemeetid $insql", $params);
        $stats['subscriptions'] = $DB->count_records_select('googlemeet_recording_subs', "googlemeetid $insql", $params);
        $DB->delete_records_select('googlemeet_recording_subs', "googlemeetid $insql", $params);

        $eventselect = "eventid IN (SELECT id FROM {googlemeet_events} WHERE googlemeetid $insql)";
        $stats['notifications'] = $DB->count_records_select('googlemeet_notify_done', $eventselect, $params);
        $DB->delete_records_select('googlemeet_notify_done', $eventselect, $params);

        // Attendance read from Google Meet is student data too (names, Google ids).
        foreach ($googlemeetids as $googlemeetid) {
            try {
                $stats['attendance'] += attendance\privacy::delete($googlemeetid);
            } catch (\moodle_exception $e) {
                if ($e->errorcode !== 'attendance_busy') {
                    throw $e;
                }
                $stats['attendancebusy']++;
            }
        }

        return $stats;
    }

    /**
     * Trash retention in days (0 = never purge automatically).
     *
     * @return int
     */
    public static function get_retention_days(): int {
        $value = get_config('googlemeet', 'trashretentiondays');
        if ($value === false || $value === '' || $value === null) {
            return self::DEFAULT_RETENTION_DAYS;
        }
        return max(0, (int)$value);
    }

    /**
     * When a recording moved to the trash at $timedeleted will be purged automatically.
     *
     * @param int $timedeleted Trash timestamp (0 = unknown: counted from now).
     * @param int|null $retentiondays Retention, defaults to the site setting.
     * @return int Timestamp, or 0 when automatic purge is disabled.
     */
    public static function purge_time(int $timedeleted, ?int $retentiondays = null): int {
        $retentiondays = $retentiondays ?? self::get_retention_days();
        if ($retentiondays <= 0) {
            return 0;
        }
        $base = $timedeleted > 0 ? $timedeleted : time();
        return $base + $retentiondays * DAYSECS;
    }

    /**
     * Teacher-facing notice "Will be deleted on dd/mm" for one trashed recording.
     *
     * @param int $timedeleted Trash timestamp.
     * @param int|null $retentiondays Retention, defaults to the site setting.
     * @param int|null $now Current time (tests).
     * @param string $trashreason trashreason of the row; only manual trash is purged.
     * @return string '' when automatic purge is disabled or does not apply.
     */
    public static function purge_notice(
        int $timedeleted,
        ?int $retentiondays = null,
        ?int $now = null,
        string $trashreason = self::TRASH_MANUAL
    ): string {
        if ($trashreason !== self::TRASH_MANUAL) {
            // Sync-trashed recordings are never purged automatically.
            return '';
        }
        $purgetime = self::purge_time($timedeleted, $retentiondays);
        if (!$purgetime) {
            return '';
        }
        if ($purgetime <= ($now ?? time())) {
            return get_string('recordings_trash_purgesoon', 'googlemeet');
        }
        return get_string(
            'recordings_trash_purgeon',
            'googlemeet',
            userdate($purgetime, get_string('trash_purge_dateformat', 'googlemeet'))
        );
    }

    /**
     * Purge recordings that have been in the trash longer than the retention period.
     *
     * Only recordings a teacher trashed by hand (trashreason = manual) are purged: the Drive sync
     * also trashes recordings that are missing from a listing (filter change, permissions, partial
     * listing) and those must never disappear for good without a human decision.
     *
     * @param int|null $now Current time (tests).
     * @param int|null $retentiondays Retention, defaults to the site setting.
     * @return array Counters, see empty_stats().
     */
    public static function purge_expired_trash(?int $now = null, ?int $retentiondays = null): array {
        global $DB;

        $now = $now ?? time();
        $retentiondays = $retentiondays ?? self::get_retention_days();
        $stats = self::empty_stats();
        if ($retentiondays <= 0) {
            return $stats;
        }

        $cutoff = $now - $retentiondays * DAYSECS;
        $rows = $DB->get_records_select(
            'googlemeet_recordings',
            'deleted = 1 AND trashreason = ? AND timedeleted > 0 AND timedeleted < ?',
            [self::TRASH_MANUAL, $cutoff],
            'googlemeetid, id',
            'id, googlemeetid',
            0,
            self::PURGE_BATCH
        );
        $bygooglemeet = [];
        foreach ($rows as $row) {
            $bygooglemeet[(int)$row->googlemeetid][] = (int)$row->id;
        }

        foreach ($bygooglemeet as $googlemeetid => $ids) {
            $cm = get_coursemodule_from_instance('googlemeet', $googlemeetid, 0, false, IGNORE_MISSING);
            $context = $cm ? \context_module::instance($cm->id, IGNORE_MISSING) : null;
            // An activity that is gone has no sync to keep the file from.
            $result = $DB->record_exists('googlemeet', ['id' => $googlemeetid])
                ? self::purge_recordings($ids, $context ?: null)
                : self::delete_recordings($ids, null);
            foreach ($result as $key => $value) {
                $stats[$key] += $value;
            }
        }
        return $stats;
    }

    /**
     * Empty the transcripts and notes that hold the error Google answered instead of the document.
     *
     * Only a text that is that JSON error and nothing else is emptied; the document ids stay, so a sync of a
     * recent recording reads the document again. Notes a teacher released were never notes: what arrives
     * later waits for its own release.
     *
     * @return int Rows changed.
     */
    public static function drop_error_bodies(): int {
        global $DB;

        $changed = 0;
        foreach (['transcripttext' => [], 'notestext' => ['notesreviewed' => 0]] as $field => $also) {
            $rows = $DB->get_recordset_select(
                'googlemeet_recordings',
                $DB->sql_like($field, ':pattern'),
                ['pattern' => '{%error%'],
                '',
                "id, $field"
            );
            foreach ($rows as $row) {
                if (\mod_googlemeet\rest::is_error_body($row->$field)) {
                    $DB->update_record('googlemeet_recordings', (object)(['id' => $row->id, $field => null] + $also));
                    $changed++;
                }
            }
            $rows->close();
        }
        return $changed;
    }

    /**
     * Find data left behind by recordings or activities that no longer exist.
     *
     * @return array Map kind => list of ids (question ids, file ids, preference names, row ids...).
     */
    public static function find_orphans(): array {
        global $DB;

        $orphans = [];

        // Recordings of activities that no longer exist (purged with all their dependents).
        $orphans['recordings'] = self::ids_sql(
            "SELECT r.id FROM {googlemeet_recordings} r
          LEFT JOIN {googlemeet} g ON g.id = r.googlemeetid
              WHERE g.id IS NULL"
        );

        // Rows whose recording no longer exists. An emptied row of a recording deleted for good is no recording.
        $purged = "r.trashreason = '" . self::TRASH_PURGED . "'";
        foreach (
            [
            'analysis' => 'googlemeet_ai_analysis',
            'progress' => 'googlemeet_recording_progress',
            ] as $key => $table
        ) {
            $orphans[$key] = self::ids_sql(
                "SELECT x.id FROM {{$table}} x
              LEFT JOIN {googlemeet_recordings} r ON r.id = x.recordingid
                  WHERE r.id IS NULL OR $purged"
            );
        }
        $orphans['attempts'] = self::ids_sql(
            "SELECT x.id FROM {googlemeet_practice_attempts} x
          LEFT JOIN {googlemeet_recordings} r ON r.id = x.recordingid
          LEFT JOIN {googlemeet} g ON g.id = x.googlemeetid
              WHERE r.id IS NULL OR g.id IS NULL OR $purged"
        );

        // Rows whose activity no longer exists.
        foreach (
            [
            'subscriptions' => 'googlemeet_recording_subs',
            'events' => 'googlemeet_events',
            'holidays' => 'googlemeet_holidays',
            'cancelled' => 'googlemeet_cancelled',
            'rules' => 'googlemeet_rules',
            ] as $key => $table
        ) {
            $orphans[$key] = self::ids_sql(
                "SELECT x.id FROM {{$table}} x
              LEFT JOIN {googlemeet} g ON g.id = x.googlemeetid
                  WHERE g.id IS NULL"
            );
        }
        // Rows whose session (or the session's activity) no longer exists: one pass is enough even
        // when the sessions themselves are orphans found above.
        $orphans['notifications'] = self::ids_sql(
            "SELECT x.id FROM {googlemeet_notify_done} x
          LEFT JOIN {googlemeet_events} e ON e.id = x.eventid
          LEFT JOIN {googlemeet} g ON g.id = e.googlemeetid
              WHERE e.id IS NULL OR g.id IS NULL"
        );
        foreach (
            [
            'attendance' => 'googlemeet_attendance',
            'attendancesync' => 'googlemeet_attendance_sync',
            ] as $key => $table
        ) {
            $orphans[$key] = self::ids_sql(
                "SELECT x.id FROM {{$table}} x
              LEFT JOIN {googlemeet_events} e ON e.id = x.eventid
              LEFT JOIN {googlemeet} g ON g.id = x.googlemeetid
                  WHERE e.id IS NULL OR g.id IS NULL"
            );
        }

        // Material files whose recording no longer exists.
        $orphans['files'] = self::ids_sql(
            "SELECT f.id FROM {files} f
          LEFT JOIN {googlemeet_recordings} r ON r.id = f.itemid
              WHERE f.component = :component AND f.filearea = :filearea AND (r.id IS NULL OR $purged)",
            ['component' => 'mod_googlemeet', 'filearea' => 'recordingmaterial']
        );

        // Per-recording preferences whose recording no longer exists.
        $orphans['preferences'] = [];
        foreach (self::PREFERENCE_PREFIXES as $prefix) {
            $names = $DB->get_fieldset_sql(
                'SELECT DISTINCT name FROM {user_preferences} WHERE ' . $DB->sql_like('name', ':prefix'),
                ['prefix' => $DB->sql_like_escape($prefix) . '%']
            );
            $ids = [];
            foreach ($names as $name) {
                $suffix = substr($name, strlen($prefix));
                if (ctype_digit($suffix)) {
                    $ids[(int)$suffix][] = $name;
                }
            }
            $existing = self::existing_recording_ids(array_keys($ids));
            foreach ($ids as $id => $idnames) {
                if (!isset($existing[$id])) {
                    $orphans['preferences'] = array_merge($orphans['preferences'], $idnames);
                }
            }
        }

        // Questions tagged for a recording that no longer exists.
        $orphans['questions'] = [];
        $tags = $DB->get_records_sql(
            "SELECT DISTINCT t.id, t.name
               FROM {tag} t
               JOIN {tag_instance} ti ON ti.tagid = t.id
              WHERE ti.component = :component AND ti.itemtype = :itemtype
                AND " . $DB->sql_like('t.name', ':prefix', false),
            ['component' => 'core_question', 'itemtype' => 'question',
            'prefix' => $DB->sql_like_escape(question_service::TAG_PREFIX) . '%']
        );
        $tagbyrecording = [];
        foreach ($tags as $tag) {
            $suffix = substr($tag->name, strlen(question_service::TAG_PREFIX));
            if (ctype_digit($suffix)) {
                $tagbyrecording[(int)$suffix] = $tag;
            }
        }
        $existing = self::existing_recording_ids(array_keys($tagbyrecording));
        foreach ($tagbyrecording as $recordingid => $tag) {
            if (isset($existing[$recordingid])) {
                continue;
            }
            // Only questions living in a Google Meet activity's own bank: a teacher may have moved
            // practice questions to a shared bank (mod_qbank), and restored tags may point at ids
            // of another site. Those are never touched.
            $questionids = $DB->get_fieldset_sql(
                "SELECT DISTINCT ti.itemid
                   FROM {tag_instance} ti
                   JOIN {question_versions} qv ON qv.questionid = ti.itemid
                   JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                   JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                   JOIN {context} ctx ON ctx.id = qc.contextid AND ctx.contextlevel = :ctxlevel
                   JOIN {course_modules} cm ON cm.id = ctx.instanceid
                   JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  WHERE ti.tagid = :tagid AND ti.component = :component AND ti.itemtype = :itemtype",
                ['ctxlevel' => CONTEXT_MODULE, 'modname' => 'googlemeet', 'tagid' => $tag->id,
                'component' => 'core_question',
                'itemtype' => 'question']
            );
            foreach ($questionids as $questionid) {
                $orphans['questions'][(int)$questionid] = $tag->name;
            }
        }

        return $orphans;
    }

    /**
     * Delete the orphans found by find_orphans().
     *
     * @param array $orphans Result of find_orphans().
     * @return array Map kind => number removed (questions: also 'questionshidden').
     */
    public static function delete_orphans(array $orphans): array {
        global $DB;

        $result = [];
        if (!empty($orphans['recordings'])) {
            $stats = self::delete_recordings($orphans['recordings'], null);
            $result['recordings'] = $stats['recordings'];
        }

        $tables = [
            'analysis' => 'googlemeet_ai_analysis',
            'progress' => 'googlemeet_recording_progress',
            'attempts' => 'googlemeet_practice_attempts',
            'subscriptions' => 'googlemeet_recording_subs',
            'notifications' => 'googlemeet_notify_done',
            'attendance' => 'googlemeet_attendance',
            'attendancesync' => 'googlemeet_attendance_sync',
            'events' => 'googlemeet_events',
            'holidays' => 'googlemeet_holidays',
            'cancelled' => 'googlemeet_cancelled',
            'rules' => 'googlemeet_rules',
        ];
        foreach ($tables as $key => $table) {
            $result[$key] = 0;
            foreach (array_chunk($orphans[$key] ?? [], self::CHUNK) as $chunk) {
                [$insql, $params] = $DB->get_in_or_equal($chunk);
                $result[$key] += $DB->count_records_select($table, "id $insql", $params);
                $DB->delete_records_select($table, "id $insql", $params);
            }
        }

        $fs = get_file_storage();
        $result['files'] = 0;
        foreach ($orphans['files'] ?? [] as $fileid) {
            if ($file = $fs->get_file_by_id($fileid)) {
                if (!$file->is_directory()) {
                    $result['files']++;
                }
                $file->delete();
            }
        }

        $result['preferences'] = self::delete_preferences_by_name($orphans['preferences'] ?? []);

        $result['questions'] = 0;
        $result['questionshidden'] = 0;
        foreach ($orphans['questions'] ?? [] as $questionid => $tagname) {
            [$d, $h] = self::delete_question((int)$questionid, (string)$tagname);
            $result['questions'] += $d;
            $result['questionshidden'] += $h;
        }

        return $result;
    }

    /**
     * Run a query returning ids.
     *
     * @param string $sql SQL selecting one id column.
     * @param array $params Parameters.
     * @return int[]
     */
    protected static function ids_sql(string $sql, array $params = []): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql($sql, $params));
    }

    /**
     * Which of the given recording ids still exist; one deleted for good does not.
     *
     * @param int[] $ids Recording ids.
     * @return array Map id => true.
     */
    protected static function existing_recording_ids(array $ids): array {
        global $DB;

        $existing = [];
        foreach (array_chunk(self::clean_ids($ids), self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            $params[] = self::TRASH_PURGED;
            $select = "id $insql AND trashreason <> ?";
            foreach ($DB->get_fieldset_select('googlemeet_recordings', 'id', $select, $params) as $id) {
                $existing[(int)$id] = true;
            }
        }
        return $existing;
    }

    /**
     * Normalise a list of ids (positive, unique ints).
     *
     * @param array $ids Ids.
     * @return int[]
     */
    protected static function clean_ids(array $ids): array {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
    }
}
