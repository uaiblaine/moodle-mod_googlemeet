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

/**
 * Attendance read from the Google Meet REST API v2.
 *
 * API constraints that shape this class:
 * - conferenceRecords.list only returns conferences where the authenticated user is the organizer,
 *   so it must run with the token of the Google account that owns the room (creatoremail).
 * - Participants expose a display name and, for signed-in users, an opaque id "users/{id}"; the
 *   API never returns e-mail addresses, so matching relies on remembered ids and names.
 * - Scope: meetings.space.readonly (sensitive: requires the OAuth app to be verified by Google
 *   for external users).
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class meet_api_source implements source {
    /** @var int Safety cap on paginated calls. */
    protected const MAX_PAGES = 20;

    /** @var meet_rest */
    protected $rest;

    /** @var string Google id of the account that reads, '' when not told. */
    protected string $account = '';

    /**
     * Constructor.
     *
     * @param meet_rest $rest REST client authenticated as the room organiser.
     * @param string $account Google id of that account ({@see \mod_googlemeet\client::get_account_id()}).
     */
    public function __construct(meet_rest $rest, string $account = '') {
        $this->rest = $rest;
        $this->account = $account;
    }

    /**
     * The Google account that reads, as {@see self::list_participants()} names whoever joined with it.
     *
     * @return string Google id, '' when it was not told.
     */
    public function account(): string {
        return $this->account;
    }

    /**
     * Parse an RFC 3339 timestamp (with or without fractional seconds).
     *
     * @param string|null $value Timestamp.
     * @return int Unix time, 0 when empty/invalid.
     */
    public static function parse_time(?string $value): int {
        $value = trim((string)$value);
        if ($value === '') {
            return 0;
        }
        $value = preg_replace('/\.\d+(?=(Z|[+-]\d{2}:?\d{2})$)/i', '', $value);
        $time = strtotime($value);
        return $time === false ? 0 : (int)$time;
    }

    /**
     * Format a Unix time for Meet API filters.
     *
     * @param int $time Unix time.
     * @return string
     */
    protected static function format_time(int $time): string {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    /**
     * Call the API translating authorisation errors; an answer that is not a JSON object is an error too.
     *
     * @param string $function Function name.
     * @param array $args Arguments.
     * @return \stdClass
     */
    protected function call(string $function, array $args): \stdClass {
        try {
            $response = $this->rest->call($function, $args);
        } catch (\core\oauth2\rest_exception $e) {
            $message = $e->getMessage();
            if (self::is_scope_error($message)) {
                throw new scope_exception($message);
            }
            throw $e;
        }
        if (!is_object($response)) {
            // An empty list is still an object: anything else is an error page or a cut answer.
            throw new \core\oauth2\rest_exception('Google Meet did not answer with JSON.');
        }
        return $response;
    }

    /**
     * Whether a Google error means the token lacks the scope (as opposed to the API being disabled).
     *
     * @param string $message Error message ("403: ...").
     * @return bool
     */
    public static function is_scope_error(string $message): bool {
        if (!preg_match('/^\s*(401|403)\b/', $message)) {
            return false;
        }
        if (preg_match('/has not been used|is disabled|SERVICE_DISABLED/i', $message)) {
            return false;
        }
        return (bool)preg_match('/scope|insufficient|PERMISSION_DENIED|unauthenticated|invalid credentials/i', $message);
    }

    /**
     * Collect every page of a list call.
     *
     * @param string $function Function name.
     * @param array $args Arguments.
     * @param string $key Collection key in the response.
     * @return array
     */
    protected function list_all(string $function, array $args, string $key): array {
        $items = [];
        $pagetoken = '';
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $callargs = $args + ['pageSize' => 100];
            if ($pagetoken !== '') {
                $callargs['pageToken'] = $pagetoken;
            }
            $response = $this->call($function, $callargs);
            foreach ((array)($response->{$key} ?? []) as $item) {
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
     * Conferences held in the room with this meeting code that started in [$from, $to].
     *
     * @param string $meetingcode Meeting code (abc-defg-hij).
     * @param int $from Earliest start time.
     * @param int $to Latest start time.
     * @return array[] Each: ['name' => 'conferenceRecords/...', 'start' => int, 'end' => int].
     * @throws scope_exception When the token lacks the Meet scope.
     */
    public function list_conferences(string $meetingcode, int $from, int $to): array {
        $filter = 'space.meeting_code = "' . str_replace(['\\', '"'], ['\\\\', '\\"'], $meetingcode) . '"'
            . ' AND start_time >= "' . self::format_time($from) . '"'
            . ' AND start_time <= "' . self::format_time($to) . '"';
        $conferences = [];
        foreach ($this->list_all('conferencerecords', ['filter' => $filter], 'conferenceRecords') as $record) {
            if (empty($record->name)) {
                continue;
            }
            $conferences[] = [
                'name' => (string)$record->name,
                'start' => self::parse_time($record->startTime ?? ''),
                'end' => self::parse_time($record->endTime ?? ''),
            ];
        }
        return $conferences;
    }

    /**
     * The room with this meeting code: its resource name and its settings.
     *
     * @param string $meetingcode Meeting code (abc-defg-hij).
     * @return \stdClass The Space resource as Google answers it (name, config).
     * @throws scope_exception When the token lacks every scope that reads a room.
     * @throws \coding_exception When the text is no meeting code: it becomes part of an address.
     */
    public function get_space(string $meetingcode): \stdClass {
        if (!preg_match('~^' . \mod_googlemeet\local\room_entry::MEET_CODE . '$~D', $meetingcode)) {
            throw new \coding_exception('Not a Google Meet meeting code.');
        }
        return $this->call('space', ['name' => 'spaces/' . $meetingcode]);
    }

    /**
     * Change one setting of a room, and nothing else of it.
     *
     * @param string $name Resource name of the room, as {@see self::get_space()} answered it (spaces/...).
     * @param string $setting Path of the setting inside the room's config.
     * @param string $value New value, '' to clear it.
     * @return void
     * @throws scope_exception When the token lacks the permission to change rooms.
     * @throws \core\oauth2\rest_exception When Google refuses the change or does not answer.
     * @throws \coding_exception When the name is not one of a room: it becomes part of an address.
     */
    public function patch_space(string $name, string $setting, string $value): void {
        if (!preg_match('~^spaces/[\w-]+$~D', $name)) {
            throw new \coding_exception('Not a Google Meet room.');
        }
        $config = new \stdClass();
        if ($value !== '') {
            $config = $value;
            foreach (array_reverse(explode('.', $setting)) as $key) {
                $config = [$key => $config];
            }
        }
        try {
            // Without the mask Google would take every field sent, and with "*" it would clear the ones left out.
            $this->rest->call('patchspace', ['name' => $name, 'updateMask' => 'config.' . $setting], json_encode(
                ['config' => $config]
            ));
        } catch (\core\oauth2\rest_exception $e) {
            // Only this wording: any other 403 is about the room, the edition or the licence.
            if (preg_match('/insufficient authentication scopes/i', $e->getMessage())) {
                throw new scope_exception($e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Participants of one conference.
     *
     * @param string $conference Conference resource name (conferenceRecords/...).
     * @return array[] Each: ['type' => signedin|anonymous|phone, 'displayname' => string,
     *                 'googleuserid' => string ('' unless signed in), 'email' => string ('' when unknown),
     *                 'sessions' => [[start, end], ...]].
     * @throws scope_exception When the token lacks the Meet scope.
     */
    public function list_participants(string $conference): array {
        $participants = [];
        foreach ($this->list_all('participants', ['parent' => $conference], 'participants') as $item) {
            $type = 'signedin';
            $user = $item->signedinUser ?? null;
            if (!$user && !empty($item->anonymousUser)) {
                $type = 'anonymous';
                $user = $item->anonymousUser;
            } else if (!$user && !empty($item->phoneUser)) {
                $type = 'phone';
                $user = $item->phoneUser;
            }

            $sessions = [];
            if (!empty($item->name)) {
                $sessionitems = $this->list_all('participantsessions', ['parent' => $item->name], 'participantSessions');
                foreach ($sessionitems as $session) {
                    $sessions[] = [self::parse_time($session->startTime ?? ''), self::parse_time($session->endTime ?? '')];
                }
            }
            if (!$sessions) {
                // Google answered and lists no join: its first join and last leave are all there is. A failed
                // call throws instead, since this span hides every absence in between.
                $sessions[] = [self::parse_time($item->earliestStartTime ?? ''), self::parse_time($item->latestEndTime ?? '')];
            }

            $participants[] = [
                'type' => $type,
                'displayname' => trim((string)($user->displayName ?? '')),
                'googleuserid' => $type === 'signedin' ? trim((string)($user->user ?? '')) : '',
                'email' => '',
                'sessions' => $sessions,
            ];
        }
        return $participants;
    }

    /**
     * Recordings, transcripts or Gemini notes of one conference.
     *
     * The three Meet collections share one shape: a state, start and end times, and the Drive file
     * the artifact was saved to (driveDestination for a recording, docsDestination for a document).
     *
     * @param string $conference Conference resource name (conferenceRecords/...).
     * @param string $kind 'recordings', 'transcripts' or 'smartnotes'.
     * @return array[] Each: ['name' => string, 'state' => string, 'start' => int, 'end' => int,
     *                 'fileid' => string ('' until the file is generated), 'exporturi' => string].
     * @throws scope_exception When the token lacks the Meet scope.
     * @throws \coding_exception On an unknown kind.
     */
    public function list_artifacts(string $conference, string $kind): array {
        $keys = ['recordings' => 'recordings', 'transcripts' => 'transcripts', 'smartnotes' => 'smartNotes'];
        if (!isset($keys[$kind])) {
            throw new \coding_exception('Unknown Meet artifact kind: ' . $kind);
        }
        $artifacts = [];
        foreach ($this->list_all($kind, ['parent' => $conference], $keys[$kind]) as $item) {
            $destination = $item->driveDestination ?? $item->docsDestination ?? null;
            $artifacts[] = [
                'name' => (string)($item->name ?? ''),
                'state' => (string)($item->state ?? ''),
                'start' => self::parse_time($item->startTime ?? ''),
                'end' => self::parse_time($item->endTime ?? ''),
                'fileid' => (string)($destination->file ?? $destination->document ?? ''),
                'exporturi' => (string)($destination->exportUri ?? ''),
            ];
        }
        return $artifacts;
    }
}
