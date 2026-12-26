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
 * Compare where the recordings of one activity can be found (read-only).
 *
 * Usage: php mod/googlemeet/cli/probe_recording_sources.php --cmid=12 [--sessions=10] [--json]
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_googlemeet\client;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\impersonation;
use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recording_probe;

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params([
    'cmid' => 0,
    'googlemeetid' => 0,
    'sessions' => 10,
    'before' => '',
    'after' => '',
    'json' => false,
    'help' => false,
], [
    'c' => 'cmid',
    'g' => 'googlemeetid',
    'n' => 'sessions',
    'j' => 'json',
    'h' => 'help',
]);

if ($unrecognized) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognized)));
}

if ($options['help'] || (empty($options['cmid']) && empty($options['googlemeetid']))) {
    cli_writeln("
Read-only probe: for the last sessions of one Google Meet activity, list what the Google
Calendar event attachments, the Google Meet REST API (recordings, transcripts, Gemini notes) and
today's Drive name search each return, next to the recordings already stored. It runs as the
activity organiser with their linked Google account and writes nothing to Moodle or to Google.

Options:
  -c, --cmid=ID           Course module id of the activity (the id= of view.php)
  -g, --googlemeetid=ID   Activity instance id, instead of --cmid
  -n, --sessions=N        Number of sessions to probe, one about to start included (default 10)
      --before=MIN        Minutes before a session start that still belong to it (default: the
                          activity's session window, as the sync uses it)
      --after=MIN         Minutes after a session end that still belong to it (default: the
                          activity's session window)
  -j, --json              Print the raw report as JSON instead of text
  -h, --help              Show this help

The Meet REST API answers only when the organiser linked Google while the Meet read-only scope was
requested (real attendance enabled, or the Google Meet meeting record among the recording sources);
otherwise its section reports the scope error. Each session also shows the sync's verdict on the
Meet conferences: the recordings it would store for that session, or that it waits for one.

Example:
  php mod/googlemeet/cli/probe_recording_sources.php --cmid=12
");
    exit(0);
}

if (!empty($options['cmid'])) {
    $cm = get_coursemodule_from_id('googlemeet', (int)$options['cmid']);
    if (!$cm) {
        cli_error("No Google Meet activity has course module id {$options['cmid']}.");
    }
    $googlemeetid = (int)$cm->instance;
} else {
    $googlemeetid = (int)$options['googlemeetid'];
}
$googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid]);
if (!$googlemeet) {
    cli_error("No Google Meet activity has id {$googlemeetid}.");
}

$creator = creator::resolve($googlemeet);
if (!$creator) {
    cli_error("No active Moodle user owns the organiser account of activity #{$googlemeetid} "
        . "(creatoruserid " . (int)$googlemeet->creatoruserid . ", e-mail {$googlemeet->creatoremail}).");
}

$now = time();
[$before, $after] = recording_locator::windows($googlemeet);
if ($options['before'] !== '') {
    $before = max(0, (int)$options['before']) * MINSECS;
}
if ($options['after'] !== '') {
    $after = max(0, (int)$options['after']) * MINSECS;
}
$sessions = recording_probe::load_sessions($googlemeetid, max(1, (int)$options['sessions']), $now, $before);

// Impersonate the organiser so core resolves their Google refresh token, as the autosync task does.
$impersonation = impersonation::begin($creator);
try {
    $client = new client();
    if (!$client->enabled) {
        cli_error('The Google OAuth issuer of mod_googlemeet is not configured or not enabled.');
    }
    if (!$client->check_login()) {
        cli_error("The organiser ({$creator->username}) has no valid Google login: link the account in the "
            . 'activity and run the probe again.');
    }
    $service = $client->get_rest_service();
    $probe = new recording_probe(
        $googlemeet,
        $service,
        $client->get_attendance_source(),
        static function () use ($client, $service, $googlemeet): array {
            return $client->list_drive_recordings($service, $googlemeet);
        },
        $before,
        $after
    );
    $report = $probe->run($sessions, $now);
    $report['activity']['organiser'] = $creator->username;
    $report['activity']['linkedemail'] = (string)$client->get_email();
    $report['activity']['meetscopegranted'] = scope::granted((int)$creator->id);
    // Rendered while impersonating, so times read in the organiser's timezone.
    $text = recording_probe::render_text($report);
} finally {
    impersonation::end($impersonation);
}

if ($options['json']) {
    cli_writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    exit(0);
}

cli_writeln("Organiser {$report['activity']['organiser']}, linked Google account {$report['activity']['linkedemail']}, "
    . 'Meet scope ' . ($report['activity']['meetscopegranted'] ? 'granted' : 'not recorded as granted'));
cli_write($text);
