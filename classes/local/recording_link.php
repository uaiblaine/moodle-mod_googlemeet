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

use mod_googlemeet\client;
use mod_googlemeet\task\process_recording_enrichment;
use mod_googlemeet\task\process_video_analysis;
use stdClass;

/**
 * A recording the organiser links by hand from their own Google Drive, when the sync did not find it.
 *
 * Only the organiser sees the list and links, in their own session and with the Google account of the
 * activity: the list shows the private videos of a person, and a linked one reaches the students at once.
 * The stored row says so (source manual), and that is what lets its texts be read and its file be shared
 * ({@see recording_locator::vouches()}); the sync never rewrites it.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class recording_link {
    /** @var int Seconds around a session in which its video is looked for, and may date itself. */
    public const PERIOD = 2 * DAYSECS;

    /** @var int Longest text a search takes. */
    public const QUERY_MAX = 500;

    /** @var int Seconds to wait for a sync of the activity to finish. */
    private const LOCK_TIMEOUT = 10;

    /** @var callable|null Test seam: fn(): client. */
    private static $clientfactory = null;

    /**
     * Override how the Google client of the current user is built (PHPUnit only).
     *
     * @param callable|null $factory fn(): client, null restores the default.
     * @return void
     */
    public static function set_client_factory(?callable $factory): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('recording_link::set_client_factory() is for unit tests only.');
        }
        self::$clientfactory = $factory;
    }

    /**
     * Throw unless the current user may link recordings, as far as Moodle alone can tell.
     *
     * Whose Google account they have linked is asked by {@see self::open_drive()}.
     *
     * @param \context_module $context Module context.
     * @return void
     * @throws \moodle_exception
     */
    public static function require_allowed(\context_module $context): void {
        if (isguestuser()) {
            throw new \moodle_exception('guestsarenotallowed', 'error');
        }
        if (\core\session\manager::is_loggedinas()) {
            // The Google link of the account would show its owner's private files to somebody else.
            throw new \moodle_exception('linkrecording_loggedinas', 'googlemeet');
        }
        require_capability('mod/googlemeet:editrecording', $context);
        require_capability('mod/googlemeet:syncgoogledrive', $context);
    }

    /**
     * The sessions of an activity a recording can belong to, newest first.
     *
     * @param int $googlemeetid Activity id.
     * @return stdClass[] id, eventdate, duration and recordings (how many class recordings it has).
     */
    public static function sessions(int $googlemeetid): array {
        global $DB;
        return $DB->get_records_sql(
            'SELECT e.id, e.eventdate, e.duration, COUNT(r.id) AS recordings
               FROM {googlemeet_events} e
          LEFT JOIN {googlemeet_recordings} r ON r.sessionid = e.id AND ' . class_recordings::sql('r', true) . '
              WHERE e.googlemeetid = :googlemeetid AND e.eventdate <= :now
           GROUP BY e.id, e.eventdate, e.duration
           ORDER BY e.eventdate DESC, e.id DESC',
            ['googlemeetid' => $googlemeetid, 'now' => time()]
        );
    }

    /**
     * One of {@see self::sessions()}, or none.
     *
     * @param int $googlemeetid Activity id.
     * @param int $sessionid Session posted, 0 for a recording of no scheduled session.
     * @return stdClass|null
     * @throws \moodle_exception When the activity has no such session, or it has not started.
     */
    private static function session(int $googlemeetid, int $sessionid): ?stdClass {
        global $DB;
        if ($sessionid === 0) {
            return null;
        }
        $session = $DB->get_record_select(
            'googlemeet_events',
            'id = :id AND googlemeetid = :googlemeetid AND eventdate <= :now',
            ['id' => $sessionid, 'googlemeetid' => $googlemeetid, 'now' => time()],
            'id, eventdate, duration'
        );
        if (!$session) {
            throw new \moodle_exception('linkrecording_unknownsession', 'googlemeet');
        }
        return $session;
    }

    /**
     * What the dialogue needs to open: the sessions, the newest without a recording chosen.
     *
     * @param stdClass $googlemeet Activity record.
     * @return array Context of mod_googlemeet/link_recording.
     */
    public static function dialogue_context(stdClass $googlemeet): array {
        $sessions = [];
        $chosen = null;
        foreach (self::sessions((int)$googlemeet->id) as $session) {
            $label = self::session_label($session);
            $missing = (int)$session->recordings === 0;
            if ($missing && $chosen === null) {
                $chosen = count($sessions);
            }
            $sessions[] = [
                'id' => (int)$session->id,
                'label' => $label,
                'text' => $missing ? get_string('linkrecording_session_none', 'googlemeet', $label) : $label,
                'selected' => false,
            ];
        }
        if ($sessions) {
            $sessions[$chosen ?? 0]['selected'] = true;
        }
        return [
            'sessions' => $sessions,
            'public' => recording_sharing::enabled(),
            'querymax' => self::QUERY_MAX,
        ];
    }

    /**
     * How a session is named, in the reader's timezone.
     *
     * @param stdClass $session Row with eventdate.
     * @return string
     */
    private static function session_label(stdClass $session): string {
        return recording_format::short_date((int)$session->eventdate, 'strftimedmyhm');
    }

    /**
     * The videos of the organiser's Drive a search finds, and what can be done with each.
     *
     * Without a text they are those saved around the session; with one, those of any time with such a name; and
     * the address of a Drive file finds that file.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param int $sessionid Session chosen, 0 for none.
     * @param string $query Text typed.
     * @return array Shape of {@see \mod_googlemeet\external\search_drive_videos::execute_returns()}.
     */
    public static function search(stdClass $googlemeet, \context_module $context, int $sessionid, string $query): array {
        self::require_allowed($context);
        $session = self::session((int)$googlemeet->id, $sessionid);
        $query = trim(\core_text::substr($query, 0, self::QUERY_MAX));
        $driveid = null;
        if (preg_match('~^https?://~i', $query)) {
            $driveid = process_video_analysis::extract_drive_file_id($query);
            if ($driveid === null) {
                return ['videos' => [], 'message' => get_string('linkrecording_badlink', 'googlemeet')];
            }
        }

        $videos = self::open_drive($googlemeet);
        if ($driveid !== null) {
            $file = self::ask(fn() => $videos->read($driveid));
            $problem = drive_videos::problem($file);
            // One that Drive is still processing is shown, for the organiser to know that it is the right one.
            if ($problem !== '' && $problem !== 'linkrecording_notready') {
                return ['videos' => [], 'message' => self::reason($problem)];
            }
            $found = ['files' => [$file], 'more' => false];
        } else {
            [$from, $to] = $session && $query === ''
                ? [(int)$session->eventdate - self::PERIOD, self::end($session) + self::PERIOD] : [0, 0];
            $found = self::ask(fn() => $videos->search($query, $from, $to));
        }

        $stored = self::stored((int)$googlemeet->id, array_map(static fn($file): string => (string)$file->id, $found['files']));
        $list = [];
        foreach ($found['files'] as $file) {
            $problem = drive_videos::problem($file) ?: self::refusal($stored[(string)$file->id] ?? null);
            $list[] = [
                'driveid' => (string)$file->id,
                // A name is somebody's text, and a tag in a PARAM_TEXT value would fail the whole answer.
                'name' => clean_param((string)($file->name ?? ''), PARAM_TEXT),
                'created' => userdate(
                    \mod_googlemeet\local\attendance\meet_api_source::parse_time((string)($file->createdTime ?? '')),
                    get_string('strftimedatetimeshort', 'langconfig')
                ),
                'duration' => isset($file->videoMediaMetadata->durationMillis)
                    ? client::formatseconds((int)$file->videoMediaMetadata->durationMillis) : '',
                'selectable' => $problem === '',
                'note' => $problem === '' ? '' : self::reason($problem),
            ];
        }
        return ['videos' => $list, 'message' => self::outcome(count($list), $found['more'], $query, $session !== null)];
    }

    /**
     * What a search says about itself.
     *
     * @param int $count Videos found.
     * @param bool $more Whether there may be others.
     * @param string $query Text searched.
     * @param bool $insession Whether a session was chosen.
     * @return string
     */
    private static function outcome(int $count, bool $more, string $query, bool $insession): string {
        if ($count === 0) {
            return $query === '' && $insession ? get_string('linkrecording_none', 'googlemeet')
                : get_string('linkrecording_none_name', 'googlemeet');
        }
        if ($more) {
            return get_string('linkrecording_more', 'googlemeet', $count);
        }
        return $count === 1 ? get_string('linkrecording_found_one', 'googlemeet')
            : get_string('linkrecording_found', 'googlemeet', $count);
    }

    /**
     * Store a video of the organiser's Drive as a class recording students see.
     *
     * Its transcript and notes, the AI analysis and the notice to the subscribers follow in the same task as
     * those of a synced recording.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param string $driveid Drive id posted.
     * @param int $sessionid Session chosen, 0 for none.
     * @return array 'recordingid' and 'message'.
     * @throws \moodle_exception Nothing is written then.
     */
    public static function link(stdClass $googlemeet, \context_module $context, string $driveid, int $sessionid): array {
        global $DB;

        self::require_allowed($context);
        self::session((int)$googlemeet->id, $sessionid);
        if (!drive_videos::is_id($driveid)) {
            throw new \moodle_exception('linkrecording_notfound', 'googlemeet');
        }
        $videos = self::open_drive($googlemeet);
        $file = self::ask(fn() => $videos->read($driveid));
        $problem = drive_videos::problem($file);
        if ($problem !== '') {
            throw new \moodle_exception($problem, 'googlemeet');
        }

        // The lock of the syncs: one that read the rows before this write would insert the file again.
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')
            ->get_lock('sync_' . (int)$googlemeet->id, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('linkrecording_busy', 'googlemeet');
        }
        try {
            $session = self::session((int)$googlemeet->id, $sessionid);
            $stored = self::stored((int)$googlemeet->id, [$driveid])[$driveid] ?? null;
            $problem = self::refusal($stored);
            if ($problem !== '') {
                throw new \moodle_exception($problem, 'googlemeet');
            }
            $recording = drive_videos::as_recording($file);
            $recording->source = recording_locator::SOURCE_MANUAL;
            $recording->sessionid = $sessionid;
            $recording->createdTime = self::date((int)$recording->createdTime, $session);
            $row = recordings::row_from_file(
                (int)$googlemeet->id,
                $recording,
                recordings::sessions_by_id((int)$googlemeet->id),
                recording_locator::extra_minutes()
            );
            $row->timelinked = time();
            if ($stored) {
                // Deleted for good or unlinked before: the emptied row that kept the file away holds it again. A
                // deletion is remembered, for undoing this link to leave it as it was.
                $row->id = (int)$stored->id;
                $row->timedeleted = recording_cleanup::is_unlinked($stored) ? 0 : (int)$stored->timedeleted;
                $DB->update_record('googlemeet_recordings', $row);
            } else {
                $row->id = $DB->insert_record('googlemeet_recordings', $row);
            }
        } finally {
            $lock->release();
        }

        \mod_googlemeet\event\recording_linked::create([
            'context' => $context,
            'objectid' => $row->id,
            'other' => ['sessionid' => $sessionid],
        ])->trigger();
        recording_sharing::queue_for_rows([(int)$row->id]);
        $task = new process_recording_enrichment();
        $task->set_custom_data([
            'googlemeetid' => (int)$googlemeet->id,
            'recordingids' => [(int)$row->id],
            'newrecordingids' => [(int)$row->id],
        ]);
        \core\task\manager::queue_adhoc_task($task, true);

        return [
            'recordingid' => (int)$row->id,
            'message' => $session ? get_string('linkrecording_done', 'googlemeet', self::session_label($session))
                : get_string('linkrecording_done_nosession', 'googlemeet'),
        ];
    }

    /**
     * Undo a link made by hand: the recording leaves the activity for good, with all that hangs from it.
     *
     * The file stays in Drive. This activity's sync does not bring it back; another activity's may, unless the
     * recording had been deleted for good before it was linked; and the organiser can link it again
     * ({@see recording_cleanup::keeps_file_from()}).
     *
     * @param int $googlemeetid Activity id.
     * @param \context_module $context Its context.
     * @param int $recordingid Recording id.
     * @return void
     * @throws \moodle_exception
     */
    public static function unlink(int $googlemeetid, \context_module $context, int $recordingid): void {
        global $DB;

        if (isguestuser()) {
            throw new \moodle_exception('guestsarenotallowed', 'error');
        }
        // What moving it to the trash and deleting it from there ask for.
        require_capability('mod/googlemeet:editrecording', $context);
        require_capability('mod/googlemeet:removerecording', $context);
        $recording = $DB->get_record('googlemeet_recordings', ['id' => $recordingid, 'googlemeetid' => $googlemeetid]);
        if (!$recording || !empty($recording->deleted) || $recording->source !== recording_locator::SOURCE_MANUAL) {
            throw new \moodle_exception('recordingnotfound', 'googlemeet');
        }
        recording_cleanup::purge_recordings([(int)$recording->id], $context, empty($recording->timedeleted));
        $event = \mod_googlemeet\event\recording_unlinked::create(['context' => $context, 'objectid' => $recording->id]);
        $event->add_record_snapshot('googlemeet_recordings', $recording);
        $event->trigger();
    }

    /**
     * The Drive of the current user, who must be the organiser with the organiser's Google account.
     *
     * The session is closed before Google is waited for: everything the login writes to it is written by then.
     *
     * @param stdClass $googlemeet Activity record.
     * @return drive_videos
     * @throws \moodle_exception
     */
    private static function open_drive(stdClass $googlemeet): drive_videos {
        $videos = self::ask(static function () use ($googlemeet): drive_videos {
            $client = self::$clientfactory !== null ? (self::$clientfactory)() : new client();
            if (!$client->enabled || !$client->check_login()) {
                throw new \moodle_exception('sync_status_notlinked', 'googlemeet');
            }
            return $client->own_videos($googlemeet);
        });
        \core\session\manager::write_close();
        return $videos;
    }

    /**
     * Ask Google something, and tell a failure in the plugin's words: Google's can carry anything.
     *
     * @param callable $question fn(): mixed.
     * @return mixed What it returns.
     * @throws \moodle_exception
     */
    private static function ask(callable $question) {
        try {
            return $question();
        } catch (\moodle_exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            debugging('mod_googlemeet: linking a recording: ' . $e->getMessage(), DEBUG_DEVELOPER);
            throw new \moodle_exception('linkrecording_outage', 'googlemeet');
        }
    }

    /**
     * The rows an activity has of some files.
     *
     * @param int $googlemeetid Activity id.
     * @param string[] $driveids Drive ids.
     * @return stdClass[] Drive id => row (id, recordingid, deleted, trashreason, timedeleted, timelinked).
     */
    private static function stored(int $googlemeetid, array $driveids): array {
        global $DB;
        if (!$driveids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($driveids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_select(
            'googlemeet_recordings',
            "googlemeetid = :googlemeetid AND recordingid $insql",
            $params + ['googlemeetid' => $googlemeetid],
            // An active row last, should there be two of a file: it is the one that decides.
            'deleted DESC, id',
            'id, recordingid, deleted, trashreason, timedeleted, timelinked'
        );
        return array_column($rows, null, 'recordingid');
    }

    /**
     * Why a file the activity has a row of cannot be linked.
     *
     * One deleted for good can: who deleted it did so to keep the sync away, and this is a person's choice again.
     *
     * @param stdClass|null $row Row of {@see self::stored()}, null for none.
     * @return string Lang string id, '' when it can be linked.
     */
    private static function refusal(?stdClass $row): string {
        if ($row === null) {
            return '';
        }
        if (empty($row->deleted)) {
            return 'linkrecording_alreadylinked';
        }
        return recording_cleanup::is_in_trash($row) ? 'linkrecording_intrash' : '';
    }

    /**
     * The text of a refusal.
     *
     * @param string $problem Lang string id {@see drive_videos::problem()} or {@see self::refusal()} returned.
     * @return string
     */
    private static function reason(string $problem): string {
        return match ($problem) {
            'linkrecording_alreadylinked' => get_string('linkrecording_alreadylinked', 'googlemeet'),
            'linkrecording_intrash' => get_string('linkrecording_intrash', 'googlemeet'),
            'linkrecording_notowner' => get_string('linkrecording_notowner', 'googlemeet'),
            'linkrecording_notready' => get_string('linkrecording_notready', 'googlemeet'),
            'linkrecording_notvideo' => get_string('linkrecording_notvideo', 'googlemeet'),
            default => get_string('linkrecording_notfound', 'googlemeet'),
        };
    }

    /**
     * When a session ends.
     *
     * @param stdClass $session Row with eventdate and duration.
     * @return int
     */
    private static function end(stdClass $session): int {
        return (int)$session->eventdate + (int)$session->duration;
    }

    /**
     * The date a linked recording is listed by.
     *
     * Drive's, as for any recording, unless the video was saved days away from its class: an old class uploaded
     * now would be the newest one of the list.
     *
     * @param int $created When Drive saved the video.
     * @param stdClass|null $session Session it is linked to.
     * @return int
     */
    private static function date(int $created, ?stdClass $session): int {
        if (
            $session === null
                || ($created >= (int)$session->eventdate - self::PERIOD && $created <= self::end($session) + self::PERIOD)
        ) {
            return $created;
        }
        return self::end($session);
    }
}
