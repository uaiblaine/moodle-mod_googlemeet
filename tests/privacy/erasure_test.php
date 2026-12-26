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

namespace mod_googlemeet\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\external_location;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\recordings;
use mod_googlemeet\tests\attendance_source_double;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/attendance_source_double.php');

/**
 * An erasure is final: neither a new read of the session nor a sync brings back what was erased; and
 * everything declared is exported, found and removed.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
#[CoversClass(\mod_googlemeet\local\attendance\privacy::class)]
#[CoversClass(service::class)]
final class erasure_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass Activity record. */
    private $googlemeet;
    /** @var \context_module */
    private $context;
    /** @var \stdClass */
    private $ana;
    /** @var \stdClass */
    private $luis;
    /** @var int Session start. */
    private $start;
    /** @var int Session id. */
    private $eventid;

    /**
     * An activity with attendance on, two students and one past session both attended.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('attendanceenabled', 1, 'googlemeet');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->ana = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ana', 'lastname' => 'Costa']);
        $this->luis = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Luis', 'lastname' => 'Prado']);
        $gm = $gen->create_module('googlemeet', ['course' => $this->course->id]);
        $DB->update_record('googlemeet', (object)['id' => $gm->id, 'attendanceenabled' => 1,
            'url' => 'https://meet.google.com/abc-defg-hij']);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id]);
        $this->context = \context_module::instance($gm->cmid);
        $this->start = time() - DAYSECS;
        $this->eventid = (int)$DB->insert_record('googlemeet_events', (object)['googlemeetid' => $gm->id,
            'eventdate' => $this->start, 'duration' => HOURSECS, 'timemodified' => time()]);
        $this->read();
    }

    /**
     * Ask for a read of the session, as a teacher does, and run it.
     *
     * @return string Resulting status.
     */
    private function read(): string {
        global $DB;
        $t = $this->start;
        $source = new attendance_source_double();
        $source->conferences = [['name' => 'c', 'start' => $t, 'end' => $t + 3600]];
        $source->participants['c'] = [
            ['type' => 'signedin', 'displayname' => 'Ana Costa', 'googleuserid' => 'users/1', 'email' => 'a@example.com',
                'sessions' => [[$t, $t + 600]]],
            ['type' => 'signedin', 'displayname' => 'Luis Prado', 'googleuserid' => 'users/2', 'email' => '',
                'sessions' => [[$t, $t + 1200]]],
            ['type' => 'anonymous', 'displayname' => 'Guest', 'googleuserid' => '', 'email' => '',
                'sessions' => [[$t, $t + 60]]],
        ];
        service::request_refetch((int)$this->googlemeet->id, $this->eventid);
        $sync = $DB->get_record_sql('SELECT s.*, ge.eventdate, ge.duration FROM {googlemeet_attendance_sync} s
            JOIN {googlemeet_events} ge ON ge.id = s.eventid WHERE s.eventid = ?', [$this->eventid], MUST_EXIST);
        return service::process($this->googlemeet, $sync, $source, time());
    }

    /**
     * Users matched in the session.
     *
     * @return int[]
     */
    private function matched(): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select(
            'googlemeet_attendance',
            'userid',
            'eventid = ? AND userid > 0 ORDER BY userid',
            [$this->eventid]
        ));
    }

    /**
     * Everything stored about the session's participants, as one text.
     *
     * @return string
     */
    private function stored(): string {
        global $DB;
        return json_encode($DB->get_records('googlemeet_attendance', ['eventid' => $this->eventid]));
    }

    /**
     * Both per-user deletions.
     *
     * @return array[]
     */
    public static function deletion_provider(): array {
        return ['one user' => [false], 'a list of users' => [true]];
    }

    /**
     * An erased person is not stored again by a new read, neither matched nor as an unknown
     * participant; the counts follow, and nothing about them is left or listed.
     *
     * @param bool $list Delete through the user list.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deletion_provider')]
    public function test_a_new_read_does_not_bring_back_an_erased_person(bool $list): void {
        global $DB;
        $sync = fn() => $DB->get_record('googlemeet_attendance_sync', ['eventid' => $this->eventid]);
        $this->assertSame([(int)$this->ana->id, (int)$this->luis->id], $this->matched());
        $this->assertEquals([3, 2], [$sync()->participants, $sync()->matched]);

        if ($list) {
            provider::delete_data_for_users(new approved_userlist($this->context, 'mod_googlemeet', [(int)$this->ana->id]));
        } else {
            provider::delete_data_for_user(new approved_contextlist($this->ana, 'mod_googlemeet', [$this->context->id]));
        }
        $this->assertEquals([2, 1], [$sync()->participants, $sync()->matched]);

        $this->assertSame(service::STATUS_DONE, $this->read());
        $this->assertSame([(int)$this->luis->id], $this->matched());
        $this->assertEquals([2, 1], [$sync()->participants, $sync()->matched]);
        foreach (['Ana', 'users\\/1', 'a@example.com'] as $trace) {
            $this->assertStringNotContainsString($trace, $this->stored());
        }
        $this->assertNotContains($this->context->id, provider::get_contexts_for_userid((int)$this->ana->id)->get_contextids());
        $names = array_column(service::get_attendance((int)$this->googlemeet->id, $this->eventid), 'displayname');
        $this->assertEqualsCanonicalizing(['Luis Prado', 'Guest'], $names);

        // Still final after the course is reset and a teacher decides to read the session again.
        \mod_googlemeet\local\recording_cleanup::delete_user_data([(int)$this->googlemeet->id]);
        $this->assertSame([], service::get_attendance((int)$this->googlemeet->id, $this->eventid));
        $this->read();
        $this->assertSame([(int)$this->luis->id], $this->matched());
    }

    /**
     * An emptied session is not read again on its own, and the empty row of an erased person is not one held.
     */
    public function test_an_emptied_session_is_neither_due_nor_held(): void {
        global $DB;
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $held = fn(): int => report::staff_summary($this->googlemeet, time(), (int)get_admin()->id)[0]['held'];
        $this->assertNotEmpty($teacher->id);
        $this->assertSame(1, $held());
        provider::delete_data_for_user(new approved_contextlist($this->ana, 'mod_googlemeet', [$this->context->id]));
        $this->assertSame(1, $held(), 'The session still holds the attendance of others.');

        provider::delete_data_for_all_users_in_context($this->context);
        $this->assertTrue($DB->record_exists('googlemeet_attendance', ['eventid' => $this->eventid]));
        $this->assertSame(0, $held());
        $this->assertSame([], service::get_due(time() + DAYSECS));
        $this->assertSame(0, service::queue_due_sessions(time()));
    }

    /**
     * Run something while somebody else holds the lock of the activity's attendance.
     *
     * @param callable $action The action.
     * @return mixed What it returns.
     */
    private function while_locked(callable $action) {
        global $CFG;
        require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/impatient_file_lock_factory.php');
        $CFG->lock_factory = \mod_googlemeet\tests\impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_attendance')
            ->get_lock('activity_' . $this->googlemeet->id, 0);
        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    /**
     * The three deletions.
     *
     * @return array[]
     */
    public static function erasure_provider(): array {
        return ['one user' => ['user'], 'a list of users' => ['list'], 'everybody' => ['context']];
    }

    /**
     * An erasure that cannot have the attendance of an activity still deletes everything else, there and in the
     * other activities, and then fails, so that nobody takes it for done; asked again, it ends.
     *
     * @param string $how user, list or context.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('erasure_provider')]
    public function test_an_erasure_stopped_by_the_lock_does_the_rest_and_fails(string $how): void {
        global $DB;
        $other = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $anaid = (int)$this->ana->id;
        foreach ([$this->googlemeet->id, $other->id] as $gmid) {
            $DB->insert_record('googlemeet_recording_subs', (object)['googlemeetid' => $gmid, 'userid' => $anaid,
                'timecreated' => time()]);
        }
        $recording = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $this->googlemeet->id, 'transcripttext' => 'Ana: hello']);
        $DB->insert_record('googlemeet_recording_progress', (object)['recordingid' => $recording->id, 'userid' => $anaid,
            'watchedseconds' => 60, 'timecreated' => time(), 'timemodified' => time()]);
        $contexts = [$this->context->id, \context_module::instance($other->cmid)->id];
        $erase = fn() => match ($how) {
            'user' => provider::delete_data_for_user(new approved_contextlist($this->ana, 'mod_googlemeet', $contexts)),
            'list' => provider::delete_data_for_users(new approved_userlist($this->context, 'mod_googlemeet', [$anaid])),
            'context' => provider::delete_data_for_all_users_in_context($this->context),
        };

        try {
            $this->while_locked($erase);
            $this->fail('The erasure was reported as done.');
        } catch (\moodle_exception $e) {
            $this->assertSame('attendance_busy', $e->errorcode);
        }
        $this->assertContains($anaid, $this->matched());
        $subs = ['userid' => $anaid] + ($how === 'user' ? [] : ['googlemeetid' => $this->googlemeet->id]);
        $this->assertSame(0, $DB->count_records('googlemeet_recording_subs', $subs));
        $this->assertSame(0, $DB->count_records('googlemeet_recording_progress', ['userid' => $anaid]));
        if ($how === 'context') {
            $this->assertNull($DB->get_field('googlemeet_recordings', 'transcripttext', ['id' => $recording->id]));
        }

        $erase();
        $this->assertNotContains($anaid, $this->matched());
    }

    /**
     * A course reset that cannot have the attendance deletes the rest, moves the dates and says what is left.
     */
    public function test_a_reset_stopped_by_the_lock_says_so(): void {
        global $DB;
        $DB->insert_record('googlemeet_recording_subs', (object)['googlemeetid' => $this->googlemeet->id,
            'userid' => $this->ana->id, 'timecreated' => time()]);
        $reset = fn(int $shift): array => array_column(googlemeet_reset_userdata((object)['courseid' => $this->course->id,
            'reset_googlemeet_userdata' => 1, 'timeshift' => $shift]), 'error', 'item');
        $userdata = get_string('reset_userdata', 'googlemeet');

        $status = $this->while_locked(fn() => $reset(-DAYSECS));
        $this->assertSame(get_string('attendance_busy', 'googlemeet'), $status[$userdata]);
        $this->assertFalse($status[get_string('date')]);
        $this->assertEquals(
            $this->start - DAYSECS,
            $DB->get_field('googlemeet_events', 'eventdate', ['id' => $this->eventid])
        );
        $this->assertSame(0, $DB->count_records('googlemeet_recording_subs', ['googlemeetid' => $this->googlemeet->id]));
        $this->assertNotSame([], $this->matched());

        $this->assertFalse($reset(0)[$userdata]);
        $this->assertSame([], $this->matched());
    }

    /**
     * Every column of the attendance the metadata declares reaches the export.
     */
    public function test_every_declared_attendance_column_is_exported(): void {
        $collection = new collection('mod_googlemeet');
        \mod_googlemeet\local\attendance\privacy::add_metadata($collection);
        $declared = array_keys($collection->get_collection()[0]->get_privacy_fields());
        // The user is the subject of the export; the session is exported by its date and the display name as meetname.
        $expected = array_diff($declared, ['userid', 'eventid', 'displayname']);
        array_push($expected, 'session', 'meetname');

        provider::export_user_data(new approved_contextlist($this->ana, 'mod_googlemeet', [$this->context->id]));
        $data = writer::with_context($this->context)->get_data([get_string('privacy:attendance', 'googlemeet')]);
        $this->assertCount(1, $data->sessions);
        $this->assertEqualsCanonicalizing($expected, array_keys($data->sessions[0]));
        $this->assertSame('users/1', $data->sessions[0]['googleuserid']);
        $this->assertSame(get_string('attendance_type_signedin', 'googlemeet'), $data->sessions[0]['participanttype']);
        $this->assertSame(get_string('attendance_matchedby_name', 'googlemeet'), $data->sessions[0]['matchedby']);
        $pass = array_map([\core_privacy\local\request\transform::class, 'datetime'], [$this->start, $this->start + 600]);
        $this->assertSame([$pass], $data->sessions[0]['spans']);
        $this->assertSame(get_string('no'), $data->sessions[0]['isstaff']);
    }

    /**
     * A sync does not import again the notes and transcript of an activity whose data was erased; an
     * activity nobody erased (the control) receives its notes. A permanently deleted recording takes the mark too: its
     * file can be linked by hand again.
     */
    public function test_a_sync_does_not_import_erased_texts_again(): void {
        global $DB;
        $plugingen = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $other = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $ids = [];
        foreach (['erased' => $this->googlemeet->id, 'kept' => $other->id] as $key => $gmid) {
            $ids[$key] = (int)$plugingen->create_recording(['googlemeetid' => $gmid, 'recordingid' => 'file-' . $key,
                'transcripttext' => 'Ana: hello'])->id;
        }
        $purged = (int)$plugingen->create_recording(['googlemeetid' => $this->googlemeet->id, 'recordingid' => 'gone'])->id;
        $DB->update_record('googlemeet_recordings', (object)['id' => $purged, 'deleted' => 1, 'trashreason' => 'purged',
            'transcriptfileid' => null, 'notesdocid' => null]);

        provider::delete_data_for_all_users_in_context($this->context);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $ids['erased']]);
        $this->assertNull($row->transcripttext);
        $this->assertNull($row->notestext);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $purged]);
        $this->assertSame([provider::TEXT_ERASED, provider::TEXT_ERASED], [$row->transcriptfileid, $row->notesdocid]);
        $this->assertSame([1, 'purged'], [(int)$row->deleted, $row->trashreason]);

        $file = fn(string $id): \stdClass => (object)['recordingId' => $id, 'name' => 'Class', 'createdTime' => time(),
            'duration' => '1:00', 'webViewLink' => 'https://drive.google.com/file/d/x/view',
            'notestext' => '<p>Ana spoke</p>', 'notesdocid' => 'doc'];
        recordings::sync_recordings($this->googlemeet->id, [$file('file-erased')]);
        recordings::sync_recordings($other->id, [$file('file-kept')]);
        $this->assertNull($DB->get_field('googlemeet_recordings', 'notestext', ['id' => $ids['erased']]));
        $this->assertSame('<p>Ana spoke</p>', $DB->get_field('googlemeet_recordings', 'notestext', ['id' => $ids['kept']]));

        // Nor does taking it out of the trash.
        $DB->update_record('googlemeet_recordings', (object)['id' => $ids['erased'], 'deleted' => 1, 'trashreason' => 'sync']);
        recordings::sync_recordings($this->googlemeet->id, [$file('file-erased')]);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $ids['erased']]);
        $this->assertEquals(0, $row->deleted);
        $this->assertNull($row->notestext);
    }

    /**
     * Somebody whose only trace is a preference about a recording is found, by person and by activity,
     * and both kinds of deletion remove it.
     */
    public function test_recording_preferences_are_found_and_erased(): void {
        $jumper = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $reader = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $plugingen = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $recording = $plugingen->create_recording(['googlemeetid' => $this->googlemeet->id]);
        $jump = provider::LASTJUMP_PREFIX . $recording->id;
        $points = provider::KEYPOINTS_PREFIX . $recording->id;
        set_user_preference($jump, 75, $jumper);
        set_user_preference($points, '0a0b0c0d:101', $reader);
        // Control: a preference about another recording id finds nothing here.
        $nobody = $this->getDataGenerator()->create_user();
        set_user_preference(provider::LASTJUMP_PREFIX . ($recording->id + 1000), 5, $nobody);

        foreach ([$jumper, $reader] as $user) {
            $this->assertEquals([$this->context->id], provider::get_contexts_for_userid((int)$user->id)->get_contextids());
        }
        $this->assertSame([], provider::get_contexts_for_userid((int)$nobody->id)->get_contextids());
        $list = new userlist($this->context, 'mod_googlemeet');
        provider::get_users_in_context($list);
        $found = array_map('intval', $list->get_userids());
        $this->assertContains((int)$jumper->id, $found);
        $this->assertContains((int)$reader->id, $found);
        $this->assertNotContains((int)$nobody->id, $found);

        provider::delete_data_for_user(new approved_contextlist($jumper, 'mod_googlemeet', [$this->context->id]));
        $this->assertNull(get_user_preferences($jump, null, (int)$jumper->id));
        $this->assertNotNull(get_user_preferences($points, null, (int)$reader->id));
        provider::delete_data_for_all_users_in_context($this->context);
        $this->assertNull(get_user_preferences($points, null, (int)$reader->id));
    }

    /**
     * Core's own deletion of a user's context removes the site-wide preferences of the plugin, so the
     * provider names no user context for them.
     */
    public function test_core_erases_the_site_wide_preferences(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        set_user_preference(provider::RECORDINGSVIEW_PREFERENCE, 'cards', $user);
        set_user_preference(scope::PREF_GRANTED, time(), $user);
        $this->assertSame(2, $DB->count_records_select(
            'user_preferences',
            'userid = ? AND ' . $DB->sql_like('name', '?'),
            [$user->id, 'mod%googlemeet%']
        ));
        $context = \context_user::instance($user->id);
        \core_user\privacy\provider::delete_data_for_user(new approved_contextlist($user, 'core_user', [$context->id]));
        $this->assertSame(0, $DB->count_records('user_preferences', ['userid' => $user->id]));
    }

    /**
     * Uninstalling removes every preference of the plugin and no other.
     */
    public function test_uninstall_removes_the_preferences(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/googlemeet/db/uninstall.php');
        $user = $this->getDataGenerator()->create_user();
        $names = [provider::RECORDINGSVIEW_PREFERENCE, scope::PREF_GRANTED, provider::LASTJUMP_PREFIX . '7',
            provider::KEYPOINTS_PREFIX . '7'];
        foreach (array_merge($names, ['modXgooglemeetXother', 'mod_forum_x']) as $name) {
            set_user_preference($name, '1', $user);
        }
        $this->assertTrue(xmldb_googlemeet_uninstall());
        $left = $DB->get_fieldset_select('user_preferences', 'name', 'userid = ?', [$user->id]);
        $this->assertEqualsCanonicalizing(['modXgooglemeetXother', 'mod_forum_x'], $left);
    }

    /**
     * What leaves for Google is declared: the link sharing of recordings, and their title and duration.
     */
    public function test_metadata_declares_what_leaves_for_google(): void {
        $fields = [];
        foreach (provider::get_metadata(new collection('mod_googlemeet'))->get_collection() as $item) {
            if ($item instanceof external_location) {
                $fields[$item->get_name()] = $item->get_privacy_fields();
            }
        }
        $this->assertEqualsCanonicalizing(['duration', 'title', 'transcript', 'video'], array_keys($fields['google_gemini']));
        $this->assertArrayHasKey('linksharing', $fields['google_drive']);
        foreach (array_merge(...array_values(array_map('array_values', $fields))) as $string) {
            $this->assertTrue(get_string_manager()->string_exists($string, 'mod_googlemeet'), $string);
        }
    }
}
