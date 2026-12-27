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

use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');

/**
 * An edit of the schedule rewrites what is still to come and keeps the sessions that already took place.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(schedule::class)]
final class schedule_history_test extends \advanced_testcase {
    /** @var \stdClass Course that started long before the sessions. */
    private \stdClass $course;

    /**
     * An administrator and a course in UTC, so that "today" is the same day for the tests and the plugin.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('UTC', 'UTC');
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course(['startdate' => time() - 400 * DAYSECS]);
    }

    /**
     * Midnight UTC of a day relative to today.
     *
     * @param int $days Days from today.
     * @return int
     */
    private static function day(int $days): int {
        return (intdiv(time(), DAYSECS) + $days) * DAYSECS;
    }

    /**
     * An activity with a class every day from three weeks ago to two weeks from now, at 00:00 to 00:01 UTC.
     *
     * Two weeks, so that an edit to every second week drops a class on any weekday: one week from now can be
     * a week with classes from end to end.
     *
     * @param array $changes Settings that replace the defaults.
     * @return int Activity id.
     */
    private function create_series(array $changes = []): int {
        $every = array_fill_keys(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], 1);
        $record = $changes + [
            'course' => $this->course->id, 'eventdate' => self::day(-21), 'eventenddate' => self::day(14),
            'starthour' => 0, 'startminute' => 0, 'endhour' => 0, 'endminute' => 1,
            'addmultiply' => 1, 'days' => $every, 'period' => 1,
        ];
        if (!$record['addmultiply']) {
            unset($record['days']);
        }
        return (int)$this->getDataGenerator()->create_module('googlemeet', $record)->id;
    }

    /**
     * Save the activity as the form does, with some settings changed.
     *
     * @param int $id Activity id.
     * @param array $changes Settings that change; addmultiply and days are absent when the box is not ticked.
     * @return void
     */
    private function save(int $id, array $changes): void {
        global $DB;
        $data = $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
        $data->instance = $id;
        $data->coursemodule = get_coursemodule_from_instance('googlemeet', $id)->id;
        $data->days = json_decode((string)$data->days, true);
        if (!$data->addmultiply) {
            unset($data->addmultiply, $data->days);
        }
        foreach ($changes as $field => $value) {
            $data->$field = $value;
        }
        googlemeet_update_instance($data);
    }

    /**
     * Sessions of an activity in order, with the fields an edit must not touch on past ones.
     *
     * @param int $id Activity id.
     * @param bool $past Sessions already over, or the others.
     * @return array Session id => [start, length, autosynced, attempts].
     */
    private static function sessions(int $id, bool $past): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records('googlemeet_events', ['googlemeetid' => $id], 'eventdate, id') as $row) {
            if (((int)$row->eventdate + (int)$row->duration <= time()) === $past) {
                $out[(int)$row->id] = [(int)$row->eventdate, (int)$row->duration, (int)$row->autosynced, (int)$row->syncattempts];
            }
        }
        return $out;
    }

    /**
     * Edits of a running series that change its time, its length or its days.
     *
     * @return array
     */
    public static function edit_provider(): array {
        return [
            'start time' => [['starthour' => 23, 'startminute' => 58, 'endhour' => 23, 'endminute' => 59]],
            'length' => [['endhour' => 23, 'endminute' => 59]],
            'weekday' => [['days' => [gmdate('D', self::day(3)) => 1]]],
            'every second week' => [['period' => 2]],
        ];
    }

    /**
     * Past sessions keep their ids, state and recordings whatever the edit; the ones to come follow it.
     *
     * @param array $changes Settings changed by the teacher.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('edit_provider')]
    public function test_an_edit_keeps_past_sessions_and_rewrites_the_next_ones(array $changes): void {
        global $DB;
        $id = $this->create_series();
        $DB->set_field_select('googlemeet_events', 'autosynced', 1234, 'googlemeetid = ? AND eventdate < ?', [$id, self::day(0)]);
        $past = self::sessions($id, true);
        $next = self::sessions($id, false);
        $this->assertGreaterThanOrEqual(21, count($past));
        $this->assertNotEmpty($next);
        $lesson = array_key_first($past);
        $recording = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')
            ->create_recording(['googlemeetid' => $id, 'sessionid' => $lesson]);

        $this->save($id, $changes);

        $yesterday = array_filter($past, static fn(array $row): bool => $row[0] < self::day(0));
        $this->assertSame($yesterday, array_intersect_key(self::sessions($id, true), $yesterday));
        $this->assertSame([], array_diff_key(self::sessions($id, true), $past), 'No session is invented in the past.');
        $this->assertSame($lesson, (int)$DB->get_field('googlemeet_recordings', 'sessionid', ['id' => $recording->id]));
        // The force was on: the sessions to come did change.
        $this->assertNotEquals(array_column($next, 1, 0), array_column(self::sessions($id, false), 1, 0));
    }

    /**
     * A session created already over is closed for auto-sync and attendance; one to come is open.
     */
    public function test_sessions_created_in_the_past_are_closed(): void {
        global $DB;
        set_config('attendanceenabled', 1, 'googlemeet');
        $id = $this->create_series(['attendanceenabled' => 1]);

        foreach (self::sessions($id, true) as [, , $autosynced]) {
            $this->assertGreaterThan(0, $autosynced);
        }
        $this->assertSame([0], array_values(array_unique(array_column(self::sessions($id, false), 2))));
        attendance\service::queue_due_sessions(time());
        $this->assertSame([], attendance\service::get_due(time()));

        // Control: the same session never closed is read.
        $DB->delete_records('googlemeet_attendance_sync', ['googlemeetid' => $id]);
        $this->assertGreaterThan(0, attendance\service::queue_due_sessions(time()));
        $this->assertNotEmpty(attendance\service::get_due(time()));
    }

    /**
     * An earlier start date adds the earlier classes, closed; a period no longer excluded gets its past classes back.
     */
    public function test_the_past_grows_only_where_the_teacher_opens_it(): void {
        $id = $this->create_series([
            'holiday_repeats' => 1, 'holidayname' => ['Break'],
            'holidaystartdate' => [self::day(-10)], 'holidayenddate' => [self::day(-8)],
        ]);
        $past = self::sessions($id, true);
        $this->assertNotContains(self::day(-9), array_column($past, 0));

        $this->save($id, ['eventdate' => self::day(-23), 'starthour' => 0, 'endhour' => 0]);

        $new = array_diff_key(self::sessions($id, true), $past);
        $this->assertSame(
            [self::day(-23), self::day(-22), self::day(-10), self::day(-9), self::day(-8)],
            array_column($new, 0)
        );
        $this->assertNotContains(0, array_column($new, 2), 'They are closed.');
    }

    /**
     * Correcting the date of a single past class moves that same session, with everything it holds.
     */
    public function test_a_single_past_date_moves_with_its_session(): void {
        global $DB;
        $id = $this->create_series(['addmultiply' => 0, 'eventdate' => self::day(-5)]);
        $before = self::sessions($id, true);
        $this->assertCount(1, $before);
        $DB->set_field('googlemeet_events', 'autosynced', 99, ['id' => array_key_first($before)]);

        $this->save($id, ['eventdate' => self::day(-6)]);

        $this->assertSame([array_key_first($before) => [self::day(-6), 60, 99, 0]], self::sessions($id, true));
        $mirrors = $DB->get_fieldset('event', 'timestart', ['modulename' => 'googlemeet', 'instance' => $id]);
        $this->assertEquals([self::day(-6)], $mirrors);
    }

    /**
     * A single class moved to the future leaves its session behind only when that session holds a recording.
     */
    public function test_a_single_class_reused_for_the_next_one(): void {
        global $DB;
        $single = ['addmultiply' => 0, 'eventdate' => self::day(-5)];
        $empty = $this->create_series($single);
        $emptysession = array_key_first(self::sessions($empty, true));
        $this->save($empty, ['eventdate' => self::day(4)]);
        $this->assertSame([], self::sessions($empty, true));
        $this->assertSame([$emptysession => [self::day(4), 60, 0, 0]], self::sessions($empty, false));

        $held = $this->create_series($single);
        $heldsession = array_key_first(self::sessions($held, true));
        $recording = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')
            ->create_recording(['googlemeetid' => $held, 'sessionid' => $heldsession]);
        $this->save($held, ['eventdate' => self::day(4)]);
        $this->assertSame([$heldsession], array_keys(self::sessions($held, true)));
        $this->assertSame([self::day(4)], array_column(self::sessions($held, false), 0));
        $this->assertSame($heldsession, (int)$DB->get_field('googlemeet_recordings', 'sessionid', ['id' => $recording->id]));
    }

    /**
     * A single class to come moved to another time gets its reminders again; moved into the past it is closed, as is a
     * series that a course reset moves back before it took place.
     */
    public function test_a_class_to_come_moved_elsewhere(): void {
        global $DB;
        $id = $this->create_series(['addmultiply' => 0, 'eventdate' => self::day(5)]);
        $session = array_key_first(self::sessions($id, false));
        $DB->insert_record('googlemeet_notify_done', (object)['eventid' => $session, 'userid' => 2]);

        $this->save($id, ['name' => 'Another name']);
        $this->assertSame(1, $DB->count_records('googlemeet_notify_done'), 'Control: the time did not change.');
        $this->save($id, ['eventdate' => self::day(6)]);
        $this->assertSame([$session => [self::day(6), 60, 0, 0]], self::sessions($id, false));
        $this->assertSame(0, $DB->count_records('googlemeet_notify_done'));

        $this->save($id, ['eventdate' => self::day(-2)]);
        $this->assertGreaterThan(0, self::sessions($id, true)[$session][2]);

        $reset = $this->create_series(['addmultiply' => 0, 'eventdate' => self::day(5)]);
        schedule::shift_dates([$reset], -7 * DAYSECS, time());
        $this->assertSame([self::day(-2)], array_column(self::sessions($reset, true), 0));
        $this->assertNotContains(0, array_column(self::sessions($reset, true), 2));
    }

    /**
     * No recording points at a session that does not exist, neither after its session is dropped nor from before.
     */
    public function test_no_recording_keeps_a_dropped_session(): void {
        global $DB;
        $id = $this->create_series();
        $other = $this->create_series();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $dropped = array_key_last(self::sessions($id, false));
        $kept = array_key_first(self::sessions($id, true));
        $recordings = [];
        foreach (['dropped' => $dropped, 'dangling' => 987654321, 'kept' => $kept] as $name => $session) {
            $recordings[$name] = $generator->create_recording(['googlemeetid' => $id, 'sessionid' => $session])->id;
        }
        $foreign = $generator->create_recording(['googlemeetid' => $other, 'sessionid' => 987654321])->id;

        $this->save($id, ['eventenddate' => self::day(2)]);

        $this->assertFalse($DB->record_exists('googlemeet_events', ['id' => $dropped]));
        $sessionof = static fn(int $recid) => $DB->get_field('googlemeet_recordings', 'sessionid', ['id' => $recid]);
        $this->assertNull($sessionof($recordings['dropped']));
        $this->assertNull($sessionof($recordings['dangling']));
        $this->assertEquals($kept, $sessionof($recordings['kept']));
        $this->assertEquals(987654321, $sessionof($foreign), 'Another activity is left alone.');
    }
}
