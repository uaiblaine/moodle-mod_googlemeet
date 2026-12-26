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
 * Google Rest API.
 *
 * @package     mod_googlemeet
 * @copyright   2023 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_googlemeet;

/**
 * Google Rest API.
 *
 * @copyright   2023 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rest extends \core\oauth2\rest {
    /**
     * Call an API function and throw for every answer Google marks as an error.
     *
     * Core throws only when a JSON response carries an 'error' member: the error body of a raw download
     * would come back as the file's content, and an HTML error page as an empty JSON answer.
     *
     * @param string $functionname One of {@see self::get_api_functions()}.
     * @param array $functionargs Arguments.
     * @param string|false $rawpost Raw request body, false for none.
     * @param string|false $contenttype Content-Type of the request, false for JSON.
     * @return string|\stdClass|null
     * @throws \core\oauth2\rest_exception "STATUS: message", the form {@see helper} reads the status from.
     */
    public function call($functionname, $functionargs, $rawpost = false, $contenttype = false) {
        $response = parent::call($functionname, $functionargs, $rawpost, $contenttype);
        $status = (int)($this->curl->get_info()['http_code'] ?? 0);
        if ($status >= 400) {
            $error = is_string($response) ? (json_decode($response)->error ?? null) : null;
            $message = is_object($error) ? (string)($error->message ?? '') : '';
            // The reason tells a rate limit (worth a retry) from a refusal: both are a 403.
            $reason = is_object($error) ? (string)($error->errors[0]->reason ?? '') : '';
            throw new \core\oauth2\rest_exception(
                $status . ': ' . ($message !== '' ? $message : 'Google answered without a message')
                    . ($reason !== '' ? " ({$reason})" : '')
            );
        }
        return $response;
    }

    /**
     * Call an API function only if what it changes is still as it was read.
     *
     * The header is set here and not by the caller: core clears the headers after every request, so a retry of the call
     * would go out without it. For the same reason this is never sent through {@see helper::request()}.
     *
     * @param string $functionname One of {@see self::get_api_functions()}.
     * @param array $functionargs Arguments.
     * @param string $etag Version of the resource the change was made from.
     * @param string $rawpost Raw request body.
     * @return string|\stdClass|null
     * @throws \core\oauth2\rest_exception "412: ..." when somebody changed it since.
     */
    public function patch_if_unchanged(string $functionname, array $functionargs, string $etag, string $rawpost) {
        $this->curl->setHeader('If-Match: ' . $etag);
        return $this->call($functionname, $functionargs, $rawpost);
    }

    /**
     * Whether a stored text is the JSON error body Google answers a failed download with.
     *
     * @param string|null $text Transcript text, or notes HTML (whose quotes may be entities).
     * @return bool
     */
    public static function is_error_body(?string $text): bool {
        $text = trim((string)$text);
        if (!str_starts_with($text, '{')) {
            return false;
        }
        $body = json_decode(html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
        return is_object($body) && array_keys((array)$body) === ['error']
            && (int)($body->error->code ?? 0) >= 400 && isset($body->error->message);
    }

    /**
     * Define the functions of the rest API.
     *
     * @return array
     */
    public function get_api_functions() {
        return [
            'insertevent' => [
                'endpoint' => 'https://www.googleapis.com/calendar/v3/calendars/{calendarid}/events',
                'method' => 'post',
                'args' => [
                    'calendarid' => PARAM_RAW,
                    'sendUpdates' => PARAM_ALPHA,
                ],
                'response' => 'json',
            ],
            'createconference' => [
                'endpoint' => 'https://www.googleapis.com/calendar/v3/calendars/{calendarid}/events/{eventid}',
                'method' => 'patch',
                'args' => [
                    'calendarid' => PARAM_RAW,
                    'eventid' => PARAM_RAW,
                    'conferenceDataVersion' => PARAM_RAW,
                ],
                'response' => 'json',
            ],
            // Used by the calendar_update_event / calendar_delete_event adhoc tasks to keep the Calendar
            // event in step with the activity.
            'updateevent' => [
                'endpoint' => 'https://www.googleapis.com/calendar/v3/calendars/{calendarid}/events/{eventid}',
                'method' => 'patch',
                'args' => [
                    'calendarid' => PARAM_RAW,
                    'eventid' => PARAM_RAW,
                    'sendUpdates' => PARAM_ALPHA,
                ],
                'response' => 'json',
            ],
            // Read-only: the room of the event, its guests and the attachments Meet adds.
            'getevent' => [
                'endpoint' => 'https://www.googleapis.com/calendar/v3/calendars/{calendarid}/events/{eventid}',
                'method' => 'get',
                'args' => [
                    'calendarid' => PARAM_RAW,
                    'eventid' => PARAM_RAW,
                ],
                'response' => 'json',
            ],
            'eventinstances' => [
                'endpoint' => 'https://www.googleapis.com/calendar/v3/calendars/{calendarid}/events/{eventid}/instances',
                'method' => 'get',
                'args' => [
                    'calendarid' => PARAM_RAW,
                    'eventid' => PARAM_RAW,
                    'timeMin' => PARAM_RAW,
                    'timeMax' => PARAM_RAW,
                    'maxResults' => PARAM_INT,
                    'pageToken' => PARAM_RAW,
                ],
                'response' => 'json',
            ],
            'deleteevent' => [
                'endpoint' => 'https://www.googleapis.com/calendar/v3/calendars/{calendarid}/events/{eventid}',
                'method' => 'delete',
                'args' => [
                    'calendarid' => PARAM_RAW,
                    'eventid' => PARAM_RAW,
                    'sendUpdates' => PARAM_ALPHA,
                ],
                // JSON so that a 404/410 error body raises a rest_exception; a 204 decodes to null.
                'response' => 'json',
            ],
            'list' => [
                'endpoint' => 'https://www.googleapis.com/drive/v3/files',
                'method' => 'get',
                'args' => [
                    'fields' => PARAM_RAW,
                    'pageSize' => PARAM_INT,
                    'pageToken' => PARAM_RAW,
                    'orderBy' => PARAM_RAW,
                    'q' => PARAM_RAW,
                ],
                'response' => 'json',
            ],
            'create_permission' => [
                'endpoint' => 'https://www.googleapis.com/drive/v3/files/{fileid}/permissions',
                'method' => 'post',
                'args' => [
                    'fileid' => PARAM_RAW,
                    'fields' => PARAM_RAW,
                ],
                'response' => 'json',
            ],
            'delete_permission' => [
                'endpoint' => 'https://www.googleapis.com/drive/v3/files/{fileid}/permissions/{permissionid}',
                'method' => 'delete',
                'args' => [
                    'fileid' => PARAM_RAW,
                    'permissionid' => PARAM_RAW,
                ],
                'response' => 'json',
            ],
            'get' => [
                'endpoint' => 'https://www.googleapis.com/drive/v3/files/{fileid}',
                'method' => 'get',
                'args' => [
                    'fileid' => PARAM_RAW,
                    'alt' => PARAM_RAW,
                ],
                'response' => 'raw',
            ],
            // Metadata as JSON; 'get' above answers raw because it also downloads file bodies.
            'filemetadata' => [
                'endpoint' => 'https://www.googleapis.com/drive/v3/files/{fileid}',
                'method' => 'get',
                'args' => [
                    'fileid' => PARAM_RAW,
                    'fields' => PARAM_RAW,
                ],
                'response' => 'json',
            ],
            'export' => [
                'endpoint' => 'https://www.googleapis.com/drive/v3/files/{fileid}/export',
                'method' => 'get',
                'args' => [
                    'fileid' => PARAM_RAW,
                    'mimeType' => PARAM_RAW,
                ],
                'response' => 'raw',
            ],
        ];
    }
}
