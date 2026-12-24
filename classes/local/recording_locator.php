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

use mod_googlemeet\local\attendance\meet_api_source;
use mod_googlemeet\local\attendance\scope_exception;
use stdClass;

/**
 * Finds the recordings of an activity's sessions in the Google Meet meeting records.
 *
 * A Meet recording becomes a candidate of the session whose window holds its start time
 * ([session start - window before, session end + window after]); the time filter is what makes a
 * reused meeting code harmless and ties a recording started before the schedule to its session.
 * Only the Drive id is taken from Meet: {@see \mod_googlemeet\client::syncrecordings()} confirms each
 * candidate with Drive before storing it. Errors are reported in the result, never thrown, so the
 * Drive name search still runs.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_locator {
    /** @var string Source: the Google Meet REST API meeting records. */
    public const SOURCE_MEETAPI = 'meetapi';

    /** @var string Source: the Drive search by file name. */
    public const SOURCE_DRIVESEARCH = 'drivesearch';

    /** @var string Source: a teacher linked the Drive file by hand; the sync never rewrites such a row. */
    public const SOURCE_MANUAL = 'manual';

    /** @var string[] Sources an administrator can switch on in googlemeet/recordingsources, in the order they run. */
    public const SOURCES = [self::SOURCE_MEETAPI, self::SOURCE_DRIVESEARCH];

    /** @var int Default minutes before a session start that still belong to it (googlemeet/sessionwindowbefore). */
    public const DEFAULT_WINDOW_BEFORE = 60;

    /** @var int Default minutes after a session end that still belong to it (googlemeet/sessionwindowafter). */
    public const DEFAULT_WINDOW_AFTER = 180;

    /** @var int Largest window margin in minutes: both margins together stay within the 24 h a Meet meeting lasts. */
    public const WINDOW_MAX_MINUTES = 720;

    /** @var int Sessions older than this many seconds are not looked up in Meet (cost bound; the name search still runs). */
    public const MEET_LOOKBACK = 31 * 86400;

    /** @var string Placement of a class recording: listed and played as the lesson of its session. */
    public const PLACEMENT_MAIN = 'main';

    /** @var string Placement of another video of the meeting: listed apart, hidden from students when the sync adds it. */
    public const PLACEMENT_EXTRA = 'extra';

    /** @var int Default shortest class recording in minutes (googlemeet/extraminutes). */
    public const DEFAULT_EXTRA_MINUTES = 2;

    /** @var int Largest value of googlemeet/extraminutes. */
    public const EXTRA_MINUTES_MAX = 60;

    /** @var string Meet artifact state of a recording or document whose Drive file exists. */
    private const FILE_GENERATED = 'FILE_GENERATED';

    /** @var meet_api_source|null Meet REST API source authenticated as the organiser, null when not used. */
    private $meet;

    /** @var string Why $meet is null, reported as the result's 'skipped'. */
    private $unavailable;

    /**
     * Constructor.
     *
     * @param meet_api_source|null $meet Meet REST API source of the organiser, null when the source is off or not granted.
     * @param string $unavailable Why $meet is null (reported, not an error).
     */
    public function __construct(?meet_api_source $meet, string $unavailable = '') {
        $this->meet = $meet;
        $this->unavailable = $unavailable;
    }

    /**
     * The recording sources switched on for the site, in the order they run.
     *
     * A site that never saved googlemeet/recordingsources (the setting is new) gets its default:
     * every source on.
     *
     * @return string[]
     */
    public static function enabled_sources(): array {
        $value = get_config('googlemeet', 'recordingsources');
        if ($value === false || $value === null) {
            return self::SOURCES;
        }
        $chosen = array_map('trim', explode(',', (string)$value));
        return array_values(array_intersect(self::SOURCES, $chosen));
    }

    /**
     * Whether one recording source is switched on.
     *
     * @param string $source One of self::SOURCES.
     * @return bool
     */
    public static function source_enabled(string $source): bool {
        return in_array($source, self::enabled_sources(), true);
    }

    /**
     * Whether how a recording was found stands for its file, whatever the file is called.
     *
     * The meeting record of the room does, and so does the organiser who linked it by hand. A name may be one
     * that somebody else gave the activity ({@see \mod_googlemeet\client::vouches_for_name()}).
     *
     * @param string $source Stored source of the recording.
     * @return bool
     */
    public static function vouches(string $source): bool {
        return $source === self::SOURCE_MEETAPI || $source === self::SOURCE_MANUAL;
    }

    /**
     * One window margin in minutes: the activity's override, else the site setting, within bounds.
     *
     * @param mixed $activityvalue The activity column (NULL or '' = site value).
     * @param string $setting Site setting name (sessionwindowbefore or sessionwindowafter).
     * @param int $default Value while the site setting was never saved.
     * @return int Minutes between 0 and WINDOW_MAX_MINUTES.
     */
    public static function window_minutes($activityvalue, string $setting, int $default): int {
        if ($activityvalue === null || $activityvalue === '') {
            $site = get_config('googlemeet', $setting);
            $minutes = ($site === false || $site === null || $site === '') ? $default : (int)$site;
        } else {
            $minutes = (int)$activityvalue;
        }
        return max(0, min(self::WINDOW_MAX_MINUTES, $minutes));
    }

    /**
     * The session window margins of an activity.
     *
     * @param stdClass $googlemeet Activity record (sessionwindowbefore, sessionwindowafter).
     * @return int[] [seconds before a session start, seconds after its end].
     */
    public static function windows(stdClass $googlemeet): array {
        return [
            self::window_minutes($googlemeet->sessionwindowbefore ?? null, 'sessionwindowbefore', self::DEFAULT_WINDOW_BEFORE)
                * MINSECS,
            self::window_minutes($googlemeet->sessionwindowafter ?? null, 'sessionwindowafter', self::DEFAULT_WINDOW_AFTER)
                * MINSECS,
        ];
    }

    /**
     * Sessions of an activity a recording can already exist for, oldest first.
     *
     * A session that starts within $before from now counts: its early recording may exist.
     *
     * @param int $googlemeetid Activity id.
     * @param int $now Current time.
     * @param int $before Seconds before a session start that still belong to it.
     * @return array[] Each: ['id' => int, 'start' => int, 'end' => int].
     */
    public static function load_sessions(int $googlemeetid, int $now, int $before): array {
        global $DB;

        $records = $DB->get_records_select(
            'googlemeet_events',
            'googlemeetid = :googlemeetid AND eventdate <= :latest',
            ['googlemeetid' => $googlemeetid, 'latest' => $now + $before],
            'eventdate ASC, id ASC',
            'id, eventdate, duration'
        );
        $sessions = [];
        foreach ($records as $record) {
            $sessions[] = [
                'id' => (int)$record->id,
                'start' => (int)$record->eventdate,
                'end' => (int)$record->eventdate + (int)$record->duration,
            ];
        }
        return $sessions;
    }

    /**
     * The session a conference, recording, attachment or file belongs to.
     *
     * A time belongs to a session when it falls in [start - before, end + after]. When windows overlap, a
     * session whose schedule holds the time wins over one that only starts nearer; then the nearest start.
     *
     * @param array $sessions Sessions as returned by load_sessions().
     * @param int $time Start time of the recording, conference or instance, or creation time of a file.
     * @param int $before Seconds before a session start.
     * @param int $after Seconds after a session end.
     * @return int Session id, 0 when none.
     */
    public static function assign_session(array $sessions, int $time, int $before, int $after): int {
        if ($time <= 0) {
            return 0;
        }
        $best = 0;
        $bestdistance = PHP_INT_MAX;
        $bestscheduled = false;
        foreach ($sessions as $session) {
            if ($time < $session['start'] - $before || $time > $session['end'] + $after) {
                continue;
            }
            $distance = abs($time - $session['start']);
            $scheduled = $time >= $session['start'] && $time < $session['end'];
            if ($scheduled === $bestscheduled ? $distance < $bestdistance : $scheduled) {
                $best = (int)$session['id'];
                $bestdistance = $distance;
                $bestscheduled = $scheduled;
            }
        }
        return $best;
    }

    /**
     * The shortest class recording in minutes: googlemeet/extraminutes within bounds.
     *
     * @return int Minutes between 0 and EXTRA_MINUTES_MAX.
     */
    public static function extra_minutes(): int {
        $value = get_config('googlemeet', 'extraminutes');
        $minutes = ($value === false || $value === null || $value === '') ? self::DEFAULT_EXTRA_MINUTES : (int)$value;
        return max(0, min(self::EXTRA_MINUTES_MAX, $minutes));
    }

    /**
     * Whether a recording is a class recording or another video of its meeting.
     *
     * A recording with a session and a measured span is a class recording when the span overlaps
     * the session's scheduled time and lasts at least $extraminutes; otherwise it is an extra. A
     * recording without a session or a measured span (name search, manual link, Meet without an
     * end time) stays a class recording: the rule never demotes what it cannot measure, so sites
     * with only name-search rows see no change. The caller skips rows a teacher placed by hand.
     *
     * @param int $recordingstart Recorded start (0 = unknown).
     * @param int $recordingend Recorded end (0 = unknown).
     * @param array|null $session The recording's session as ['start' => int, 'end' => int], null when it has none.
     * @param int $extraminutes Shortest class recording in minutes.
     * @return string PLACEMENT_MAIN or PLACEMENT_EXTRA.
     */
    public static function placement(int $recordingstart, int $recordingend, ?array $session, int $extraminutes): string {
        if ($session === null || $recordingstart <= 0 || $recordingend < $recordingstart) {
            return self::PLACEMENT_MAIN;
        }
        $start = (int)$session['start'];
        // A session without a duration still has its start instant to overlap.
        $end = max((int)$session['end'], $start + 1);
        $overlaps = $recordingstart < $end && max($recordingend, $recordingstart + 1) > $start;
        $longenough = $recordingend - $recordingstart >= $extraminutes * MINSECS;
        return ($overlaps && $longenough) ? self::PLACEMENT_MAIN : self::PLACEMENT_EXTRA;
    }

    /**
     * The placement the rule gives a stored or incoming recording row.
     *
     * @param stdClass $row Fields sessionid, recordingstart, recordingend.
     * @param array $sessions Sessions keyed by id, each ['start' => int, 'end' => int].
     * @param int $extraminutes Shortest class recording in minutes.
     * @return string PLACEMENT_MAIN or PLACEMENT_EXTRA.
     */
    public static function placement_of(stdClass $row, array $sessions, int $extraminutes): string {
        $sessionid = (int)($row->sessionid ?? 0);
        return self::placement(
            (int)($row->recordingstart ?? 0),
            (int)($row->recordingend ?? 0),
            $sessionid > 0 ? ($sessions[$sessionid] ?? null) : null,
            $extraminutes
        );
    }

    /**
     * Look the sessions' recordings up in the Meet meeting records of the activity's room.
     *
     * Only sessions of the last MEET_LOOKBACK seconds are looked up, and only conferences whose span
     * touches one of their windows have their artifacts listed (three Meet calls each).
     *
     * @param stdClass $googlemeet Activity record (url, sessionwindowbefore, sessionwindowafter).
     * @param array $sessions Sessions as returned by load_sessions().
     * @param int $now Current time.
     * @return array 'candidates' (see verdict()), 'pending' (session id => true: a recording Meet has
     *     not saved to Drive yet), 'skipped' (why the source did not run, '' when it ran), 'error'
     *     (Google's answer when a call failed, '' otherwise), 'scopeerror' (true when the token
     *     lacks the Meet scope) and 'outage' (true when Google did not answer, so a session without a
     *     candidate may have a recording all the same).
     */
    public function locate(stdClass $googlemeet, array $sessions, int $now): array {
        $result = ['candidates' => [], 'pending' => [], 'skipped' => '', 'error' => '', 'scopeerror' => false,
            'outage' => false];
        if ($this->meet === null) {
            $result['skipped'] = $this->unavailable !== '' ? $this->unavailable : 'Meet REST API source not used.';
            return $result;
        }
        $sessions = array_values(array_filter($sessions, static function (array $session) use ($now): bool {
            return $session['end'] >= $now - self::MEET_LOOKBACK;
        }));
        if (!$sessions) {
            $result['skipped'] = 'No recent session.';
            return $result;
        }
        $code = (string)(\mod_googlemeet\client::extract_meeting_code((string)($googlemeet->url ?? '')) ?? '');
        if ($code === '') {
            $result['skipped'] = 'No meeting code in the activity URL.';
            return $result;
        }
        [$before, $after] = self::windows($googlemeet);
        $from = min(array_column($sessions, 'start')) - $before;

        try {
            $conferences = $this->meet->list_conferences($code, $from, $now);
        } catch (scope_exception $e) {
            $result['error'] = self::error_text($e);
            $result['scopeerror'] = true;
            return $result;
        } catch (\Throwable $e) {
            $result['error'] = self::error_text($e);
            $result['outage'] = \mod_googlemeet\helper::is_infrastructure_error($e);
            return $result;
        }

        $read = [];
        $errors = [];
        foreach ($conferences as $conference) {
            if (!self::touches_a_window($conference, $sessions, $before, $after, $now)) {
                continue;
            }
            $entry = $conference;
            foreach (['recordings', 'transcripts', 'smartnotes'] as $kind) {
                try {
                    $entry[$kind] = $this->meet->list_artifacts((string)$conference['name'], $kind);
                } catch (\Throwable $e) {
                    // A missing transcript or notes list must not hide the recording itself.
                    $entry[$kind] = [];
                    $errors[] = "{$conference['name']} {$kind}: " . self::error_text($e);
                    if ($kind === 'recordings' && $e instanceof scope_exception) {
                        $result['scopeerror'] = true;
                    } else if ($kind === 'recordings' && \mod_googlemeet\helper::is_infrastructure_error($e)) {
                        $result['outage'] = true;
                    }
                }
            }
            $read[] = $entry;
        }

        $verdict = self::verdict($read, $sessions, $before, $after);
        $result['candidates'] = $verdict['candidates'];
        $result['pending'] = $verdict['pending'];
        $result['error'] = \core_text::substr(implode('; ', $errors), 0, 1000);
        return $result;
    }

    /**
     * Candidates and pending sessions from conferences already read with their artifacts.
     *
     * Shared by locate() and the probe ({@see recording_probe}), so the probe shows exactly what the
     * sync decides. A recording belongs to the session whose window holds its start (the conference
     * start when Meet gives none); one outside every window is no candidate. A recording Meet has
     * not saved yet (STARTED, ENDED, or FILE_GENERATED without a file) marks its session pending.
     *
     * @param array $conferences Each: 'name', 'start', 'end' and the lists 'recordings',
     *     'transcripts', 'smartnotes' as {@see meet_api_source::list_artifacts()} returns them.
     * @param array $sessions Sessions as returned by load_sessions().
     * @param int $before Seconds before a session start.
     * @param int $after Seconds after a session end.
     * @return array 'candidates': list of ['driveid', 'source' (meetapi), 'sessionid', 'conferencerecord',
     *     'recordingstart', 'recordingend', 'notesdocid', 'transcriptdocid'] ('' when Meet names no
     *     document); 'pending': session id => true.
     */
    public static function verdict(array $conferences, array $sessions, int $before, int $after): array {
        $candidates = [];
        $pending = [];
        foreach ($conferences as $conference) {
            $notesdocid = self::generated_file((array)($conference['smartnotes'] ?? []));
            $transcriptdocid = self::generated_file((array)($conference['transcripts'] ?? []));
            foreach ((array)($conference['recordings'] ?? []) as $recording) {
                $start = (int)($recording['start'] ?? 0) ?: (int)($conference['start'] ?? 0);
                $sessionid = self::assign_session($sessions, $start, $before, $after);
                if ($sessionid === 0) {
                    continue;
                }
                $fileid = (string)($recording['fileid'] ?? '');
                if (($recording['state'] ?? '') !== self::FILE_GENERATED || $fileid === '') {
                    $pending[$sessionid] = true;
                    continue;
                }
                $candidates[] = [
                    'driveid' => $fileid,
                    'source' => self::SOURCE_MEETAPI,
                    'sessionid' => $sessionid,
                    'conferencerecord' => (string)($conference['name'] ?? ''),
                    'recordingstart' => (int)($recording['start'] ?? 0),
                    'recordingend' => (int)($recording['end'] ?? 0),
                    'notesdocid' => $notesdocid,
                    'transcriptdocid' => $transcriptdocid,
                ];
            }
        }
        return ['candidates' => $candidates, 'pending' => $pending];
    }

    /**
     * Drive id of the first artifact Meet has saved, '' when none.
     *
     * @param array $artifacts Artifacts as {@see meet_api_source::list_artifacts()} returns them.
     * @return string
     */
    private static function generated_file(array $artifacts): string {
        foreach ($artifacts as $artifact) {
            if (($artifact['state'] ?? '') === self::FILE_GENERATED && (string)($artifact['fileid'] ?? '') !== '') {
                return (string)$artifact['fileid'];
            }
        }
        return '';
    }

    /**
     * Whether a conference's span overlaps the window of any session.
     *
     * @param array $conference 'start' and 'end' (0 while the conference is still running).
     * @param array $sessions Sessions.
     * @param int $before Seconds before a session start.
     * @param int $after Seconds after a session end.
     * @param int $now Current time, the end of a running conference.
     * @return bool
     */
    private static function touches_a_window(array $conference, array $sessions, int $before, int $after, int $now): bool {
        $start = (int)($conference['start'] ?? 0);
        $end = (int)($conference['end'] ?? 0) ?: $now;
        foreach ($sessions as $session) {
            if ($start <= $session['end'] + $after && $end >= $session['start'] - $before) {
                return true;
            }
        }
        return false;
    }

    /**
     * Short text of an exception for the result.
     *
     * @param \Throwable $e Exception.
     * @return string At most 300 characters.
     */
    private static function error_text(\Throwable $e): string {
        $text = trim($e->getMessage());
        // The plugin's own exceptions (scope_exception among them) keep Google's answer in debuginfo.
        if ($e instanceof \moodle_exception && !empty($e->debuginfo)) {
            $text .= ' (' . trim((string)$e->debuginfo) . ')';
        }
        return \core_text::substr((string)preg_replace('/\s+/', ' ', $text), 0, 300);
    }
}
