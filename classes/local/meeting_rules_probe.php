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
use mod_googlemeet\local\attendance\meet_api_source;
use mod_googlemeet\local\attendance\scope_exception;
use stdClass;

/**
 * What Google Meet answers about the settings of the rooms of some activities (read-only).
 *
 * Behind cli/probe_meeting_rules.php. A room comes from a Google Calendar event, and Google does not document
 * which of its settings an application then reads: the meeting rules of docs/recording-lookup-plan.md, M7, are
 * built on the answer. Neither a meeting code nor a Google account is reported, so the output can be shared.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_rules_probe {
    /** @var string[] Settings of a room (SpaceConfig of the Meet REST API v2), by their path. */
    public const SETTINGS = [
        'artifactConfig.recordingConfig.autoRecordingGeneration',
        'artifactConfig.transcriptionConfig.autoTranscriptionGeneration',
        'artifactConfig.smartNotesConfig.autoSmartNotesGeneration',
        'accessType',
        'entryPointAccess',
        'moderation',
        'moderationRestrictions.chatRestriction',
        'moderationRestrictions.reactionRestriction',
        'moderationRestrictions.presentRestriction',
        'moderationRestrictions.defaultJoinAsViewerType',
        'attendanceReportGenerationType',
    ];

    /**
     * Read the room of one activity.
     *
     * @param stdClass $googlemeet Activity record.
     * @param meet_api_source $meet Meet REST API as the organiser.
     * @return array 'id', 'fromcalendar' (bool: the plugin still holds the Calendar event of the room), 'answered' (bool),
     *     'error' ('' or why not), 'ownname' (bool: Google names the room by something else than its code) and
     *     'settings' (path => value, only what Google returned).
     */
    public static function read(stdClass $googlemeet, meet_api_source $meet): array {
        $result = ['id' => (int)$googlemeet->id, 'fromcalendar' => !empty($googlemeet->eventid), 'answered' => false,
            'error' => '', 'ownname' => false, 'settings' => []];
        $code = strtolower((string)client::extract_meeting_code((string)($googlemeet->url ?? '')));
        if ($code === '') {
            $result['error'] = 'the activity has no Google Meet address';
            return $result;
        }
        try {
            $space = $meet->get_space($code);
        } catch (scope_exception $e) {
            $result['error'] = 'the organiser did not grant the Google Meet permission: ' . self::hide($e->debuginfo ?? '', $code);
            return $result;
        } catch (\Throwable $e) {
            $result['error'] = self::hide($e->getMessage(), $code);
            return $result;
        }
        $name = (string)($space->name ?? '');
        $result['answered'] = true;
        $result['ownname'] = $name !== '' && strtolower($name) !== 'spaces/' . $code;
        $result['settings'] = self::leaves((array)($space->config ?? []));
        return $result;
    }

    /**
     * The report as text.
     *
     * @param array[] $rooms Results of {@see self::read()}.
     * @return string
     */
    public static function render(array $rooms): string {
        $lines = [];
        $returned = [];
        foreach ($rooms as $room) {
            $origin = $room['fromcalendar'] ? 'created from Google Calendar' : 'no Calendar event of its own';
            $lines[] = "Activity #{$room['id']} ({$origin})";
            if (!$room['answered']) {
                $lines[] = '  no answer: ' . $room['error'];
                continue;
            }
            $lines[] = '  answered; Google names the room by ' . ($room['ownname'] ? 'an id of its own' : 'its code');
            foreach (self::SETTINGS as $setting) {
                $lines[] = '  ' . str_pad($setting, 64) . ($room['settings'][$setting] ?? '(not returned)');
            }
            foreach (array_diff_key($room['settings'], array_flip(self::SETTINGS)) as $setting => $value) {
                $lines[] = '  ' . str_pad($setting, 64) . $value . ' (new to this script)';
            }
            $returned += $room['settings'];
        }
        $calendar = array_filter($rooms, static fn(array $room): bool => $room['fromcalendar']);
        $answered = array_filter($calendar, static fn(array $room): bool => $room['answered']);
        $lines[] = '';
        $lines[] = 'Rooms created from Google Calendar that answered: ' . count($answered) . ' of ' . count($calendar) . '.';
        $lines[] = 'Settings returned for some room: ' . (implode(', ', array_keys($returned)) ?: 'none') . '.';
        return implode("\n", $lines) . "\n";
    }

    /**
     * The values of a nested configuration, by path.
     *
     * @param array $config Object or array of Google's answer.
     * @param string $prefix Path so far.
     * @return array Path => value as text.
     */
    private static function leaves(array $config, string $prefix = ''): array {
        $leaves = [];
        foreach ($config as $key => $value) {
            if (is_object($value) || is_array($value)) {
                $leaves += self::leaves((array)$value, $prefix . $key . '.');
            } else {
                $leaves[$prefix . $key] = log_text::one_line(is_bool($value) ? ($value ? 'true' : 'false') : (string)$value);
            }
        }
        return $leaves;
    }

    /**
     * An error of Google in one line and without the meeting code it repeats.
     *
     * @param string $message Error text.
     * @param string $code Meeting code.
     * @return string At most 300 characters.
     */
    private static function hide(string $message, string $code): string {
        return \core_text::substr(log_text::one_line(str_ireplace($code, '(code)', $message)), 0, 300);
    }
}
