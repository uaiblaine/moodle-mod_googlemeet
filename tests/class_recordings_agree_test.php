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

use mod_googlemeet\completion\custom_completion;
use mod_googlemeet\local\class_recordings;
use mod_googlemeet\local\list_aggregates;
use mod_googlemeet\local\practice_attempts;
use mod_googlemeet\local\participation\cell;
use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\facts;
use mod_googlemeet\local\participation\table;
use mod_googlemeet\output\hero;
use mod_googlemeet\output\mobile;
use mod_googlemeet\output\recordings_list;
use mod_googlemeet\task\notify_new_recordings;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/offline_issuer.php');

/**
 * Every place that counts or lists the classes of an activity gives the same numbers.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(class_recordings::class)]
#[CoversClass(hero::class)]
#[CoversClass(recordings_list::class)]
#[CoversClass(custom_completion::class)]
#[CoversClass(facts::class)]
#[CoversClass(table::class)]
#[CoversClass(mobile::class)]
#[CoversClass(practice_attempts::class)]
#[CoversClass(notify_new_recordings::class)]
#[CoversClass(list_aggregates::class)]
final class class_recordings_agree_test extends \advanced_testcase {
    use offline_issuer;

    /** @var int When the first recording was made. */
    private const T0 = 1792490400;

    /** @var \stdClass Course. */
    private $course;
    /** @var \stdClass Activity. */
    private $googlemeet;
    /** @var \stdClass Course module. */
    private $cm;
    /** @var \context_module Module context. */
    private $context;
    /** @var \stdClass Student. */
    private $student;
    /** @var \stdClass Editing teacher. */
    private $teacher;
    /** @var int[] Recording ids by name. */
    private $ids = [];

    /**
     * Two classes students can see (one of them viewed), then a hidden class, a visible extra the
     * student viewed, a hidden extra, a class in the trash and the emptied row of a deleted one:
     * every row a wrong counter would take is newer than both classes and viewed by the student.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->configure_offline_issuer();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['enablecompletion' => 1]);
        $module = $generator->create_module('googlemeet', [
            'course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionrecordings' => 2,
        ]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $module->id, $this->course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->student = $generator->create_and_enrol($this->course, 'student');
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');

        $rows = [
            'viewed' => [],
            'unviewed' => [],
            'hidden' => ['visible' => 0],
            'extra' => ['placement' => 'extra'],
            'hiddenextra' => ['placement' => 'extra', 'visible' => 0],
            'trashed' => ['deleted' => 1, 'timedeleted' => self::T0, 'trashreason' => 'manual'],
            'purged' => ['deleted' => 1, 'timedeleted' => self::T0, 'trashreason' => 'purged'],
        ];
        $plugin = $generator->get_plugin_generator('mod_googlemeet');
        $time = self::T0;
        foreach ($rows as $name => $row) {
            $time += DAYSECS;
            $id = (int)$plugin->create_recording($row + [
                'googlemeetid' => $module->id,
                'name' => $name,
                'createdtime' => $time,
            ])->id;
            $this->ids[$name] = $id;
            $plugin->create_ai_analysis(['recordingid' => $id, 'reviewed' => 1, 'topics' => json_encode(['Topic ' . $name])]);
            if ($name !== 'unviewed') {
                $this->progress($id, 600, 1);
            }
        }
    }

    /**
     * Store the student's progress on a recording.
     *
     * @param int $recordingid Recording.
     * @param int $seconds Watched seconds.
     * @param int $completed Completed flag.
     * @return void
     */
    private function progress(int $recordingid, int $seconds, int $completed): void {
        global $DB;
        $DB->insert_record('googlemeet_recording_progress', (object)[
            'recordingid' => $recordingid,
            'userid' => $this->student->id,
            'watchedseconds' => $seconds,
            'completed' => $completed,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Render the recordings list as the current user.
     *
     * @param bool $pendingonly Only the recordings not viewed.
     * @return \DOMXPath
     */
    private function render_list(bool $pendingonly = false): \DOMXPath {
        global $PAGE;
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
        $PAGE->set_cm($this->cm);
        $PAGE->set_context($this->context);
        ob_start();
        recordings_list::print_recordings($this->googlemeet, $this->cm, $this->context, 0, null, '', '', $pendingonly);
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . ob_get_clean());
        libxml_clear_errors();
        return new \DOMXPath($dom);
    }

    /**
     * Ids of the class rows of a rendered list, in page order.
     *
     * @param \DOMXPath $xpath Page.
     * @return int[]
     */
    private static function class_rows(\DOMXPath $xpath): array {
        $rows = $xpath->query('//div[contains(concat(" ", @class, " "), " googlemeet-recording-listitem ")]/@data-recordingid');
        return array_map(static fn($node) => (int)$node->nodeValue, iterator_to_array($rows, false));
    }

    /**
     * The students of the participation page, as the current user reads them.
     *
     * @param array $params Request parameters.
     * @return table
     */
    private function report(array $params = []): table {
        return table::of(new facts($this->googlemeet, $this->cm, $this->context), new criteria($params));
    }

    /**
     * Hero, list, "Not viewed" filter, completion, report, export and app count one class viewed of two.
     */
    public function test_every_counter_agrees(): void {
        $this->setUser($this->student);
        $summary = hero::get_progress_summary($this->googlemeet, $this->context);
        $this->assertSame(
            ['total' => 2, 'watched' => 1, 'started' => 0, 'pending' => 1, 'pct' => 50],
            array_intersect_key($summary, array_flip(['total', 'watched', 'started', 'pending', 'pct']))
        );

        $list = $this->render_list();
        $this->assertSame([$this->ids['unviewed'], $this->ids['viewed']], self::class_rows($list));
        $body = $list->query('//body')->item(0)->textContent;
        $this->assertStringContainsString(get_string('recordings_filter_pending', 'googlemeet', 1), $body);
        $this->assertSame([$this->ids['unviewed']], self::class_rows($this->render_list(true)));

        $app = mobile::recordings_page($this->googlemeet, $this->context, 0);
        $this->assertSame(2, $app['total']);
        $this->assertSame([$this->ids['unviewed'], $this->ids['viewed']], array_column($app['recordings'], 'id'));
        $this->assertSame([false, true], array_column($app['recordings'], 'watched'));

        $this->assertSame(2, custom_completion::count_visible((int)$this->googlemeet->id));
        $this->assertSame(1, custom_completion::count_watched((int)$this->googlemeet->id, (int)$this->student->id));
        $this->assertTrue(custom_completion::watched_percent_met((int)$this->googlemeet->id, (int)$this->student->id, 50));
        $this->assertFalse(custom_completion::watched_percent_met((int)$this->googlemeet->id, (int)$this->student->id, 51));

        $this->setUser($this->teacher);
        $figures = $this->report()->rows()[$this->student->id]->figures;
        $this->assertSame([1, 2], [$figures->recordings, $figures->recordingstotal]);
        $map = $this->report(['view' => 'map'])->file();
        $this->assertSame(cell::of(1, 2), $map['rows'][0]['total']);
        // The map has the two classes students can see, and no recording of any other kind.
        $this->assertSame(
            ['name', 'total', 'r' . $this->ids['unviewed'], 'r' . $this->ids['viewed']],
            array_keys($map['columns'])
        );
        $this->assertSame(array_keys($map['columns']), array_keys($map['rows'][0]));
        // The classes still have the one the teacher hid, marked, and no extra.
        $hidden = array_map(
            static fn(\stdClass $row): bool => (bool)$row->class->hidden,
            $this->report(['tab' => 'classes'])->rows()
        );
        // The session the generator made has no recording.
        $hidden = array_filter($hidden, static fn(string $key): bool => $key[0] === 'r', ARRAY_FILTER_USE_KEY);
        ksort($hidden);
        $expected = [
            'r' . $this->ids['viewed'] => false,
            'r' . $this->ids['unviewed'] => false,
            'r' . $this->ids['hidden'] => true,
        ];
        ksort($expected);
        $this->assertSame($expected, $hidden);
    }

    /**
     * The teacher's own page counts the class recordings the teacher manages, hidden ones included,
     * in the hero and in the list alike, and no extra.
     */
    public function test_teacher_page_agrees(): void {
        $this->setUser($this->teacher);
        $this->assertSame(3, hero::get_progress_summary($this->googlemeet, $this->context)['total']);
        $this->assertSame(
            [$this->ids['hidden'], $this->ids['unviewed'], $this->ids['viewed']],
            self::class_rows($this->render_list())
        );
    }

    /**
     * Neither "continue watching" nor "latest class" is ever an extra, though the extra is newer.
     */
    public function test_continue_card_is_a_class(): void {
        global $DB;
        $this->setUser($this->student);
        $card = hero::get_continue_watching_context($this->googlemeet, $this->cm, $this->context);
        $this->assertStringContainsString('recording=' . $this->ids['unviewed'], $card['continueurl']);

        // Started, and the most recent activity, but still not a class.
        $DB->set_field(
            'googlemeet_recording_progress',
            'completed',
            0,
            ['recordingid' => $this->ids['extra'], 'userid' => $this->student->id]
        );
        $card = hero::get_continue_watching_context($this->googlemeet, $this->cm, $this->context);
        $this->assertStringContainsString('recording=' . $this->ids['unviewed'], $card['continueurl']);

        // Control: a class started is the one to continue, and once every class is viewed there is none.
        $this->progress($this->ids['unviewed'], 60, 0);
        $card = hero::get_continue_watching_context($this->googlemeet, $this->cm, $this->context);
        $this->assertSame(get_string('continue_watching_label', 'googlemeet'), $card['continuelabel']);
        $this->assertStringContainsString('recording=' . $this->ids['unviewed'], $card['continueurl']);
        $DB->set_field('googlemeet_recording_progress', 'completed', 1, ['recordingid' => $this->ids['unviewed']]);
        $card = hero::get_continue_watching_context($this->googlemeet, $this->cm, $this->context);
        $this->assertFalse($card['hascontinue']);
    }

    /**
     * An extra completes nothing: the rule needs a second class, whichever extra was viewed.
     */
    public function test_extra_does_not_complete_the_activity(): void {
        $state = function (): int {
            $cm = get_fast_modinfo($this->course->id, $this->student->id)->get_cm($this->cm->id);
            return (new custom_completion($cm, (int)$this->student->id))->get_state('completionrecordings');
        };
        $this->assertSame(COMPLETION_INCOMPLETE, $state());
        $this->progress($this->ids['unviewed'], 600, 1);
        $this->assertSame(COMPLETION_COMPLETE, $state());
    }

    /**
     * Practice questions of an extra are served on its own page, not by the activity's practice, and
     * their answers do not count for completion.
     */
    public function test_practice_reads_classes(): void {
        $this->setAdminUser();
        $plugin = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $questions = [];
        $create = static fn(int $id) => (int)$plugin->create_practice_question(
            ['recordingid' => $id, 'stem' => 'Q', 'options' => 'A,B,C,D', 'correct' => 1]
        )->id;
        $userid = (int)$this->student->id;
        $instance = (int)$this->googlemeet->id;
        foreach (['extra', 'hidden'] as $name) {
            $questions[$name] = $create($this->ids[$name]);
            practice_attempts::record($instance, $this->ids[$name], $questions[$name], $userid, false);
        }
        $this->setUser($this->student);
        $args = [$this->googlemeet, $this->cm, $this->context, $userid];
        $this->assertNull(practice_attempts::hero_cta_context(...$args), 'Nothing to practise.');
        $this->assertSame(0, practice_attempts::count_failed_questions(...$args));
        $this->assertSame([], practice_attempts::get_practice_topics($this->googlemeet, $this->cm, $this->context));
        $this->assertSame(0, custom_completion::count_answered_questions($instance, $userid));
        $own = (new question_service())->get_ready_practice_questions(
            $this->googlemeet,
            $this->cm,
            $this->context,
            $this->ids['extra']
        );
        $this->assertCount(1, $own);

        $this->setAdminUser();
        $question = $create($this->ids['viewed']);
        practice_attempts::record($instance, $this->ids['viewed'], $question, $userid, false);
        $this->setUser($this->student);
        $this->assertTrue(practice_attempts::hero_cta_context(...$args)['hasfailed']);
        $this->assertSame(1, practice_attempts::count_failed_questions(...$args));
        $topics = practice_attempts::get_practice_topics($this->googlemeet, $this->cm, $this->context);
        $this->assertSame(['Topic viewed'], array_column($topics, 'topic'));
        $this->assertSame(1, custom_completion::count_answered_questions($instance, $userid));
    }

    /**
     * A new-recording notice announces classes only.
     */
    public function test_notice_announces_classes(): void {
        $lessons = notify_new_recordings::get_lessons($this->googlemeet, (int)$this->cm->id, array_values($this->ids));
        $this->assertSame([$this->ids['viewed'], $this->ids['unviewed']], array_column($lessons, 'id'));
    }

    /**
     * Extras keep a list of their own in the app and open their own page, and previous and next stay
     * among the recordings of the same kind.
     */
    public function test_extras_keep_their_own_list_and_page(): void {
        global $DB;
        $this->setUser($this->student);
        $args = ['cmid' => $this->cm->id, 'courseid' => $this->course->id];
        $app = mobile::recordings_page($this->googlemeet, $this->context, 0);
        $this->assertSame([$this->ids['extra']], array_column($app['extras'], 'id'));
        $html = mobile::mobile_course_view($args)['templates'][0]['html'];
        $this->assertStringContainsString('recordingid: ' . $this->ids['extra'] . '}', $html);
        $this->assertStringNotContainsString('recordingid: ' . $this->ids['hiddenextra'] . '}', $html);
        $view = mobile::mobile_recording_view($args + ['recordingid' => $this->ids['extra']]);
        $this->assertNotEmpty($view['templates'][0]['html']);

        $row = fn(string $name) => $DB->get_record('googlemeet_recordings', ['id' => $this->ids[$name]]);
        [, $next] = list_aggregates::hub_neighbours($row('unviewed'), true);
        $this->assertNull($next, 'The extra made later is not the next class.');
        [$previous, $next] = list_aggregates::hub_neighbours($row('extra'), true);
        $this->assertNull($previous);
        $this->assertNull($next);
        [, $next] = list_aggregates::hub_neighbours($row('extra'), false);
        $this->assertEquals($this->ids['hiddenextra'], $next->id);
    }

    /**
     * The SQL, the field conditions and the row test are one rule.
     */
    public function test_one_rule(): void {
        global $DB;
        foreach ([[false, ['viewed', 'unviewed']], [true, ['viewed', 'unviewed', 'hidden']]] as [$withhidden, $names]) {
            $expected = array_map(fn($name) => $this->ids[$name], $names);
            $conditions = class_recordings::conditions((int)$this->googlemeet->id, $withhidden);
            $this->assertEqualsCanonicalizing(
                $expected,
                array_map('intval', array_keys($DB->get_records('googlemeet_recordings', $conditions)))
            );
            $this->assertEqualsCanonicalizing($expected, array_map('intval', $DB->get_fieldset_sql(
                "SELECT r.id FROM {googlemeet_recordings} r WHERE r.googlemeetid = :id AND "
                    . class_recordings::sql('r', $withhidden),
                ['id' => $this->googlemeet->id]
            )));
            $rows = $DB->get_records('googlemeet_recordings', ['googlemeetid' => $this->googlemeet->id]);
            $kept = array_filter($rows, static fn($row) => class_recordings::is_class($row, $withhidden));
            $this->assertEqualsCanonicalizing($expected, array_map('intval', array_keys($kept)));
        }
    }
}
