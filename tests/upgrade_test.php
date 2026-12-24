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

use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * The upgrade steps of db/upgrade.php.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('xmldb_googlemeet_upgrade')]
final class upgrade_test extends \advanced_testcase {
    /** @var string[] Columns step 2026042004 adds to googlemeet_recordings. */
    private const RECORDING_FIELDS = ['source', 'sessionid', 'conferencerecord', 'recordingstart', 'recordingend',
        'placement', 'placementmanual', 'timelinked'];

    /**
     * Load the upgrade library and this plugin's upgrade function.
     *
     * @return void
     */
    private function load_upgrade_lib(): void {
        global $CFG;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/googlemeet/db/upgrade.php');
    }

    /**
     * Step 2026042004 on a site with recordings: the columns come back with their defaults on the
     * existing rows, the session key is restored, and the savepoint is recorded.
     */
    public function test_recording_lookup_step_on_a_site_with_rows(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        $recording = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $gm->id,
            'recordingid' => 'drive-before-upgrade',
        ]);

        // The schema of 2026042000.
        $dbman = $DB->get_manager();
        $recordings = new \xmldb_table('googlemeet_recordings');
        $dbman->drop_key(
            $recordings,
            new \xmldb_key('sessionidfk', XMLDB_KEY_FOREIGN, ['sessionid'], 'googlemeet_events', ['id'])
        );
        foreach (self::RECORDING_FIELDS as $name) {
            $dbman->drop_field($recordings, new \xmldb_field($name));
        }
        $activities = new \xmldb_table('googlemeet');
        foreach (['sessionwindowbefore', 'sessionwindowafter'] as $name) {
            $dbman->drop_field($activities, new \xmldb_field($name));
        }
        $this->assertFalse($dbman->field_exists($recordings, 'source'), 'Control: the column is gone.');
        set_config('version', 2026042000, 'mod_googlemeet');

        $this->assertTrue(xmldb_googlemeet_upgrade(2026042000));

        foreach (self::RECORDING_FIELDS as $name) {
            $this->assertTrue($dbman->field_exists($recordings, $name), $name);
        }
        $this->assertTrue($dbman->field_exists($activities, 'sessionwindowbefore'));
        $this->assertTrue($dbman->field_exists($activities, 'sessionwindowafter'));
        $this->assertTrue($dbman->index_exists($recordings, new \xmldb_index('sessionid', XMLDB_INDEX_NOTUNIQUE, ['sessionid'])));
        $row = $DB->get_record('googlemeet_recordings', ['id' => $recording->id], '*', MUST_EXIST);
        $this->assertSame('drivesearch', $row->source);
        $this->assertNull($row->sessionid);
        $this->assertNull($row->conferencerecord);
        $this->assertSame(0, (int)$row->recordingstart);
        $this->assertSame(0, (int)$row->recordingend);
        $this->assertSame('main', $row->placement);
        $this->assertSame(0, (int)$row->placementmanual);
        $this->assertSame(0, (int)$row->timelinked);
        $this->assertNull($DB->get_field('googlemeet', 'sessionwindowbefore', ['id' => $gm->id]));
        $this->assertSame('2026042005', (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042005: the columns come back with their defaults, the name in force becomes the name the
     * sync may search with, and the Drive id gets its index.
     */
    public function test_audit_step_on_a_site_with_rows(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id, 'name' => 'Before the step']);
        $recording = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $gm->id,
            'recordingid' => 'drive-before-upgrade',
        ]);

        $dbman = $DB->get_manager();
        $added = ['googlemeet' => ['timezone', 'searchname'], 'googlemeet_events' => ['noticesent'],
            'googlemeet_recordings' => ['notesreviewed', 'timeshared'], 'googlemeet_ai_analysis' => ['forcedownload']];
        foreach ($added as $table => $names) {
            foreach ($names as $name) {
                $dbman->drop_field(new \xmldb_table($table), new \xmldb_field($name));
            }
        }
        $recordings = new \xmldb_table('googlemeet_recordings');
        $index = new \xmldb_index('recordingid', XMLDB_INDEX_NOTUNIQUE, ['recordingid']);
        $dbman->drop_index($recordings, $index);
        $this->assertFalse($dbman->field_exists($recordings, 'timeshared'), 'Control: the column is gone.');
        set_config('version', 2026042004, 'mod_googlemeet');
        set_config('roomurlexpanded', 1, 'googlemeet');
        set_config('minutesbefore', 25, 'googlemeet');

        $this->assertTrue(xmldb_googlemeet_upgrade(2026042004));

        foreach ($added as $table => $names) {
            foreach ($names as $name) {
                $this->assertTrue($dbman->field_exists($table, $name), $table . '.' . $name);
            }
        }
        $this->assertTrue($dbman->index_exists($recordings, $index));
        $row = $DB->get_record('googlemeet_recordings', ['id' => $recording->id], '*', MUST_EXIST);
        $this->assertSame(0, (int)$row->notesreviewed);
        $this->assertSame(0, (int)$row->timeshared);
        $activity = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->assertSame('Before the step', $activity->searchname);
        $this->assertNull($activity->timezone);
        $this->assertFalse(get_config('googlemeet', 'roomurlexpanded'));
        $this->assertSame('25', (string)get_config('googlemeet', 'minutesbefore'), 'Control: a setting in use stays.');
        $this->assertSame('2026042005', (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * No upgrade step records a version above version.php's: the next upgrade of a stack running
     * such a tree would record it and then read version.php as a downgrade.
     */
    public function test_no_savepoint_is_ahead_of_version_php(): void {
        global $CFG;
        $pattern = '/upgrade_mod_savepoint\(\s*true,\s*(\d{10}),/';
        // Control: the pattern reads a savepoint written the way the steps write it.
        $this->assertSame(1, preg_match($pattern, "upgrade_mod_savepoint(true, 2026042004, 'googlemeet');"));

        $source = file_get_contents($CFG->dirroot . '/mod/googlemeet/db/upgrade.php');
        $this->assertGreaterThan(0, preg_match_all($pattern, $source, $matches));
        $versiondisk = (int)\core_plugin_manager::instance()->get_plugin_info('mod_googlemeet')->versiondisk;
        foreach (array_map('intval', $matches[1]) as $savepoint) {
            $this->assertLessThanOrEqual($versiondisk, $savepoint);
        }
    }
}
