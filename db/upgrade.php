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
        // How and for which session each recording was found, whether it is a class or another video of
        // the meeting, and when a teacher linked it by hand.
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

    if ($oldversion < 2026042005) {
        // The state the audit of December 2026 found missing: each column records a fact a later decision reads.
        $columns = [
            'googlemeet' => [
                new xmldb_field('timezone', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'sessionwindowafter'),
                new xmldb_field('searchname', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'timezone'),
            ],
            'googlemeet_events' => [
                new xmldb_field('noticesent', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'nextsyncattempt'),
            ],
            'googlemeet_recordings' => [
                new xmldb_field('notesreviewed', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'timelinked'),
                new xmldb_field('timeshared', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'notesreviewed'),
            ],
            'googlemeet_ai_analysis' => [
                new xmldb_field('forcedownload', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'nextretry'),
            ],
        ];
        foreach ($columns as $tablename => $fields) {
            $table = new xmldb_table($tablename);
            foreach ($fields as $field) {
                if (!$dbman->field_exists($table, $field)) {
                    $dbman->add_field($table, $field);
                }
            }
        }
        $table = new xmldb_table('googlemeet_recordings');
        $index = new xmldb_index('recordingid', XMLDB_INDEX_NOTUNIQUE, ['recordingid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Form settings that nothing reads.
        foreach (['multieventdateexpanded', 'roomurlexpanded', 'notificationexpanded'] as $name) {
            unset_config($name, 'googlemeet');
        }

        // Names in force before this version are the ones the sync already searched with.
        $DB->execute('UPDATE {googlemeet} SET searchname = name WHERE searchname IS NULL');

        upgrade_mod_savepoint(true, 2026042005, 'googlemeet');
    }

    if ($oldversion < 2026042006) {
        // The staff summary is for editing teachers too, and core reads a changed archetype only when it adds the
        // capability. A role with a permission of its own for it keeps that; a site that does not have the
        // capability yet gets it from db/access.php after these steps.
        $capability = 'mod/googlemeet:viewstaffattendance';
        if ($DB->record_exists('capabilities', ['name' => $capability])) {
            assign_legacy_capabilities($capability, ['editingteacher' => CAP_ALLOW]);
        }

        upgrade_mod_savepoint(true, 2026042006, 'googlemeet');
    }

    if ($oldversion < 2026042008) {
        // What the room of an activity does by itself: a row per rule somebody chose.
        $table = new xmldb_table('googlemeet_rules');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('googlemeetid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('rule', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL);
        $table->add_field('choice', XMLDB_TYPE_CHAR, '4', null, XMLDB_NOTNULL);
        $table->add_field('status', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'waiting');
        $table->add_field('found', XMLDB_TYPE_CHAR, '8');
        $table->add_field('written', XMLDB_TYPE_CHAR, '8');
        $table->add_field('timechecked', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('googlemeetidfk', XMLDB_KEY_FOREIGN, ['googlemeetid'], 'googlemeet', ['id']);
        $table->add_index('googlemeetid_rule', XMLDB_INDEX_UNIQUE, ['googlemeetid', 'rule']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026042008, 'googlemeet');
    }

    if ($oldversion < 2026042009) {
        // Who can join: the access level of a room has longer values than ON and OFF.
        $table = new xmldb_table('googlemeet_rules');
        $dbman->change_field_precision($table, new xmldb_field('found', XMLDB_TYPE_CHAR, '32', null, null, null, null, 'status'));
        $dbman->change_field_precision($table, new xmldb_field('written', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'found'));

        // The guests the plugin keeps on a Calendar event.
        $table = new xmldb_table('googlemeet_guestlists');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('googlemeetid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('eventid', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('url', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('creatoruserid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('creatoremail', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('status', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'waiting');
        $table->add_field('reason', XMLDB_TYPE_CHAR, '16');
        $table->add_field('invited', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('leftout', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('attempts', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('nextrun', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timechanged', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timesynced', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('eventid', XMLDB_INDEX_UNIQUE, ['eventid']);
        $table->add_index('googlemeetid', XMLDB_INDEX_NOTUNIQUE, ['googlemeetid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('googlemeet_guests');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('listid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('addresshash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
        $table->add_field('status', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('listidfk', XMLDB_KEY_FOREIGN, ['listid'], 'googlemeet_guestlists', ['id']);
        $table->add_key('useridfk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026042009, 'googlemeet');
    }

    if ($oldversion < 2026042011) {
        // The files of a former organiser are not gone because the account of the new one does not see them.
        $table = new xmldb_table('googlemeet');
        $field = new xmldb_field('organisersince', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'searchname');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026042011, 'googlemeet');
    }

    if ($oldversion < 2026042012) {
        // An activity may be for one group; the ones there are stay for everybody.
        $table = new xmldb_table('googlemeet');
        $fields = [
            new xmldb_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'organisersince'),
            new xmldb_field('guestallgroups', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'groupid'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026042012, 'googlemeet');
    }

    if ($oldversion < 2026042013) {
        // The activities made together for the groups of a course; the ones there are belong to no set.
        $table = new xmldb_table('googlemeet');
        $field = new xmldb_field('groupset', XMLDB_TYPE_CHAR, '32', null, null, null, null, 'guestallgroups');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026042013, 'googlemeet');
    }

    if ($oldversion < 2026042019) {
        // Each pass in the room, and who ran the class: what a rule about the time in a class is computed from.
        $table = new xmldb_table('googlemeet_attendance');
        $fields = [
            new xmldb_field('spans', XMLDB_TYPE_TEXT, null, null, null, null, null, 'sessions'),
            new xmldb_field('isstaff', XMLDB_TYPE_INTEGER, '1', null, null, null, null, 'spans'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Google keeps a meeting for 30 days: the sessions it still has are read once more, the oldest first and within
        // a day, a part at each run of the task (every 30 minutes). They stay "read" meanwhile.
        $now = time();
        $ids = $DB->get_fieldset_sql(
            "SELECT s.id
               FROM {googlemeet_attendance_sync} s
               JOIN {googlemeet_events} ge ON ge.id = s.eventid
               JOIN {googlemeet} gm ON gm.id = s.googlemeetid
              WHERE gm.attendanceenabled = 1 AND s.participants > 0 AND ge.eventdate >= :earliest
           ORDER BY ge.eventdate, s.id",
            ['earliest' => $now - 28 * DAYSECS]
        );
        foreach (array_chunk($ids, max(50, (int)ceil(count($ids) / 48))) as $run => $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $DB->execute(
                "UPDATE {googlemeet_attendance_sync}
                    SET attempts = 0, nextattempt = :nextattempt
                  WHERE status = :done AND id $insql",
                ['nextattempt' => $now + $run * 30 * MINSECS, 'done' => 'done'] + $params
            );
        }

        upgrade_mod_savepoint(true, 2026042019, 'googlemeet');
    }

    if ($oldversion < 2026042021) {
        // The Google accounts people proved to be theirs.
        $table = new xmldb_table('googlemeet_account');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('googleid', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('email', XMLDB_TYPE_CHAR, '255');
        $table->add_field('source', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL);
        $table->add_field('issuerid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('linkedloginid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeremoved', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('useridfk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('userid_googleid', XMLDB_INDEX_UNIQUE, ['userid', 'googleid']);
        $table->add_index('googleid', XMLDB_INDEX_NOTUNIQUE, ['googleid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026042021, 'googlemeet');
    }

    return true;
}
