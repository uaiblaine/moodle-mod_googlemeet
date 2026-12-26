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

use mod_googlemeet\local\activity_state;
use mod_googlemeet\local\calendar_sync;
use mod_googlemeet\local\group_activities;
use mod_googlemeet\local\group_changes;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\materials;
use mod_googlemeet\local\schedule;
use mod_googlemeet\task\calendar_update_event;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/group_activity.php');
require_once(__DIR__ . '/fixtures/group_series.php');
require_once(__DIR__ . '/fixtures/impatient_file_lock_factory.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');

/**
 * One change of an activity given to the activities of other groups: who may, what it does, and all it leaves alone.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(group_changes::class)]
#[CoversClass(activity_state::class)]
#[CoversClass(schedule::class)]
#[CoversClass(materials::class)]
final class group_changes_test extends \advanced_testcase {
    use group_activity;
    use group_series;
    use offline_issuer;

    /**
     * The series of the group Morning, and the ones of Evening and Saturday made from it. An editing teacher is logged in.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->configure_offline_issuer();
        $this->build_group_series();
        $this->setUser($this->people['editing']);
        group_activities::add($this->googlemeet, $this->rows(['evening', 'saturday']));
        $this->googlemeet = $this->stored();
        $this->reschedule('morning');
    }

    /**
     * The activity of a group as it is stored now.
     *
     * @param string $group Key of a group.
     * @return activity_state
     */
    private function state(string $group): activity_state {
        $record = $this->of_group($group);
        $cmid = (int)get_coursemodule_from_instance('googlemeet', $record->id, $this->course->id, false, MUST_EXIST)->id;
        return activity_state::read([$cmid => $record])[$cmid];
    }

    /**
     * Save the schedule of an activity as its form would, with other values.
     *
     * @param string $group Key of a group.
     * @param array|null $periods First day => last day, in the place of its exclusion periods; null leaves them.
     * @param array|null $cancelled Day => reason, in the place of its cancelled classes; null leaves them.
     * @param string|null $until Last day.
     * @return void
     */
    private function reschedule(string $group, ?array $periods = null, ?array $cancelled = null, ?string $until = null): void {
        $state = $this->state($group);
        $holidays = $periods === null ? $state->holidays : array_map(fn(string $first, string $last): \stdClass => (object)[
            'name' => "From $first", 'startdate' => $this->day($first), 'enddate' => $this->day($last),
        ], array_keys($periods), $periods);
        $dates = $cancelled === null ? $state->cancelled : array_map(fn(string $day, string $reason): \stdClass => (object)[
            'cancelleddate' => $this->day($day), 'reason' => $reason,
        ], array_keys($cancelled), $cancelled);
        $this->save_schedule($state->record, $holidays, $dates, $until);
    }

    /**
     * What the page shows of a change: the plan of each other activity.
     *
     * @param string $key Change.
     * @return \stdClass[] Key of a group => plan, with what was seen.
     */
    private function plans(string $key): array {
        get_fast_modinfo(0, 0, true);
        $from = $this->state('morning');
        $plans = [];
        foreach (['evening', 'saturday'] as $group) {
            $to = $this->state($group);
            $change = group_changes::all($from, [$to])[$key] ?? null;
            if ($change) {
                $plans[$group] = group_changes::plan($change, $from, $to);
                $plans[$group]->cmid = $to->cmid;
                $plans[$group]->seen = group_changes::seen($change, $from, $to);
            }
        }
        return $plans;
    }

    /**
     * Send the page with some activities ticked.
     *
     * @param string $key Change.
     * @param string[] $groups Keys of groups.
     * @param \stdClass[]|null $plans What was shown, read now by default.
     * @return array[] How it ended => names of activities, without the ways nothing ended in.
     */
    private function give(string $key, array $groups = ['evening', 'saturday'], ?array $plans = null): array {
        $plans = array_intersect_key($plans ?? $this->plans($key), array_flip($groups));
        // A request of its own.
        get_fast_modinfo(0, 0, true);
        return array_filter(group_changes::give($this->stored(), $key, array_column($plans, 'seen', 'cmid')));
    }

    /**
     * The keys of the changes on the page.
     *
     * @return string[]
     */
    private function offered(): array {
        get_fast_modinfo(0, 0, true);
        $states = activity_state::read([$this->cm->id => $this->stored()] + group_changes::targets($this->stored()));
        $from = $states[$this->cm->id];
        unset($states[$this->cm->id]);
        return array_keys(group_changes::offered($from, $states));
    }

    /**
     * Every setting an activity is made with is either given to the others or left out on purpose.
     */
    public function test_every_setting_is_decided(): void {
        $decided = [...array_merge(...array_values(group_changes::COLUMNS)), ...group_changes::NOT_GIVEN, 'intro', 'introformat'];
        $this->assertEqualsCanonicalizing(group_activities::COPIED, $decided);
    }

    /**
     * Only what differs is offered. The class cancelled in the first activity was not copied, and is the only difference.
     */
    public function test_what_is_offered(): void {
        $this->assertSame(['cancelled-20300320'], $this->offered());
        $this->give('cancelled-20300320');
        $this->assertSame([], $this->offered());

        $this->reschedule('morning', ['2030-03-11' => '2030-03-15', '2030-04-01' => '2030-04-02'], null, '2030-04-30');
        $this->reschedule('evening', ['2030-03-11' => '2030-03-15', '2030-04-08' => '2030-04-08']);
        $this->store(['intro' => 'Another text', 'minutesbefore' => 30, 'maxrecordings' => 9, 'autosynchours' => 5]);
        $this->assertSame(['period-20300401-20300402', 'until-', 'intro-', 'reminders-', 'lists-', 'search-',
            'periodout-20300408-20300408'], $this->offered());
        // A period that is over is nobody's business.
        $this->reschedule('morning', ['2030-03-11' => '2030-03-15', '2020-01-01' => '2020-01-10'], null, '2030-04-24');
        $this->assertNotContains('period-20200101-20200110', $this->offered());
        // An activity without a description does not empty the others.
        $this->store(['intro' => ' ']);
        $this->assertNotContains('intro-', $this->offered());
    }

    /**
     * A period without class is added to the ones each activity has, and what happens is what was shown.
     */
    public function test_an_exclusion_period(): void {
        global $DB;
        $this->reschedule('morning', ['2030-03-11' => '2030-03-15', '2030-04-01' => '2030-04-02']);
        $this->reschedule('evening', ['2030-04-10' => '2030-04-10'], ['2030-04-15' => 'Ill']);
        $evening = $this->state('evening');
        $past = $this->add_class((int)$evening->record->id, $this->day('2020-04-01'));
        $untouched = $this->state('saturday');

        $key = 'period-20300401-20300402';
        $plan = $this->plans($key)['evening'];
        $this->assertSame([group_changes::GIVES, false, []], [$plan->state, $plan->replaces, $plan->enters]);
        $this->assertSame($evening->classes['2030-04-01'], $plan->leaves);
        $this->assertSame(['gives' => ['Class · Evening']], $this->give($key, ['evening']));

        $after = $this->state('evening');
        $this->assertSame(['2030-04-01/2030-04-02', '2030-04-10/2030-04-10'], array_keys($after->holidays));
        $this->assertSame('From 2030-04-01', $after->holidays['2030-04-01/2030-04-02']->name);
        $this->assertSame(['Ill'], array_column($after->cancelled, 'reason'));
        $this->assertSame(array_values(array_diff_key($evening->classes, ['2030-04-01' => 1])), array_values($after->classes));
        $this->assertTrue($DB->record_exists('googlemeet_events', ['id' => $past]));
        $this->assertEquals($untouched, $this->state('saturday'));

        // Sent again, or where the days are free already, nothing happens.
        $this->assertSame(['same' => ['Class · Evening']], $this->give($key, ['evening']));
        $this->reschedule('saturday', ['2030-03-30' => '2030-04-01', '2030-04-02' => '2030-04-05']);
        $this->assertSame(group_changes::SAME, $this->plans($key)['saturday']->state);
        $this->reschedule('saturday', ['2030-03-30' => '2030-04-01']);
        $this->assertSame(group_changes::GIVES, $this->plans($key)['saturday']->state);
    }

    /**
     * A period only other activities have is taken out of them, and its classes come back.
     */
    public function test_a_period_is_taken_out(): void {
        $this->reschedule('morning', []);
        $key = 'periodout-20300311-20300315';
        $plans = $this->plans($key);
        $this->assertSame([[group_changes::GIVES, true], [group_changes::GIVES, true]], array_map(
            static fn(\stdClass $plan): array => [$plan->state, $plan->replaces],
            array_values($plans)
        ));
        $this->assertCount(2, $plans['evening']->enters);
        $this->assertSame([], $plans['evening']->leaves);
        $this->assertSame(['gives' => ['Class · Evening']], $this->give($key, ['evening']));
        $this->assertSame([], $this->state('evening')->holidays);
        $this->assertSame($plans['evening']->enters, array_merge(
            $this->state('evening')->classes['2030-03-11'],
            $this->state('evening')->classes['2030-03-13']
        ));
        // Taken out by somebody else meanwhile, or put back in the first activity.
        $this->assertSame(['same' => ['Class · Evening']], $this->give($key, ['evening'], $plans));
        $this->reschedule('morning', ['2030-03-11' => '2030-03-15']);
        $this->assertSame(['stale' => ['Class · Saturday']], $this->give($key, ['saturday'], $plans));
        $this->assertCount(1, $this->state('saturday')->holidays);
    }

    /**
     * A period is told by its days, whatever each activity calls it.
     */
    public function test_a_period_with_two_names(): void {
        global $DB;
        $this->reschedule('morning', []);
        $DB->set_field('googlemeet_holidays', 'name', '', ['googlemeetid' => $this->of_group('evening')->id]);
        $key = 'periodout-20300311-20300315';
        // As the page reads it: one change, made from all the others.
        $states = ['evening' => $this->state('evening'), 'saturday' => $this->state('saturday')];
        $names = array_map(static fn(activity_state $state): array => array_column($state->holidays, 'name'), $states);
        $this->assertSame(['evening' => [''], 'saturday' => ['Break']], $names);
        $from = $this->state('morning');
        $change = group_changes::offered($from, $states)[$key];
        $seen = [];
        foreach ($states as $state) {
            $seen[$state->cmid] = group_changes::seen($change, $from, $state);
        }
        $this->assertSame(
            ['gives' => ['Class · Evening', 'Class · Saturday']],
            array_filter(group_changes::give($this->stored(), $key, $seen))
        );
    }

    /**
     * Nothing enters what is past, not even when a period that has begun is taken out.
     */
    public function test_a_period_that_has_begun(): void {
        global $DB;
        $today = local\schedule_zone::day(time(), 'America/Sao_Paulo');
        $day = static fn(int $days): string => local\schedule_zone::add_days($today, $days);
        $this->store(['days' => json_encode(array_fill_keys(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], '1')),
            'eventdate' => $this->day($day(-10))]);
        $this->reschedule('morning', [], [], $day(10));
        $evening = $this->of_group('evening');
        $DB->update_record('googlemeet', (object)['id' => $evening->id, 'days' => $this->stored()->days,
            'eventdate' => $this->day($day(-10)), 'eventenddate' => $this->day($day(10))]);
        $this->reschedule('evening', [$day(-5) => $day(5)]);
        $before = $this->state('evening');
        $past = $DB->count_records_select('googlemeet_events', 'googlemeetid = ? AND eventdate <= ?', [$evening->id, time()]);
        $this->assertGreaterThan(0, $past);

        $key = 'periodout-' . str_replace('-', '', $day(-5)) . '-' . str_replace('-', '', $day(5));
        $plan = $this->plans($key)['evening'];
        $this->assertGreaterThanOrEqual(5, count($plan->enters));
        $this->assertSame(['gives' => ['Class · Evening']], $this->give($key, ['evening']));
        $after = $this->state('evening');
        $starts = static fn(activity_state $state): array => array_merge(...array_values($state->classes));
        $this->assertSame($plan->enters, array_values(array_diff($starts($after), $starts($before))));
        $this->assertSame($past, $DB->count_records_select(
            'googlemeet_events',
            'googlemeetid = ? AND eventdate <= ?',
            [$evening->id, time()]
        ));
        // Each class that entered has its place in the Moodle calendar.
        $this->assertSame(
            $DB->count_records('googlemeet_events', ['googlemeetid' => $evening->id]),
            $DB->count_records('event', ['modulename' => 'googlemeet', 'instance' => $evening->id])
        );
    }

    /**
     * Cancelling one class moves no other: after a course reset they may stand on other days than the settings say.
     */
    public function test_classes_on_other_days(): void {
        global $DB;
        foreach (['morning', 'evening'] as $group) {
            $id = $this->of_group($group)->id;
            $DB->execute('UPDATE {googlemeet_events} SET eventdate = eventdate + ? WHERE googlemeetid = ?', [DAYSECS, $id]);
        }
        $this->store(['timemodified' => 1]);
        $of = ['googlemeetid' => $this->googlemeet->id];
        $DB->set_field('googlemeet_cancelled', 'cancelleddate', $this->day('2030-03-21'), $of);
        $before = $this->state('evening');
        $this->assertArrayHasKey('2030-03-21', $before->classes);
        $plan = $this->plans('cancelled-20300321')['evening'];
        $this->assertSame([[], [], $before->classes['2030-03-21']], [$plan->enters, $plan->leaves, $plan->cancels]);
        $this->assertSame(['gives' => ['Class · Evening']], $this->give('cancelled-20300321', ['evening']));
        $this->assertSame($before->classes, $this->state('evening')->classes);
        $this->assertSame(['2030-03-21'], array_keys($this->state('evening')->cancelled));
        // Another change of the schedule says that they move.
        $this->store(['eventenddate' => $this->day('2030-05-02')]);
        $this->assertNotSame([], $this->plans('until-')['evening']->leaves);
    }

    /**
     * The last day of the series: classes enter or leave at its end, unless the series could not be saved like that.
     */
    public function test_the_last_day(): void {
        $this->reschedule('morning', null, null, '2030-05-02');
        $before = $this->state('evening');
        $plan = $this->plans('until-')['evening'];
        $this->assertSame([group_changes::GIVES, true, []], [$plan->state, $plan->replaces, $plan->leaves]);
        $this->assertCount(2, $plan->enters);
        $this->give('until-', ['evening']);
        $after = $this->state('evening');
        $this->assertSame('2030-05-02', $after->until());
        $this->assertSame($plan->enters, array_merge(...array_values(array_diff_key($after->classes, $before->classes))));
        $this->assertSame(['2030-03-11/2030-03-15'], array_keys($after->holidays));

        $this->reschedule('morning', null, null, '2030-04-10');
        $plan = $this->plans('until-')['evening'];
        $this->assertCount(6, $plan->leaves);
        // Before the first class of the other one.
        $this->store(['eventdate' => $this->day('2030-02-04')]);
        $this->reschedule('morning', null, null, '2030-03-01');
        $plan = $this->plans('until-')['evening'];
        $this->assertSame([group_changes::REFUSED, get_string('invalideventenddate', 'googlemeet')], [$plan->state, $plan->why]);
        $this->assertSame(['stale' => ['Class · Evening']], $this->give('until-', ['evening']));
        $this->assertSame('2030-05-02', $this->state('evening')->until());
    }

    /**
     * A class is cancelled only where there is one on that day, and keeps the reason it had.
     */
    public function test_a_cancelled_class(): void {
        global $DB;
        $this->reschedule('morning', null, ['2030-03-20' => 'Strike', '2030-03-27' => '']);
        $this->reschedule('evening', null, ['2030-03-20' => 'Ill']);
        $plans = $this->plans('cancelled-20300320');
        $this->assertSame([group_changes::SAME, group_changes::GIVES], array_column($plans, 'state'));
        $this->assertFalse($plans['saturday']->replaces);
        $this->give('cancelled-20300320');
        $this->assertSame('Ill', $this->state('evening')->cancelled['2030-03-20']->reason);
        $this->assertSame('Strike', $this->state('saturday')->cancelled['2030-03-20']->reason);
        // The class stays in the schedule, marked.
        $this->assertArrayHasKey('2030-03-20', $this->state('saturday')->classes);
        // The Moodle calendar has the other classes only.
        $saturday = ['modulename' => 'googlemeet', 'instance' => $this->of_group('saturday')->id];
        $this->assertSame(count($this->state('saturday')->classes) - 1, $DB->count_records('event', $saturday));

        $this->reschedule('evening', ['2030-03-27' => '2030-03-27']);
        $plan = $this->plans('cancelled-20300327')['evening'];
        $this->assertSame([group_changes::REFUSED, 'noclass'], [$plan->state, $plan->why]);
    }

    /**
     * The description goes with its files, in the place of the one that was there.
     */
    public function test_the_description(): void {
        $evening = $this->state('evening');
        $this->assertSame(group_changes::SAME, $this->plans('intro-')['evening']->state);
        $file = ['contextid' => $this->context->id, 'component' => 'mod_googlemeet', 'filearea' => 'intro', 'itemid' => 0,
            'filepath' => '/new/', 'filename' => 'map.txt'];
        get_file_storage()->create_file_from_string($file, 'map');
        // The same text with another file is another description.
        $this->assertSame([group_changes::GIVES, true], [$this->plans('intro-')['evening']->state,
            $this->plans('intro-')['evening']->replaces]);
        $this->store(['intro' => '<p>New <img src="@@PLUGINFILE@@/new/map.txt" alt=""></p>']);
        $own = ['contextid' => \context_module::instance($evening->cmid)->id, 'filename' => 'own.txt'] + $file;
        get_file_storage()->create_file_from_string($own, 'own');
        $this->give('intro-', ['evening']);
        $after = $this->state('evening');
        $this->assertSame($this->state('morning')->description(), $after->description());
        $this->assertSame(['/board.txt', '/spare.txt', '/new/map.txt'], array_keys($after->images));
        $this->assertSame($evening->files, $after->files);
        $this->assertEquals($evening->classes, $after->classes);
        $this->assertNotSame($after->description(), $this->state('saturday')->description());
        // One that has none loses nothing.
        global $DB;
        $DB->set_field('googlemeet', 'intro', '', ['id' => $this->of_group('saturday')->id]);
        $this->assertFalse($this->plans('intro-')['saturday']->replaces);
    }

    /**
     * Files for students are told by their name, and the other files of an activity stay.
     */
    public function test_a_file(): void {
        $write = function (string $group, string $name, string $content): void {
            $at = ['contextid' => \context_module::instance($this->state($group)->cmid)->id, 'component' => 'mod_googlemeet',
                'filearea' => 'attachment', 'itemid' => 0, 'filepath' => '/', 'filename' => $name];
            get_file_storage()->create_file_from_string($at, $content);
        };
        $write('morning', 'plan.txt', 'new');
        $write('evening', 'plan.txt', 'old');
        $write('evening', 'own.txt', 'own');
        $key = 'file-' . sha1('plan.txt');
        $plans = $this->plans($key);
        $this->assertSame([true, false], array_column($plans, 'replaces'));
        $this->assertSame(['gives' => ['Class · Evening', 'Class · Saturday']], $this->give($key));
        $this->assertSame(sha1('new'), $this->state('evening')->files['plan.txt']);
        $this->assertSame(sha1('new'), $this->state('saturday')->files['plan.txt']);
        $this->assertSame(['own.txt', 'plan.txt', 'reading.txt'], array_keys($this->state('evening')->files));
        $this->assertSame(['same' => ['Class · Evening', 'Class · Saturday']], $this->give($key));

        // One the first activity does not have goes, and only that one.
        $out = 'fileout-' . sha1('own.txt');
        $this->assertContains($out, $this->offered());
        $this->assertTrue($this->plans($out)['evening']->replaces);
        $this->give($out, ['evening']);
        $this->assertSame(['plan.txt', 'reading.txt'], array_keys($this->state('evening')->files));
        $this->assertSame(['plan.txt', 'reading.txt'], array_keys($this->state('morning')->files));
    }

    /**
     * Settings go together, one without a value of its own included, and nothing else of the activity changes.
     */
    public function test_settings(): void {
        global $DB;
        $evening = $this->of_group('evening');
        $DB->update_record('googlemeet', (object)['id' => $evening->id, 'creatoruserid' => $this->people['otherteacher']->id,
            'creatoremail' => 'otherteacher@example.com', 'eventid' => 'b3RoZXI', 'recordingfilter' => 'Evening',
            'url' => 'https://meet.google.com/eve-ning-abc', 'searchname' => 'Mine', 'lastsync' => 5, 'timemodified' => 5]);
        $before = (array)$this->of_group('evening');
        $this->store(['notify' => 0, 'minutesbefore' => 30, 'autosynchours' => 9, 'sessionwindowbefore' => null,
            'completionrecordings' => 7, 'attendanceenabled' => 0, 'name' => 'Class · Morning 2']);
        $this->assertTrue($this->plans('search-')['evening']->replaces);
        $this->give('search-', ['evening']);
        $this->give('reminders-', ['evening']);
        $after = (array)$this->of_group('evening');
        $this->assertGreaterThan(5, $after['timemodified']);
        unset($after['timemodified'], $before['timemodified']);
        $this->assertSame(null, $after['sessionwindowbefore']);
        $given = ['notify' => 0, 'minutesbefore' => 30, 'autosynchours' => 9, 'sessionwindowbefore' => null];
        $this->assertEquals($given + $before, $after);
    }

    /**
     * Who sees all groups and edits both activities; asked again when it is sent, and only of what was sent.
     */
    public function test_who_may(): void {
        global $DB;
        $key = 'cancelled-20300320';
        $plans = $this->plans($key);
        $cancelled = fn(): array => [count($this->state('evening')->cancelled), count($this->state('saturday')->cancelled)];
        $refused = function (string $code, string $who) use ($key, $plans, $cancelled): void {
            $this->setUser($this->people[$who]);
            try {
                $this->give($key, ['evening', 'saturday'], $plans);
                $this->fail('It was accepted.');
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode);
            }
            $this->assertSame([0, 0], $cancelled());
        };
        $this->assertTrue(group_changes::may_give($this->context));
        foreach (['teacher', 'student'] as $who) {
            $refused('nopermissions', $who);
            $this->assertFalse(group_changes::may_give($this->context));
        }
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        foreach (['moodle/course:manageactivities', 'moodle/site:accessallgroups'] as $capability) {
            // Not in this activity.
            assign_capability($capability, CAP_PROHIBIT, $roleid, $this->context->id, true);
            $refused('nopermissions', 'editing');
            unassign_capability($capability, $roleid, $this->context->id);
            // Not in the other one: it is no error, and it is not even named.
            assign_capability($capability, CAP_PROHIBIT, $roleid, \context_module::instance($plans['evening']->cmid)->id, true);
            get_fast_modinfo(0, 0, true);
            $this->assertSame([$plans['saturday']->cmid], array_keys(group_changes::targets($this->stored())));
            $this->assertSame([], $this->give($key, ['evening'], $plans));
            $this->assertSame([0, 0], $cancelled());
            unassign_capability($capability, $roleid, \context_module::instance($plans['evening']->cmid)->id);
        }

        // Of another set, being deleted, and this one itself.
        $evening = $this->of_group('evening');
        $away = [
            ['googlemeet', 'groupset', $evening->id, local\group_set::new_key(), $evening->groupset],
            ['course_modules', 'deletioninprogress', $plans['evening']->cmid, 1, 0],
        ];
        foreach ($away as [$table, $field, $id, $value, $back]) {
            $DB->set_field($table, $field, $value, ['id' => $id]);
            $this->assertSame([], $this->give($key, ['evening'], $plans));
            $this->assertCount(0, activity_state::read([$plans['evening']->cmid => $evening])[$plans['evening']->cmid]->cancelled);
            $DB->set_field($table, $field, $back, ['id' => $id]);
        }
        $this->assertNotContains((int)$this->cm->id, array_keys(group_changes::targets($this->stored())));
        $this->assertSame(['gives' => ['Class · Evening']], $this->give($key, ['evening'], $plans));
        $this->assertSame([1, 0], $cancelled());
    }

    /**
     * An activity whose group is not in the course gets nothing, and one single date has no series to change.
     */
    public function test_activities_that_cannot(): void {
        global $DB;
        $this->reschedule('morning', ['2030-04-01' => '2030-04-02'], null, '2030-05-02');
        $DB->set_field('googlemeet', 'addmultiply', 0, ['id' => $this->of_group('evening')->id]);
        foreach (['period-20300401-20300402', 'until-'] as $key) {
            $plan = $this->plans($key)['evening'];
            $this->assertSame([group_changes::REFUSED, 'single'], [$plan->state, $plan->why]);
            $this->assertSame(['stale' => ['Class · Evening']], $this->give($key, ['evening']));
        }
        $this->assertSame(group_changes::SAME, $this->plans('reminders-')['evening']->state);

        // One day only is changed by cancelling it, as any other.
        $DB->set_field('googlemeet', 'addmultiply', 1, ['id' => $this->of_group('evening')->id]);
        $saturday = $this->of_group('saturday');
        $cmid = $this->plans('until-')['saturday']->cmid;
        groups_delete_group($this->groups['saturday']);
        get_fast_modinfo(0, 0, true);
        $states = activity_state::read([$this->cm->id => $this->stored()] + group_changes::targets($this->stored()));
        $this->assertTrue($states[$cmid]->isclosed);
        $change = group_changes::all($states[$this->cm->id], [])['until-'];
        $plan = group_changes::plan($change, $states[$this->cm->id], $states[$cmid]);
        $this->assertSame([group_changes::REFUSED, 'closed'], [$plan->state, $plan->why]);
        $seen = group_changes::seen($change, $states[$this->cm->id], $states[$cmid]);
        $this->assertSame(['stale' => ['Class · Saturday']], array_filter(
            group_changes::give($this->stored(), 'until-', [$cmid => $seen])
        ));
        $this->assertEquals($saturday, $DB->get_record('googlemeet', ['id' => $saturday->id]));
    }

    /**
     * What somebody saved after the page was read is not overwritten, in the other activity or in this one.
     */
    public function test_a_page_that_is_old(): void {
        global $DB;
        $this->reschedule('morning', ['2030-04-01' => '2030-04-02'], null, '2030-05-02');
        $key = 'period-20300401-20300402';
        $evening = (int)$this->of_group('evening')->id;
        // Each of these decides what the page says of the activity.
        $changes = ['days' => json_encode(['Tue' => 1]), 'starthour' => 7, 'intro' => 'Mine', 'minutesbefore' => 55,
            'eventenddate' => $this->day('2030-04-25'), 'period' => 2];
        foreach ($changes as $column => $value) {
            $plans = $this->plans($key);
            $before = $DB->get_field('googlemeet', $column, ['id' => $evening]);
            $DB->set_field('googlemeet', $column, $value, ['id' => $evening]);
            $this->assertSame(['stale' => ['Class · Evening']], $this->give($key, ['evening'], $plans), $column);
            $DB->set_field('googlemeet', $column, $before, ['id' => $evening]);
        }
        foreach ([[['2030-04-10' => '2030-04-10'], null], [null, ['2030-03-20' => '']]] as [$periods, $cancelled]) {
            $plans = $this->plans($key);
            $this->reschedule('evening', $periods, $cancelled);
            $this->assertSame(['stale' => ['Class · Evening']], $this->give($key, ['evening'], $plans));
        }
        $this->assertArrayNotHasKey('2030-04-01/2030-04-02', $this->state('evening')->holidays);

        // The first activity has another last day, another text or no such period by now.
        $plans = $this->plans('until-');
        $this->reschedule('morning', null, null, '2030-05-03');
        $this->assertSame(['stale' => ['Class · Evening']], $this->give('until-', ['evening'], $plans));
        $this->store(['intro' => 'One']);
        $plans = $this->plans('intro-');
        $this->store(['intro' => 'Two']);
        $this->assertSame(['stale' => ['Class · Evening']], $this->give('intro-', ['evening'], $plans));
        $plans = $this->plans($key);
        $this->reschedule('morning', []);
        $this->assertSame(['stale' => ['Class · Evening']], $this->give($key, ['evening'], $plans));
        $this->assertSame(['stale' => ['Class · Evening']], $this->give('nothing-', ['evening'], $plans));
        // A control: read again, it is given.
        $this->assertSame(['gives' => ['Class · Evening']], $this->give('intro-', ['evening']));
    }

    /**
     * One activity that is being saved, or that fails halfway, is left as it was, and the others get the change.
     */
    public function test_one_that_fails(): void {
        global $CFG, $DB;
        $factory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = tests\impatient_file_lock_factory::class;
        $locks = \core\lock\lock_config::get_lock_factory('mod_googlemeet');
        $key = 'cancelled-20300320';
        $lock = $locks->get_lock('groupset_' . $this->course->id, 0);
        try {
            $this->give($key);
            $this->fail('Two people changed the same activities.');
        } catch (\moodle_exception $e) {
            $this->assertSame('groupset_change_busy', $e->errorcode);
        }
        $lock->release();
        $lock = $locks->get_lock('schedule_' . $this->of_group('evening')->id, 0);
        $this->assertSame(['gives' => ['Class · Saturday'], 'failed' => ['Class · Evening']], $this->give($key));
        $lock->release();
        $this->assertSame(['gives' => ['Class · Evening'], 'same' => ['Class · Saturday']], $this->give($key));
        $CFG->lock_factory = $factory;

        $at = ['contextid' => $this->context->id, 'component' => 'mod_googlemeet', 'filearea' => 'attachment', 'itemid' => 0,
            'filepath' => '/', 'filename' => 'reading.txt'];
        get_file_storage()->get_file(...array_values($at))->delete();
        get_file_storage()->create_file_from_string($at, 'second edition');
        $before = $this->state('evening');
        $evening = \context_module::instance($before->cmid)->id;
        $this->redirectHook(\core_files\hook\after_file_created::class, static function ($hook) use ($evening): void {
            if ((int)$hook->storedfile->get_contextid() === $evening) {
                throw new \moodle_exception('error');
            }
        });
        $this->assertSame(
            ['gives' => ['Class · Saturday'], 'failed' => ['Class · Evening']],
            $this->give('file-' . sha1('reading.txt'))
        );
        $this->assertDebuggingCalled();
        $this->assertFalse($DB->is_transaction_started());
        $this->assertSame($before->fingerprint(), $this->state('evening')->fingerprint());
        $file = get_file_storage()->get_file($evening, ...array_slice(array_values($at), 1));
        $this->assertSame('reading.txt', $file->get_content());

        $transaction = $DB->start_delegated_transaction();
        try {
            $this->give('file-' . sha1('reading.txt'));
            $this->fail('A transaction was accepted.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('transaction', $e->getMessage());
        }
        $transaction->allow_commit();
    }

    /**
     * Google hears of a schedule in the account of the organiser of each activity, and of nothing else.
     */
    public function test_what_google_hears(): void {
        global $DB;
        $queued = static fn(): array => array_map(
            static fn($task): array => (array)$task->get_custom_data(),
            array_values(\core\task\manager::get_adhoc_tasks(calendar_update_event::class))
        );
        $evening = $this->of_group('evening');
        $DB->update_record('googlemeet', (object)['id' => $evening->id, 'creatoruserid' => $this->people['otherteacher']->id,
            'creatoremail' => 'otherteacher@example.com', 'eventid' => 'b3RoZXI']);
        $this->store(['minutesbefore' => 30, 'intro' => 'Another text']);
        $this->give('reminders-');
        $this->give('intro-');
        $this->assertSame([], $queued());
        // Saturday has no room, so there is nobody to tell.
        $this->give('cancelled-20300320');
        $editor = (int)$this->people['editing']->id;
        $this->assertEquals([['googlemeetid' => (int)$evening->id, 'editorid' => $editor]], $queued());
        $this->assertSame('b3RoZXI', $this->of_group('evening')->eventid);
        $this->assertStringContainsString('EXDATE', json_encode(calendar_sync::current_body($this->of_group('evening'))));
    }

    /**
     * Whoever follows the changes of an activity hears of this one, after it is stored.
     */
    public function test_it_is_logged(): void {
        $sink = $this->redirectEvents();
        $this->give('cancelled-20300320', ['evening']);
        $this->give('cancelled-20300320', ['evening']);
        $events = array_filter($sink->get_events(), static fn($event): bool => $event instanceof \core\event\course_module_updated);
        $this->assertSame([$this->state('evening')->cmid], array_values(array_map(
            static fn($event): int => (int)$event->objectid,
            $events
        )));
    }
}
