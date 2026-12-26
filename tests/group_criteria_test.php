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

use mod_googlemeet\local\group_criteria;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\group_set;
use mod_googlemeet\output\group_panel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/completion/criteria/completion_criteria_activity.php');
require_once($CFG->dirroot . '/completion/criteria/completion_criteria_self.php');
require_once(__DIR__ . '/fixtures/group_activity.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');

/**
 * What is said of a course whose completion asks for the activities of groups, against who completes it in core.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(group_criteria::class)]
#[CoversClass(group_panel::class)]
final class group_criteria_test extends \advanced_testcase {
    use group_activity;
    use offline_issuer;

    /** @var int[] Key of an activity => its course module: morning, morninglab, evening, everybody. */
    private $cms = [];

    /**
     * Two activities of the group Morning, one of Evening and a page for everybody, each marked as done by hand.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_offline_issuer();
        set_config('enablecompletion', 1);
        $manual = ['completion' => COMPLETION_TRACKING_MANUAL];
        $this->build_group_activity(['name' => 'Class · Morning']);
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
        $DB->set_field('course_modules', 'completion', COMPLETION_TRACKING_MANUAL, ['id' => $this->cm->id]);
        $this->cms['morning'] = (int)$this->cm->id;
        $others = ['morninglab' => ['morning', 'Lab · Morning'], 'evening' => ['evening', 'Class · Evening']];
        foreach ($others as $key => [$group, $name]) {
            $activity = $this->add_activity($manual + ['name' => $name, 'groupid' => $this->groups[$group]->id]);
            $this->cms[$key] = (int)get_coursemodule_from_instance('googlemeet', $activity->id)->id;
        }
        $page = $this->getDataGenerator()->create_module('page', $manual + ['course' => $this->course->id, 'name' => 'Reading']);
        $this->cms['everybody'] = (int)$page->cmid;
        rebuild_course_cache($this->course->id, true);
        $this->course = get_course($this->course->id);
    }

    /**
     * Save the conditions of the course, as core's page does.
     *
     * @param string[] $activities Keys of the activities selected.
     * @param int $activitymethod All of them, or any.
     * @param bool $self Whether the student marking the course as completed is another condition.
     * @param int $overall All the conditions, or any.
     * @return void
     */
    private function ask(
        array $activities,
        int $activitymethod = COMPLETION_AGGREGATION_ALL,
        bool $self = false,
        int $overall = COMPLETION_AGGREGATION_ALL
    ): void {
        (new \completion_info($this->course))->clear_criteria(false);
        $data = (object)['id' => $this->course->id, 'criteria_self' => (int)$self,
            'criteria_activity' => array_fill_keys(array_map(fn(string $key): int => $this->cms[$key], $activities), 1)];
        (new \completion_criteria_activity())->update_config($data);
        (new \completion_criteria_self())->update_config($data);
        foreach ([[null, $overall], [COMPLETION_CRITERIA_TYPE_ACTIVITY, $activitymethod]] as [$type, $method]) {
            $aggregation = new \completion_aggregation(['course' => $this->course->id, 'criteriatype' => $type]);
            $aggregation->setMethod($method);
            $aggregation->save();
        }
    }

    /**
     * The students who complete the course when each one does everything they can enter.
     *
     * @return string[] Keys of people.
     */
    private function who_completes(): array {
        global $DB;
        // Core counts an activity when it becomes complete, and the conditions may have changed since the last time.
        $DB->delete_records('course_modules_completion');
        \cache::make('core', 'completion')->purge();
        $done = [];
        foreach (['student', 'otherstudent'] as $who) {
            $userid = (int)$this->people[$who]->id;
            $completion = new \completion_info($this->course);
            $place = new \completion_completion(['userid' => $userid, 'course' => $this->course->id]);
            $place->mark_inprogress();
            foreach (get_fast_modinfo($this->course->id, $userid)->get_cms() as $cm) {
                if ($cm->uservisible) {
                    $completion->update_state($cm, COMPLETION_COMPLETE, $userid);
                }
            }
            foreach ($completion->get_criteria(COMPLETION_CRITERIA_TYPE_SELF) as $criterion) {
                $criterion->complete($completion->get_user_completion($userid, $criterion));
            }
            $DB->set_field('course_completions', 'reaggregate', 1, ['userid' => $userid, 'course' => $this->course->id]);
            aggregate_completions((int)$DB->get_field('course_completions', 'id', [
                'userid' => $userid, 'course' => $this->course->id]));
            if ((new \completion_info($this->course))->is_course_complete($userid)) {
                $done[] = $who;
            }
        }
        return $done;
    }

    /**
     * The warning names the activities that leave people out, and there is none when everybody can complete the course.
     *
     * @param array $asked Arguments of {@see self::ask()}.
     * @param string[] $completes Who completes the course in core.
     * @param string|null $text String of the warning, null for none.
     * @param string|null $list What it names.
     * @param string|null $advice String of the advice.
     */
    #[DataProvider('conditions')]
    public function test_who_is_left_out(array $asked, array $completes, ?string $text, ?string $list, ?string $advice): void {
        $this->ask(...$asked);
        $warning = group_criteria::warning((int)$this->course->id);
        $this->assertSame($completes, $this->who_completes());
        if ($text === null) {
            $this->assertSame([], $warning);
            return;
        }
        $any = get_string('activityaggregation_any', 'completion');
        $this->assertSame([
            'text' => get_string("groupset_criteria_$text", 'googlemeet', $list),
            'advice' => get_string("groupset_criteria_$advice", 'googlemeet', $any),
            'url' => (new \moodle_url('/course/completion.php', ['id' => $this->course->id]))->out(false),
            'islocked' => false,
        ], $warning);
    }

    /**
     * Cases of {@see self::test_who_is_left_out()}.
     *
     * @return array[]
     */
    public static function conditions(): array {
        [$all, $any] = [COMPLETION_AGGREGATION_ALL, COMPLETION_AGGREGATION_ANY];
        $both = ['student', 'otherstudent'];
        $morning = 'Class · Morning';
        $two = 'Class · Morning, Class · Evening';
        return [
            'no activity' => [[[], $all, true], $both, null, null, null],
            'all, for everybody' => [[['everybody']], $both, null, null, null],
            'all, of one group' => [[['morning']], ['student'], 'one', $morning, 'any'],
            'all, of two groups' => [[['morning', 'evening']], [], 'many', $two, 'any'],
            'all, with one for everybody' => [[['morning', 'everybody']], ['student'], 'one', $morning, 'remove'],
            'all, two of one group' => [[['morning', 'morninglab']], ['student'], 'many',
                'Class · Morning, Lab · Morning', 'remove'],
            'all, beside another condition' => [[['morning'], $all, true], ['student'], 'one', $morning, 'any'],
            'all, or another condition' => [[['morning', 'evening'], $all, true, $any], $both, null, null, null],
            'all, any of no other condition' => [[['morning'], $all, false, $any], ['student'], 'one', $morning, 'any'],
            'any, one of each group' => [[['morning', 'evening'], $any], $both, null, null, null],
            'any, without a group' => [[['morning', 'morninglab'], $any], ['student'], 'left', 'Class · Evening', 'select'],
            'any, with one for everybody' => [[['morning', 'everybody'], $any], $both, null, null, null],
            'any, or another condition' => [[['morning'], $any, true, $any], $both, null, null, null],
        ];
    }

    /**
     * No student enters an activity whose group is not in the course: asking for it stops everybody, and says what to repair.
     */
    public function test_a_closed_activity_is_asked(): void {
        global $DB;
        $DB->set_field('googlemeet', 'groupid', group_fence::LOST, ['groupid' => $this->groups['evening']->id]);
        rebuild_course_cache($this->course->id, true);
        $closed = [get_string('groupset_criteria_closed', 'googlemeet', 'Class · Evening'),
            get_string('groupset_criteria_reopen', 'googlemeet')];
        $says = fn(): array => array_slice(array_values(group_criteria::warning((int)$this->course->id)), 0, 2);
        $this->ask(['morning', 'evening']);
        $this->assertSame($closed, $says());
        $this->assertSame([], $this->who_completes());
        $this->ask(['evening'], COMPLETION_AGGREGATION_ANY);
        $this->assertSame($closed, $says());
        $this->assertSame([], $this->who_completes());
        $this->ask(['morning', 'evening'], COMPLETION_AGGREGATION_ANY);
        $this->assertSame([], $says());
        $this->assertSame(['student'], $this->who_completes());
        // With one group left, any one of its activities is no answer for the others.
        $this->ask(['morning']);
        $this->assertSame(get_string('groupset_criteria_remove', 'googlemeet'), $says()[1]);
    }

    /**
     * Nothing is said where completion is off, nor of an activity being deleted.
     */
    public function test_nothing_to_say(): void {
        global $DB;
        $this->ask(['morning', 'evening']);
        $says = fn(): string => group_criteria::warning((int)$this->course->id)['text'] ?? '';
        $this->assertStringContainsString('Class · Evening', $says());
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $this->cms['evening']]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(get_string('groupset_criteria_one', 'googlemeet', 'Class · Morning'), $says());
        set_config('enablecompletion', 0);
        $this->assertSame('', $says());
        set_config('enablecompletion', 1);
        $this->assertNotSame('', $says());
        // An activity whose group is gone leaves nobody of its group out.
        $this->ask(['morning'], COMPLETION_AGGREGATION_ANY);
        $DB->set_field('course_modules', 'deletioninprogress', 0, ['id' => $this->cms['evening']]);
        rebuild_course_cache($this->course->id, true);
        $this->assertStringContainsString('Class · Evening', $says());
        $DB->set_field('googlemeet', 'groupid', group_fence::LOST, ['groupid' => $this->groups['evening']->id]);
        $this->assertSame('', $says());
    }

    /**
     * Only activities the reader sees are named; whoever changes the conditions sees all of them in core's form.
     */
    public function test_who_reads_the_names(): void {
        $this->ask(['morning', 'evening']);
        $this->setUser($this->people['teacher']);
        $warning = group_criteria::warning((int)$this->course->id);
        $this->assertSame(get_string('groupset_criteria_many', 'googlemeet', 'Class · Morning'), $warning['text']);
        $this->assertSame('', $warning['url']);
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $this->assertSame([], group_criteria::warning((int)$this->course->id));

        $this->setUser($this->people['teacher']);
        $this->set_permission('teacher', 'moodle/course:update', CAP_ALLOW);
        $warning = group_criteria::warning((int)$this->course->id);
        $this->assertStringContainsString('Class · Morning, Class · Evening', $warning['text']);
        $this->assertStringContainsString('/course/completion.php', $warning['url']);
    }

    /**
     * Whoever saves the conditions reads it on the next page, with the names as text.
     */
    public function test_after_the_conditions_are_saved(): void {
        global $DB;
        $save = function (array $activities): array {
            $this->ask($activities);
            \core\event\course_completion_updated::create([
                'courseid' => $this->course->id,
                'context' => \context_course::instance($this->course->id),
            ])->trigger();
            return array_map(static fn($notification): string => $notification->get_message(), \core\notification::fetch());
        };
        $this->setUser($this->people['editing']);
        $this->assertSame([], $save(['everybody']));
        $DB->set_field('googlemeet', 'name', 'A & B <i>', ['id' => $this->googlemeet->id]);
        rebuild_course_cache($this->course->id, true);
        $told = $save(['morning']);
        $this->assertCount(1, $told);
        $this->assertStringContainsString('A &amp; B', $told[0]);
        $this->assertStringNotContainsString('<i>', $told[0]);
        $this->assertStringContainsString("/course/completion.php?id={$this->course->id}", $told[0]);
    }

    /**
     * The page of the groups says it too.
     */
    public function test_the_page_of_the_groups(): void {
        global $OUTPUT;
        $this->store(['groupset' => group_set::new_key()]);
        $this->setUser($this->people['editing']);
        $read = fn(): string => $OUTPUT->render_from_template(
            'mod_googlemeet/group_panel',
            group_panel::context($this->stored(), $this->context)
        );
        $this->ask(['everybody']);
        $this->assertStringNotContainsString('alert-warning', $read());
        $this->ask(['morning']);
        $this->assertStringContainsString('alert-warning', $read());
        // Unlocking the conditions costs something only once somebody met one.
        $locked = get_string('groupset_criteria_locked', 'googlemeet');
        $this->assertStringNotContainsString($locked, $read());
        $this->who_completes();
        $this->assertStringContainsString($locked, $read());
    }
}
