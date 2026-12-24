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
 * Show what Google Meet answers about the settings of the rooms (read-only).
 *
 * Usage: php mod/googlemeet/cli/probe_meeting_rules.php --cmid=12 | --all [--limit=20]
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_googlemeet\client;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\impersonation;
use mod_googlemeet\local\log_text;
use mod_googlemeet\local\meeting_rules_probe;

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(
    ['cmid' => 0, 'all' => false, 'limit' => 20, 'help' => false],
    ['c' => 'cmid', 'a' => 'all', 'n' => 'limit', 'h' => 'help']
);

if ($unrecognized) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognized)));
}

if ($options['help'] || (empty($options['cmid']) && empty($options['all']))) {
    cli_writeln("
Read-only probe: ask Google Meet for the settings of the room of one activity, or of the most recent
ones: automatic recording, transcription and notes, who can enter, moderation. It runs as the organiser
of each activity with their linked Google account, and changes nothing in Moodle or in Google.

The output has no meeting code, name or Google account: it can be sent to whoever develops the plugin.

Options:
  -c, --cmid=ID    Course module id of the activity (the id= of view.php)
  -a, --all        The most recent activities instead of one
  -n, --limit=N    How many of them with --all (default 20)
  -h, --help       Show this help

Google answers with the Meet read-only permission the plugin already asks for (real attendance enabled,
or the Google Meet meeting record among the recording sources).

Example:
  php mod/googlemeet/cli/probe_meeting_rules.php --all
");
    exit(0);
}

if (!empty($options['cmid'])) {
    $cm = get_coursemodule_from_id('googlemeet', (int)$options['cmid']);
    if (!$cm) {
        cli_error("No Google Meet activity has course module id {$options['cmid']}.");
    }
    $activities = $DB->get_records('googlemeet', ['id' => $cm->instance]);
} else {
    $activities = $DB->get_records('googlemeet', null, 'id DESC', '*', 0, max(1, (int)$options['limit']));
}

$rooms = [];
foreach ($activities as $googlemeet) {
    $noanswer = ['id' => (int)$googlemeet->id, 'fromcalendar' => !empty($googlemeet->eventid), 'answered' => false,
        'ownname' => false, 'settings' => []];
    $creator = creator::resolve($googlemeet);
    if (!$creator) {
        $rooms[] = $noanswer + ['error' => 'no active Moodle user is its organiser'];
        continue;
    }
    // The organiser's Google refresh token is found by the current user, as in the autosync task.
    $impersonation = impersonation::begin($creator);
    try {
        $client = new client();
        if (!$client->enabled) {
            cli_error('The Google OAuth issuer of mod_googlemeet is not configured or not enabled.');
        }
        $rooms[] = $client->check_login() ? meeting_rules_probe::read($googlemeet, $client->get_attendance_source())
            : $noanswer + ['error' => 'the organiser has no valid Google login'];
    } catch (\Throwable $e) {
        $rooms[] = $noanswer + ['error' => log_text::one_line($e->getMessage())];
    } finally {
        impersonation::end($impersonation);
    }
}

cli_write(meeting_rules_probe::render($rooms));
