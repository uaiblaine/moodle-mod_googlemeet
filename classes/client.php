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

namespace mod_googlemeet;

use DateTime;
use mod_googlemeet\local\attendance\meet_api_source;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\drive_videos;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\organiser_exception;
use mod_googlemeet\local\recording_cleanup;
use mod_googlemeet\local\erased_texts;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recording_notes;
use mod_googlemeet\local\recording_sharing;
use mod_googlemeet\local\recordings;
use mod_googlemeet\local\sync_manager;
use moodle_url;
use dml_missing_record_exception;
use moodle_exception;
use stdClass;

/**
 * Google OAuth client for mod_googlemeet: Calendar event creation and Drive recording sync as the current user.
 *
 * @package     mod_googlemeet
 * @copyright   2023 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class client {
    /**
     * OAuth 2 client
     * @var \core\oauth2\client
     */
    private $client = null;

    /**
     * OAuth 2 Issuer
     * @var \core\oauth2\issuer
     */
    private $issuer = null;

    /**
     * @var bool|null Memoised result of check_login() for this instance (null = not checked yet).
     */
    private $loggedin = null;

    /**
     * Cached Google Docs listing for notes during a sync.
     * @var array|null
     */
    private $notesdocscache = null;

    /** @var int Defensive page cap for Google Drive list calls. */
    private const DRIVE_LIST_MAX_PAGES = 10;

    /** @var int Max allowed distance between a recording and its Gemini notes doc. */
    private const NOTES_PROXIMITY_SECONDS = 36 * 3600;

    /**
     * @var string Drive fields read to confirm a Meet candidate: those of the name search list query, plus
     *     what decides whether the file may be stored ({@see self::confirm_meet_candidates()}).
     */
    private const MEET_FILE_FIELDS = 'id,name,permissionIds,createdTime,videoMediaMetadata,webViewLink,trashed,owners(me)';

    /** @var bool False when googlemeet/issuerid names no enabled OAuth issuer. */
    public $enabled = true;

    /**
     * Google scopes always requested: Drive (recordings, transcripts, notes) and Calendar events.
     */
    const SCOPES = 'https://www.googleapis.com/auth/drive https://www.googleapis.com/auth/calendar.events';

    /**
     * Scopes requested from Google.
     *
     * The Meet REST API read-only scope is requested while real attendance is enabled or the
     * recording sync reads the Meet meeting records ({@see scope::requested()}), so a site that uses
     * neither never asks teachers for it. The one that changes the settings of a room is requested while the site
     * offers a rule that needs it ({@see meeting_rules::permission_requested()}).
     *
     * @return string Space-separated scopes.
     */
    public static function get_scopes(): string {
        $scopes = self::SCOPES;
        if (scope::requested()) {
            $scopes .= ' ' . scope::MEET_SCOPE;
        }
        if (meeting_rules::permission_requested()) {
            $scopes .= ' ' . scope::SETTINGS_SCOPE;
        }
        return $scopes;
    }

    /**
     * Constructor.
     *
     * @return void
     */
    public function __construct() {
        try {
            $this->issuer = \core\oauth2\api::get_issuer(get_config('googlemeet', 'issuerid'));
        } catch (dml_missing_record_exception $e) {
            $this->enabled = false;
        }

        if ($this->issuer && (!$this->issuer->get('enabled') || $this->issuer->get('id') == 0)) {
            $this->enabled = false;
        }

        // Only build the OAuth client (and validate the issuer host) when the plugin is
        // actually configured. Calling get_user_oauth_client() with a null issuer — e.g. in a
        // cron context where issuerid is unset — would otherwise error.
        if ($this->enabled) {
            $client = $this->get_user_oauth_client();
            if ($client->get_login_url()->get_host() !== 'accounts.google.com') {
                throw new moodle_exception('invalidissuerid', 'googlemeet');
            }
        }
    }

    /**
     * Get a cached user authenticated oauth client.
     *
     * @return \core\oauth2\client
     */
    protected function get_user_oauth_client() {
        if ($this->client) {
            return $this->client;
        }

        $returnurl = new moodle_url('/mod/googlemeet/callback.php');
        $returnurl->param('callback', 'yes');
        $returnurl->param('sesskey', sesskey());

        $this->client = \core\oauth2\api::get_user_oauth_client($this->issuer, $returnurl, self::get_scopes(), true);

        return $this->client;
    }

    /**
     * Meet REST API attendance source authenticated as the current user.
     *
     * @param string $account {@see self::get_account_id()}, for a reader that has to tell the organiser among the people.
     * @return \mod_googlemeet\local\attendance\meet_api_source
     */
    public function get_attendance_source(string $account = ''): \mod_googlemeet\local\attendance\meet_api_source {
        return new \mod_googlemeet\local\attendance\meet_api_source(
            new \mod_googlemeet\local\attendance\meet_rest($this->get_user_oauth_client()),
            $account
        );
    }

    /**
     * Escape a value for safe interpolation inside a Google Drive query string literal.
     *
     * Drive query terms such as `name contains "..."` or `name = "..."` use double-quoted
     * string literals. Values controlled by the teacher (activity name, recording filter,
     * meeting code, recording filename) must have any backslash and double-quote escaped,
     * otherwise a `"` would break out of the literal and let the value alter the query
     * (query injection). See https://developers.google.com/drive/api/guides/ref-search-terms.
     *
     * @param string $value The raw value to embed inside a double-quoted Drive query literal.
     * @return string The escaped value (without surrounding quotes).
     */
    public static function drive_quote($value) {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $value);
    }

    /**
     * Extract the Google Meet code from a room URL.
     *
     * @param string $url Room URL.
     * @return string|null The lower-case meeting code, or null when the URL does not contain one.
     */
    public static function extract_meeting_code(string $url): ?string {
        if (preg_match('~meet\.google\.com/([a-z]{3}-[a-z]{4}-[a-z]{3})~i', $url, $matches)) {
            return \core_text::strtolower($matches[1]);
        }

        return null;
    }

    /**
     * List all Drive files for a query, following nextPageToken with a defensive cap.
     *
     * @param object $service The REST service.
     * @param array $params Drive files.list parameters.
     * @return array Accumulated files from all retrieved pages.
     */
    protected function list_all_pages($service, array $params): array {
        $files = [];
        $pagetoken = null;
        $pages = 0;

        do {
            $requestparams = $params;
            if ($pagetoken !== null && $pagetoken !== '') {
                $requestparams['pageToken'] = $pagetoken;
            }

            $response = helper::request($service, 'list', $requestparams, false);
            $files = array_merge($files, $response->files ?? []);
            $pagetoken = $response->nextPageToken ?? null;
            $pages++;

            if ($pagetoken && $pages >= self::DRIVE_LIST_MAX_PAGES) {
                $message = 'mod_googlemeet: Drive list pagination stopped after ' .
                    self::DRIVE_LIST_MAX_PAGES . ' pages for query: ' . ($params['q'] ?? '');
                debugging($message, DEBUG_DEVELOPER);
                if (defined('CLI_SCRIPT') && CLI_SCRIPT) {
                    mtrace(local\log_text::one_line($message));
                }
                break;
            }
        } while (!empty($pagetoken));

        return $files;
    }

    /**
     * Build the Drive parent query for the localised Meet Recordings folders.
     *
     * Google now saves in "Google Meet", one folder per meeting inside it, and an account that recorded before that
     * keeps the old folder: with both, the old one no longer says where the recordings are.
     *
     * @param object $service The REST service.
     * @return string Drive query fragment, or empty string when the whole Drive is to be searched.
     */
    private function get_meet_recordings_parents_query($service): string {
        // Search for Meet Recordings folder in multiple languages.
        // Google localises the auto-created folder name to the account language.
        $folderparams = [
            'q' => '(name = "Meet Recordings" or name contains "Registros de reuniones" or name = "Google Meet") and
                    trashed = false and
                    mimeType = "application/vnd.google-apps.folder" and
                    "me" in owners',
            'pageSize' => 1000,
            'fields' => 'nextPageToken, files(id,name,owners)',
        ];

        $folders = $this->list_all_pages($service, $folderparams);
        foreach ($folders as $folder) {
            if (\core_text::strtolower((string)($folder->name ?? '')) === 'google meet') {
                return '';
            }
        }
        $parents = '';
        $folderscount = count($folders);
        for ($i = 0; $i < $folderscount; $i++) {
            $parents .= 'parents="' . self::drive_quote($folders[$i]->id) . '"';
            if ($i + 1 < $folderscount) {
                $parents .= ' or ';
            }
        }

        return $parents;
    }

    /**
     * Print the login in a popup.
     *
     * @param array|null $attr Custom attributes to be applied to popup div.
     *
     * @return string HTML code
     */
    public function print_login_popup($attr = null) {
        global $OUTPUT, $PAGE;

        $client = $this->get_user_oauth_client();
        $loginurl = $client->get_login_url();

        // No inline onclick: the URL travels in a data-* attribute (escaped by Mustache) and the
        // mod_googlemeet/google_login module opens it, so no URL value is interpolated into inline JS.
        // It must stay a window.open() popup: callback.php reloads the opener and closes the popup.
        $buttonid = 'googlemeet_login_' . random_string(12);
        $PAGE->requires->js_call_amd('mod_googlemeet/google_login', 'init', [$buttonid]);

        return $OUTPUT->render_from_template('mod_googlemeet/google_login_button', [
            'buttonid' => $buttonid,
            'loginurl' => $loginurl->out(false),
        ]);
    }

    /**
     * Print user info.
     *
     * @param string|null $scope 'calendar' or 'drive' Defines which link will be used.
     *
     * @return string HTML code
     */
    public function print_user_info($scope = null) {
        global $OUTPUT, $PAGE;

        if (!$this->check_login()) {
            return '';
        }

        $userinfo = $this->get_cached_userinfo();
        if ($userinfo === null) {
            return '';
        }

        $username = $userinfo['username'];
        $name = $userinfo['name'];
        $userpicture = $userinfo['picture'];

        $userurl = '#';
        if ($scope == 'calendar') {
            $userurl = 'https://calendar.google.com/';
        }
        if ($scope == 'drive') {
            $userurl = 'https://drive.google.com/';
        }

        $logouturl = new moodle_url($PAGE->url);
        $logouturl->param('logout', true);
        $logouturl->param('sesskey', sesskey());

        return $OUTPUT->render_from_template('mod_googlemeet/google_user_info', [
            'userurl' => $userurl,
            'picture' => $userpicture,
            'name' => $name,
            'username' => $username,
            'logouturl' => $logouturl->out(false),
            'logouticon' => $OUTPUT->pix_icon('logout', '', 'googlemeet', ['class' => 'm-0']),
        ]);
    }

    /**
     * Whether the current user has a valid Google login (memoised for this instance).
     *
     * @return bool true when logged in.
     */
    public function check_login() {
        if ($this->loggedin === null) {
            $client = $this->get_user_oauth_client();
            $this->loggedin = (bool)$client->is_logged_in();
            if (!$this->loggedin) {
                self::purge_userinfo_cache();
            }
        }
        return $this->loggedin;
    }

    /**
     * Cache key for the current Moodle user + OAuth issuer.
     *
     * The key includes the Moodle user id because cron tasks switch users (set_user) within a
     * single session; the issuer id keeps entries apart if the configured issuer changes.
     *
     * @return string
     */
    private static function userinfo_cache_key(): string {
        global $USER;
        return 'u' . (int)($USER->id ?? 0) . '_i' . (int)get_config('googlemeet', 'issuerid');
    }

    /**
     * Drop the cached Google userinfo for the current user (logout, new link, expired token).
     *
     * @return void
     */
    public static function purge_userinfo_cache(): void {
        \cache::make('mod_googlemeet', 'userinfo')->delete(self::userinfo_cache_key());
    }

    /**
     * Linked Google account info, cached in the session.
     *
     * Avoids the userinfo + avatar HTTP requests on every page load of a linked teacher.
     * Entries live for an hour (cache TTL) and are purged on logout/relink.
     *
     * @return array|null ['username' => email, 'id' => Google's id of the account, 'name' => full name,
     *                    'picture' => base64 jpeg] or null.
     */
    public function get_cached_userinfo(): ?array {
        if (!$this->check_login()) {
            return null;
        }

        $cache = \cache::make('mod_googlemeet', 'userinfo');
        $key = self::userinfo_cache_key();
        $cached = $cache->get($key);
        if (is_array($cached) && isset($cached['username'])) {
            return $cached;
        }

        $oauth = $this->get_user_oauth_client();
        $userinfo = $oauth->get_userinfo();
        if (empty($userinfo) || !is_array($userinfo)) {
            return null;
        }
        // The mapping of core leaves the id out; the answer it was made from is kept, so this asks nothing again.
        $raw = $oauth->get_raw_userinfo();

        $data = [
            'username' => (string)($userinfo['username'] ?? ''),
            'id' => (string)($raw->sub ?? ''),
            'name' => trim(($userinfo['firstname'] ?? '') . ' ' . ($userinfo['lastname'] ?? '')),
            'picture' => !empty($userinfo['picture']) ? base64_encode($userinfo['picture']) : '',
        ];
        $cache->set($key, $data);
        return $data;
    }

    /**
     * Logout.
     *
     * @return void
     */
    public function logout() {
        global $PAGE;

        if ($this->check_login()) {
            $url = new moodle_url($PAGE->url);
            $this->forget_login();

            // End the request with a page that navigates back to $PAGE->url. out(false) gives the URL
            // without HTML entities, and json_encode() keeps it from breaking out of the script literal.
            $jsurl = json_encode($url->out(false));
            $html = '<!DOCTYPE html><html><head><script type="text/javascript">' .
                    'window.location = ' . $jsurl . ';' .
                    '</script></head><body></body></html>';
            die($html);
        }
    }

    /**
     * Forget the Google login of the current user, so that the next one asks Google again.
     *
     * @return void
     */
    public function forget_login(): void {
        $this->get_user_oauth_client()->log_out();
        $this->loggedin = null;
        self::purge_userinfo_cache();
    }

    /**
     * Store the access token.
     *
     * @return void
     */
    public function callback() {
        $client = $this->get_user_oauth_client();
        // A (possibly different) Google account is being linked: forget any cached userinfo.
        self::purge_userinfo_cache();
        $this->loggedin = null;
        // This will upgrade to an access token if we have an authorization code and save the access token in the session.
        $client->is_logged_in();
    }

    /**
     * Throw unless the current user may sync the activity with the Google account they have linked.
     *
     * The one check of the account, for every caller that searches or changes the organiser's Drive.
     *
     * @param stdClass $googlemeet Activity record.
     * @return void
     * @throws organiser_exception When the account or its user may not.
     * @throws \core\oauth2\rest_exception When Google does not say which account is linked.
     */
    public function require_organiser(stdClass $googlemeet): void {
        global $USER;
        try {
            $email = (string)$this->get_email();
        } catch (\Throwable $e) {
            debugging('mod_googlemeet: the linked Google account could not be read: ' . $e->getMessage(), DEBUG_DEVELOPER);
            $email = '';
        }
        creator::require_organiser($googlemeet, $USER, $email);
    }

    /**
     * Bring the link permission of Drive files in line with who may see their recordings.
     *
     * @param stdClass $googlemeet Activity whose organiser the current user acts as (it may be deleted).
     * @param array $files Drive id => when this plugin shared the file, 0 when only the rows say.
     * @param array $known Drive id => file read in this request (id, name, permissionIds).
     * @return array 'left' (files this account does not settle, same shape as $files) and 'retry' (bool).
     */
    public function share_recordings(stdClass $googlemeet, array $files, array $known = []): array {
        $maygive = true;
        try {
            $this->require_organiser($googlemeet);
        } catch (organiser_exception $e) {
            if (in_array($e->problem, [creator::PROBLEM_NONE, creator::PROBLEM_GONE, creator::PROBLEM_ACCOUNT], true)) {
                return ['left' => $files, 'retry' => false];
            }
            // The right account, whose user lost their place in the course: it only takes back.
            $maygive = false;
        }
        return recording_sharing::apply($this->get_sync_service(), $googlemeet, $files, $known, $maygive);
    }

    /**
     * The videos of the linked Google account, for the organiser to choose a recording from.
     *
     * @param stdClass $googlemeet Activity record.
     * @return drive_videos
     * @throws organiser_exception When the user or their Google account may not sync the activity.
     */
    public function own_videos(stdClass $googlemeet): drive_videos {
        $this->require_organiser($googlemeet);
        return new drive_videos($this->get_sync_service());
    }

    /**
     * Google REST service authenticated as the current user, for {@see \mod_googlemeet\local\calendar_sync}.
     *
     * @return rest
     */
    public function get_rest_service(): rest {
        return new rest($this->get_user_oauth_client());
    }

    /**
     * Create the Google Calendar event of an activity being added, with its Meet room, in the calendar of the current user.
     *
     * Its title is the plain activity name: Meet names the recordings after it, and the Drive sync matches them by
     * that name.
     *
     * @param object $googlemeet An object from the form.
     * @return \stdClass Google Calendar event, whose hangoutLink is the room.
     * @throws \Throwable When there is no room.
     */
    public function create_meeting_event($googlemeet): \stdClass {
        $body = \mod_googlemeet\local\calendar_sync::form_body($googlemeet);
        // The activity has no id yet to make one of.
        $eventid = \mod_googlemeet\local\room_creation::random_id();
        return \mod_googlemeet\local\room_creation::make_event($this->get_rest_service(), $body, [$eventid]);
    }

    /**
     * Get recordings from Google Drive and sync with database.
     *
     * @param object $googlemeet An object instance.
     * @param bool $noredirect When true, skip the final redirect() call and return stats.
     *                         Required for background/cron contexts (no $PAGE, no HTTP).
     * @param bool $deferenrichment When true, only upsert Drive metadata and queue enrichment.
     *
     * @return array|void Stats array ['inserted','updated','trashed','restored','missing','found'] and 'pending' (ids of
     *                    sessions whose Meet recording Drive does not hold yet), 'preparing' (number of other files Drive
     *                    is still processing, which 'found' leaves out), plus 'meeterror' when a Meet call failed
     *                    and 'meetoutage' when that says nothing about the recordings, when $noredirect=true; nothing
     *                    when the user is not logged in to Google.
     * @throws organiser_exception When the user or their Google account may not sync the activity.
     */
    public function syncrecordings($googlemeet, $noredirect = false, bool $deferenrichment = false) {
        global $PAGE, $DB, $CFG, $USER;
        require_once($CFG->dirroot . '/mod/googlemeet/lib.php');

        if ($this->check_login()) {
            $this->require_organiser($googlemeet);
            $service = $this->get_sync_service();

            // Sources in order: the Meet meeting records, then the Drive name search. Each file
            // carries the session it belongs to, so autosync can close exactly that session.
            $now = time();
            [$before, $after] = recording_locator::windows($googlemeet);
            $sessions = recording_locator::load_sessions((int)$googlemeet->id, $now, $before);
            $located = $this->get_recording_locator()->locate($googlemeet, $sessions, $now);
            if ($located['scopeerror']) {
                // Google refused the Meet scope: the organiser gets the relink notice again.
                scope::mark_missing((int)$USER->id);
            }
            if ($located['error'] !== '') {
                debugging('mod_googlemeet: Meet recording lookup for activity #' . $googlemeet->id . ' failed: '
                    . $located['error'], DEBUG_DEVELOPER);
            }
            $meetoutage = !empty($located['outage']);
            $meetfiles = $this->confirm_meet_candidates($service, (int)$googlemeet->id, $located['candidates'], $meetoutage);
            $pending = $located['pending'];

            $parents = '';
            $namefiles = [];
            if (recording_locator::source_enabled(recording_locator::SOURCE_DRIVESEARCH)) {
                $found = $this->list_drive_recordings($service, $googlemeet);
                $parents = $found['parents'];
                $namefiles = $found['files'];
            }
            $recordings = self::merge_recording_sources($meetfiles, $namefiles, $sessions, $before, $after);

            // What Drive said about each file, before the loop below strips it.
            $known = [];
            foreach ($recordings as $file) {
                $known[(string)$file->id] = clone $file;
            }

            // Remove sync param to avoid redirect loop (skipped when running in cron).
            $url = null;
            if (!$noredirect) {
                $url = new moodle_url($PAGE->url);
                $url->remove_params(['sync']);
            }
            $recordingscount = $recordings ? count($recordings) : 0;
            $unprocessed = [];
            if ($recordingscount > 0) {
                // In inline mode, pre-fetch existing rows so we only do heavy enrichment
                // for new recordings and for recent ones that still lack notes or a transcript.
                $existingids = [];
                $lacking = [];
                if (!$deferenrichment) {
                    $existingids = $DB->get_fieldset_select(
                        'googlemeet_recordings',
                        'recordingid',
                        'googlemeetid = ?',
                        [$googlemeet->id]
                    );
                    $existingids = array_flip($existingids);
                    // Google often publishes the notes and the transcript later than the recording.
                    foreach (recordings::missing_documents((int)$googlemeet->id) as $row) {
                        $lacking[$row->recordingid] = $row;
                    }
                }

                for ($i = 0; $i < $recordingscount; $i++) {
                    $recording = $recordings[$i];

                    // Drive has finished processing the video; otherwise the sync skips it as unprocessed.
                    if (isset($recording->videoMediaMetadata)) {
                        // Format it into a human-readable time.
                        $duration = self::formatseconds((int)$recording->videoMediaMetadata->durationMillis);

                        $createdtime = new DateTime($recording->createdTime);

                        $recordings[$i]->recordingId = $recording->id;
                        $recordings[$i]->duration = $duration;
                        $recordings[$i]->createdTime = $createdtime->getTimestamp();

                        if ($deferenrichment) {
                            // The enrichment task reads these documents ({@see self::enrich_recordings()}).
                            if (!empty($recording->meetnotesdocid)) {
                                $recordings[$i]->notesdocid = $recording->meetnotesdocid;
                            }
                            if (!empty($recording->meettranscriptdocid)) {
                                $recordings[$i]->transcriptfileid = $recording->meettranscriptdocid;
                            }
                        }

                        // New recordings, and recent stored ones still without the document. A file nobody
                        // vouched for may be a private video of the organiser: its texts stay on Drive.
                        $isnew = !isset($existingids[$recording->id]);
                        $row = $lacking[$recording->id] ?? null;
                        $source = (string)($row->source ?? '');
                        $vouched = empty($recording->unvouched) || recording_locator::vouches($source);
                        if (!$deferenrichment && $vouched && ($isnew || !empty($row->lackstranscript))) {
                            // The Meet transcript document first; Drive caption files stay as the fallback.
                            $transcriptdata = null;
                            if (!empty($recording->meettranscriptdocid)) {
                                $transcriptdata = $this->find_transcript_in_doc(
                                    $service,
                                    $recording->meettranscriptdocid,
                                    (string)($recording->meetnotesdocid ?? '')
                                );
                            }
                            if (!$transcriptdata) {
                                $transcriptdata = $this->find_transcript_for_recording(
                                    $service,
                                    $parents,
                                    $recording->name,
                                    $source === recording_locator::SOURCE_MANUAL
                                );
                            }
                            if ($transcriptdata) {
                                $recordings[$i]->transcriptfileid = $transcriptdata['fileid'];
                                $recordings[$i]->transcripttext = $transcriptdata['content'];
                            }

                            if (empty($recordings[$i]->transcripttext) && !empty($recording->webViewLink)) {
                                $extractor = new subtitle_extractor(get_config('googlemeet', 'subtitlelanguage') ?: 'es');
                                if ($extractor->is_available()) {
                                    $cctext = $extractor->extract($recording->webViewLink);
                                    if (!empty($cctext)) {
                                        $recordings[$i]->transcripttext = $cctext;
                                    }
                                }
                            }
                        }

                        if (!$deferenrichment && $vouched && ($isnew || !empty($row->lacksnotes))) {
                            // Meet names the notes document of the conference: no search by name then.
                            $notesdata = !empty($recording->meetnotesdocid)
                                ? $this->notes_from_doc($service, $recording->meetnotesdocid)
                                : $this->find_notes_for_recording(
                                    $service,
                                    $recording->name,
                                    $recordings[$i]->createdTime,
                                    $source === recording_locator::SOURCE_MANUAL
                                );
                            if ($notesdata) {
                                $recordings[$i]->notestext = $notesdata['content'];
                                $recordings[$i]->notesdocid = $notesdata['docid'];
                                if (empty($recordings[$i]->transcripttext) && ($isnew || !empty($row->lackstranscript))) {
                                    $transcriptdata = $this->transcript_in_notes($service, (string)$notesdata['docid']);
                                    if ($transcriptdata) {
                                        $recordings[$i]->transcriptfileid = $transcriptdata['fileid'];
                                        $recordings[$i]->transcripttext = $transcriptdata['content'];
                                    }
                                }
                            }
                        }

                        unset($recordings[$i]->id);
                        unset($recordings[$i]->permissionIds);
                        unset($recordings[$i]->videoMediaMetadata);
                        unset($recordings[$i]->meetnotesdocid);
                        unset($recordings[$i]->meettranscriptdocid);
                    } else {
                        $recordings[$i]->unprocessed = true;
                        $unprocessed[] = $recordings[$i];
                        if (!empty($recording->sessionid) && ($recording->source ?? '') === recording_locator::SOURCE_MEETAPI) {
                            // Meet saved the file but Drive is still processing it: the session waits for it.
                            $pending[(int)$recording->sessionid] = true;
                        }
                    }
                }
            }

            // Also when the search found nothing: a stored row whose Drive file is gone still goes to the
            // trash, and lastsync is written either way.
            $result = recordings::sync_recordings(
                $googlemeet->id,
                $recordings ?: [],
                $deferenrichment,
                function (array $driveids) use ($service): array {
                    return $this->drive_files_gone($service, $driveids);
                }
            );
            $stats = $result['stats'];

            // After the rows are stored: who may see each recording decides whether its file is shared.
            $files = recording_sharing::due(
                array_merge(array_keys($known), array_keys(recording_sharing::files_given((int)$googlemeet->id))),
                $known
            );
            if (!$noredirect) {
                recording_sharing::queue($googlemeet, $files);
            } else if ($files) {
                $settled = $this->share_recordings($googlemeet, $files, $known);
                if ($settled['retry']) {
                    recording_sharing::queue($googlemeet, $settled['left']);
                }
            }
            if (!$deferenrichment && $stats['inserted'] + $stats['restored'] > 0) {
                recordings::queue_late_documents((int)$googlemeet->id, 1);
            }

            // Sessions with a Meet recording not in Drive yet: autosync keeps them open.
            $stats['pending'] = array_map('intval', array_keys($pending));
            // Classes Drive has not finished, of no session above: for the message only, no session waits for them.
            $preparing = [];
            foreach ($unprocessed as $file) {
                $session = (int)($file->sessionid ?? 0);
                if (!isset($pending[$session])) {
                    // Two parts of one class are one class; a file of no session stands for itself.
                    $preparing[$session ?: 'file' . $file->id] = true;
                }
            }
            $stats['preparing'] = count($preparing);
            $ready = $recordingscount - count($unprocessed);

            if ($noredirect) {
                $stats['found'] = $ready;
                if ($located['error'] !== '') {
                    $stats['meeterror'] = $located['error'];
                }
                $stats['meetoutage'] = $meetoutage;
                return $stats;
            }

            // Build feedback message.
            $message = $this->build_sync_message($stats, $ready);
            $messagetype = ((int)($stats['inserted'] ?? 0) > 0 || (int)($stats['restored'] ?? 0) > 0)
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_INFO;

            redirect($url, $message, null, $messagetype);
        }
    }

    /**
     * Drive videos the name search attributes to an activity (no write, no permission change).
     *
     * Used by syncrecordings() and, unchanged, by cli/probe_recording_sources.php so the probe shows
     * exactly what the sync would see.
     *
     * @param rest $service Drive REST service of the organiser.
     * @param stdClass $googlemeet Activity record.
     * @return array ['parents' => Drive parent clause ('' when the whole Drive was searched),
     *               'files' => Drive file objects after filter_recordings_for_activity()].
     */
    public function list_drive_recordings($service, $googlemeet): array {
        $parents = $this->get_meet_recordings_parents_query($service);
        $meetingcode = self::extract_meeting_code((string)($googlemeet->url ?? ''));
        if ($meetingcode === null) {
            debugging('mod_googlemeet: could not extract meeting code from URL for activity #' .
                ($googlemeet->id ?? '?') . '; Drive sync will use name/filter matching only.', DEBUG_DEVELOPER);
            $meetingcode = '';
        }
        $name = (string)$googlemeet->name;
        $names = self::vouched_names($googlemeet);
        $customfilter = trim($googlemeet->recordingfilter ?? '');

        // Always match the meeting code, the activity name now and the names the organiser saved, plus the
        // custom filter when set, so a custom filter that matches no filename does not hide the recordings.
        $conditions = [];
        if ($meetingcode !== '') {
            $conditions[] = 'name contains "' . self::drive_quote($meetingcode) . '"';
        }
        foreach (array_unique(array_filter([...$names, $name, $customfilter], 'strlen')) as $term) {
            $conditions[] = 'name contains "' . self::drive_quote($term) . '"';
        }
        $namefilter = '(' . implode(' or ', $conditions) . ')';

        // No folder that holds them all: search all of the user's Drive (no parent filter).
        if (empty($parents)) {
            $recordingparams = [
                'q' => 'trashed = false and
                        mimeType = "video/mp4" and
                        "me" in owners and
                        ' . $namefilter,
                'pageSize' => 100,
                'fields' => 'nextPageToken, files(id,name,permissionIds,createdTime,videoMediaMetadata,webViewLink)',
            ];
        } else {
            $recordingparams = [
                'q' => '(' . $parents . ') and
                        trashed = false and
                        mimeType = "video/mp4" and
                        "me" in owners and
                        ' . $namefilter,
                'pageSize' => 1000,
                'fields' => 'nextPageToken, files(id,name,permissionIds,createdTime,videoMediaMetadata,webViewLink)',
            ];
        }

        $recordings = $this->list_all_pages($service, $recordingparams);

        // Additional filtering for duplicate check across activities.
        $recordings = $this->filter_recordings_for_activity(
            $recordings,
            $meetingcode,
            $name,
            $googlemeet->id,
            $customfilter,
            $names
        );

        return ['parents' => $parents, 'files' => $recordings];
    }

    /**
     * The names of an activity its organiser or an administrator stands for.
     *
     * The Calendar event had the original title when the organiser created the room, and takes a later name
     * only when it is one of these ({@see \mod_googlemeet\local\calendar_sync::apply_update()}).
     *
     * @param stdClass $googlemeet Activity record.
     * @return string[]
     */
    private static function vouched_names(stdClass $googlemeet): array {
        $names = array_map('trim', [(string)($googlemeet->searchname ?? ''), (string)($googlemeet->originalname ?? '')]);
        return array_values(array_unique(array_filter($names, 'strlen')));
    }

    /**
     * Whether a file name holds a term the organiser or an administrator chose for the search.
     *
     * @param stdClass $googlemeet Activity record.
     * @param string $filename Drive file name.
     * @return bool
     */
    public static function vouches_for_name(stdClass $googlemeet, string $filename): bool {
        return self::name_matches(
            $filename,
            (string)self::extract_meeting_code((string)($googlemeet->url ?? '')),
            trim((string)($googlemeet->recordingfilter ?? '')),
            self::vouched_names($googlemeet)
        );
    }

    /**
     * Whether a file name holds the custom filter, the meeting code or one of the names as a whole.
     *
     * @param string $filename Drive file name.
     * @param string $meetingcode Meeting code, '' for none.
     * @param string $customfilter Custom filter, '' for none.
     * @param string[] $names Activity names ({@see self::name_marks_activity()}).
     * @return bool
     */
    private static function name_matches(string $filename, string $meetingcode, string $customfilter, array $names): bool {
        $filename = \core_text::strtolower($filename);
        foreach ([$customfilter, $meetingcode] as $term) {
            if ($term !== '' && str_contains($filename, \core_text::strtolower($term))) {
                return true;
            }
        }
        foreach ($names as $name) {
            // The name as a whole word, followed by "(", "-", the extension or the end:
            // "Name - 2026/10/20 17:06 GMT-03:00 - Recording" (Meet), "Name (2024-01-15 10:00).mp4",
            // "Prefix Name - ...". "Name 2 - ..." is another activity's recording and does not match.
            $name = \core_text::strtolower(trim($name));
            if ($name !== '' && self::name_marks_activity($filename, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Google REST service the sync talks to, authenticated as the current user.
     *
     * @return object {@see rest}, or a test double answering call().
     */
    protected function get_sync_service() {
        return new rest($this->get_user_oauth_client());
    }

    /**
     * The Meet meeting-record locator of the sync, with the current user's Meet source when it may run.
     *
     * The Meet source runs only while it is switched on for the site and the user's grant of the Meet
     * scope is recorded ({@see scope::granted()}); a token without it would answer every call with 403.
     *
     * @return recording_locator
     */
    protected function get_recording_locator(): recording_locator {
        global $USER;

        if (!recording_locator::source_enabled(recording_locator::SOURCE_MEETAPI)) {
            return new recording_locator(null, 'Meet REST API source switched off.');
        }
        if (!scope::granted((int)$USER->id)) {
            return new recording_locator(null, 'Meet scope not granted by this Google account.');
        }
        return new recording_locator($this->get_attendance_source());
    }

    /**
     * Drive files of the Meet candidates the sync may store, keyed by Drive id.
     *
     * Meet is trusted for the id only: each file is read from Drive and dropped when it is in the
     * Drive trash, not owned by the linked account, unreadable, or already linked to another activity
     * and not to this one (as {@see self::filter_recordings_for_activity()} does for the name search).
     * The first candidate of a Drive id wins.
     *
     * @param object $service Drive REST service of the organiser.
     * @param int $googlemeetid Activity id.
     * @param array $candidates Candidates from {@see recording_locator::locate()}.
     * @param bool $outage Set to true when a file could not be read because Google did not answer.
     * @return array Drive id => Drive file object with the name search fields plus source, sessionid,
     *     conferencerecord, recordingstart, recordingend, meetnotesdocid and meettranscriptdocid.
     */
    protected function confirm_meet_candidates($service, int $googlemeetid, array $candidates, bool &$outage = false): array {
        global $DB;

        $files = [];
        foreach ($candidates as $candidate) {
            $driveid = (string)$candidate['driveid'];
            if ($driveid === '' || isset($files[$driveid])) {
                continue;
            }
            try {
                $file = helper::request($service, 'filemetadata', ['fileid' => $driveid, 'fields' => self::MEET_FILE_FIELDS]);
            } catch (\Throwable $e) {
                $message = "mod_googlemeet: Meet recording {$driveid} not readable in Drive, skipped: " . $e->getMessage();
                debugging($message, DEBUG_DEVELOPER);
                $outage = $outage || helper::is_infrastructure_error($e);
                continue;
            }
            if (!is_object($file) || !empty($file->trashed) || !self::owned_by_linked_account($file)) {
                continue;
            }
            $file->id = $driveid;
            $file->permissionIds = (array)($file->permissionIds ?? []);
            unset($file->trashed, $file->owners);
            $file->source = recording_locator::SOURCE_MEETAPI;
            $file->sessionid = (int)$candidate['sessionid'];
            $file->conferencerecord = (string)$candidate['conferencerecord'];
            $file->recordingstart = (int)$candidate['recordingstart'];
            $file->recordingend = (int)$candidate['recordingend'];
            $file->meetnotesdocid = (string)$candidate['notesdocid'];
            $file->meettranscriptdocid = (string)$candidate['transcriptdocid'];
            $files[$driveid] = $file;
        }

        if ($files) {
            $owners = self::file_owners(array_keys($files), $googlemeetid);
            foreach ($owners as $driveid => $activities) {
                if (empty($activities[$googlemeetid])) {
                    unset($files[$driveid]);
                }
            }
        }
        return $files;
    }

    /**
     * The activities that have each file, so that no other imports it ({@see recording_cleanup::keeps_file_from()}).
     *
     * @param string[] $driveids Drive ids.
     * @param int $googlemeetid The activity asking; its own rows always count.
     * @return array Drive id => activity id => true.
     */
    private static function file_owners(array $driveids, int $googlemeetid): array {
        global $DB;

        if (!$driveids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('strval', $driveids), SQL_PARAMS_NAMED);
        $course = (int)$DB->get_field('googlemeet', 'course', ['id' => $googlemeetid]);
        $owners = [];
        $rows = $DB->get_recordset_sql(
            "SELECT r.id, r.recordingid, r.googlemeetid, r.deleted, r.trashreason, r.timelinked, g.course
               FROM {googlemeet_recordings} r
          LEFT JOIN {googlemeet} g ON g.id = r.googlemeetid
              WHERE r.recordingid $insql",
            $params
        );
        foreach ($rows as $row) {
            if ((int)$row->googlemeetid === $googlemeetid || recording_cleanup::keeps_file_from($row, $course)) {
                $owners[$row->recordingid][(int)$row->googlemeetid] = true;
            }
        }
        $rows->close();
        return $owners;
    }

    /**
     * Whether Drive lists the linked account among the file's owners.
     *
     * @param object $file Drive file with owners(me).
     * @return bool
     */
    public static function owned_by_linked_account($file): bool {
        foreach ((array)($file->owners ?? []) as $owner) {
            if (!empty($owner->me)) {
                return true;
            }
        }
        return false;
    }

    /**
     * One list of Drive recordings from both sources, each tagged with its source and session.
     *
     * Meet wins for a Drive id both sources return: its source, session, recorded times and notes
     * document are what the meeting record says. A name-search file gets the session whose window
     * holds the time it was recorded: Drive creates it when the recording ends or later, so its creation
     * time minus its duration is the closest known start.
     *
     * @param array $meetfiles Drive id => file from confirm_meet_candidates().
     * @param array $namefiles Files of the name search ({@see self::list_drive_recordings()}).
     * @param array $sessions Sessions ({@see recording_locator::load_sessions()}).
     * @param int $before Seconds before a session start.
     * @param int $after Seconds after a session end.
     * @return array List of Drive file objects.
     */
    public static function merge_recording_sources(
        array $meetfiles,
        array $namefiles,
        array $sessions,
        int $before,
        int $after
    ): array {
        $merged = $meetfiles;
        foreach ($namefiles as $file) {
            $driveid = (string)($file->id ?? '');
            if ($driveid === '' || isset($merged[$driveid])) {
                continue;
            }
            $file->source = recording_locator::SOURCE_DRIVESEARCH;
            $file->sessionid = recording_locator::assign_session($sessions, self::recorded_time($file), $before, $after);
            $merged[$driveid] = $file;
        }
        return array_values($merged);
    }

    /**
     * About when a Drive video started to be recorded: its creation time minus its duration.
     *
     * @param object $file Drive file (createdTime, videoMediaMetadata).
     * @return int 0 when Drive gives no creation time.
     */
    public static function recorded_time($file): int {
        $created = meet_api_source::parse_time((string)($file->createdTime ?? ''));
        return $created > 0 ? $created - intdiv((int)($file->videoMediaMetadata->durationMillis ?? 0), 1000) : 0;
    }

    /**
     * The Drive files among $driveids that are gone: deleted (404) or in the owner's Drive trash.
     *
     * Any other answer (a permission error, a Google outage) keeps the file: the sync only trashes a
     * recording on a fact about its own file, never on a failed or empty lookup.
     *
     * @param object $service Drive REST service of the organiser.
     * @param array $driveids Drive file ids (strings).
     * @return array The ids that are gone.
     */
    public function drive_files_gone($service, array $driveids): array {
        $gone = [];
        foreach ($driveids as $driveid) {
            try {
                $file = helper::request($service, 'filemetadata', ['fileid' => $driveid, 'fields' => 'id,trashed']);
                if (!empty($file->trashed)) {
                    $gone[] = $driveid;
                }
            } catch (\Throwable $e) {
                if (preg_match('/^\s*404\b/', $e->getMessage())) {
                    $gone[] = $driveid;
                } else {
                    $message = "mod_googlemeet: Drive state of {$driveid} unknown, recording kept: " . $e->getMessage();
                    debugging($message, DEBUG_DEVELOPER);
                }
            }
        }
        return $gone;
    }

    /**
     * Build a user-friendly sync feedback message.
     *
     * @param array $stats Array with inserted, updated, trashed and restored counts, pending session ids and the
     *     number of other files being prepared.
     * @param int $totalfound Recordings found in Drive that are ready to be stored.
     * @return string The feedback message.
     */
    public function build_sync_message(array $stats, int $totalfound): string {
        return sync_manager::build_message(['found' => $totalfound] + $stats, false);
    }

    /**
     * Whether a lowercased file name holds the lowercased activity name as a whole.
     *
     * The name must not continue a word before it and must be followed, after optional spaces, by
     * "(" or "-", by a file extension, or by the end of the name: an activity called "Class" does not
     * take "Class 2 - 2026/10/20 - Recording".
     *
     * @param string $filename Lowercased Drive file name.
     * @param string $activityname Lowercased activity name.
     * @return bool
     */
    public static function name_marks_activity(string $filename, string $activityname): bool {
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($activityname, '/') . '\s*(?:[\(\-]|\.[a-z0-9]{2,4}$|$)/u';
        return (bool)preg_match($pattern, $filename);
    }

    /**
     * Filter recordings to match only those belonging to this specific activity.
     *
     * The Drive API "contains" filter is broad and may return recordings from
     * other activities with similar names. A recording already linked to this activity is kept;
     * one linked only to other activities is dropped. A new recording is kept when its name
     * (case-insensitive) contains the custom filter, contains the meeting code, or holds the activity
     * name as a whole ({@see self::name_marks_activity()}), unless it is rather of an activity for other people
     * ({@see self::belongs_to_another()}).
     *
     * @param array $recordings Array of recording objects from Drive API
     * @param string $meetingcode The meeting code (e.g., "abc-defg-hij")
     * @param string $activityname The activity name in Moodle
     * @param int $googlemeetid The current activity ID
     * @param string $customfilter Custom filter pattern set by user
     * @param string[]|null $vouchednames Names the organiser stands for; null means the activity name is one. A file
     *     none of them (nor the filter or the code) finds comes back with ->unvouched set.
     * @return array Filtered array of recordings
     */
    protected function filter_recordings_for_activity(
        $recordings,
        $meetingcode,
        $activityname,
        $googlemeetid,
        $customfilter = '',
        ?array $vouchednames = null
    ) {
        global $DB;

        if (empty($recordings)) {
            return [];
        }

        // Batch query: get all existing recordings by their IDs to avoid N+1 queries.
        $recordingids = array_filter(array_map(function ($r) {
            return $r->id ?? null;
        }, $recordings));

        // Map Drive recording id => [googlemeetid => true]. A Drive file can belong to several
        // activities (a duplicated or restored activity keeps its source's recordings); the copy's
        // own rows must not be skipped here, or the sync would trash them.
        $existingrecordings = self::file_owners(array_values($recordingids), (int)$googlemeetid);

        $filtered = [];
        $others = null;
        $vouchednames = $vouchednames ?? [$activityname];

        foreach ($recordings as $recording) {
            $recordingname = (string)($recording->name ?? '');
            $recordingid = $recording->id ?? null;

            // Check if this recording already exists using our batch-loaded map.
            $owners = $existingrecordings[$recordingid] ?? [];

            if (!empty($owners) && empty($owners[(int)$googlemeetid])) {
                // Skip this recording - it's already associated with another activity (and not
                // with this one).
                continue;
            }

            if (!self::name_matches($recordingname, (string)$meetingcode, trim((string)$customfilter), $vouchednames)) {
                $recording->unvouched = true;
            }

            // If recording already exists in this activity, include it (for updates).
            if (!empty($owners[(int)$googlemeetid])) {
                $filtered[] = $recording;
                continue;
            }

            // A new one is kept for a term somebody vouches for, or for the activity's current name.
            if (empty($recording->unvouched) || self::name_matches($recordingname, '', '', [$activityname])) {
                $terms = [...$vouchednames, $activityname];
                $others ??= self::terms_of_other_groups((int)$googlemeetid);
                $filter = trim((string)$customfilter);
                if (!self::belongs_to_another($recordingname, (string)$meetingcode, $filter, $terms, $others)) {
                    $filtered[] = $recording;
                }
            }
        }

        return $filtered;
    }

    /**
     * What the activities for other people are searched with, when their recordings are, or were, in the same Drive.
     *
     * The ones of the same organiser, and the ones of the same course: a file stays where it is when an activity changes
     * organiser.
     *
     * @param int $googlemeetid Activity id.
     * @return array[] names (string[]) and filters (string[]).
     */
    private static function terms_of_other_groups(int $googlemeetid): array {
        global $DB;
        $others = $DB->get_records_sql(
            "SELECT o.id, o.name, o.searchname, o.originalname, o.recordingfilter
               FROM {googlemeet} g
               JOIN {googlemeet} o ON o.groupid <> g.groupid
                    AND (o.course = g.course OR LOWER(o.creatoremail) = LOWER(g.creatoremail))
              WHERE g.id = :id AND g.creatoremail <> ''",
            ['id' => $googlemeetid]
        );
        $terms = ['names' => [], 'filters' => []];
        foreach ($others as $other) {
            array_push($terms['names'], trim((string)$other->name), ...self::vouched_names($other));
            $terms['filters'][] = trim((string)$other->recordingfilter);
        }
        return array_map(static fn(array $all): array => array_values(array_unique(array_filter($all, 'strlen'))), $terms);
    }

    /**
     * Whether a file found by its name is rather the recording of an activity for other people.
     *
     * A name says little when one teacher has "Class" for everybody and "Class - Group 1": the longest name or filter in
     * the name of the file wins, and one both have is nobody's. A room code in the name is of one room, so nothing beats
     * it. What is left out here is still found by the records of the room.
     *
     * @param string $filename Drive file name.
     * @param string $meetingcode Meeting code of the activity, '' for none.
     * @param string $customfilter Custom filter of the activity, '' for none.
     * @param string[] $names Names of the activity.
     * @param array[] $others {@see self::terms_of_other_groups()}.
     * @return bool
     */
    private static function belongs_to_another(
        string $filename,
        string $meetingcode,
        string $customfilter,
        array $names,
        array $others
    ): bool {
        if (!array_filter($others) || self::name_matches($filename, $meetingcode, '', [])) {
            return false;
        }
        $longest = static function (array $names, array $filters) use ($filename): int {
            $marking = [
                ...array_filter($names, static fn(string $name): bool => self::name_matches($filename, '', '', [$name])),
                ...array_filter($filters, static fn(string $filter): bool => self::name_matches($filename, '', $filter, [])),
            ];
            return max([0, ...array_map(static fn(string $term): int => \core_text::strlen(trim($term)), $marking)]);
        };
        return $longest($others['names'], $others['filters']) >= max(1, $longest($names, [$customfilter]));
    }

    /**
     * Find and fetch transcript for a recording.
     *
     * @param rest $service The REST service
     * @param string $parents The parent folders query
     * @param string $videoname The video filename
     * @param bool $samename Take only a file named exactly like the video: one a person linked can be called anything
     *     ("class.mp4"), and a longer name that holds it belongs to something else.
     * @return array|null Array with 'fileid' and 'content' or null if not found
     */
    private function find_transcript_for_recording($service, $parents, $videoname, bool $samename = false) {
        // Get the base name without extension.
        $basename = pathinfo($videoname, PATHINFO_FILENAME);

        // Search for text, VTT or SubRip files whose name contains the video's base name. With no
        // folder to look in ($parents empty) search all of Drive, as the recording search does,
        // instead of sending an invalid "() and ..." parent clause.
        $parentclause = !empty($parents) ? '(' . $parents . ') and ' : '';
        $transcriptparams = [
            'q' => $parentclause . 'trashed = false and
                    "me" in owners and
                    (mimeType = "text/plain" or mimeType = "text/vtt" or mimeType = "application/x-subrip") and
                    name contains "' . self::drive_quote($basename) . '"',
            'pageSize' => 10,
            'fields' => 'nextPageToken, files(id,name,mimeType)',
        ];

        try {
            $files = $this->list_all_pages($service, $transcriptparams);
            if ($samename) {
                $files = array_filter($files, static fn($file): bool => \core_text::strtolower(
                    pathinfo((string)$file->name, PATHINFO_FILENAME)
                ) === \core_text::strtolower($basename));
            }

            if (!empty($files)) {
                // Prefer timed captions (.sbv, .vtt, .srt: parse_transcript() drops their times), then .txt.
                $transcriptfile = null;
                foreach ($files as $file) {
                    $ext = strtolower(pathinfo($file->name, PATHINFO_EXTENSION));
                    if ($ext === 'sbv' || $ext === 'vtt' || $ext === 'srt') {
                        $transcriptfile = $file;
                        break;
                    }
                    if ($ext === 'txt' && !$transcriptfile) {
                        $transcriptfile = $file;
                    }
                }

                if ($transcriptfile) {
                    // Download the transcript content.
                    $content = $this->download_file_content($service, $transcriptfile->id);
                    if ($content) {
                        // Parse the transcript to extract just the text.
                        $parsedcontent = $this->parse_transcript($content, pathinfo($transcriptfile->name, PATHINFO_EXTENSION));
                        return [
                            'fileid' => $transcriptfile->id,
                            'content' => $parsedcontent,
                        ];
                    }
                }
            }
        } catch (\Exception $e) {
            // Transcript not found or error, continue without it.
            debugging("Failed to fetch transcript: " . $e->getMessage(), DEBUG_DEVELOPER);
        }

        return null;
    }

    /**
     * Transcript text of the Google Doc Meet saved for a conference.
     *
     * Meet may point its transcript at the Gemini notes document itself, although its documentation does
     * not say so; then only the part after the transcript heading is kept,
     * when the export carries one.
     *
     * @param object $service Drive REST service of the organiser.
     * @param string $docid Google Doc id of the transcript.
     * @param string $notesdocid Google Doc id of the notes of the same conference ('' when none).
     * @return array|null ['fileid' => string, 'content' => string], null when the export fails or is empty.
     */
    protected function find_transcript_in_doc($service, string $docid, string $notesdocid): ?array {
        $text = $this->export_doc_text($service, $docid);
        if ($docid === $notesdocid) {
            $text = self::transcript_part($text);
        }
        return $text === '' ? null : ['fileid' => $docid, 'content' => $text];
    }

    /**
     * The transcript Google wrote inside the notes document of a recording Meet named no transcript of.
     *
     * A document without the heading of a transcript gives nothing: the rest of it is the notes.
     *
     * @param object $service Drive REST service of the organiser.
     * @param string $docid Google Doc id of the notes.
     * @return array|null ['fileid' => string, 'content' => string] or null.
     */
    private function transcript_in_notes($service, string $docid): ?array {
        $text = self::after_transcript_heading($this->export_doc_text($service, $docid));
        return (string)$text === '' ? null : ['fileid' => $docid, 'content' => $text];
    }

    /**
     * A Google Doc as plain text.
     *
     * @param object $service Drive REST service of the organiser.
     * @param string $docid Google Doc id.
     * @return string '' when the export fails or is empty.
     */
    private function export_doc_text($service, string $docid): string {
        try {
            $text = helper::request($service, 'export', ['fileid' => $docid, 'mimeType' => 'text/plain'], false);
        } catch (\Throwable $e) {
            debugging("Failed to export the transcript doc {$docid}: " . $e->getMessage(), DEBUG_DEVELOPER);
            return '';
        }
        // Google opens the export with a byte order mark, which trim() leaves.
        return trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$text));
    }

    /**
     * The transcript part of a notes document exported as plain text; the whole text without a heading of one, and
     * nothing when nobody spoke.
     *
     * @param string $text Plain-text export.
     * @return string
     */
    public static function transcript_part(string $text): string {
        return self::after_transcript_heading($text) ?? trim($text);
    }

    /**
     * What follows the heading of the transcript in a notes document exported as plain text.
     *
     * The heading is the word "transcript" in a language {@see recording_notes::TRANSCRIPT} knows, alone or after the
     * title of the meeting and a dash. The title is written in the notes too and may itself end in that word, so the
     * heading right before the first clock time is taken, and the last one when no clock time follows any.
     *
     * @param string $text Plain-text export.
     * @return string|null Null without a heading, '' when nobody spoke.
     */
    private static function after_transcript_heading(string $text): ?string {
        $title = '/^\h*(?:📖\h*)?(?:\S.*\h[-–—]\h+)?(?:' . recording_notes::TRANSCRIPT . ')[\p{L}\p{M}]*\h*$/iu';
        $start = null;
        $linessince = 0;
        foreach (preg_split('/\R/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [$line, $offset]) {
            if (trim($line) === '') {
                continue;
            }
            $end = $offset + strlen($line);
            if (preg_match($title, $line) === 1 && trim(substr($text, $end)) !== '') {
                $start = $end;
                $linessince = 0;
                continue;
            }
            $linessince++;
            if ($start !== null && $linessince <= 3 && preg_match('/^\W*' . recording_notes::CLOCK . '/u', $line) === 1) {
                break;
            }
        }
        if ($start === null) {
            return null;
        }
        $part = trim(substr($text, $start));
        // Google closes the transcript saying how long it ran. When that is all there is, nobody spoke.
        $first = preg_split('/\R/u', $part, 2)[0];
        return preg_match('/^(?!\W*' . recording_notes::CLOCK . ').*' . recording_notes::CLOCK . '/u', $first) === 1 ? '' : $part;
    }

    /**
     * Gemini notes from the Google Doc Meet named for the conference.
     *
     * @param object $service Drive REST service of the organiser.
     * @param string $docid Google Doc id.
     * @return array|null ['docid' => string, 'content' => string] or null.
     */
    protected function notes_from_doc($service, string $docid): ?array {
        $html = $this->export_doc_html($service, $docid);
        if (empty($html)) {
            return null;
        }
        $clean = $this->sanitize_notes_html($html);
        return trim($clean) === '' ? null : ['docid' => $docid, 'content' => $clean];
    }

    /**
     * Find and fetch the Gemini meeting notes (a Google Doc) for a recording.
     *
     * Notes are optional and often generated after the recording appears, so this
     * is called both for new recordings and for existing ones still missing notes. The Google Docs
     * the user owns are listed once per client instance and the match is chosen by
     * {@see self::select_notes_candidate_for_recording()}.
     *
     * Notes are searched across the whole Drive, not only the Meet Recordings folders.
     *
     * @param rest $service The REST service
     * @param string $videoname The video filename
     * @param int $recordingcreatedtime Recording creation timestamp.
     * @param bool $datedname Look only when the video still has the date Meet writes in its name: a person can link
     *     "Class.mp4", and the notes of any meeting called "Class" of those days would do.
     * @return array|null ['docid' => string, 'content' => string] or null
     */
    private function find_notes_for_recording($service, $videoname, int $recordingcreatedtime, bool $datedname = false) {
        $prefix = self::recording_notes_prefix($videoname);
        if ($prefix === '' || $recordingcreatedtime <= 0) {
            return null;
        }
        if ($datedname && !preg_match('~\d{4}[/_-]\d{1,2}[/_-]\d{1,2}\s+\d{1,2}[:_h]\d{2}~u', $prefix)) {
            return null;
        }
        $notesparams = [
            'q' => 'trashed = false and "me" in owners and mimeType = "application/vnd.google-apps.document"',
            'orderBy' => 'createdTime desc',
            'pageSize' => 1000,
            'fields' => 'nextPageToken, files(id,name,createdTime)',
        ];

        try {
            if ($this->notesdocscache === null) {
                $this->notesdocscache = $this->list_all_pages($service, $notesparams);
            }
            if (empty($this->notesdocscache)) {
                return null;
            }
            $candidate = self::select_notes_candidate_for_recording(
                $this->notesdocscache,
                $videoname,
                $recordingcreatedtime,
                true
            );
            if (!$candidate) {
                return null;
            }
            $html = $this->export_doc_html($service, $candidate->id);
            if (empty($html)) {
                return null;
            }
            $clean = $this->sanitize_notes_html($html);
            if (trim($clean) === '') {
                return null;
            }
            return [
                'docid' => $candidate->id,
                'content' => $clean,
            ];
        } catch (\Exception $e) {
            debugging('Failed to fetch notes: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * The Drive file of a stored recording, when its texts may be fetched.
     *
     * @param object $service Drive REST service of the organiser.
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $recording googlemeet_recordings row.
     * @return stdClass|null Null when Drive does not show the file, or when neither the room, nor the organiser by
     *     hand, nor a name the organiser stands for led to it.
     */
    private function read_vouched_file($service, stdClass $googlemeet, stdClass $recording): ?stdClass {
        try {
            $params = ['fileid' => $recording->recordingid, 'fields' => 'id,name,owners(me)'];
            $file = helper::request($service, 'filemetadata', $params);
        } catch (\Throwable $e) {
            if (helper::is_infrastructure_error($e)) {
                throw $e;
            }
            debugging("mod_googlemeet: recording #{$recording->id} not readable in Drive: " . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
        if (!is_object($file) || !self::owned_by_linked_account($file)) {
            return null;
        }
        $vouched = recording_locator::vouches((string)$recording->source)
            || self::vouches_for_name($googlemeet, (string)($file->name ?? ''));
        return $vouched ? $file : null;
    }

    /**
     * Enrich already-synced recording rows with their transcript and notes.
     *
     * @param object $googlemeet Activity instance.
     * @param int[] $recordingids Local googlemeet_recordings ids.
     * @return int[] Recording ids that were still active and processed.
     */
    public function enrich_recordings($googlemeet, array $recordingids): array {
        global $DB;

        $recordingids = array_values(array_unique(array_filter(array_map('intval', $recordingids))));
        if (empty($recordingids)) {
            return [];
        }

        $this->require_organiser($googlemeet);
        $service = $this->get_sync_service();
        $parents = $this->get_meet_recordings_parents_query($service);
        $processedids = [];

        foreach ($recordingids as $recordingid) {
            $recording = $DB->get_record('googlemeet_recordings', [
                'id' => $recordingid,
                'googlemeetid' => $googlemeet->id,
            ]);

            if (!$recording) {
                mtrace("mod_googlemeet enrichment: recording #{$recordingid} no longer exists; skipping.");
                continue;
            }

            if (!empty($recording->deleted)) {
                mtrace("mod_googlemeet enrichment: recording #{$recordingid} is deleted; skipping.");
                continue;
            }

            // The stored name is the teacher's to edit: only what Drive calls the file may search the
            // organiser's Drive for its texts.
            $file = $this->read_vouched_file($service, $googlemeet, $recording);
            if ($file === null) {
                $processedids[] = $recordingid;
                continue;
            }

            $update = (object)[
                'id' => $recordingid,
                'timemodified' => time(),
            ];
            $haschanges = false;

            if (empty($recording->transcripttext) && !erased_texts::is_erased($recording)) {
                // Meet named the transcript document, whose text a deferred sync has not read.
                $transcriptdata = null;
                if (recording_locator::vouches((string)$recording->source) && !empty($recording->transcriptfileid)) {
                    $transcriptdata = $this->find_transcript_in_doc(
                        $service,
                        (string)$recording->transcriptfileid,
                        (string)($recording->notesdocid ?? '')
                    );
                }
                if (!$transcriptdata) {
                    $transcriptdata = $this->find_transcript_for_recording(
                        $service,
                        $parents,
                        (string)$file->name,
                        $recording->source === recording_locator::SOURCE_MANUAL
                    );
                }
                if ($transcriptdata) {
                    $update->transcriptfileid = $transcriptdata['fileid'];
                    $update->transcripttext = $transcriptdata['content'];
                    $recording->transcripttext = $update->transcripttext;
                    $haschanges = true;
                }

                if (empty($recording->transcripttext) && !empty($recording->webviewlink)) {
                    $extractor = new subtitle_extractor(get_config('googlemeet', 'subtitlelanguage') ?: 'es');
                    if ($extractor->is_available()) {
                        $cctext = $extractor->extract($recording->webviewlink);
                        if (!empty($cctext)) {
                            $update->transcripttext = $cctext;
                            $recording->transcripttext = $cctext;
                            $haschanges = true;
                        }
                    }
                }
            }

            if (empty($recording->notestext) && !erased_texts::is_erased($recording)) {
                // A notes document id without text was named by Meet (deferred sync): read that one.
                $notesdata = !empty($recording->notesdocid)
                    ? $this->notes_from_doc($service, (string)$recording->notesdocid)
                    : $this->find_notes_for_recording(
                        $service,
                        (string)$file->name,
                        (int)$recording->createdtime,
                        $recording->source === recording_locator::SOURCE_MANUAL
                    );
                if ($notesdata) {
                    foreach (
                        \mod_googlemeet\local\recording_notes::new_content(
                            $notesdata['content'],
                            $notesdata['docid']
                        ) as $field => $value
                    ) {
                        $update->$field = $value;
                    }
                    $haschanges = true;
                }
            }

            $notesdocid = (string)($update->notesdocid ?? $recording->notesdocid ?? '');
            if (empty($recording->transcripttext) && $notesdocid !== '' && !erased_texts::is_erased($recording)) {
                $transcriptdata = $this->transcript_in_notes($service, $notesdocid);
                if ($transcriptdata) {
                    $update->transcriptfileid = $transcriptdata['fileid'];
                    $update->transcripttext = $transcriptdata['content'];
                    $haschanges = true;
                }
            }

            // Google took its time: a recording trashed, deleted for good or erased meanwhile takes no text.
            if ($haschanges && $DB->record_exists('googlemeet_recordings', ['id' => $recordingid, 'deleted' => 0])) {
                $DB->update_record('googlemeet_recordings', (object)erased_texts::drop($recordingid, (array)$update));
            }

            $processedids[] = $recordingid;
        }

        return $processedids;
    }

    /**
     * Select the best Gemini notes document for a recording from an already fetched docs list.
     *
     * A candidate carries the name Meet gives the notes of that recording ({@see self::is_notes_name()})
     * and was created within NOTES_PROXIMITY_SECONDS of it; the nearest in time wins. A document that
     * only mentions the class in its name is somebody's own and is never taken.
     *
     * @param array $docs Google Docs Drive file objects.
     * @param string $videoname Recording filename.
     * @param int $recordingcreatedtime Recording creation timestamp.
     * @param bool $debugdiscarded Whether to emit debugging() for discarded temporal candidates.
     * @return stdClass|null Selected Drive file object.
     */
    public static function select_notes_candidate_for_recording(
        array $docs,
        string $videoname,
        int $recordingcreatedtime,
        bool $debugdiscarded = false
    ): ?stdClass {
        $prefix = self::recording_notes_prefix($videoname);
        if ($prefix === '' || $recordingcreatedtime <= 0) {
            return null;
        }

        $pool = [];
        foreach ($docs as $file) {
            $filename = $file->name ?? '';
            if (!self::is_notes_name($filename, $prefix)) {
                continue;
            }

            $doctime = self::google_time_to_timestamp($file->createdTime ?? null);
            if ($doctime === null) {
                if ($debugdiscarded) {
                    debugging(
                        'mod_googlemeet: notes candidate discarded without createdTime: ' . $filename,
                        DEBUG_DEVELOPER
                    );
                }
                continue;
            }

            $distance = abs($doctime - $recordingcreatedtime);
            if ($distance > self::NOTES_PROXIMITY_SECONDS) {
                if ($debugdiscarded) {
                    debugging(
                        'mod_googlemeet: notes candidate discarded outside 36h window: ' . $filename,
                        DEBUG_DEVELOPER
                    );
                }
                continue;
            }

            $pool[] = ['file' => $file, 'distance' => $distance];
        }

        if (empty($pool)) {
            return null;
        }

        usort($pool, static function (array $a, array $b): int {
            return $a['distance'] <=> $b['distance'];
        });

        return $pool[0]['file'];
    }

    /**
     * Whether a document name is the one Meet gives the notes of a recording.
     *
     * Meet writes "<title> - <date time zone> - Notes by Gemini", the last part in the language of the
     * meeting; the product name stays in every language. The date is optional because the recording may
     * have been renamed without it.
     *
     * @param string $filename Google Doc name.
     * @param string $prefix Prefix of the recording ({@see self::recording_notes_prefix()}).
     * @return bool
     */
    private static function is_notes_name(string $filename, string $prefix): bool {
        $dash = '\s*[-–—]\s*';
        $pattern = '/^' . preg_quote($prefix, '/') . '(?:' . $dash . '\d{4}[\/_-]\d{1,2}[\/_-]\d{1,2}[^–—]*?)?' . $dash
            . '(?:(?:(?!\s[-–—]\s).)*\bGemini\b(?:(?!\s[-–—]\s).)*|Notas|Notes|Anotações)$/iu';
        return preg_match($pattern, trim($filename)) === 1;
    }

    /**
     * Derive the filename prefix shared by Meet recordings and Gemini notes.
     *
     * Strips a trailing "- Recording" suffix (hyphen, en or em dash); when there is none, strips
     * the file extension instead.
     *
     * @param string $videoname Recording filename.
     * @return string Prefix used for matching.
     */
    private static function recording_notes_prefix(string $videoname): string {
        $prefix = preg_replace('/\s*[-–—]\s*Recording\s*$/iu', '', $videoname);
        $prefix = trim($prefix);
        if ($prefix === '' || $prefix === trim($videoname)) {
            $prefix = preg_replace('/\.[A-Za-z0-9]{2,4}$/', '', trim($videoname));
        }

        return trim($prefix);
    }

    /**
     * Convert a Google RFC3339 timestamp to Unix time.
     *
     * @param mixed $value Timestamp value.
     * @return int|null Unix timestamp, or null when invalid.
     */
    private static function google_time_to_timestamp($value): ?int {
        if (empty($value) || !is_string($value)) {
            return null;
        }

        try {
            return (new DateTime($value))->getTimestamp();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Export a Google Doc to HTML.
     *
     * @param rest $service The REST service
     * @param string $docid The Google Doc file ID
     * @return string|null The HTML body or null on failure
     */
    private function export_doc_html($service, $docid) {
        try {
            $params = ['fileid' => $docid, 'mimeType' => 'text/html'];
            return helper::request($service, 'export', $params, false);
        } catch (\Exception $e) {
            debugging("Failed to export notes doc {$docid}: " . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * Sanitize the HTML exported from a Google Doc into safe, structure-preserving HTML.
     *
     * Google Docs HTML wraps content in <html><head><style>...</style></head><body>...</body>.
     * We keep only the body's inner HTML and run it through Moodle's clean_text() with
     * FORMAT_HTML, which strips scripts/styles/event handlers but preserves headings/lists.
     *
     * @param string $html Raw exported HTML
     * @return string Safe HTML (may be empty string)
     */
    private function sanitize_notes_html($html) {
        if ($html === null || trim($html) === '') {
            return '';
        }

        // Extract inner <body> if present; otherwise use the whole string.
        if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $m)) {
            $html = $m[1];
        }

        // Drop <style> blocks Google Docs inlines in the body.
        $html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $html);

        // Strip Google Docs' inline presentation (style/class/id/dir/lang attributes) so the
        // plugin's own CSS governs appearance; otherwise the export's fonts and sizes override the
        // notes panel. Semantic tags (h1-h6, ul/li, p, strong) survive and carry the structure.
        $html = preg_replace('/\s(?:style|class|id|dir|lang)="[^"]*"/i', '', $html);

        $html = clean_text($html, FORMAT_HTML);

        // The document also holds the attendees, the transcript and promo paragraphs: keep the notes.
        $html = \mod_googlemeet\local\recording_notes::only_notes($html);
        // Drop the Gemini promo and disclaimer paragraphs (es/en/pt).
        $html = preg_replace(
            '/<p\b[^>]*>(?:(?!<\/p>).)*?(?:Revisa las notas de Gemini|Check Gemini.?s notes'
                . '|Revise as (?:notas|anotações) do Gemini'
                . '|Gemini (?:toma|tom[oó]|takes) notas|Obt[eé]n sugerencias|Get tips|Responde una breve encuesta'
                . '|Take a .{0,14}survey|Responda .{0,14}pesquisa)(?:(?!<\/p>).)*?<\/p>/isu',
            '',
            $html
        );
        // Timestamp references point to the (removed) transcript anchors; flatten to plain text.
        $html = preg_replace('/<a\b[^>]*href="#[^"]*"[^>]*>(.*?)<\/a>/is', '$1', $html);

        return trim($html);
    }

    /**
     * Download file content from Google Drive.
     *
     * @param rest $service The REST service
     * @param string $fileid The file ID
     * @return string|null The file content or null on failure
     */
    private function download_file_content($service, $fileid) {
        try {
            $params = ['fileid' => $fileid, 'alt' => 'media'];
            $response = helper::request($service, 'get', $params, false);
            return $response;
        } catch (\Exception $e) {
            debugging("Failed to download file {$fileid}: " . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * Parse transcript content to extract plain text.
     *
     * @param string $content The raw transcript content
     * @param string $format The file format (sbv, vtt, srt, txt)
     * @return string The parsed text content
     */
    private function parse_transcript($content, $format) {
        $format = strtolower($format);

        if ($format === 'txt') {
            // Plain text, return as is.
            return trim($content);
        }

        // For SBV, VTT and SubRip formats, remove timestamps and cue numbers and keep only text.
        $lines = explode("\n", $content);
        $text = [];
        $skipnext = false;

        foreach ($lines as $line) {
            $line = trim($line);

            // Skip empty lines.
            if (empty($line)) {
                continue;
            }

            // Skip WEBVTT header.
            if (strpos($line, 'WEBVTT') === 0) {
                continue;
            }

            // Skip timestamp lines, written as "00:00:00.000 --> 00:00:00.000" or "0:00:00.000,0:00:00.000".
            if (preg_match('/^\d{1,2}:\d{2}:\d{2}[.,]\d{3}/', $line)) {
                continue;
            }

            // Skip cue identifiers (numbers).
            if (preg_match('/^\d+$/', $line)) {
                continue;
            }

            // This is actual transcript text.
            // Remove speaker labels like "[Speaker Name]" or "<v Speaker Name>".
            $line = preg_replace('/^\[.*?\]\s*/', '', $line);
            $line = preg_replace('/<v\s+[^>]+>/', '', $line);
            $line = preg_replace('/<\/v>/', '', $line);

            if (!empty($line)) {
                $text[] = $line;
            }
        }

        return implode(' ', $text);
    }

    /**
     * Format a duration as M:SS below an hour, else H:MM:SS.
     *
     * @param int $milli The time in milliseconds.
     *
     * @return string The formatted time
     */
    public static function formatseconds($milli = 0) {
        // Whole seconds first: % on a float with a fraction is deprecated since PHP 8.1. Truncating here
        // gives the same digits the per-part floor() calls gave.
        $secs = (int) floor($milli / 1000);

        if ($secs < MINSECS) {
            return '0:' . str_pad((string) $secs, 2, "0", STR_PAD_LEFT);
        } else if ($secs < HOURSECS) {
            return intdiv($secs, MINSECS) . ':' . str_pad((string) ($secs % MINSECS), 2, "0", STR_PAD_LEFT);
        } else {
            return intdiv($secs, HOURSECS) . ':' .
                str_pad((string) intdiv($secs % HOURSECS, MINSECS), 2, "0", STR_PAD_LEFT) . ':' .
                str_pad((string) ($secs % MINSECS), 2, "0", STR_PAD_LEFT);
        }
    }

    /**
     * Get the email of the logged in Google account
     *
     * @return string The email, or '' when no Google account is logged in
     */
    public function get_email() {
        $userinfo = $this->get_cached_userinfo();
        return $userinfo['username'] ?? '';
    }

    /**
     * The id of the logged in Google account, as the Meet API names whoever joined a meeting with it.
     *
     * It comes from the answer that gave {@see self::get_email()}, so both speak of the same account.
     *
     * @return string users/<id>, or '' when no account is logged in or Google did not say its id.
     */
    public function get_account_id(): string {
        $id = $this->get_cached_userinfo()['id'] ?? '';
        return $id === '' ? '' : 'users/' . $id;
    }
}
