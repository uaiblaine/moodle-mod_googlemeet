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

use mod_googlemeet\helper;
use mod_googlemeet\local\attendance\meet_api_source;
use stdClass;

/**
 * Read-only comparison of the places a recording of an activity can be found.
 *
 * For each past session it lists what the Google Calendar event carries as attachments, what the
 * Meet REST API reports as recordings, transcripts and Gemini notes, what the current Drive name
 * search returns, and the rows already stored, next to what the sync's locator decides for each
 * session ({@see recording_locator::verdict()}). It is for finding out why
 * a recording was not found; nothing here writes to Moodle or to Google.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_probe {
    /** @var string Drive fields read for every file the sources name. */
    private const FILE_FIELDS = 'id,name,mimeType,createdTime,trashed,parents,owners(emailAddress),'
        . 'videoMediaMetadata(durationMillis),webViewLink';

    /** @var int Folder levels shown above a file (sub-folder, "Google Meet", "My Drive"). */
    private const FOLDER_DEPTH = 4;

    /** @var int Safety cap on paginated Calendar calls. */
    private const MAX_PAGES = 20;

    /** @var stdClass Activity record. */
    private $googlemeet;

    /** @var object Google REST service of the organiser ({@see \mod_googlemeet\rest} or a test double). */
    private $service;

    /** @var meet_api_source|null Meet REST API source, null when it cannot be built. */
    private $meet;

    /** @var callable|null Returns the name search result of {@see \mod_googlemeet\client::list_drive_recordings()}. */
    private $namesearch;

    /** @var int Seconds before a session start that still belong to it. */
    private $before;

    /** @var int Seconds after a session end that still belong to it. */
    private $after;

    /** @var array Folder id => ['name' => string, 'parent' => string]. */
    private $folders = [];

    /**
     * Constructor.
     *
     * @param stdClass $googlemeet Activity record.
     * @param object $service Google REST service authenticated as the organiser.
     * @param meet_api_source|null $meet Meet REST API source, null to skip that source.
     * @param callable|null $namesearch Name search, null to skip it.
     * @param int $before Seconds before a session start that still belong to it.
     * @param int $after Seconds after a session end that still belong to it.
     */
    public function __construct(
        stdClass $googlemeet,
        $service,
        ?meet_api_source $meet,
        ?callable $namesearch,
        int $before,
        int $after
    ) {
        $this->googlemeet = $googlemeet;
        $this->service = $service;
        $this->meet = $meet;
        $this->namesearch = $namesearch;
        $this->before = $before;
        $this->after = $after;
    }

    /**
     * The last sessions of an activity a recording can already exist for, oldest first.
     *
     * The same bound as the sync ({@see recording_locator::load_sessions()}): one that starts within $before counts.
     *
     * @param int $googlemeetid Activity id.
     * @param int $count Number of sessions.
     * @param int $now Current time.
     * @param int $before Seconds before a session start that still belong to it.
     * @return array[] Each: ['id' => int, 'start' => int, 'end' => int] and the autosync columns
     *                 'autosynced', 'syncattempts', 'nextsyncattempt'.
     */
    public static function load_sessions(int $googlemeetid, int $count, int $now, int $before): array {
        global $DB;

        $records = $DB->get_records_select(
            'googlemeet_events',
            'googlemeetid = :googlemeetid AND eventdate <= :latest',
            ['googlemeetid' => $googlemeetid, 'latest' => $now + $before],
            'eventdate DESC',
            'id, eventdate, duration, autosynced, syncattempts, nextsyncattempt',
            0,
            max(1, $count)
        );
        $sessions = [];
        foreach (array_reverse($records) as $record) {
            $sessions[] = [
                'id' => (int)$record->id,
                'start' => (int)$record->eventdate,
                'end' => (int)$record->eventdate + (int)$record->duration,
                'autosynced' => (int)$record->autosynced,
                'syncattempts' => (int)$record->syncattempts,
                'nextsyncattempt' => (int)$record->nextsyncattempt,
            ];
        }
        return $sessions;
    }

    /**
     * What a Calendar attachment or Drive file looks like it is.
     *
     * The title test is a guess on names Google does not document; the probe reports it so the
     * real titles can be read, nothing decides on it.
     *
     * @param string $mimetype MIME type.
     * @param string $title Title or file name.
     * @return string 'video', 'transcript', 'notes', 'document' or 'other'.
     */
    public static function classify(string $mimetype, string $title): string {
        if (strpos($mimetype, 'video/') === 0) {
            return 'video';
        }
        if ($mimetype !== 'application/vnd.google-apps.document') {
            return 'other';
        }
        if (preg_match('/transcri/iu', $title)) {
            return 'transcript';
        }
        if (preg_match('/gemini|notes|anota/iu', $title)) {
            return 'notes';
        }
        return 'document';
    }

    /**
     * Run every source and collect the report.
     *
     * @param array $sessions Sessions as returned by load_sessions().
     * @param int $now Current time.
     * @return array Report: 'activity', 'window', 'sessions', 'calendar', 'meet', 'namesearch',
     *               'locator' (the sync's verdict on the Meet conferences: 'candidates' and 'pending'),
     *               'stored', 'autosync', 'files' and 'answers' (see render_text() for the meaning of each).
     */
    public function run(array $sessions, int $now): array {
        $from = $sessions ? $sessions[0]['start'] - max($this->before, DAYSECS) : $now - 30 * DAYSECS;

        $report = [
            'activity' => [
                'id' => (int)$this->googlemeet->id,
                'name' => (string)$this->googlemeet->name,
                'url' => (string)($this->googlemeet->url ?? ''),
                'meetingcode' => $this->meeting_code(),
                'eventid' => calendar_sync::decode_event_id($this->googlemeet->eventid ?? ''),
                'creatoremail' => (string)($this->googlemeet->creatoremail ?? ''),
            ],
            'window' => ['before' => $this->before, 'after' => $this->after, 'from' => $from, 'to' => $now],
            'sessions' => $sessions,
            'calendar' => $this->probe_calendar($sessions, $from, $now + $this->before),
            'meet' => $this->probe_meet($sessions, $from, $now),
            'namesearch' => $this->probe_namesearch($sessions),
            'stored' => $this->load_stored(),
            'autosync' => $this->load_autosync_state(),
        ];
        $report['locator'] = recording_locator::verdict($report['meet']['conferences'], $sessions, $this->before, $this->after);
        $report['files'] = $this->describe_files($report);
        $report['answers'] = self::answers($report);
        return $report;
    }

    /**
     * Calendar event of the activity and, for a series, its instances in [$from, $to].
     *
     * @param array $sessions Sessions.
     * @param int $from Earliest instance start.
     * @param int $to Latest instance start.
     * @return array ['error' => string, 'summary' => string, 'conferenceid' => string,
     *               'recurring' => bool, 'instances' => array of instance arrays].
     */
    private function probe_calendar(array $sessions, int $from, int $to): array {
        $result = ['error' => '', 'summary' => '', 'conferenceid' => '', 'recurring' => false, 'instances' => []];
        $eventid = calendar_sync::decode_event_id($this->googlemeet->eventid ?? '');
        if ($eventid === '') {
            $result['error'] = 'No Google Calendar event id is stored for this activity.';
            return $result;
        }
        try {
            $event = helper::request($this->service, 'getevent', ['calendarid' => 'primary', 'eventid' => $eventid]);
            $result['summary'] = (string)($event->summary ?? '');
            $result['conferenceid'] = (string)($event->conferenceData->conferenceId ?? '');
            $result['recurring'] = !empty($event->recurrence);
            $events = [$event];
            if ($result['recurring']) {
                $events = $this->list_instances($eventid, $from, $to);
            }
            foreach ($events as $item) {
                $start = meet_api_source::parse_time($item->start->dateTime ?? $item->start->date ?? '');
                $attachments = [];
                foreach ((array)($item->attachments ?? []) as $attachment) {
                    $attachments[] = [
                        'title' => (string)($attachment->title ?? ''),
                        'mimetype' => (string)($attachment->mimeType ?? ''),
                        'fileid' => (string)($attachment->fileId ?? ''),
                        'kind' => self::classify((string)($attachment->mimeType ?? ''), (string)($attachment->title ?? '')),
                    ];
                }
                $result['instances'][] = [
                    'id' => (string)($item->id ?? ''),
                    'start' => $start,
                    'status' => (string)($item->status ?? ''),
                    'sessionid' => recording_locator::assign_session($sessions, $start, $this->before, $this->after),
                    'attachments' => $attachments,
                ];
            }
        } catch (\Throwable $e) {
            $result['error'] = self::error_text($e);
        }
        return $result;
    }

    /**
     * Every instance of a recurring event starting in [$from, $to].
     *
     * @param string $eventid Series id.
     * @param int $from Earliest start.
     * @param int $to Latest start.
     * @return array Calendar event objects.
     */
    private function list_instances(string $eventid, int $from, int $to): array {
        $items = [];
        $pagetoken = '';
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $params = [
                'calendarid' => 'primary',
                'eventid' => $eventid,
                'timeMin' => gmdate('Y-m-d\TH:i:s\Z', $from),
                'timeMax' => gmdate('Y-m-d\TH:i:s\Z', $to + 1),
                'maxResults' => 250,
            ];
            if ($pagetoken !== '') {
                $params['pageToken'] = $pagetoken;
            }
            $response = helper::request($this->service, 'eventinstances', $params);
            foreach ((array)($response->items ?? []) as $item) {
                $items[] = $item;
            }
            $pagetoken = (string)($response->nextPageToken ?? '');
            if ($pagetoken === '') {
                break;
            }
        }
        return $items;
    }

    /**
     * Meet conferences of the room in [$from, $to] with their artifacts.
     *
     * @param array $sessions Sessions.
     * @param int $from Earliest conference start.
     * @param int $to Latest conference start.
     * @return array ['error' => string, 'conferences' => array of conference arrays].
     */
    private function probe_meet(array $sessions, int $from, int $to): array {
        $result = ['error' => '', 'conferences' => []];
        if ($this->meet === null) {
            $result['error'] = 'Meet REST API source not available.';
            return $result;
        }
        $code = $this->meeting_code();
        if ($code === '') {
            $result['error'] = 'No meeting code in the activity URL.';
            return $result;
        }
        try {
            $conferences = $this->meet->list_conferences($code, $from, $to);
        } catch (\Throwable $e) {
            $result['error'] = self::error_text($e);
            return $result;
        }
        foreach ($conferences as $conference) {
            $entry = $conference + [
                'sessionid' => recording_locator::assign_session($sessions, (int)$conference['start'], $this->before, $this->after),
                'errors' => [],
            ];
            foreach (['recordings', 'transcripts', 'smartnotes'] as $kind) {
                try {
                    $entry[$kind] = $this->meet->list_artifacts($conference['name'], $kind);
                } catch (\Throwable $e) {
                    $entry[$kind] = [];
                    $entry['errors'][$kind] = self::error_text($e);
                }
            }
            $result['conferences'][] = $entry;
        }
        return $result;
    }

    /**
     * What today's Drive name search attributes to the activity.
     *
     * @param array $sessions Sessions.
     * @return array ['error' => string, 'parents' => bool, 'files' => array of file arrays].
     */
    private function probe_namesearch(array $sessions): array {
        $result = ['error' => '', 'parents' => false, 'files' => []];
        if ($this->namesearch === null) {
            $result['error'] = 'Name search skipped.';
            return $result;
        }
        try {
            $found = ($this->namesearch)();
            $result['parents'] = !empty($found['parents']);
            foreach ((array)($found['files'] ?? []) as $file) {
                $created = meet_api_source::parse_time($file->createdTime ?? '');
                $result['files'][] = [
                    'fileid' => (string)($file->id ?? ''),
                    'name' => (string)($file->name ?? ''),
                    'created' => $created,
                    'processed' => isset($file->videoMediaMetadata),
                    // The session the sync gives this file ({@see \mod_googlemeet\client::merge_recording_sources()}).
                    'sessionid' => recording_locator::assign_session(
                        $sessions,
                        \mod_googlemeet\client::recorded_time($file),
                        $this->before,
                        $this->after
                    ),
                ];
            }
        } catch (\Throwable $e) {
            $result['error'] = self::error_text($e);
        }
        return $result;
    }

    /**
     * Recording rows already stored for the activity.
     *
     * @return array[] Each: ['id' => int, 'fileid' => string, 'name' => string, 'created' => int, 'deleted' => bool].
     */
    private function load_stored(): array {
        global $DB;

        $rows = $DB->get_records(
            'googlemeet_recordings',
            ['googlemeetid' => $this->googlemeet->id],
            'createdtime ASC',
            'id, recordingid, name, createdtime, deleted'
        );
        $stored = [];
        foreach ($rows as $row) {
            $stored[] = [
                'id' => (int)$row->id,
                'fileid' => (string)$row->recordingid,
                'name' => (string)$row->name,
                'created' => (int)$row->createdtime,
                'deleted' => !empty($row->deleted),
            ];
        }
        return $stored;
    }

    /**
     * What the autosync task knows about the activity, to explain a sync that never happened.
     *
     * @return array ['autosynchours' => int, 'lastsync' => int, 'maxattempts' => int,
     *               'task' => ['found' => bool, 'disabled' => bool, 'lastruntime' => int, 'nextruntime' => int],
     *               'log' => the last sync_log rows, newest first, as arrays].
     */
    private function load_autosync_state(): array {
        global $DB;

        $record = $DB->get_record('googlemeet', ['id' => $this->googlemeet->id], 'autosynchours, lastsync');
        $task = $DB->get_record(
            'task_scheduled',
            ['classname' => '\\' . \mod_googlemeet\task\process_autosync::class],
            'disabled, lastruntime, nextruntime'
        );
        $log = [];
        $rows = $DB->get_records(
            sync_log::TABLE,
            ['googlemeetid' => $this->googlemeet->id],
            'id DESC',
            'id, kind, status, timequeued, timefinished, message',
            0,
            5
        );
        foreach ($rows as $row) {
            $log[] = [
                'kind' => (string)$row->kind,
                'status' => (string)$row->status,
                'timequeued' => (int)$row->timequeued,
                'timefinished' => (int)$row->timefinished,
                'message' => (string)$row->message,
            ];
        }
        return [
            'autosynchours' => (int)($record->autosynchours ?? 0),
            'lastsync' => (int)($record->lastsync ?? 0),
            'maxattempts' => max(1, (int)get_config('googlemeet', 'maxsyncattempts')),
            'task' => [
                'found' => (bool)$task,
                'disabled' => !empty($task->disabled),
                'lastruntime' => (int)($task->lastruntime ?? 0),
                'nextruntime' => (int)($task->nextruntime ?? 0),
            ],
            'log' => $log,
        ];
    }

    /**
     * Drive metadata and folder path of every file id any source named.
     *
     * @param array $report Report built so far.
     * @return array File id => ['name', 'mimetype', 'created', 'trashed', 'owner', 'path', 'durationms', 'error'].
     */
    private function describe_files(array $report): array {
        $ids = [];
        foreach ($report['calendar']['instances'] as $instance) {
            foreach ($instance['attachments'] as $attachment) {
                $ids[] = $attachment['fileid'];
            }
        }
        foreach ($report['meet']['conferences'] as $conference) {
            foreach (['recordings', 'transcripts', 'smartnotes'] as $kind) {
                foreach ($conference[$kind] as $artifact) {
                    $ids[] = $artifact['fileid'];
                }
            }
        }
        foreach ($report['namesearch']['files'] as $file) {
            $ids[] = $file['fileid'];
        }
        foreach ($report['stored'] as $row) {
            $ids[] = $row['fileid'];
        }

        $files = [];
        foreach (array_unique(array_filter($ids)) as $id) {
            try {
                $file = helper::request($this->service, 'filemetadata', ['fileid' => $id, 'fields' => self::FILE_FIELDS]);
                $parents = (array)($file->parents ?? []);
                $files[$id] = [
                    'name' => (string)($file->name ?? ''),
                    'mimetype' => (string)($file->mimeType ?? ''),
                    'created' => meet_api_source::parse_time($file->createdTime ?? ''),
                    'trashed' => !empty($file->trashed),
                    'owner' => (string)($file->owners[0]->emailAddress ?? ''),
                    'path' => $parents ? $this->folder_path((string)$parents[0]) : '',
                    'durationms' => (int)($file->videoMediaMetadata->durationMillis ?? 0),
                    'error' => '',
                ];
            } catch (\Throwable $e) {
                $files[$id] = ['name' => '', 'mimetype' => '', 'created' => 0, 'trashed' => false, 'owner' => '',
                    'path' => '', 'durationms' => 0, 'error' => self::error_text($e)];
            }
        }
        return $files;
    }

    /**
     * Folder names from the top down to $folderid, at most FOLDER_DEPTH levels.
     *
     * @param string $folderid Drive folder id.
     * @return string Path such as "My Drive / Google Meet / <meeting>".
     */
    private function folder_path(string $folderid): string {
        $names = [];
        for ($level = 0; $folderid !== '' && $level < self::FOLDER_DEPTH; $level++) {
            if (!isset($this->folders[$folderid])) {
                try {
                    $params = ['fileid' => $folderid, 'fields' => 'id,name,parents'];
                    $folder = helper::request($this->service, 'filemetadata', $params);
                    $this->folders[$folderid] = [
                        'name' => (string)($folder->name ?? '?'),
                        'parent' => (string)(((array)($folder->parents ?? []))[0] ?? ''),
                    ];
                } catch (\Throwable $e) {
                    $this->folders[$folderid] = ['name' => '?', 'parent' => ''];
                }
            }
            array_unshift($names, $this->folders[$folderid]['name']);
            $folderid = $this->folders[$folderid]['parent'];
        }
        return implode(' / ', $names);
    }

    /**
     * What each source answered, summed up from a report.
     *
     * @param array $report Report.
     * @return array 'calendarattachments' (int), 'calendardoctitles' (string[]), 'smartnotes'
     *               ('answered', 'error: ...' or 'not reached'), 'earlyrecordings' (int),
     *               'outsidesessions' (int conferences in no session window).
     */
    public static function answers(array $report): array {
        $attachments = 0;
        $doctitles = [];
        foreach ($report['calendar']['instances'] as $instance) {
            foreach ($instance['attachments'] as $attachment) {
                $attachments++;
                if ($attachment['kind'] !== 'video') {
                    $doctitles[] = $attachment['title'];
                }
            }
        }

        $sessions = [];
        foreach ($report['sessions'] as $session) {
            $sessions[$session['id']] = $session;
        }
        $smartnotes = 'not reached';
        $early = 0;
        $outside = 0;
        foreach ($report['meet']['conferences'] as $conference) {
            if (isset($conference['errors']['smartnotes'])) {
                $smartnotes = 'error: ' . $conference['errors']['smartnotes'];
            } else if ($smartnotes === 'not reached') {
                $smartnotes = 'answered';
            }
            if (empty($conference['sessionid'])) {
                $outside++;
                continue;
            }
            $start = $sessions[$conference['sessionid']]['start'] ?? 0;
            foreach ($conference['recordings'] as $recording) {
                if ($recording['start'] > 0 && $recording['start'] < $start) {
                    $early++;
                }
            }
        }

        return [
            'calendarattachments' => $attachments,
            'calendardoctitles' => array_values(array_unique($doctitles)),
            'smartnotes' => $smartnotes,
            'earlyrecordings' => $early,
            'outsidesessions' => $outside,
        ];
    }

    /**
     * Plain-text rendering of a report, per session.
     *
     * @param array $report Report from run().
     * @return string
     */
    public static function render_text(array $report): string {
        $time = static function (int $t): string {
            return $t > 0 ? userdate($t, '%Y-%m-%d %H:%M') : '-';
        };
        $file = static function (string $id) use ($report, $time): string {
            $meta = $report['files'][$id] ?? null;
            if ($id === '') {
                return '(no file yet)';
            }
            if (!$meta) {
                return $id;
            }
            if ($meta['error'] !== '') {
                return "{$id} [Drive: {$meta['error']}]";
            }
            $flags = $meta['trashed'] ? ' TRASHED' : '';
            return "{$id} \"{$meta['name']}\" {$meta['mimetype']} created {$time($meta['created'])} "
                . "owner {$meta['owner']} in \"{$meta['path']}\"{$flags}";
        };

        $a = $report['activity'];
        $out = [];
        $out[] = "Activity #{$a['id']} \"{$a['name']}\"";
        $out[] = "  Meet URL {$a['url']} (meeting code {$a['meetingcode']}), organiser {$a['creatoremail']}";
        $out[] = "  Calendar event id {$a['eventid']}";
        $w = $report['window'];
        $out[] = '  Session window ' . intdiv($w['before'], MINSECS) . ' min before / ' . intdiv($w['after'], MINSECS)
            . " min after; sources read from {$time($w['from'])} to {$time($w['to'])}";

        $cal = $report['calendar'];
        $out[] = '';
        $out[] = 'Google Calendar' . ($cal['error'] !== '' ? ": ERROR {$cal['error']}" : '');
        if ($cal['error'] === '') {
            $out[] = "  summary \"{$cal['summary']}\", conferenceId {$cal['conferenceid']}, "
                . ($cal['recurring'] ? 'recurring, ' . count($cal['instances']) . ' instance(s) in range' : 'single event');
        }

        $meet = $report['meet'];
        $out[] = 'Google Meet REST API' . ($meet['error'] !== '' ? ": ERROR {$meet['error']}"
            : ': ' . count($meet['conferences']) . ' conference(s) in range');
        $ns = $report['namesearch'];
        $scopetext = $ns['parents'] ? 'inside a "Meet Recordings" folder'
            : 'whole Drive (a "Google Meet" folder, or no "Meet Recordings" one)';
        $out[] = 'Drive name search (today\'s sync)' . ($ns['error'] !== '' ? ": ERROR {$ns['error']}"
            : ': ' . count($ns['files']) . " file(s), {$scopetext}");
        $out[] = 'Stored rows: ' . count($report['stored']);

        $buckets = [];
        foreach ($report['sessions'] as $session) {
            $buckets[$session['id']] = '=== Session ' . $time($session['start']) . ' - ' . userdate($session['end'], '%H:%M')
                . " (googlemeet_events #{$session['id']})";
        }
        $buckets[0] = '=== Outside every session window';
        $lines = array_fill_keys(array_keys($buckets), []);

        foreach ($cal['instances'] as $instance) {
            $lines[$instance['sessionid']][] = "  Calendar instance {$instance['id']} start {$time($instance['start'])} "
                . "{$instance['status']}: " . count($instance['attachments']) . ' attachment(s)';
            foreach ($instance['attachments'] as $attachment) {
                $lines[$instance['sessionid']][] = "    [{$attachment['kind']}] \"{$attachment['title']}\" -> "
                    . $file($attachment['fileid']);
            }
        }
        foreach ($meet['conferences'] as $conference) {
            $sid = (int)$conference['sessionid'];
            $lines[$sid][] = "  Meet {$conference['name']} {$time((int)$conference['start'])} - {$time((int)$conference['end'])}";
            foreach (['recordings', 'transcripts', 'smartnotes'] as $kind) {
                if (isset($conference['errors'][$kind])) {
                    $lines[$sid][] = "    {$kind}: ERROR {$conference['errors'][$kind]}";
                    continue;
                }
                if (!$conference[$kind]) {
                    $lines[$sid][] = "    {$kind}: none";
                }
                foreach ($conference[$kind] as $artifact) {
                    $lines[$sid][] = "    {$kind}: {$artifact['state']} {$time($artifact['start'])} - {$time($artifact['end'])} -> "
                        . $file($artifact['fileid']);
                }
            }
        }
        foreach ($ns['files'] as $found) {
            $lines[$found['sessionid']][] = '  Name search: ' . $file($found['fileid'])
                . ($found['processed'] ? '' : ' (not processed yet)');
        }
        // What the sync decides for each session from the Meet conferences above.
        $verdict = [];
        foreach ($report['locator']['candidates'] as $candidate) {
            $verdict[$candidate['sessionid']][] = "candidate {$candidate['driveid']} recorded "
                . "{$time($candidate['recordingstart'])} - {$time($candidate['recordingend'])}"
                . ($candidate['notesdocid'] !== '' ? ", notes {$candidate['notesdocid']}" : '')
                . ($candidate['transcriptdocid'] !== '' ? ", transcript {$candidate['transcriptdocid']}" : '');
        }
        $verdictlines = [];
        foreach ($report['sessions'] as $session) {
            $sid = $session['id'];
            $parts = $verdict[$sid] ?? [];
            if (!empty($report['locator']['pending'][$sid])) {
                $parts[] = 'PENDING (a Meet recording is not in Drive yet)';
            }
            $verdictlines[$sid] = '  Locator verdict: ' . ($parts ? implode('; ', $parts) : 'no Meet recording for this session');
        }

        foreach ($buckets as $sid => $title) {
            if ($sid === 0 && !$lines[0]) {
                continue;
            }
            $out[] = '';
            $out[] = $title;
            $out = array_merge($out, $lines[$sid] ?: ['  nothing found by any source']);
            if (isset($verdictlines[$sid])) {
                $out[] = $verdictlines[$sid];
            }
        }

        $out[] = '';
        $out[] = '=== Stored rows (googlemeet_recordings)';
        foreach ($report['stored'] as $row) {
            $out[] = "  #{$row['id']}" . ($row['deleted'] ? ' (in the activity trash)' : '') . ': ' . $file($row['fileid']);
        }

        $as = $report['autosync'];
        $out[] = '';
        $out[] = '=== Auto-sync state';
        $out[] = "  autosynchours {$as['autosynchours']}" . ($as['autosynchours'] > 0 ? '' : ' (auto-sync OFF for this activity)')
            . ", lastsync {$time($as['lastsync'])}, max attempts {$as['maxattempts']}";
        $out[] = $as['task']['found']
            ? '  task process_autosync: ' . ($as['task']['disabled'] ? 'DISABLED' : 'enabled')
                . ", last run {$time($as['task']['lastruntime'])}, next run {$time($as['task']['nextruntime'])}"
            : '  task process_autosync: not registered';
        foreach ($report['sessions'] as $session) {
            $due = $as['autosynchours'] > 0 ? $session['end'] + $as['autosynchours'] * HOURSECS : 0;
            $out[] = "  session #{$session['id']}: first attempt due {$time($due)}, attempts {$session['syncattempts']}, "
                . 'closed ' . $time($session['autosynced']) . ", next retry {$time($session['nextsyncattempt'])}";
        }
        foreach ($as['log'] as $row) {
            $out[] = "  log {$row['kind']} {$row['status']} queued {$time($row['timequeued'])} "
                . "finished {$time($row['timefinished'])}: {$row['message']}";
        }
        if (!$as['log']) {
            $out[] = '  log: no sync recorded for this activity';
        }

        $ans = $report['answers'];
        $out[] = '';
        $out[] = '=== What each source answered';
        $out[] = '  Calendar attachments returned by the API: ' . $ans['calendarattachments'];
        $out[] = '  Titles of non-video Calendar attachments: '
            . ($ans['calendardoctitles'] ? '"' . implode('", "', $ans['calendardoctitles']) . '"' : 'none');
        $out[] = '  Meet smartNotes endpoint: ' . $ans['smartnotes'];
        $out[] = '  Meet recordings started before their session: ' . $ans['earlyrecordings'];
        $out[] = '  Meet conferences outside every session window: ' . $ans['outsidesessions'];
        return implode("\n", $out) . "\n";
    }

    /**
     * Meeting code of the activity's Meet URL.
     *
     * @return string '' when the URL carries none.
     */
    private function meeting_code(): string {
        return (string)(\mod_googlemeet\client::extract_meeting_code((string)($this->googlemeet->url ?? '')) ?? '');
    }

    /**
     * Short text of an exception for the report.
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
        $text = preg_replace('/\s+/', ' ', $text);
        return \core_text::substr($text, 0, 300);
    }
}
