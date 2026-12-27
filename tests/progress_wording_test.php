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

use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\facts;
use mod_googlemeet\local\recording_progress;
use mod_googlemeet\output\hero;
use mod_googlemeet\output\participation_student_page;
use mod_googlemeet\output\recording_hub;
use mod_googlemeet\output\recordings_list;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/offline_issuer.php');

/**
 * A started recording says what is left to count as viewed, never a percentage of the video.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_progress::class)]
#[CoversClass(hero::class)]
#[CoversClass(recording_hub::class)]
#[CoversClass(recordings_list::class)]
#[CoversClass(participation_student_page::class)]
final class progress_wording_test extends \advanced_testcase {
    use offline_issuer;

    /**
     * What is left follows the watched rule: 8 minutes, or 60 % of a short recording.
     */
    public function test_minutes_left(): void {
        $this->resetAfterTest();
        $state = static fn(string $duration, int $watched, array $flags = []) => recording_progress::recording_progress_state(
            (object)['duration' => $duration],
            (object)($flags + ['watchedseconds' => $watched, 'completed' => 0, 'markedviewed' => 0])
        );
        $left = static fn(int $n) => $n === 1 ? get_string('recording_progress_left_one', 'googlemeet', $n)
            : get_string('recording_progress_left', 'googlemeet', $n);

        $this->assertSame($left(5), $state('1:00:00', 190)['progressleftlabel']);
        $this->assertSame($left(1), $state('1:00:00', 479)['progressleftlabel']);
        $this->assertSame($left(2), $state('5:00', 90)['progressleftlabel']);
        $this->assertSame(39, $state('1:00:00', 190)['progresspct'], 'The bar keeps measuring the rule.');
        $this->assertSame('', $state('1:00:00', 0)['progressleftlabel']);
        $this->assertSame('', $state('1:00:00', 600, ['completed' => 1])['progressleftlabel']);
        $this->assertSame('', $state('1:00:00', 60, ['markedviewed' => 1])['progressleftlabel']);
    }

    /**
     * Hero, list in both views, recording page and teacher report say it, and none prints the percentage.
     */
    public function test_pages(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->configure_offline_issuer();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $module = $generator->create_module('googlemeet', ['course' => $course->id]);
        $googlemeet = $DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('googlemeet', $module->id, $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $student = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $recording = $generator->get_plugin_generator('mod_googlemeet')->create_recording(['googlemeetid' => $module->id]);
        $DB->insert_record('googlemeet_recording_progress', (object)['recordingid' => $recording->id, 'userid' => $student->id,
            'watchedseconds' => 190, 'completed' => 0, 'timecreated' => time(), 'timemodified' => time()]);
        $left = get_string('recording_progress_left', 'googlemeet', 5);

        $render = function (callable $print) use ($cm, $context): string {
            global $PAGE;
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $cm->id]);
            $PAGE->set_cm($cm);
            $PAGE->set_context($context);
            ob_start();
            $print();
            return ob_get_clean();
        };
        $list = static fn() => recordings_list::print_recordings($googlemeet, $cm, $context);
        $pages = [];
        $this->setUser($student);
        $pages['hero'] = $render(function () use ($googlemeet, $cm, $context): void {
            global $OUTPUT;
            echo $OUTPUT->render_from_template(
                'mod_googlemeet/hero',
                hero::get_classroom_hero_context($googlemeet, $cm, $context, [], true)
            );
        });
        $pages['list'] = $render($list);
        set_user_preference(privacy\provider::RECORDINGSVIEW_PREFERENCE, 'cards');
        $pages['cards'] = $render($list);
        $pages['page'] = $render(static fn() => recording_hub::print_recording_hub($googlemeet, $cm, $context, $recording));
        foreach ($pages as $name => $html) {
            $this->assertStringContainsString('aria-valuetext="' . $left . '"', $html, $name);
            $this->assertStringContainsString(get_string('recording_progress_partial', 'googlemeet'), $html, $name);
            $this->assertStringContainsString(s(get_string('recording_progress_meter', 'googlemeet')), $html, $name);
            $this->assertDoesNotMatchRegularExpression('/>\s*39\s*%?\s*</', $html, $name);
        }

        $this->setUser($teacher);
        $facts = new facts($googlemeet, $cm, $context);
        $page = new participation_student_page($facts, new criteria(), $facts->students()[$student->id]);
        $html = $render(function () use ($page): void {
            global $OUTPUT;
            echo $OUTPUT->render_from_template('mod_googlemeet/participation_student_page', $page->export_for_template($OUTPUT));
        });
        $this->assertStringContainsString($left, $html);
        $this->assertDoesNotMatchRegularExpression('/>\s*39\s*%?\s*</', $html);
        $this->assertStringNotContainsString('39%', $html);
    }
}
