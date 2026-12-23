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
            // Read-only, for cli/probe_recording_sources.php: the attachments Meet adds to the event.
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
