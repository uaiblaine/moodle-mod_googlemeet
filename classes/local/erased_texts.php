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
use stdClass;

/**
 * Recordings whose transcript and notes were erased under the Privacy API.
 *
 * The documents stay on the organiser's Drive and the video keeps its subtitles, so an empty text would
 * be filled again. The erased row carries {@see provider::TEXT_ERASED} in place of its document ids, and
 * everything that stores a text of a recording asks here when it writes: Google can take minutes to
 * answer, time enough for the erasure.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class erased_texts {
    /** @var string[] Fields of googlemeet_recordings that hold a text, its document or its release. */
    private const FIELDS = ['transcripttext', 'transcriptfileid', 'notestext', 'notesdocid', 'notesreviewed'];

    /**
     * Whether the texts of a recording were erased.
     *
     * @param stdClass $recording Row with transcriptfileid and notesdocid.
     * @return bool
     */
    public static function is_erased(stdClass $recording): bool {
        return ($recording->transcriptfileid ?? null) === provider::TEXT_ERASED
            || ($recording->notesdocid ?? null) === provider::TEXT_ERASED;
    }

    /**
     * SQL condition of the recordings whose texts were not erased.
     *
     * @param string $alias Table alias with its dot, '' for none.
     * @return string
     */
    public static function not_erased_sql(string $alias = ''): string {
        $mark = "'" . provider::TEXT_ERASED . "'";
        return "({$alias}transcriptfileid IS NULL OR {$alias}transcriptfileid <> {$mark})"
            . " AND ({$alias}notesdocid IS NULL OR {$alias}notesdocid <> {$mark})";
    }

    /**
     * Whether the texts of any recording of a Drive file were erased, in this activity or another.
     *
     * The speech is the same in all of them: a new recording of the file would read it from Drive again.
     *
     * @param string $driveid Drive id.
     * @return bool
     */
    public static function is_file_erased(string $driveid): bool {
        global $DB;
        return $DB->record_exists_select(
            'googlemeet_recordings',
            'recordingid = :driveid AND NOT (' . self::not_erased_sql() . ')',
            ['driveid' => $driveid]
        );
    }

    /**
     * The fields that may be written to a recording now: all of them, without its texts when they were erased.
     *
     * @param int $recordingid Recording id.
     * @param array $fields Field => value.
     * @return array
     */
    public static function drop(int $recordingid, array $fields): array {
        global $DB;

        $texts = array_flip(self::FIELDS);
        if (!array_intersect_key($fields, $texts)) {
            return $fields;
        }
        $row = $DB->get_record('googlemeet_recordings', ['id' => $recordingid], 'id, transcriptfileid, notesdocid');
        return $row && self::is_erased($row) ? array_diff_key($fields, $texts) : $fields;
    }

    /**
     * Store the subtitles read from a recording as its transcript.
     *
     * @param int $recordingid Recording id.
     * @param string $transcript Text.
     * @return bool False when the recording is deleted or its texts were erased: nothing was stored.
     */
    public static function store_transcript(int $recordingid, string $transcript): bool {
        global $DB;

        $select = 'id = :id AND deleted = 0 AND ' . self::not_erased_sql();
        if (!$DB->record_exists_select('googlemeet_recordings', $select, ['id' => $recordingid])) {
            return false;
        }
        return $DB->set_field_select('googlemeet_recordings', 'transcripttext', $transcript, $select, ['id' => $recordingid]);
    }

    /**
     * Throw when the texts of a recording were erased: the AI would make them, or a digest of them, again.
     *
     * @param int $recordingid Recording id.
     * @return void
     * @throws \moodle_exception ai_texts_erased.
     */
    public static function require_not_erased(int $recordingid): void {
        global $DB;

        $row = $DB->get_record('googlemeet_recordings', ['id' => $recordingid], 'id, transcriptfileid, notesdocid');
        if ($row && self::is_erased($row)) {
            throw new \moodle_exception('ai_texts_erased', 'googlemeet');
        }
    }
}
