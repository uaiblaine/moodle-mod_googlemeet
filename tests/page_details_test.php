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

use mod_googlemeet\local\reminders;
use mod_googlemeet\local\view_page;
use mod_googlemeet\output\recording_hub;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Small rules of the pages: the room link without a key, a double subscription, one escape, one expansion.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(view_page::class)]
#[CoversClass(reminders::class)]
#[CoversClass(recording_hub::class)]
final class page_details_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;

    /** @var \stdClass Course module. */
    private \stdClass $cm;

    /**
     * An activity.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $this->course->id, false, MUST_EXIST);
    }

    /**
     * Request enter.php.
     *
     * @param array $params Request parameters besides the id.
     * @return array [error code it ended with, room entries logged]
     */
    private function enter(array $params): array {
        // The page runs in this method's scope and reads these as its globals.
        global $CFG, $DB, $OUTPUT, $PAGE, $SESSION, $SITE, $USER, $COURSE;

        $PAGE = new \moodle_page();
        $_GET = ['id' => $this->cm->id] + $params;
        $sink = $this->redirectEvents();
        $code = '';
        try {
            require($CFG->dirroot . '/mod/googlemeet/enter.php');
        } catch (\moodle_exception $e) {
            $code = $e->errorcode;
        } finally {
            $_GET = [];
        }
        $logged = array_filter($sink->get_events(), static fn($event) => $event instanceof event\room_entered);
        $sink->close();
        return [$code, count($logged)];
    }

    /**
     * A link to the room without the key, or with a wrong one, still reaches the room and logs nothing.
     */
    public function test_the_room_link_works_without_a_key(): void {
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $this->assertSame(['redirecterrordetected', 0], $this->enter([]));
        $this->assertSame(['redirecterrordetected', 0], $this->enter(['sesskey' => 'wrong']));
        $this->assertSame(['redirecterrordetected', 1], $this->enter(['sesskey' => sesskey()]));
    }

    /**
     * Two subscriptions sent at once end as one, with no error for the second.
     */
    public function test_two_subscriptions_at_once_are_one(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $gmid = (int)$this->googlemeet->id;
        view_page::add_subscription($gmid, (int)$user->id);
        view_page::add_subscription($gmid, (int)$user->id);
        $this->assertSame(1, $DB->count_records('googlemeet_recording_subs', ['googlemeetid' => $gmid]));
    }

    /**
     * The stored error of an analysis is escaped once on the hub.
     */
    public function test_the_analysis_error_is_escaped_once(): void {
        global $DB, $PAGE;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $recording = $generator->create_recording(['googlemeetid' => $this->googlemeet->id]);
        $generator->create_ai_analysis([
            'recordingid' => $recording->id, 'status' => 'failed', 'error' => 'Quota <b>spent</b> & "gone"',
        ]);
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        $context = \context_module::instance($this->cm->id);
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id, 'recording' => $recording->id]);
        $PAGE->set_cm($this->cm);
        $PAGE->set_context($context);
        ob_start();
        recording_hub::print_recording_hub($this->googlemeet, $this->cm, $context, $recording);
        $html = ob_get_clean();
        $this->assertStringContainsString('Quota &lt;b&gt;spent&lt;/b&gt; &amp; &quot;gone&quot;', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
    }

    /**
     * A name that reads like a placeholder is printed as it is; the template's own placeholders are filled.
     */
    public function test_a_reminder_fills_only_the_placeholders_of_the_template(): void {
        set_config('emailcontent', '<p>%userfirstname% %userlastname%: %googlemeetname% in %coursename%, %cmid%</p>', 'googlemeet');
        $user = $this->getDataGenerator()->create_user(['firstname' => '%userlastname%', 'lastname' => '%cmid%']);
        $html = reminders::get_messagehtml($user, (object)[
            'eventdate' => time(), 'duration' => HOURSECS, 'cmid' => 77, 'coursename' => 'Course %url%',
            'googlemeetname' => 'Class %coursename%',
        ]);
        $this->assertSame('<p>%userlastname% %cmid%: Class %coursename% in Course %url%, 77</p>', $html);
    }
}
