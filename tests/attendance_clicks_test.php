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

use mod_googlemeet\local\attendance\clicks;
use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\room_entry;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Whose clicks on "Join" in Moodle the attendance shows, and for which session.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(clicks::class)]
final class attendance_clicks_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private $course;
    /** @var \stdClass Activity. */
    private $googlemeet;
    /** @var \context_module Context of the activity. */
    private $context;
    /** @var int Now. */
    private $now;

    /**
     * An activity with no session, and a site whose log is written at once.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        // The log store writes after the commit, which never comes inside the transaction of a test.
        $this->preventResetByRollback();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        $this->now = time();
        $this->course = $this->getDataGenerator()->create_course();
        [$this->googlemeet, $this->context] = $this->activity();
        $DB->delete_records('googlemeet_events');
    }

    /**
     * Forget the log manager of the test.
     */
    protected function tearDown(): void {
        get_log_manager(true);
        parent::tearDown();
    }

    /**
     * One more activity of the course.
     *
     * @return array [record, context]
     */
    private function activity(): array {
        global $DB;
        $module = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id,
            'url' => 'https://meet.google.com/abc-defg-hij']);
        return [$DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST), \context_module::instance($module->cmid)];
    }

    /**
     * A session of an hour.
     *
     * @param int $start Seconds from now to its start.
     * @param int|null $activity Activity id, the first one by default.
     * @return \stdClass
     */
    private function session(int $start, ?int $activity = null): \stdClass {
        global $DB;
        $id = $DB->insert_record('googlemeet_events', (object)['googlemeetid' => $activity ?? $this->googlemeet->id,
            'eventdate' => $this->now + $start, 'duration' => HOURSECS, 'timemodified' => $this->now]);
        return $DB->get_record('googlemeet_events', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Click as the button does, then date the line of the log.
     *
     * @param \stdClass $user Who clicks.
     * @param int $at Seconds from now.
     * @param array $fields Fields of the log to change.
     * @param array|null $activity [record, context], the first one by default.
     * @return int Session the click was recorded with.
     */
    private function click(\stdClass $user, int $at, array $fields = [], ?array $activity = null): int {
        global $DB;
        [$googlemeet, $context] = $activity ?? [$this->googlemeet, $this->context];
        $this->setUser($user);
        $sessionid = room_entry::log($googlemeet, get_coursemodule_from_instance('googlemeet', $googlemeet->id), $context);
        $id = $DB->get_field_sql('SELECT MAX(id) FROM {logstore_standard_log} WHERE eventname = ?', [
            '\mod_googlemeet\event\room_entered']);
        $DB->update_record('logstore_standard_log', (object)(['id' => $id, 'timecreated' => $this->now + $at] + $fields));
        return $sessionid;
    }

    /**
     * The first click of each person counts, for the session it was recorded with.
     */
    public function test_the_first_click_of_the_recorded_session(): void {
        $live = $this->session(-10 * MINSECS);
        $next = $this->session(50 * MINSECS);
        $ana = $this->getDataGenerator()->create_user();
        $bia = $this->getDataGenerator()->create_user();

        $this->assertSame((int)$live->id, $this->click($ana, -5 * MINSECS));
        $this->click($ana, -2 * MINSECS);
        // Recorded in the live session at a time the next one is nearer: the record decides.
        $this->assertSame((int)$live->id, $this->click($bia, 45 * MINSECS));

        $this->assertSame(
            [(int)$ana->id => $this->now - 5 * MINSECS, (int)$bia->id => $this->now + 45 * MINSECS],
            clicks::of_session($this->googlemeet, $this->context, $live)
        );
        $this->assertSame([], clicks::of_session($this->googlemeet, $this->context, $next));

        // The button counts half an hour early whatever the window of the activity is.
        $this->googlemeet->sessionwindowbefore = 0;
        $carla = $this->getDataGenerator()->create_user();
        $this->assertSame((int)$live->id, $this->click($carla, -30 * MINSECS));
        $this->assertArrayHasKey((int)$carla->id, clicks::of_session($this->googlemeet, $this->context, $live));
    }

    /**
     * A click recorded with no session belongs to the one whose window holds it, and to none outside every window.
     */
    public function test_a_click_with_no_session(): void {
        $first = $this->session(-6 * HOURSECS);
        $second = $this->session(-3 * HOURSECS);
        $users = [];
        // Forty minutes early, an hour and a half early, and half an hour after the end of the last session.
        $times = ['early' => -6 * HOURSECS - 40 * MINSECS, 'tooearly' => -6 * HOURSECS - 90 * MINSECS,
            'late' => -90 * MINSECS, 'secondearly' => -3 * HOURSECS - 5 * MINSECS];
        foreach ($times as $name => $at) {
            $users[$name] = $this->getDataGenerator()->create_user();
            $this->assertSame(0, $this->click($users[$name], $at));
        }

        $ids = static fn(array $clicks): array => array_keys($clicks);
        $this->assertSame([(int)$users['early']->id], $ids(clicks::of_session($this->googlemeet, $this->context, $first)));
        $this->assertSame(
            [(int)$users['secondearly']->id, (int)$users['late']->id],
            $ids(clicks::of_session($this->googlemeet, $this->context, $second))
        );
    }

    /**
     * A click keeps its session when the timetable is written again and the session comes back under another id.
     */
    public function test_a_click_whose_session_was_written_again(): void {
        global $DB;
        $old = $this->session(20 * MINSECS);
        $next = $this->session(DAYSECS);
        $ana = $this->getDataGenerator()->create_user();
        $this->assertSame((int)$old->id, $this->click($ana, 0));

        // The class moved ten minutes, as an edit of a recurring timetable does it.
        $DB->delete_records('googlemeet_events', ['id' => $old->id]);
        $new = $this->session(30 * MINSECS);
        $this->assertSame([(int)$ana->id => $this->now], clicks::of_session($this->googlemeet, $this->context, $new));
        $this->assertSame([], clicks::of_session($this->googlemeet, $this->context, $next));
    }

    /**
     * A click for the next class is not this one's, though this one's window holds it too.
     */
    public function test_a_click_for_the_next_class(): void {
        // Over for a quarter of an hour; the next one starts in half an hour, later than this one's windows reach.
        $this->googlemeet->sessionwindowbefore = 0;
        $this->googlemeet->sessionwindowafter = 15;
        $over = $this->session(-75 * MINSECS);
        $next = $this->session(30 * MINSECS);
        $ana = $this->getDataGenerator()->create_user();
        $this->assertSame((int)$next->id, $this->click($ana, 0));
        $this->assertSame([], clicks::of_session($this->googlemeet, $this->context, $over));
        $this->assertSame([(int)$ana->id], array_keys(clicks::of_session($this->googlemeet, $this->context, $next)));
    }

    /**
     * A click somebody made logged in as a student is not the student's, nor is one in another activity.
     */
    public function test_clicks_that_are_not_the_students(): void {
        $session = $this->session(-10 * MINSECS);
        $other = $this->activity();
        $this->session(-10 * MINSECS, (int)$other[0]->id);
        $quiet = $this->activity();
        $ana = $this->getDataGenerator()->create_user();
        $bia = $this->getDataGenerator()->create_user();
        $carla = $this->getDataGenerator()->create_user();

        $this->click($ana, -5 * MINSECS, ['realuserid' => get_admin()->id]);
        $this->click($bia, -5 * MINSECS, [], $other);
        $this->click($carla, -5 * MINSECS);
        $this->assertSame([(int)$carla->id], array_keys(clicks::of_session($this->googlemeet, $this->context, $session)));
        // Nor is one in another activity that was recorded with no session: at that time this session's window holds it.
        $dora = $this->getDataGenerator()->create_user();
        $this->assertSame(0, $this->click($dora, -50 * MINSECS, [], $quiet));
        $this->assertSame([(int)$carla->id], array_keys(clicks::of_session($this->googlemeet, $this->context, $session)));
        // Her own click, later than the one made in her name.
        $this->click($ana, -MINSECS);
        $this->assertSame(
            $this->now - MINSECS,
            clicks::of_session($this->googlemeet, $this->context, $session)[(int)$ana->id]
        );
    }

    /**
     * A site with no log to read has no clicks, and nothing breaks.
     */
    public function test_a_site_without_a_log(): void {
        $session = $this->session(-10 * MINSECS);
        $this->click($this->getDataGenerator()->create_user(), -5 * MINSECS);
        $this->assertCount(1, clicks::of_session($this->googlemeet, $this->context, $session));
        set_config('enabled_stores', '', 'tool_log');
        get_log_manager(true);
        $this->assertSame([], clicks::of_session($this->googlemeet, $this->context, $session));
    }

    /**
     * The export has the click of each row, and none for a participant who is nobody yet.
     */
    public function test_the_export(): void {
        $base = ['email' => '', 'meetname' => '', 'timejoined' => 0, 'timeleft' => 0, 'durationseconds' => 0, 'sessions' => 0];
        $rows = clicks::add([
            ['name' => 'Ana', 'kind' => report::ROW_ABSENT, 'userid' => 5] + $base,
            ['name' => 'Bia', 'kind' => report::ROW_ABSENT, 'userid' => 6] + $base,
            ['name' => 'Visitor', 'kind' => report::ROW_UNMATCHED, 'userid' => 0] + $base,
        ], [5 => $this->now, 0 => $this->now]);
        $this->assertSame([$this->now, 0, 0], array_column($rows, 'clicked'));

        $table = report::export_table($rows);
        $column = array_search('clicked', array_keys($table['columns']), true);
        $this->assertSame(
            [userdate($this->now, '%Y-%m-%d %H:%M'), '', ''],
            array_column($table['rows'], $column)
        );
        $this->assertSame(array_fill(0, 3, count($table['columns'])), array_map('count', $table['rows']));

        // With no click to show the column is not there, and the ones after it keep their place.
        $none = report::export_table(clicks::add(array_map(static fn(array $row): array => ['clicked' => 0] + $row, $rows), []));
        $this->assertSame(array_values(array_diff(array_keys($table['columns']), ['clicked'])), array_keys($none['columns']));
        $this->assertSame(0, $none['rows'][0][array_search('sessions', array_keys($none['columns']), true)]);
    }
}
