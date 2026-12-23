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
 * Upgrade steps of mod_googlemeet.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade mod_googlemeet.
 *
 * Steps are numbered in the 5.2 namespace of the single main branch (20260420XX); nothing upgrades
 * into the first release 2026042000. The first step is 2026042004: 2026042001 is v5.2-r2, which has
 * none of these columns, and builds 2026042001 to 2026042003 of the recording lookup branch already
 * have them, so the step adds only what is missing.
 *
 * @param int $oldversion The version we are upgrading from.
 * @return bool Always true.
 */
function xmldb_googlemeet_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026042004) {
        // Recording lookup (docs/recording-lookup-plan.md §3.4): how and for which session each
        // recording was found, and the columns stages M5 and M8 fill (manual link, placement).
        $table = new xmldb_table('googlemeet_recordings');
        $fields = [
            new xmldb_field('source', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'drivesearch', 'timemodified'),
            new xmldb_field('sessionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'source'),
            new xmldb_field('conferencerecord', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'sessionid'),
            new xmldb_field('recordingstart', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'conferencerecord'),
            new xmldb_field('recordingend', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'recordingstart'),
            new xmldb_field('placement', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, 'main', 'recordingend'),
            new xmldb_field('placementmanual', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'placement'),
            new xmldb_field('timelinked', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'placementmanual'),
        ];
        foreach ($fields as $field) {
            if ($dbman->field_exists($table, $field)) {
                continue;
            }
            $dbman->add_field($table, $field);
            if ($field->getName() === 'sessionid') {
                // The key's index is created with the column, so a re-run never adds it twice.
                $key = new xmldb_key('sessionidfk', XMLDB_KEY_FOREIGN, ['sessionid'], 'googlemeet_events', ['id']);
                $dbman->add_key($table, $key);
            }
        }

        // Per-activity session windows; NULL means the site setting.
        $table = new xmldb_table('googlemeet');
        $fields = [
            new xmldb_field('sessionwindowbefore', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'attendanceenabled'),
            new xmldb_field('sessionwindowafter', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'sessionwindowbefore'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026042004, 'googlemeet');
    }

    return true;
}
