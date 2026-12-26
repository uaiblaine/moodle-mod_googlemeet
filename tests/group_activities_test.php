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

use mod_googlemeet\local\group_activities;
use mod_googlemeet\local\group_set;
use mod_googlemeet\local\meeting_rules;
use mod_googlemeet\local\schedule_check;
use mod_googlemeet\tests\impatient_file_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once(__DIR__ . '/fixtures/group_activity.php');
require_once(__DIR__ . '/fixtures/group_series.php');
require_once(__DIR__ . '/fixtures/impatient_file_lock_factory.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');

/**
 * Adding activities for the groups that have none: who may, what is copied and what is not, and what a failure leaves.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(group_activities::class)]
#[CoversClass(group_set::class)]
#[CoversClass(schedule_check::class)]
#[CoversFunction('googlemeet_add_instance')]
#[CoversFunction('googlemeet_update_instance')]
final class group_activities_test extends \advanced_testcase {
    use group_activity;
    use group_series;
    use offline_issuer;

    /**
     * The series of the group Morning, on a site with a Google service. Each activity is saved in a transaction of its own.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->configure_offline_issuer();
        $this->build_group_series();
        $this->setUser($this->people['editing']);
    }

    /**
     * Ask for the activity of the group Evening, and expect a refusal that writes nothing.
     *
     * @param string $errorcode Expected error.
     * @return void
     */
    private function assert_refused(string $errorcode): void {
        global $DB;
        $before = $DB->count_records('googlemeet');
        try {
            group_activities::add($this->googlemeet, $this->rows(['evening']));
            $this->fail('Nothing was refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
        $this->assertSame($before, $DB->count_records('googlemeet'));
        $this->assertNull($this->stored()->groupset);
    }

    /**
     * It takes the right to edit the course, to see all its groups and to add this kind of activity, and a Google service.
     *
     * @param string $capability What is taken away from an editing teacher, or 'service'.
     * @param string $where Where: course or activity.
     */
    #[DataProvider('rights')]
    public function test_who_may_add(string $capability, string $where): void {
        global $DB;
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $context = $where === 'course' ? \context_course::instance($this->course->id) : $this->context;
        $issuer = get_config('googlemeet', 'issuerid');
        $this->assertTrue(group_set::may_add($this->googlemeet, $this->context));
        if ($capability === 'service') {
            unset_config('issuerid', 'googlemeet');
        } else {
            assign_capability($capability, CAP_PREVENT, $roleid, $context->id, true);
        }
        if ($where === 'course' && $capability !== 'mod/googlemeet:addinstance') {
            // The activity gives it back, and says nothing about the course where the new ones go.
            assign_capability($capability, CAP_ALLOW, $roleid, $this->context->id, true);
            $this->assertTrue(has_capability($capability, $this->context));
        }
        $this->assertFalse(group_set::may_add($this->googlemeet, $this->context));
        $this->assert_refused('nopermissions');

        set_config('issuerid', $issuer, 'googlemeet');
        if ($capability !== 'service') {
            unassign_capability($capability, $roleid, $context->id);
        }
        $this->assertSame(['Evening'], group_activities::add($this->googlemeet, $this->rows(['evening']))->added);
    }

    /**
     * Cases of {@see self::test_who_may_add()}.
     *
     * @return array[]
     */
    public static function rights(): array {
        return [
            'edits nothing in the course' => ['moodle/course:manageactivities', 'course'],
            'does not edit this activity' => ['moodle/course:manageactivities', 'activity'],
            'does not see all groups in the course' => ['moodle/site:accessallgroups', 'course'],
            'does not see all groups in this activity' => ['moodle/site:accessallgroups', 'activity'],
            'does not open this activity' => ['mod/googlemeet:view', 'activity'],
            'adds no Google Meet' => ['mod/googlemeet:addinstance', 'course'],
            'no Google service' => ['service', ''],
        ];
    }

    /**
     * A teacher who edits nothing has the activity of their group, and adds none for the others.
     */
    public function test_a_teacher_of_one_group_adds_none(): void {
        $this->setUser($this->people['teacher']);
        $this->assertFalse(group_set::may_open($this->context));
        $this->assert_refused('nopermissions');
    }

    /**
     * Every column of an activity is copied, given or left on purpose: a new one has to be put in a list.
     */
    public function test_every_column_is_decided(): void {
        global $DB;
        $lists = [...group_activities::COPIED, ...group_activities::OWN, ...group_activities::LEFT];
        $this->assertSame([], array_diff(array_keys($DB->get_columns('googlemeet')), $lists), 'Neither copied nor left');
        $this->assertSame([], array_diff($lists, array_keys($DB->get_columns('googlemeet'))), 'Not a column');
        $this->assertSame($lists, array_unique($lists));
    }

    /**
     * The new activity has the settings of the first one and nothing of what happened in it.
     */
    public function test_what_is_copied(): void {
        global $DB;
        $first = $this->stored();
        $result = group_activities::add($first, $this->rows(['evening', 'saturday']));
        $this->assertSame([['Evening', 'Saturday'], [], ''], [$result->added, $result->skipped, $result->failed]);

        [$evening, $saturday] = [$this->of_group('evening'), $this->of_group('saturday')];
        $this->assertSame(['Class · Evening', 'Class · Saturday'], [$evening->name, $saturday->name]);
        foreach (array_diff(group_activities::COPIED, ['intro']) as $column) {
            $this->assertSame($first->$column, $evening->$column, $column);
            $this->assertNotContains($first->$column, [null, '', '0'], "The test says nothing about $column");
        }
        // Nothing of the room, of its organiser or of the classes there were.
        $this->assertSame(['', '', '0', '0'], [$evening->url, $evening->creatoremail, $evening->creatoruserid,
            $evening->organisersince]);
        foreach (['eventid', 'recordingfilter', 'lastsync'] as $column) {
            $this->assertNull($evening->$column, $column);
            $this->assertNotNull($first->$column, "The test says nothing about $column");
        }
        $this->assertSame(['0', 'Class · Evening', 'Class · Evening'], [$evening->stalealerttime, $evening->searchname,
            $evening->originalname]);
        foreach (['googlemeet_recordings', 'googlemeet_attendance', 'googlemeet_cancelled'] as $table) {
            $this->assertTrue($DB->record_exists($table, ['googlemeetid' => $first->id]), $table);
            $this->assertFalse($DB->record_exists($table, ['googlemeetid' => $evening->id]), $table);
        }

        // The holidays are of the whole course.
        $holidays = static fn(int $id): array => array_values(array_map(
            static fn($day): array => [$day->name, $day->startdate, $day->enddate],
            $DB->get_records('googlemeet_holidays', ['googlemeetid' => $id])
        ));
        $this->assertCount(1, $holidays((int)$first->id));
        $this->assertSame($holidays((int)$first->id), $holidays((int)$evening->id));

        // One set, whose key the first one got; nothing else of it changed.
        $this->assertTrue(group_set::is_key($this->stored()->groupset));
        $this->assertSame([$this->stored()->groupset, $this->stored()->groupset], [$evening->groupset, $saturday->groupset]);
        $this->assertEquals($first, (object)(['groupset' => null] + (array)$this->stored()));
    }

    /**
     * The class times are the ones of the row, in the timezone of the first activity and around its holidays.
     */
    public function test_the_classes_of_the_group(): void {
        global $DB;
        $this->people['editing']->timezone = 'Asia/Tokyo';
        $DB->set_field('user', 'timezone', 'Asia/Tokyo', ['id' => $this->people['editing']->id]);
        $this->setUser($this->people['editing']);
        $rows = $this->rows(['evening'], ['starthour' => 19, 'startminute' => 30, 'endhour' => 21, 'endminute' => 0,
            'days' => ['Tue' => '1'], 'eventdate' => $this->day('2030-03-05'), 'eventenddate' => $this->day('2030-03-26')]);
        group_activities::add($this->googlemeet, $rows);
        $evening = $this->of_group('evening');
        $starts = $DB->get_fieldset_select('googlemeet_events', 'eventdate', 'googlemeetid = ? ORDER BY eventdate', [$evening->id]);
        $local = array_map(
            static fn($start): string => (new \DateTime("@$start"))->setTimezone(new \DateTimeZone('America/Sao_Paulo'))
                ->format('Y-m-d H:i'),
            $starts
        );
        // The first activity is not taught from 11 to 15 March.
        $this->assertSame(['2030-03-05 19:30', '2030-03-19 19:30', '2030-03-26 19:30'], $local);
        $this->assertEquals('America/Sao_Paulo', $evening->timezone);
    }

    /**
     * The course module: where it is, who sees it, its completion, its tags and its description with files of its own.
     */
    public function test_the_course_module(): void {
        global $DB;
        $after = $this->add_activity(['name' => 'After', 'section' => 2]);
        $moved = ['visible' => 0, 'visibleold' => 1, 'visibleoncoursepage' => 0, 'showdescription' => 1, 'downloadcontent' => 0,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1, 'completionexpected' => 2000000000,
            'idnumber' => 'FIRST', 'enableaitools' => 0, 'lang' => 'en',
            'enabledaiactions' => '{"summarise_text":1,"explain_text":0}',
            'groupingid' => $this->getDataGenerator()->create_grouping(['courseid' => $this->course->id])->id];
        $DB->update_record('course_modules', (object)($moved + ['id' => $this->cm->id]));
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
        \core_tag_tag::set_item_tags('core', 'course_modules', $this->cm->id, $this->context, ['Reading & writing']);
        rebuild_course_cache($this->course->id, true);

        group_activities::add($this->googlemeet, $this->rows(['evening', 'saturday']));
        $cm = fn(string $group): \stdClass => $DB->get_record('course_modules', ['id' => get_coursemodule_from_instance(
            'googlemeet',
            $this->of_group($group)->id
        )->id], '*', MUST_EXIST);
        $evening = $cm('evening');
        foreach ($moved as $column => $value) {
            $this->assertEquals($column === 'idnumber' ? '' : $value, $evening->$column, $column);
        }
        $this->assertSame(['Reading & writing'], array_values(\core_tag_tag::get_item_tags_array(
            'core',
            'course_modules',
            $evening->id,
            \core_tag_tag::BOTH_STANDARD_AND_NOT,
            0,
            false
        )));
        // After the first one and before what followed it, in the order of the table.
        $sequence = explode(',', $DB->get_field('course_sections', 'sequence', ['id' => $this->cm->section]));
        $aftercm = get_coursemodule_from_instance('googlemeet', $after->id)->id;
        $this->assertEquals([$this->cm->id, $evening->id, $cm('saturday')->id, $aftercm], $sequence);

        $files = static fn(int $contextid, string $area): array => array_values(array_map(
            static fn(\stored_file $file): string => $file->get_filename(),
            get_file_storage()->get_area_files($contextid, 'mod_googlemeet', $area, 0, 'filename', false)
        ));
        $context = \context_module::instance($evening->id);
        foreach ([$context, $this->context] as $either) {
            $this->assertSame(['board.txt', 'spare.txt'], $files($either->id, 'intro'));
            $this->assertSame(['reading.txt'], $files($either->id, 'attachment'));
        }
        $this->assertStringContainsString('@@PLUGINFILE@@/board.txt', $this->of_group('evening')->intro);
    }

    /**
     * An activity hidden with its section is shown again with it, and so are the ones made from it.
     */
    public function test_a_hidden_section(): void {
        global $DB;
        $section = fn(bool $visible) => \core_courseformat\formatactions::section((int)$this->course->id)->update(
            get_fast_modinfo($this->course->id)->get_section_info(2),
            ['visible' => (int)$visible]
        );
        $visible = fn(): array => array_values($DB->get_records_select_menu(
            'course_modules',
            'section = ?',
            [$this->cm->section],
            'id',
            'id, visible'
        ));
        $section(false);
        group_activities::add($this->googlemeet, $this->rows(['evening']));
        $this->assertEquals([0, 0], $visible());
        $section(true);
        $this->assertEquals([1, 1], $visible());
    }

    /**
     * A restriction to the group of the first activity is one to the group of the new one; the others stay as they are.
     */
    public function test_restrictions(): void {
        global $DB;
        [$morning, $evening, $saturday] = array_map(fn($name): int => (int)$this->groups[$name]->id, ['morning', 'evening',
            'saturday']);
        $tree = static fn(int $own): array => ['op' => '&', 'showc' => [true, true, false], 'c' => [
            ['type' => 'group', 'id' => $own],
            ['type' => 'date', 'd' => '>=', 't' => 1000],
            ['op' => '|', 'c' => [['type' => 'group', 'id' => $saturday], ['type' => 'group'], ['type' => 'group', 'id' => $own]]],
        ]];
        $DB->set_field('course_modules', 'availability', json_encode($tree($morning)), ['id' => $this->cm->id]);
        rebuild_course_cache($this->course->id, true);
        group_activities::add($this->googlemeet, $this->rows(['evening']));
        $stored = $DB->get_field('course_modules', 'availability', ['id' => get_coursemodule_from_instance(
            'googlemeet',
            $this->of_group('evening')->id
        )->id]);
        $this->assertEquals($tree($evening), json_decode($stored, true));

        $names = static fn(array $condition): bool => group_activities::names_others(
            json_encode(['op' => '&', 'showc' => [true], 'c' => [['op' => '|', 'c' => [$condition]]]]),
            $morning
        );
        $this->assertFalse($names(['type' => 'group', 'id' => $morning]));
        $this->assertFalse($names(['type' => 'group']));
        $this->assertFalse($names(['type' => 'date', 'd' => '>=', 't' => 1]));
        $this->assertTrue($names(['type' => 'group', 'id' => $evening]));
        $this->assertTrue($names(['type' => 'grouping', 'id' => 1]));
        $this->assertFalse(group_activities::names_others('', $morning));
        // One for everybody names no group of its own.
        $everybody = json_encode($tree($morning));
        $this->assertSame($everybody, group_activities::conditions_for($everybody, 0, $evening));
    }

    /**
     * "The previous activity" is the one before the first activity, not the one of another group.
     */
    public function test_the_previous_activity(): void {
        global $DB;
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
        $lesson = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'section' => 1,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $previous = static fn(int $cm): string => json_encode(['op' => '&', 'showc' => [true], 'c' => [
            ['type' => 'completion', 'cm' => $cm, 'e' => COMPLETION_COMPLETE]]]);
        $DB->update_record('course_modules', (object)['id' => $this->cm->id, 'availability' => $previous(-1),
            'completion' => COMPLETION_TRACKING_MANUAL]);
        rebuild_course_cache($this->course->id, true);
        group_activities::add($this->googlemeet, $this->rows(['evening', 'saturday']));
        foreach (['evening', 'saturday'] as $group) {
            $cm = get_coursemodule_from_instance('googlemeet', $this->of_group($group)->id);
            $this->assertSame($previous((int)$lesson->cmid), $DB->get_field('course_modules', 'availability', ['id' => $cm->id]));
        }
    }

    /**
     * What waits for the first activity as "the previous one" is named before anything is added: it would wait for another group.
     */
    public function test_what_waits_for_the_first_activity(): void {
        global $CFG, $DB;
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
        $waiting = static fn(int $cm): string => json_encode(['op' => '&', 'showc' => [true], 'c' => [
            ['op' => '|', 'c' => [['type' => 'completion', 'cm' => $cm, 'e' => COMPLETION_COMPLETE]]]]]);
        $page = fn(string $name, int $cm): \stdClass => $this->getDataGenerator()->create_module('page', ['name' => $name,
            'course' => $this->course->id, 'section' => 2, 'availability' => $waiting($cm)]);
        $page('Next & last', -1);
        $page('By its name', (int)$this->cm->id);
        $DB->set_field('course_sections', 'availability', $waiting(-1), ['course' => $this->course->id, 'section' => 3]);
        $set = function (int $completion): array {
            global $DB;
            $DB->set_field('course_modules', 'completion', $completion, ['id' => $this->cm->id]);
            rebuild_course_cache($this->course->id, true);
            \cache_helper::purge_by_definition('availability_completion', 'previous_cache');
            return group_activities::followers($this->stored());
        };
        $section = get_section_name($this->course->id, 3);
        $this->assertSame(['Next &amp; last', $section], $set(COMPLETION_TRACKING_MANUAL));
        $CFG->enableavailability = 0;
        $this->assertSame([], $set(COMPLETION_TRACKING_MANUAL));
        $CFG->enableavailability = 1;
        // Without completion an activity is not "the previous one" of anything.
        $this->assertSame([], $set(COMPLETION_TRACKING_NONE));
        // Another activity in between is what they wait for.
        $set(COMPLETION_TRACKING_MANUAL);
        $between = $page('Between', (int)$this->cm->id);
        $DB->set_field('course_modules', 'completion', COMPLETION_TRACKING_MANUAL, ['id' => $between->cmid]);
        $this->assertSame(['Next &amp; last'], $set(COMPLETION_TRACKING_MANUAL));
    }

    /**
     * A restriction of a type the site has switched off is not left out, and nothing is added without it.
     */
    public function test_a_restriction_that_is_switched_off(): void {
        global $CFG, $DB;
        $tree = json_encode(['op' => '&', 'showc' => [true], 'c' => [['type' => 'nothing']]]);
        $DB->set_field('course_modules', 'availability', $tree, ['id' => $this->cm->id]);
        $this->assertFalse(group_activities::is_copyable($tree));
        $this->assertTrue(group_activities::is_copyable(''));
        $this->assert_refused('groupset_notcopyable');
        // A site without restrictions gives none to anybody.
        $CFG->enableavailability = 0;
        $this->assertSame(['Evening'], group_activities::add($this->googlemeet, $this->rows(['evening']))->added);
    }

    /**
     * An activity without a timezone of its own gets one, and the new ones have the same.
     */
    public function test_an_activity_without_a_timezone(): void {
        global $DB;
        $DB->set_field('user', 'timezone', 'Asia/Tokyo', ['id' => $this->people['editing']->id]);
        $this->people['editing']->timezone = 'Asia/Tokyo';
        $this->setUser($this->people['editing']);
        $this->store(['timezone' => null]);
        $rows = $this->rows(['evening']);
        $this->assertSame([], group_activities::errors($this->stored(), $rows));
        group_activities::add($this->stored(), $rows);
        $this->assertNotNull($this->stored()->timezone);
        $this->assertNotSame('Asia/Tokyo', $this->stored()->timezone);
        $this->assertSame($this->stored()->timezone, $this->of_group('evening')->timezone);
    }

    /**
     * Nobody is asked anything in Google, though whoever adds the activities has a login there.
     */
    public function test_google_is_not_asked(): void {
        // Whoever asks for the linked account finds no login here, and that forgets what is known of it.
        $cache = \cache::make('mod_googlemeet', 'userinfo');
        $key = (new \ReflectionMethod(client::class, 'userinfo_cache_key'))->invoke(null);
        $cache->set($key, ['username' => 'editing@example.com']);
        $added = group_activities::add($this->googlemeet, $this->rows(['evening', 'saturday']));
        $this->assertCount(2, $added->added);
        $this->assertNotFalse($cache->get($key));
        local\creator::linked_email();
        $this->assertFalse($cache->get($key));
        foreach (['evening', 'saturday'] as $group) {
            $this->assertNull($this->of_group($group)->eventid);
        }
    }

    /**
     * The meeting rules of the first activity wait for the room of the new one; "Do not change" is no rule.
     */
    public function test_the_meeting_rules_wait(): void {
        global $DB;
        foreach (['meetingrules', 'meetingaccess'] as $setting) {
            set_config($setting, 1, 'googlemeet');
        }
        $chosen = ['recording' => ['on', 'refused'], 'notes' => ['off', 'applied'], 'access' => ['on', 'held'],
            'transcription' => ['undo', 'waiting']];
        foreach ($chosen as $rule => [$choice, $status]) {
            $DB->insert_record(meeting_rules::TABLE, (object)['googlemeetid' => $this->googlemeet->id, 'rule' => $rule,
                'choice' => $choice, 'status' => $status, 'found' => 'OFF', 'written' => 'ON', 'timemodified' => 1]);
        }
        group_activities::add($this->googlemeet, $this->rows(['evening']));
        $rows = meeting_rules::rows((int)$this->of_group('evening')->id);
        $this->assertEqualsCanonicalizing(['recording', 'notes', 'access'], array_keys($rows));
        foreach ($rows as $rule => $row) {
            $this->assertSame([$rule === 'notes' ? 'off' : 'on', 'waiting', null, null], [$row->choice, $row->status, $row->found,
                $row->written], $rule);
        }
        $this->assertFalse($DB->record_exists('googlemeet_guestlists', []));
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(\mod_googlemeet\task\apply_meeting_rules::class));

        // One the site does not offer would start one day in a room whose organiser was never told of it.
        set_config('meetingrules', 0, 'googlemeet');
        group_activities::add($this->googlemeet, $this->rows(['saturday']));
        $this->assertSame(['access'], array_keys(meeting_rules::rows((int)$this->of_group('saturday')->id)));
    }

    /**
     * Sent again, the table adds only what is missing; a group that is gone or takes no part any more is left out.
     */
    public function test_only_what_is_missing(): void {
        global $DB;
        $rows = $this->rows(['evening', 'saturday']);
        $this->assertSame(['Evening'], group_activities::add($this->googlemeet, array_slice($rows, 0, 1, true))->added);
        $key = $this->stored()->groupset;
        $again = group_activities::add($this->googlemeet, $rows);
        $this->assertSame([['Saturday'], ['Evening'], ''], [$again->added, $again->skipped, $again->failed]);
        $this->assertSame($key, $this->stored()->groupset);
        $this->assertCount(3, group_set::members($this->stored()));
        $this->assertSame([], group_set::missing($this->stored()));

        // The activity of a group outside the set does not count, and neither does one being deleted.
        $third = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => 'Third']);
        $this->groups['third'] = $third;
        $this->add_activity(['groupid' => $third->id, 'name' => 'Extra']);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => get_coursemodule_from_instance(
            'googlemeet',
            $this->of_group('evening')->id
        )->id]);
        $names = array_column(group_set::missing($this->stored()), 'name');
        $this->assertSame(['Evening', 'Third'], $names);
        // Its name is free as well.
        $this->assertSame([], group_activities::errors($this->stored(), $this->rows(['evening'])));
        $DB->set_field('groups', 'participation', 0, ['id' => $third->id]);
        $other = $this->getDataGenerator()->create_group(['courseid' => $this->getDataGenerator()->create_course()->id]);
        $rows = $this->rows(['third']);
        $result = group_activities::add($this->stored(), $rows + [$other->id => reset($rows), 0 => reset($rows)]);
        $this->assertSame([[], ['Third']], [$result->added, $result->skipped]);
    }

    /**
     * What was added before a failure stays, nothing of the one that failed is left, and the next attempt goes on from there.
     */
    public function test_a_failure_in_the_middle(): void {
        global $DB;
        $this->groups['last'] = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => 'Zz last']);
        $rows = $this->rows(['evening', 'saturday', 'last']);
        set_config('meetingrules', 1, 'googlemeet');
        $rule = ['rule' => 'recording', 'choice' => 'on', 'status' => 'applied', 'timemodified' => 1];
        $DB->insert_record(meeting_rules::TABLE, (object)($rule + ['googlemeetid' => $this->googlemeet->id]));
        // The rules are the last thing that is written: another row in their place makes the database refuse them.
        $saturday = (int)$this->groups['saturday']->id;
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => \core\event\course_module_created::class,
            'callback' => static function (\core\event\base $event) use ($rule, &$saturday): void {
                global $DB;
                $id = $event->other['instanceid'];
                if ((int)$DB->get_field('googlemeet', 'groupid', ['id' => $id]) === $saturday) {
                    $DB->insert_record(meeting_rules::TABLE, (object)($rule + ['googlemeetid' => $id]));
                }
            },
        ]]);
        $counts = static fn(): array => array_map(
            static fn(string $table): int => $DB->count_records($table),
            ['googlemeet', 'course_modules', 'googlemeet_events', 'googlemeet_holidays', 'event', meeting_rules::TABLE]
        );
        group_activities::add($this->googlemeet, array_slice($rows, 0, 1, true));
        $before = $counts();
        $result = group_activities::add($this->stored(), array_slice($rows, 1, null, true));
        $this->assertDebuggingCalled();
        $this->assertSame([[], [], 'Saturday'], [$result->added, $result->skipped, $result->failed]);
        $this->assertSame($before, $counts());
        $this->assertFalse($DB->is_transaction_started());
        $this->assertCount(2, get_fast_modinfo($this->course->id)->get_instances_of('googlemeet'));

        $saturday = 0;
        $again = group_activities::add($this->stored(), $rows);
        $this->assertSame([['Saturday', 'Zz last'], ['Evening']], [$again->added, $again->skipped]);
        $this->assertCount(4, group_set::members($this->stored()));
    }

    /**
     * Somebody who is adding activities to the course is not interrupted, and a caller's transaction would undo them all.
     */
    public function test_one_at_a_time(): void {
        global $CFG, $DB;
        $factory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = impatient_file_lock_factory::class;
        $locks = \core\lock\lock_config::get_lock_factory('mod_googlemeet');
        $elsewhere = $locks->get_lock('groupset_' . ($this->course->id + 1), 0);
        $lock = $locks->get_lock('groupset_' . $this->course->id, 0);
        $this->assert_refused('groupset_busy');
        $lock->release();
        $elsewhere->release();
        $CFG->lock_factory = $factory;

        $transaction = $DB->start_delegated_transaction();
        try {
            group_activities::add($this->googlemeet, $this->rows(['evening']));
            $this->fail('A transaction was accepted.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('transaction', $e->getMessage());
        }
        $transaction->allow_commit();
        $this->assertNull($this->of_group('evening', IGNORE_MISSING));

        // Names and times are checked again: another activity may have taken the name.
        $rows = $this->rows(['evening']);
        $this->add_activity(['name' => 'CLASS · evening ', 'groupid' => 0]);
        $this->assert_refused('groupset_changed');
    }

    /**
     * What is wrong with a row is said for that row.
     */
    public function test_what_is_wrong(): void {
        $first = $this->stored();
        $evening = (int)$this->groups['evening']->id;
        $wrong = function (array $fields) use ($first, $evening): array {
            return array_keys(group_activities::errors($first, $this->rows(['evening'], $fields))[$evening] ?? []);
        };
        $this->assertSame([], $wrong([]));
        $this->assertSame(['name'], $wrong(['name' => ' ']));
        $this->assertSame(['name'], $wrong(['name' => str_repeat('é', 256)]));
        $this->assertSame([], $wrong(['name' => str_repeat('é', 255)]));
        $this->assertSame(['name'], $wrong(['name' => ' class · MORNING']));
        $this->assertSame([schedule_check::TIME], $wrong(['starthour' => 22, 'endhour' => 0]));
        $this->assertSame([schedule_check::TIME], $wrong(['eventdate' => $this->course->startdate - WEEKSECS,
            'eventenddate' => $this->course->startdate + WEEKSECS]));
        $this->assertSame([schedule_check::DAYS], $wrong(['days' => []]));
        $this->assertSame([schedule_check::UNTIL], $wrong(['eventenddate' => $this->day('2030-03-01')]));
        $this->assertSame([schedule_check::UNTIL], $wrong(['eventenddate' => $this->day('2031-06-01')]));
        // Every class of it would be in the holidays.
        $this->assertSame([schedule_check::DAYS], $wrong(['eventdate' => $this->day('2030-03-11'),
            'eventenddate' => $this->day('2030-03-15')]));

        $rows = $this->rows(['evening', 'saturday'], ['name' => 'The same']);
        $this->assertSame([['name'], ['name']], array_values(array_map('array_keys', group_activities::errors($first, $rows))));
    }

    /**
     * The name of a group is exchanged where it stands once as a whole word, and written at the end otherwise.
     *
     * @param string $name Name of the first activity.
     * @param string $from Its group.
     * @param string $to The other group.
     * @param string $expected Name suggested.
     */
    #[DataProvider('names')]
    public function test_the_suggested_name(string $name, string $from, string $to, string $expected): void {
        $this->assertSame($expected, group_activities::name_for($name, $from, $to));
    }

    /**
     * Cases of {@see self::test_the_suggested_name()}.
     *
     * @return array[]
     */
    public static function names(): array {
        return [
            'exchanged' => ['Class · Morning', 'Morning', 'Evening', 'Class · Evening'],
            'whatever the case' => ['Morning class', 'MORNING', 'Evening', 'Evening class'],
            'twice' => ['Morning class, morning room', 'Morning', 'Evening', 'Morning class, morning room · Evening'],
            'the start of another word' => ['Mornings', 'Morning', 'Evening', 'Mornings · Evening'],
            'the end of another word' => ['Goodmorning', 'Morning', 'Evening', 'Goodmorning · Evening'],
            'inside another number' => ['Class 12', '1', '2', 'Class 12 · 2'],
            'beside an accent' => ['Turmaé', 'Turma', 'Outra', 'Turmaé · Outra'],
            'of everybody' => ['Class', '', 'Evening', 'Class · Evening'],
            'signs of a pattern' => ['Class (A+)', '(A+)', '$1 \\1 (B)', 'Class $1 \\1 (B)'],
            'too long' => [str_repeat('é', 255), 'Morning', 'Evening', str_repeat('é', 245) . ' · Evening'],
        ];
    }

    /**
     * What the table is filled in with: the next class of the first activity, or a day to come when its series is over.
     */
    public function test_what_is_suggested(): void {
        $clock = $this->mock_clock_with_frozen($this->day('2030-03-04') + 7 * HOURSECS);
        $evening = (int)$this->groups['evening']->id;
        $suggested = fn(): array => group_activities::suggest($this->stored(), group_set::missing($this->stored()))[$evening];
        $this->assertSame([
            'name' => 'Class · Evening', 'eventdate' => $this->day('2030-03-04'), 'starthour' => 8, 'startminute' => 0,
            'endhour' => 9, 'endminute' => 30, 'days' => ['Mon' => 1, 'Wed' => 1], 'eventenddate' => $this->day('2030-04-24'),
        ], $suggested());
        // The class of today began; the next week has none; and then the series is over.
        $moments = [['2030-03-04', 9, '2030-03-06'], ['2030-03-07', 0, '2030-03-18'], ['2030-05-01', 7, '2030-05-01'],
            ['2030-05-01', 9, '2030-05-06']];
        foreach ($moments as [$today, $hour, $expected]) {
            $clock->set_to($this->day($today) + $hour * HOURSECS);
            $this->assertSame($this->day($expected), $suggested()['eventdate'], "$today $hour");
        }

        $this->store(['addmultiply' => 0, 'days' => null, 'period' => null]);
        $this->assertSame($this->day('2030-05-02'), $suggested()['eventdate']);
        $this->assertArrayNotHasKey('days', $suggested());
        $this->assertArrayNotHasKey('eventenddate', $suggested());
    }

    /**
     * An activity that does not repeat gives ones that do not.
     */
    public function test_a_single_class(): void {
        global $DB;
        $this->store(['addmultiply' => 0, 'days' => null, 'period' => null]);
        $rows = array_map(static fn(array $row): array => array_diff_key($row, ['days' => 1, 'eventenddate' => 1]), $this->rows([
            'evening',
        ]));
        $this->assertSame(['Evening'], group_activities::add($this->stored(), $rows)->added);
        $evening = $this->of_group('evening');
        $this->assertSame(['0', null, null], [$evening->addmultiply, $evening->days, $evening->eventenddate]);
        $this->assertSame(1, $DB->count_records('googlemeet_events', ['googlemeetid' => $evening->id]));
        $this->assertFalse($DB->record_exists('googlemeet_holidays', ['googlemeetid' => $evening->id]));
    }

    /**
     * The settings form does not take an activity out of its set, nor put it in one.
     */
    public function test_a_save_keeps_the_set(): void {
        $key = group_set::new_key();
        foreach ([$key, null] as $stored) {
            $this->store(['groupset' => $stored]);
            $data = (object)((array)$this->stored() + ['instance' => $this->googlemeet->id, 'coursemodule' => $this->cm->id]);
            [$data->groupset, $data->name] = [group_set::new_key(), 'Renamed'];
            $data->days = json_decode($data->days, true);
            $this->assertTrue(googlemeet_update_instance($data));
            $this->assertSame([$stored, 'Renamed'], [$this->stored()->groupset, $this->stored()->name]);
        }
    }
}
