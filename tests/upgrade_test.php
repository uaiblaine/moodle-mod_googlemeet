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
    /** @var string The last step, whose number every upgrade ends with. */
    private const LATEST_STEP = '2026042021';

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
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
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
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042006: the roles made from the editing teacher get the staff attendance, except one that
     * has a permission of its own for it; no other role changes.
     */
    public function test_staff_attendance_step(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $capability = 'mod/googlemeet:viewstaffattendance';
        $system = \context_system::instance();
        $roles = $DB->get_records_menu('role', null, '', 'shortname, id');
        $own = $this->getDataGenerator()->create_role(['shortname' => 'coordinator', 'archetype' => 'editingteacher']);
        assign_capability($capability, CAP_PREVENT, $own, $system, true);
        // The defaults of 2026042005.
        unassign_capability($capability, $roles['editingteacher'], $system);
        $permission = fn(int $roleid) => $DB->get_field(
            'role_capabilities',
            'permission',
            ['roleid' => $roleid, 'capability' => $capability, 'contextid' => $system->id]
        );
        $this->assertFalse($permission((int)$roles['editingteacher']), 'Control: the role does not have it.');

        set_config('version', 2026042005, 'mod_googlemeet');
        $this->assertTrue(xmldb_googlemeet_upgrade(2026042005));

        $this->assertEquals(CAP_ALLOW, $permission((int)$roles['editingteacher']));
        $this->assertEquals(CAP_PREVENT, $permission($own));
        $this->assertFalse($permission((int)$roles['teacher']));
        $this->assertEquals(CAP_ALLOW, $permission((int)$roles['manager']));
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042008 creates the table of the meeting rules as install.xml has it, and runs again without harm.
     */
    public function test_meeting_rules_step(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $installed = $DB->get_columns('googlemeet_rules', false);
        $DB->get_manager()->drop_table(new \xmldb_table('googlemeet_rules'));

        foreach ([1, 2] as $run) {
            set_config('version', 2026042007, 'mod_googlemeet');
            $this->assertTrue(xmldb_googlemeet_upgrade(2026042007));
        }
        $this->assertEquals($installed, $DB->get_columns('googlemeet_rules', false));
        $row = (object)['googlemeetid' => 1, 'rule' => 'notes', 'choice' => 'on'];
        $id = $DB->insert_record('googlemeet_rules', $row);
        $this->assertSame('waiting', $DB->get_field('googlemeet_rules', 'status', ['id' => $id]));
        try {
            $DB->insert_record('googlemeet_rules', $row);
            $this->fail('Two rows of one rule.');
        } catch (\dml_write_exception $e) {
            $this->assertSame(1, $DB->count_records('googlemeet_rules'));
        }
        $DB->delete_records('googlemeet_rules');
    }

    /**
     * Step 2026042009 creates the tables of the meeting guests as install.xml has them, and widens the values of a rule.
     */
    public function test_meeting_guests_step(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $dbman = $DB->get_manager();
        $tables = ['googlemeet_guestlists', 'googlemeet_guests', 'googlemeet_rules'];
        $installed = array_map(static fn(string $table): array => $DB->get_columns($table, false), $tables);
        $indexes = array_map(static fn(string $table): array => $DB->get_indexes($table), $tables);
        $dbman->drop_table(new \xmldb_table('googlemeet_guests'));
        $dbman->drop_table(new \xmldb_table('googlemeet_guestlists'));
        $rules = new \xmldb_table('googlemeet_rules');
        foreach (['found', 'written'] as $name) {
            $dbman->change_field_precision($rules, new \xmldb_field($name, XMLDB_TYPE_CHAR, '8'));
        }
        $kept = ['googlemeetid' => 1, 'rule' => 'notes', 'choice' => 'on', 'found' => 'OFF', 'written' => 'ON'];
        $DB->insert_record('googlemeet_rules', (object)$kept);

        foreach ([1, 2] as $run) {
            set_config('version', 2026042008, 'mod_googlemeet');
            $this->assertTrue(xmldb_googlemeet_upgrade(2026042008));
        }
        foreach ($tables as $i => $table) {
            $this->assertEquals($installed[$i], $DB->get_columns($table, false), $table);
            $columns = static fn(array $all): array => array_column($all, 'columns');
            $this->assertEqualsCanonicalizing($columns($indexes[$i]), $columns($DB->get_indexes($table)), $table);
        }
        $this->assertTrue($DB->record_exists('googlemeet_rules', $kept));
        $DB->delete_records('googlemeet_rules');
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042011 adds the date of the last change of organiser, which no activity there is has had.
     */
    public function test_organiser_date_step(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $installed = $DB->get_columns('googlemeet', false);
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        $DB->get_manager()->drop_field(new \xmldb_table('googlemeet'), new \xmldb_field('organisersince'));

        foreach ([1, 2] as $run) {
            set_config('version', 2026042009, 'mod_googlemeet');
            $this->assertTrue(xmldb_googlemeet_upgrade(2026042009));
        }
        $this->assertEquals($installed, $DB->get_columns('googlemeet', false));
        $this->assertEquals(0, $DB->get_field('googlemeet', 'organisersince', ['id' => $gm->id]));
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042012 adds the group of an activity. The activities there are stay for everybody.
     */
    public function test_group_step(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $installed = $DB->get_columns('googlemeet', false);
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        foreach (['groupid', 'guestallgroups'] as $field) {
            $DB->get_manager()->drop_field(new \xmldb_table('googlemeet'), new \xmldb_field($field));
        }

        foreach ([1, 2] as $run) {
            set_config('version', 2026042011, 'mod_googlemeet');
            $this->assertTrue(xmldb_googlemeet_upgrade(2026042011));
        }
        $this->assertEquals($installed, $DB->get_columns('googlemeet', false));
        $record = $DB->get_record('googlemeet', ['id' => $gm->id], 'groupid, guestallgroups', MUST_EXIST);
        $this->assertEquals([0, 0], [$record->groupid, $record->guestallgroups]);
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042013 adds the key of a set of activities. The ones there are belong to none.
     */
    public function test_group_set_step(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $installed = $DB->get_columns('googlemeet', false);
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        $DB->get_manager()->drop_field(new \xmldb_table('googlemeet'), new \xmldb_field('groupset'));

        foreach ([1, 2] as $run) {
            set_config('version', 2026042012, 'mod_googlemeet');
            $this->assertTrue(xmldb_googlemeet_upgrade(2026042012));
        }
        $this->assertEquals($installed, $DB->get_columns('googlemeet', false));
        $this->assertNull($DB->get_field('googlemeet', 'groupset', ['id' => $gm->id], MUST_EXIST));
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042019: the columns come back as install.xml declares them, empty; and of the sessions already read, those
     * Google may still have are marked to be read once more, the oldest first and a part at each run of the task.
     */
    public function test_attendance_passes_step(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $installed = $DB->get_columns('googlemeet_attendance', false);
        $course = $this->getDataGenerator()->create_course();
        $activities = [];
        foreach (['on' => 1, 'off' => 0] as $key => $enabled) {
            $activities[$key] = (int)$this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id])->id;
            $DB->set_field('googlemeet', 'attendanceenabled', $enabled, ['id' => $activities[$key]]);
        }
        $now = time();
        $session = static function (string $gm, int $start, string $status, int $people) use ($DB, $activities, $now): int {
            $owner = ['googlemeetid' => $activities[$gm]];
            $eventid = (int)$DB->insert_record('googlemeet_events', (object)($owner + ['eventdate' => $start, 'duration' => 3600]));
            $DB->insert_record('googlemeet_attendance_sync', (object)($owner + ['eventid' => $eventid, 'status' => $status,
                'attempts' => 4, 'participants' => $people, 'timemodified' => $now]));
            return $eventid;
        };
        $recent = [];
        for ($i = 1; $i <= 55; $i++) {
            $recent[] = $session('on', $now - 27 * DAYSECS + $i * HOURSECS, 'done', 1);
        }
        $left = [
            $session('on', $now - 29 * DAYSECS, 'done', 1), $session('off', $now - DAYSECS, 'done', 1),
            $session('on', $now - DAYSECS, 'done', 0), $session('on', $now - DAYSECS, 'error', 1),
        ];
        $DB->insert_record('googlemeet_attendance', (object)['googlemeetid' => $activities['on'], 'eventid' => $recent[0],
            'displayname' => 'Before the step', 'matchedby' => '']);
        foreach (['isstaff', 'spans'] as $name) {
            $DB->get_manager()->drop_field(new \xmldb_table('googlemeet_attendance'), new \xmldb_field($name));
        }

        foreach ([1, 2] as $run) {
            set_config('version', 2026042018, 'mod_googlemeet');
            $this->assertTrue(xmldb_googlemeet_upgrade(2026042018));
        }

        $this->assertEquals($installed, $DB->get_columns('googlemeet_attendance', false));
        $row = $DB->get_record('googlemeet_attendance', ['displayname' => 'Before the step'], '*', MUST_EXIST);
        $this->assertSame([null, null], [$row->spans, $row->isstaff]);
        $next = $DB->get_records_menu('googlemeet_attendance_sync', null, '', 'eventid, nextattempt');
        $attempts = $DB->get_records_menu('googlemeet_attendance_sync', null, '', 'eventid, attempts');
        foreach ($recent as $i => $eventid) {
            $this->assertEqualsWithDelta($now + ($i < 50 ? 0 : 30 * MINSECS), $next[$eventid], 60, "Session {$i}");
            $this->assertEquals(0, $attempts[$eventid]);
        }
        foreach ($left as $i => $eventid) {
            $this->assertEquals([0, 4], [$next[$eventid], $attempts[$eventid]], "Left alone {$i}");
        }
        $this->assertSame(55, $DB->count_records('googlemeet_attendance_sync', ['status' => 'done', 'attempts' => 0]));
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042021 creates the table of the Google accounts as install.xml has it, and runs again over it.
     */
    public function test_google_accounts_step(): void {
        global $CFG, $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $installed = $DB->get_columns('googlemeet_account', false);
        $indexes = static fn(): array => array_map(static fn(array $index): array =>
            [$index['unique'], $index['columns']], array_values($DB->get_indexes('googlemeet_account')));
        $before = $indexes();
        $this->assertCount(3, $before);
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('googlemeet_account');
        $dbman->drop_table($table);
        try {
            foreach ([1, 2] as $run) {
                set_config('version', 2026042019, 'mod_googlemeet');
                $this->assertTrue(xmldb_googlemeet_upgrade(2026042019));
            }
            $this->assertEquals($installed, $DB->get_columns('googlemeet_account', false));
            $this->assertEqualsCanonicalizing($before, $indexes());
        } finally {
            // The next tests need the table as it was, whatever the step did.
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
            $dbman->install_one_table_from_xmldb_file($CFG->dirroot . '/mod/googlemeet/db/install.xml', 'googlemeet_account');
        }
        $this->assertSame(self::LATEST_STEP, (string)get_config('mod_googlemeet', 'version'));
    }

    /**
     * Step 2026042006 on a site older than the capability leaves it to db/access.php.
     */
    public function test_staff_attendance_step_before_the_capability(): void {
        global $DB;
        $this->load_upgrade_lib();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $capability = 'mod/googlemeet:viewstaffattendance';
        $DB->delete_records('role_capabilities', ['capability' => $capability]);
        $DB->delete_records('capabilities', ['name' => $capability]);
        \cache::make('core', 'capabilities')->purge();

        set_config('version', 2026042005, 'mod_googlemeet');
        $this->assertTrue(xmldb_googlemeet_upgrade(2026042005));
        $this->assertFalse($DB->record_exists('role_capabilities', ['capability' => $capability]));

        // Control: core then adds it with its defaults.
        update_capabilities('mod_googlemeet');
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $this->assertTrue($DB->record_exists('role_capabilities', ['capability' => $capability, 'roleid' => $roleid]));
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
