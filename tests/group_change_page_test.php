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
use mod_googlemeet\local\group_activities;
use mod_googlemeet\local\group_changes;
use mod_googlemeet\local\view_page;
use mod_googlemeet\output\group_change;
use mod_googlemeet\output\group_panel;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/group_activity.php');
require_once(__DIR__ . '/fixtures/group_series.php');
require_once(__DIR__ . '/fixtures/impatient_file_lock_factory.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');
require_once(__DIR__ . '/fixtures/page_request.php');

/**
 * The page that applies a change to the activities of other groups: what it says, and what it takes when it is sent.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(group_change::class)]
#[CoversClass(group_panel::class)]
#[CoversClass(view_page::class)]
final class group_change_page_test extends \advanced_testcase {
    use group_activity;
    use group_series;
    use offline_issuer;
    use page_request;

    /**
     * The series of the group Morning, and the ones of Evening and Saturday made from it. An editing teacher is logged in, who
     * lives where the series is taught.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->configure_offline_issuer();
        $this->build_group_series();
        $DB->set_field('user', 'timezone', 'America/Sao_Paulo', ['id' => $this->people['editing']->id]);
        $this->setUser($this->people['editing']->id);
        group_activities::add($this->googlemeet, $this->rows(['evening', 'saturday']));
        $this->googlemeet = $this->stored();
        $this->reschedule($this->googlemeet, ['2030-03-11' => '2030-03-15']);
    }

    /**
     * Give a series other exclusion periods.
     *
     * @param \stdClass $record Activity record.
     * @param string[] $periods First day => last day.
     * @param string|null $until Last day.
     * @return void
     */
    private function reschedule(\stdClass $record, array $periods, ?string $until = null): void {
        $cmid = (int)get_coursemodule_from_instance('googlemeet', $record->id)->id;
        $state = activity_state::read([$cmid => $record])[$cmid];
        $this->save_schedule($state->record, array_map(fn(string $first, string $last): \stdClass => (object)[
            'name' => $first === $last ? '' : 'A & B <i>', 'startdate' => $this->day($first), 'enddate' => $this->day($last),
        ], array_keys($periods), $periods), $state->cancelled, $until);
    }

    /**
     * The second step for a change.
     *
     * @param string $key Change.
     * @return array|null Context of the template, with the rows by group.
     */
    private function step(string $key): ?array {
        get_fast_modinfo(0, 0, true);
        $context = group_change::change_context($this->stored(), $this->context, $key);
        if ($context) {
            $context['rows'] = array_column($context['rows'], null, 'group');
        }
        return $context;
    }

    /**
     * Send the second step.
     *
     * @param array $post What is posted over what the page posts for both groups.
     * @param string $method Method of the request.
     * @return string Error code; under PHPUnit a redirect is one.
     */
    private function send(array $post, string $method = 'POST'): string {
        $key = 'cancelled-20300320';
        $rows = $this->step($key)['rows'] ?? [];
        $_POST = array_filter($post + ['send' => 1, 'sesskey' => sesskey(), 'seen' => array_column($rows, 'seen', 'cmid'),
            'apply' => array_fill_keys(array_column($rows, 'cmid'), 1)], static fn($value): bool => $value !== null);
        $before = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = $method;
        try {
            view_page::handle_group_change_action($this->stored(), $this->context, $key);
            return '';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        } finally {
            $_POST = [];
            $_SERVER['REQUEST_METHOD'] = $before;
        }
    }

    /**
     * How many classes each of the other groups has cancelled.
     *
     * @return int[]
     */
    private function cancelled(): array {
        global $DB;
        return array_map(
            fn(string $group): int => $DB->count_records('googlemeet_cancelled', ['googlemeetid' => $this->of_group($group)->id]),
            ['evening', 'saturday']
        );
    }

    /**
     * The first step names each change once, with what the first activity has apart from what only the others have.
     */
    public function test_the_changes(): void {
        global $OUTPUT;
        $this->reschedule($this->stored(), ['2030-03-11' => '2030-03-15', '2030-04-01' => '2030-04-02'], '2030-04-30');
        $this->reschedule($this->of_group('evening'), ['2030-03-11' => '2030-03-15', '2030-04-08' => '2030-04-08']);
        $this->store(['maxrecordings' => 9, 'sessionwindowbefore' => null, 'intro' => 'Text']);
        get_fast_modinfo(0, 0, true);
        $list = group_change::list_context($this->stored(), $this->context);
        $this->assertSame([
            'No classes: A & B <i>, Mon. 1 Apr. 2030 to Tue. 2 Apr. 2030',
            'Cancelled class: Wed. 20 Mar. 2030 (Ill)',
            'Repeat until: Tue. 30 Apr. 2030',
            'Description',
            'Lists on the page. Upcoming sessions shown: 5; Recordings per page: 9; Recordings order: Oldest first',
            'Search for recordings. Auto-sync hours after session end: 3; Session window: minutes before the start: site value; '
                . 'Session window: minutes after the end: 25',
        ], array_column($list['here'], 'label'));
        $this->assertSame(
            [['Take out the exclusion period: Mon. 8 Apr. 2030', 'Activities that would change: 1']],
            array_map(static fn(array $row): array => [$row['label'], $row['count']], $list['elsewhere'])
        );
        $html = $OUTPUT->render_from_template('mod_googlemeet/group_change_list', $list);
        $this->assertStringContainsString('A &amp; B &lt;i&gt;', $html);
        $this->assertStringContainsString("groups_change.php?id={$this->cm->id}&amp;change=until-", $html);
        // Every one of them opens the second step.
        foreach ([...$list['here'], ...$list['elsewhere']] as $row) {
            $this->assertNotNull($this->step((new \moodle_url($row['url']))->get_param('change')), $row['label']);
        }
        $this->assertNull($this->step('until-20300430'));
        $this->assertFalse($list['nothing']);
    }

    /**
     * The second step says what happens in each activity, and ticks only where nothing of its own goes.
     */
    public function test_what_happens(): void {
        global $DB, $OUTPUT;
        $this->reschedule($this->stored(), ['2030-03-11' => '2030-03-15', '2030-04-01' => '2030-04-02'], '2030-06-05');
        $this->reschedule($this->of_group('evening'), ['2030-04-01' => '2030-04-02']);
        $DB->set_field('googlemeet', 'days', json_encode(['Thu' => 1]), ['id' => $this->of_group('saturday')->id]);
        $this->reschedule($this->of_group('saturday'), []);

        $step = $this->step('period-20300401-20300402');
        $this->assertSame(
            [[false, false, '', ['Nothing to change here.']], [true, true, ['No class enters or leaves the schedule.']]],
            [array_values(array_intersect_key($step['rows']['Evening'], array_flip(['gives', 'ticked', 'seen', 'lines']))),
                [$step['rows']['Saturday']['gives'], $step['rows']['Saturday']['ticked'], $step['rows']['Saturday']['lines']]]
        );
        $this->assertSame([true, '', false, ''], [$step['isschedule'], $step['timezone'], $step['hidden'], $step['description']]);

        // Every one that gets it is ticked, and so is the box that ticks them all.
        $this->assertTrue($step['allticked']);
        $this->reschedule($this->stored(), ['2030-03-11' => '2030-03-15'], '2030-06-05');
        $this->assertSame(['It calls this period "A & B <i>".', 'Enters the schedule: Mon. 1 Apr. 2030 08:00'], array_slice(
            $this->step('periodout-20300401-20300402')['rows']['Evening']['lines'],
            0,
            2
        ));

        $evening = $this->step('until-')['rows']['Evening'];
        $this->assertSame([true, false], [$evening['gives'], $evening['ticked']]);
        $this->assertSame('It repeats until Wed. 24 Apr. 2030 now.', $evening['lines'][0]);
        $enters = 'Enters the schedule: Mon. 29 Apr. 2030 08:00; Wed. 1 May. 2030 08:00; Mon. 6 May. 2030 08:00; '
            . 'Wed. 8 May. 2030 08:00; Mon. 13 May. 2030 08:00 and 7 more, the last one Wed. 5 June. 2030 08:00';
        $this->assertSame($enters, $evening['lines'][1]);

        // Times are the ones of the schedule, and the reader who lives elsewhere is told so.
        $DB->set_field('user', 'timezone', 'Asia/Tokyo', ['id' => $this->people['editing']->id]);
        $this->setUser($this->people['editing']->id);
        $step = $this->step('until-');
        $this->assertStringContainsString('08:00', $step['rows']['Evening']['lines'][1]);
        $this->assertStringContainsString('Tokyo', $step['timezone']);

        $DB->set_field('googlemeet', 'intro', '<p>Mine <b>&amp;</b> only</p>', ['id' => $this->of_group('evening')->id]);
        $DB->set_field('googlemeet', 'intro', '', ['id' => $this->of_group('saturday')->id]);
        $this->store(['minutesbefore' => 30, 'intro' => 'New text']);
        $step = $this->step('intro-');
        $this->assertStringContainsString('New text', $step['description']);
        $this->assertSame('', $step['timezone']);
        $this->assertStringStartsWith('This description is replaced: "Mine', $step['rows']['Evening']['lines'][0]);
        $this->assertStringContainsString('& only"', $step['rows']['Evening']['lines'][0]);
        $this->assertSame([true, ['It has no description.']], [$step['rows']['Saturday']['ticked'],
            $step['rows']['Saturday']['lines']]);
        // Only what differs.
        $this->assertSame(['It has now: Minutes before: 15'], $this->step('reminders-')['rows']['Evening']['lines']);

        $this->assertFalse($step['allticked']);
        $html = $OUTPUT->render_from_template('mod_googlemeet/group_change', ['rows' => array_values($step['rows'])] + $step);
        $cmid = $step['rows']['Saturday']['cmid'];
        $this->assertMatchesRegularExpression("/name=\"apply\\[$cmid\\]\"[^>]*checked/", $html);
        $this->assertDoesNotMatchRegularExpression("/name=\"apply\\[{$step['rows']['Evening']['cmid']}\\]\"[^>]*checked/", $html);
    }

    /**
     * An activity that cannot get a change says why, and one the user may not edit is not there.
     */
    public function test_who_is_not_there(): void {
        global $DB;
        $this->store(['minutesbefore' => 30]);
        $this->reschedule($this->stored(), ['2030-03-11' => '2030-03-15'], '2030-05-02');
        $DB->set_field('googlemeet', 'addmultiply', 0, ['id' => $this->of_group('evening')->id]);
        $evening = $this->step('until-')['rows']['Evening'];
        $this->assertSame([false, ['It has one single date, so this is not for it.']], [$evening['gives'], $evening['lines']]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $this->of_group('evening')->id]);
        $this->assertSame(
            ['It has no class on this day, so there is nothing to cancel.'],
            $this->step('cancelled-20300320')['rows']['Evening']['lines']
        );
        groups_delete_group($this->groups['evening']);
        $closed = $this->step('reminders-')['rows'][get_string('group_gone', 'googlemeet')];
        $this->assertFalse($closed['gives']);
        $this->assertSame(['It is closed. Choose its group first, on the page "Groups".'], $closed['lines']);

        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $context = \context_module::instance($closed['cmid']);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $roleid, $context->id, true);
        $step = $this->step('reminders-');
        $this->assertSame([['Saturday'], true], [array_keys($step['rows']), $step['hidden']]);
    }

    /**
     * It is sent by a POST with the session key, and only what was ticked is changed.
     */
    public function test_it_is_sent(): void {
        $this->assertSame('', $this->send(['send' => 0]));
        $this->assertSame('missingparam', $this->send(['sesskey' => null]));
        $this->assertSame('invalidsesskey', $this->send(['sesskey' => 'another']));
        $this->assertSame('invalidrequest', $this->send([], 'GET'));
        $this->assertSame('redirecterrordetected', $this->send(['apply' => null]));
        $this->assertSame([], \core\notification::fetch());
        $this->assertSame([0, 0], $this->cancelled());

        $evening = $this->step('cancelled-20300320')['rows']['Evening']['cmid'];
        $this->assertSame('redirecterrordetected', $this->send(['apply' => [$evening => 1]]));
        $this->assertSame([1, 0], $this->cancelled());
        $told = \core\notification::fetch();
        $this->assertSame([['Changed: Class · Evening.', 'success']], array_map(
            static fn($notification): array => [$notification->get_message(), $notification->get_message_type()],
            $told
        ));

        // A name is text in what is told.
        group_change::tell(['gives' => [], 'same' => ['<i>One'], 'stale' => ['Two'], 'failed' => ['Three']]);
        $told = \core\notification::fetch();
        $types = array_map(static fn($notification): string => $notification->get_message_type(), $told);
        $this->assertSame(['info', 'warning', 'error'], $types);
        $this->assertStringContainsString('&lt;i&gt;One', $told[0]->get_message());
    }

    /**
     * The page at its address: both steps, for who may; sent, it changes the activities and says so.
     */
    public function test_the_page_at_its_address(): void {
        global $CFG;
        $key = 'cancelled-20300320';
        $this->assertStringContainsString("change=$key", (string)$this->open('groups_change.php'));
        $rows = $this->step($key)['rows'];
        $html = (string)$this->open('groups_change.php', [], ['change' => $key]);
        $this->assertStringContainsString($rows['Evening']['seen'], $html);
        // A change nobody would get leads back to the list.
        $this->assertNull($this->open('groups_change.php', [], ['change' => 'until-']));

        $sent = ['change' => $key, 'send' => 1, 'sesskey' => sesskey(), 'seen' => array_column($rows, 'seen', 'cmid'),
            'apply' => [$rows['Evening']['cmid'] => 1]];
        // Somebody else is at it: nothing is changed, and it is said on the same step.
        $factory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = tests\impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('groupset_' . $this->course->id, 0);
        $this->assertNull($this->open('groups_change.php', $sent));
        $lock->release();
        $CFG->lock_factory = $factory;
        $this->assertSame(
            [get_string('groupset_change_busy', 'googlemeet')],
            array_map(static fn($said): string => $said->get_message(), \core\notification::fetch())
        );
        $this->assertSame([0, 0], $this->cancelled());

        $this->setUser($this->people['teacher']->id);
        $this->assertNull($this->open('groups_change.php'));
        $this->assertNull($this->open('groups_change.php', ['sesskey' => sesskey()] + $sent));
        $this->assertSame([0, 0], $this->cancelled());
        \core\notification::fetch();
        $this->setUser($this->people['editing']->id);
        $this->assertNull($this->open('groups_change.php', ['sesskey' => sesskey()] + $sent));
        $this->assertSame([1, 0], $this->cancelled());
    }

    /**
     * The form of an activity says that a change is only for it, where there are others.
     */
    public function test_the_note_in_the_form(): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');
        $has = function (): bool {
            global $COURSE, $PAGE;
            $PAGE = new \moodle_page();
            $PAGE->set_url('/course/modedit.php');
            $PAGE->set_course($this->course);
            $COURSE = $this->course;
            $cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, 0, false, MUST_EXIST);
            [$cm, , , $data, $section] = get_moduleinfo_data($cm, $this->course);
            $form = new \mod_googlemeet_mod_form($data, $section->section, $cm, $this->course);
            return str_contains($form->render(), get_string('groupset_change_note', 'googlemeet'));
        };
        $this->assertTrue($has());
        $key = $this->stored()->groupset;
        $this->store(['groupset' => local\group_set::new_key()]);
        $this->assertFalse($has());
        $this->store(['groupset' => $key]);
        $this->assertTrue($has());
    }

    /**
     * The way there is on the page of the groups, for who may, when there is an activity to change.
     */
    public function test_the_way_to_it(): void {
        global $DB;
        $url = function (): string {
            get_fast_modinfo(0, 0, true);
            return group_panel::context($this->stored(), $this->context)['changeurl'];
        };
        $this->assertStringContainsString("groups_change.php?id={$this->cm->id}", $url());
        $this->store(['groupset' => local\group_set::new_key()]);
        $this->assertSame('', $url());
        $this->store(['groupset' => $this->of_group_key()]);
        $this->assertNotSame('', $url());
        // Who edits the others and not this one.
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $roleid, $this->context->id, true);
        $this->assertNotSame([], group_changes::targets($this->stored()));
        $this->assertSame('', $url());
    }

    /**
     * The key of the set the activity of Evening is in.
     *
     * @return string
     */
    private function of_group_key(): string {
        global $DB;
        return $DB->get_field('googlemeet', 'groupset', ['groupid' => $this->groups['evening']->id], MUST_EXIST);
    }

    /**
     * The list costs the same for few activities as for many: the tables are read once.
     */
    public function test_the_cost(): void {
        $cost = function (): int {
            global $DB;
            get_fast_modinfo($this->course->id);
            $reads = $DB->perf_get_reads();
            $from = activity_state::read(local\group_set::members($this->stored()));
            group_changes::offered(array_shift($from), $from);
            return $DB->perf_get_reads() - $reads;
        };
        $few = $cost();
        foreach (['one', 'two', 'three', 'four'] as $name) {
            $this->groups[$name] = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => $name]);
        }
        group_activities::add($this->stored(), $this->rows(['one', 'two', 'three', 'four']));
        $cost();
        $this->assertLessThanOrEqual($few, $cost());
    }
}
