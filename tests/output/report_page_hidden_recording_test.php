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

use mod_googlemeet\local\report_builder;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The viewing report of an activity that has a hidden recording.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(report_page::class)]
final class report_page_hidden_recording_test extends \advanced_testcase {
    /**
     * The page renders and marks the hidden column; a string core lacks would call debugging() here,
     * which is an error page on a site with developer debugging.
     */
    public function test_report_renders_with_a_hidden_recording(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $googlemeet = $gen->create_module('googlemeet', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $gen->create_and_enrol($course, 'student');
        $plugingen = $gen->get_plugin_generator('mod_googlemeet');
        $plugingen->create_recording(['googlemeetid' => $googlemeet->id, 'name' => 'Seen by students']);
        $plugingen->create_recording(['googlemeetid' => $googlemeet->id, 'name' => 'Kept back', 'visible' => 0]);
        $PAGE->set_url('/mod/googlemeet/report.php', ['id' => $cm->id]);

        $builder = new report_builder($googlemeet, $cm, $context);
        $page = new report_page($builder->build(0), $googlemeet, $cm, $context, [
            'groupid' => 0, 'groups' => [], 'inactive' => false, 'page' => 0, 'perpage' => 50,
        ], $builder->get_identity_fields());
        $renderer = $PAGE->get_renderer('core');
        $html = $renderer->render_from_template('mod_googlemeet/report_page', $page->export_for_template($renderer));

        $this->assertDebuggingNotCalled();
        $this->assertSame(1, substr_count($html, get_string('hiddenfromstudents')));
        $this->assertStringNotContainsString('[[', $html);
    }
}
