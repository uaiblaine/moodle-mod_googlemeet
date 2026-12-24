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

namespace mod_googlemeet\output;

use mod_googlemeet\local\schedule;
use mod_googlemeet\offline_issuer;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/offline_issuer.php');

/**
 * What the activity page and the recording page say to a screen reader and to somebody who only looks.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(hero::class)]
#[CoversClass(recordings_list::class)]
#[CoversClass(recording_hub::class)]
final class interface_markup_test extends \advanced_testcase {
    use offline_issuer;

    /** @var \stdClass Activity row. */
    private \stdClass $googlemeet;

    /** @var \stdClass Course module. */
    private \stdClass $cm;

    /** @var \context_module Module context. */
    private \context_module $context;

    /** @var \stdClass Editing teacher. */
    private \stdClass $teacher;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /** @var array Recording rows by name. */
    private array $recordings = [];

    /**
     * An activity with a class in progress, two later ones, and a visible class, a hidden class and a hidden extra recorded.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->configure_offline_issuer();
        set_config('enableai', 1, 'googlemeet');
        set_config('geminiapikey', 'test-key', 'googlemeet');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $module = $generator->create_module('googlemeet', ['course' => $course->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $module->id, $course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $generator->create_and_enrol($course, 'editingteacher');
        $this->student = $generator->create_and_enrol($course, 'student');

        $DB->delete_records('googlemeet_events', ['googlemeetid' => $module->id]);
        foreach ([-10 * MINSECS, 2 * DAYSECS, 9 * DAYSECS] as $offset) {
            $DB->insert_record('googlemeet_events', (object)['googlemeetid' => $module->id, 'eventdate' => time() + $offset,
                'duration' => HOURSECS, 'timemodified' => time()]);
        }
        $rows = ['Shown class' => ['main', 1], 'Hidden class' => ['main', 0], 'Hidden extra' => ['extra', 0]];
        foreach ($rows as $name => [$placement, $visible]) {
            $this->recordings[$name] = $generator->get_plugin_generator('mod_googlemeet')->create_recording([
                'googlemeetid' => $module->id, 'name' => $name, 'placement' => $placement, 'visible' => $visible,
                'createdtime' => 1792490400, 'duration' => '0:40:00',
                'recordingstart' => 1792490400, 'recordingend' => 1792490400 + 40 * MINSECS,
            ]);
        }
    }

    /**
     * Run a printer on a fresh page as a user.
     *
     * @param \stdClass $user Viewer.
     * @param callable $print Prints the markup.
     * @return \DOMXPath
     */
    private function page_as(\stdClass $user, callable $print): \DOMXPath {
        global $OUTPUT, $PAGE;
        $this->setUser($user);
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
        $PAGE->set_cm($this->cm);
        $PAGE->set_context($this->context);
        // The web renderer: the CLI one draws no icon.
        $OUTPUT = $PAGE->get_renderer('core', null, RENDERER_TARGET_GENERAL);
        ob_start();
        $print();
        $html = ob_get_clean();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        return new \DOMXPath($dom);
    }

    /**
     * The hero and the schedule.
     *
     * @return void
     */
    private function print_hero(): void {
        global $OUTPUT;
        echo $OUTPUT->render_from_template('mod_googlemeet/hero', hero::get_classroom_hero_context(
            $this->googlemeet,
            $this->cm,
            $this->context,
            schedule::get_upcoming_events($this->googlemeet->id, 3),
            true,
            schedule::get_upcoming_events($this->googlemeet->id, 0, true)
        ));
    }

    /**
     * The recordings panel in one of its views.
     *
     * @param string $view cards or list.
     * @return void
     */
    private function print_list(string $view): void {
        set_user_preference(\mod_googlemeet\privacy\provider::RECORDINGSVIEW_PREFERENCE, $view);
        recordings_list::print_recordings($this->googlemeet, $this->cm, $this->context);
    }

    /**
     * Predicate for one class of an element.
     *
     * @param string $class Class name.
     * @return string
     */
    private static function has(string $class): string {
        return '[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]';
    }

    /**
     * The visible text of an element.
     *
     * @param \DOMNode|null $node Element.
     * @return string
     */
    private static function text(?\DOMNode $node): string {
        return $node ? trim(preg_replace('/\s+/u', ' ', $node->textContent)) : '';
    }

    /**
     * A hidden class or extra says so in both views; the label waits, unseen, on a visible one, for the script to show.
     */
    public function test_hidden_recordings_say_so(): void {
        foreach (['cards', 'list'] as $view) {
            $xpath = $this->page_as($this->teacher, fn() => $this->print_list($view));
            foreach ($this->recordings as $name => $recording) {
                $label = $xpath->query('//*[@id="googlemeet-recording-' . $recording->id . '"]//*[@data-region="hidden-label"]');
                $this->assertSame(1, $label->length, "$view: $name");
                $this->assertSame(get_string('recording_hidden', 'googlemeet'), self::text($label->item(0)));
                $this->assertStringContainsString('googlemeet-status', $label->item(0)->getAttribute('class'));
                $this->assertSame((bool)$recording->visible, $label->item(0)->hasAttribute('hidden'), "$view: $name");
            }
            $student = $this->page_as($this->student, fn() => $this->print_list($view));
            $shown = '//*[@id="googlemeet-recording-' . $this->recordings['Shown class']->id . '"]';
            $this->assertSame(1, $student->query($shown)->length);
            $this->assertSame(0, $student->query('//*[@data-region="hidden-label"]')->length, $view);
        }
    }

    /**
     * The view and the order are links that say which is current, not radio buttons.
     */
    public function test_view_and_order_are_links(): void {
        foreach (['cards' => 0, 'list' => 1] as $view => $chosen) {
            $xpath = $this->page_as($this->teacher, fn() => $this->print_list($view));
            $this->assertSame(0, $xpath->query('//*[@role="radio" or @role="radiogroup"]')->length);
            $controls = $xpath->query('//*' . self::has('googlemeet-seg'));
            $this->assertSame(2, $controls->length);
            foreach ([0, $chosen] as $i => $current) {
                $this->assertNotSame('', $controls->item($i)->getAttribute('aria-label'));
                $cells = $xpath->query('./a[@href]', $controls->item($i));
                $this->assertSame(2, $cells->length);
                $this->assertSame('true', $cells->item($current)->getAttribute('aria-current'));
                $this->assertFalse($cells->item(1 - $current)->hasAttribute('aria-current'));
            }
            $icons = $xpath->query('.//i', $controls->item(1));
            $this->assertStringContainsString('fa-border-all', $icons->item(0)->getAttribute('class'));
            $this->assertStringContainsString('fa-list', $icons->item(1)->getAttribute('class'));
        }
    }

    /**
     * The class in progress is live in the schedule, and "Next" is the one after it.
     */
    public function test_the_schedule_marks_the_class_in_progress(): void {
        $xpath = $this->page_as($this->student, fn() => $this->print_hero());
        $rows = $xpath->query('//*' . self::has('googlemeet-schedule-row'));
        $labels = [];
        foreach ($rows as $row) {
            $labels[] = self::text($xpath->query('.//*' . self::has('googlemeet-status'), $row)->item(0));
        }
        $this->assertSame(
            [get_string('event_status_live', 'googlemeet'), get_string('schedule_next_badge', 'googlemeet'), ''],
            $labels
        );
    }

    /**
     * One form for a date in the hero, the schedule and the list, and the length of a recording once.
     */
    public function test_one_date_form_and_one_length(): void {
        $hero = $this->page_as($this->teacher, fn() => $this->print_hero());
        $upcoming = self::text($hero->query('//*' . self::has('googlemeet-hero-nextclass-row') . '/span')->item(0));
        $scheduled = $hero->query('//*' . self::has('googlemeet-schedule-date') . '/text()[normalize-space()]');
        $this->assertNotSame('', $upcoming);
        $this->assertSame($upcoming, self::text($scheduled->item(1)));

        $recording = $this->recordings['Shown class'];
        $date = \mod_googlemeet\local\recording_format::short_date((int)$recording->createdtime, 'strftimedmy');
        $minutes = get_string('event_time_minutes', 'googlemeet', 40);
        foreach (['cards', 'list'] as $view) {
            $xpath = $this->page_as($this->teacher, fn() => $this->print_list($view));
            $row = self::text($xpath->query('//*[@id="googlemeet-recording-' . $recording->id . '"]')->item(0));
            $this->assertStringContainsString($date, $row);
            $this->assertSame(1, substr_count($row, '0:40:00'), $row);
            $this->assertStringNotContainsString($minutes, $row);
        }
    }

    /**
     * No countdown is a live region; one region waits, empty, for the class to go live.
     */
    public function test_countdowns_are_silent(): void {
        global $DB;
        $DB->delete_records_select('googlemeet_events', 'eventdate < ?', [time()]);
        $DB->set_field('googlemeet_events', 'eventdate', time() + 10 * MINSECS);
        $xpath = $this->page_as($this->student, fn() => $this->print_hero());
        $this->assertSame(2, $xpath->query('//*[@data-googlemeet-countdown]')->length);
        $live = '//*[@data-googlemeet-countdown]/ancestor-or-self::*[@aria-live or @role="status"]';
        $this->assertSame(0, $xpath->query($live)->length);
        $regions = $xpath->query('//*[@role="status"]');
        $this->assertSame(1, $regions->length);
        $this->assertSame('', self::text($regions->item(0)));
        $this->assertNotSame('', $regions->item(0)->getAttribute('data-message'));
    }

    /**
     * Each AI panel has one status region, outside the panel so that closing it does not silence it, and no alert besides.
     */
    public function test_an_ai_panel_has_one_status_region(): void {
        $xpath = $this->page_as($this->teacher, fn() => $this->print_list('list'));
        $panels = $xpath->query('//*' . self::has('googlemeet-ai-panel'));
        $this->assertSame(2, $panels->length);
        foreach ($panels as $panel) {
            $this->assertSame(0, $xpath->query('.//*[@role="alert" or @role="status" or @aria-live]', $panel)->length);
            $region = '//*[@data-region="ai-status"][@data-recordingid="' . $panel->getAttribute('data-recordingid') . '"]';
            $this->assertSame(1, $xpath->query($region . '[@role="status"]')->length);
        }
    }

    /**
     * Under the page's heading, no heading skips a level on the activity page or on a recording's.
     */
    public function test_heading_levels_do_not_skip(): void {
        global $DB;
        $recording = $this->recordings['Shown class'];
        $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_ai_analysis([
            'recordingid' => $recording->id, 'summary' => 'Summary', 'keypoints' => '["One"]', 'topics' => '["Topic"]',
            'chapters' => '[{"title":"Opening","start":"00:00"},{"title":"Closing","start":"14:02"}]', 'reviewed' => 1,
        ]);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $recording->id]);
        $pages = [
            'activity' => function (): void {
                $this->print_hero();
                $this->print_list('list');
            },
            'recording' => fn() => recording_hub::print_recording_hub($this->googlemeet, $this->cm, $this->context, $row),
        ];
        foreach ($pages as $name => $print) {
            foreach ([$this->teacher, $this->student] as $user) {
                $xpath = $this->page_as($user, $print);
                $previous = 1;
                $headings = $xpath->query('//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]'
                    . '[not(ancestor::*' . self::has('modal') . ')]');
                $this->assertGreaterThan(2, $headings->length, $name);
                foreach ($headings as $heading) {
                    $level = (int)substr($heading->nodeName, 1);
                    $this->assertLessThanOrEqual($previous + 1, $level, $name . ': ' . self::text($heading));
                    $previous = $level;
                }
            }
        }
    }

    /**
     * Every dialogue has a title it is named by, and every field in it a name of its own.
     */
    public function test_dialogues_and_their_fields_have_names(): void {
        $row = $this->recordings['Shown class'];
        $pages = [
            fn() => $this->print_list('list'),
            fn() => recording_hub::print_recording_hub($this->googlemeet, $this->cm, $this->context, $row),
        ];
        foreach ($pages as $print) {
            $xpath = $this->page_as($this->teacher, $print);
            $dialogues = $xpath->query('//*[@role="dialog"]');
            $this->assertSame(1, $dialogues->length);
            $title = $xpath->query('//*[@id="' . $dialogues->item(0)->getAttribute('aria-labelledby') . '"]');
            $this->assertNotSame('', self::text($title->item(0)));
            $names = [];
            foreach ($xpath->query('.//input[not(@type="hidden")] | .//textarea | .//select', $dialogues->item(0)) as $field) {
                $label = $xpath->query('//label[@for="' . $field->getAttribute('id') . '"]')->item(0);
                $name = $field->getAttribute('aria-label') ?: self::text($label);
                $this->assertGreaterThan(1, \core_text::strlen($name), $field->getAttribute('class'));
                $names[] = $name;
            }
            $this->assertSame($names, array_unique($names));
        }
    }

    /**
     * What a state label or a bar means is on an element that is read, not on a plain box.
     */
    public function test_labels_are_on_elements_that_are_read(): void {
        global $DB;
        $recording = $this->recordings['Shown class'];
        $DB->insert_record('googlemeet_recording_progress', (object)['recordingid' => $recording->id,
            'userid' => $this->student->id, 'watchedseconds' => 190, 'timecreated' => time(), 'timemodified' => time()]);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $recording->id]);
        $status = get_string('recording_progress_aria', 'googlemeet', get_string('recording_progress_partial', 'googlemeet'));
        $pages = [
            'hero' => fn() => $this->print_hero(),
            'cards' => fn() => $this->print_list('cards'),
            'list' => fn() => $this->print_list('list'),
            'recording' => fn() => recording_hub::print_recording_hub($this->googlemeet, $this->cm, $this->context, $row),
        ];
        foreach ($pages as $name => $print) {
            $xpath = $this->page_as($this->student, $print);
            $this->assertSame(0, $xpath->query('//div[@aria-label][not(@role)] | //span[@aria-label][not(@role)]')->length, $name);
            $read = $xpath->query('//*[@data-region="viewing-status"]//*' . self::has('visually-hidden'));
            $this->assertSame($status, self::text($read->item(0)), $name);
            $bar = $xpath->query('//*[@role="progressbar"][@aria-valuetext!=""]')->item(0);
            $this->assertNotSame('', $bar->getAttribute('aria-label'), $name);
        }
    }

    /**
     * A recording's name stays inside the label of its "Actions" button: no word of it becomes an attribute.
     */
    public function test_a_name_adds_no_attribute_to_the_actions_button(): void {
        global $DB;
        $name = 'x hidden onfocus=alert(1) "quoted" & <b>';
        $recording = $this->recordings['Hidden extra'];
        foreach ([$recording->id, $this->recordings['Shown class']->id] as $id) {
            $DB->set_field('googlemeet_recordings', 'name', $name, ['id' => $id]);
        }
        $xpath = $this->page_as($this->teacher, fn() => $this->print_list('list'));
        $plain = $xpath->query('//*[@id="googlemeet-row-actions-' . $this->recordings['Hidden class']->id . '"]')->item(0);
        $expected = array_map(static fn($attribute) => $attribute->nodeName, iterator_to_array($plain->attributes, false));
        foreach ([$recording->id, $this->recordings['Shown class']->id] as $id) {
            $button = $xpath->query('//*[@id="googlemeet-row-actions-' . $id . '"]')->item(0);
            $name = '//*[@id="googlemeet-recording-' . $id . '"]//*' . self::has('recording-name-text');
            $title = self::text($xpath->query($name)->item(0));
            $attributes = array_map(static fn($attribute) => $attribute->nodeName, iterator_to_array($button->attributes, false));
            $this->assertSame($expected, $attributes);
            $this->assertNotContains('hidden', $attributes);
            $this->assertSame(get_string('list_actions_aria', 'googlemeet', $title), $button->getAttribute('aria-label'));
        }
    }
}
