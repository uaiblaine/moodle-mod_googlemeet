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

namespace mod_googlemeet\external;

use core_external\external_api;
use mod_googlemeet\event\recording_updated;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * mod_googlemeet_set_recording_placement: a teacher moves a recording between the class
 * recordings and the other videos of the meeting.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(set_recording_placement::class)]
#[CoversClass(recording_updated::class)]
final class set_recording_placement_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private $course;
    /** @var \stdClass Course module. */
    private $cm;
    /** @var \context_module Module context. */
    private $context;
    /** @var \stdClass Editing teacher. */
    private $teacher;
    /** @var \mod_googlemeet_generator Plugin generator. */
    private $generator;
    /** @var \stdClass A hidden extra of the activity. */
    private $extra;

    /**
     * Course open to guests, an activity with a hidden extra, and an editing teacher, who acts.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['courseid' => $this->course->id, 'enrol' => 'guest']);
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $this->course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $this->extra = $this->generator->create_recording([
            'googlemeetid' => $gm->id,
            'placement' => 'extra',
            'visible' => 0,
        ]);
        $this->setUser($this->teacher);
    }

    /**
     * Call the service the way the AJAX layer does.
     *
     * @param int $recordingid Recording id.
     * @param string $placement main or extra.
     * @param int|null $cmid Course module id (default: the activity's).
     * @return array call_external_function() result.
     */
    private function call(int $recordingid, string $placement, ?int $cmid = null): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function('mod_googlemeet_set_recording_placement', [
            'coursemoduleid' => $cmid ?? (int)$this->cm->id,
            'recordingid' => $recordingid,
            'placement' => $placement,
        ]);
    }

    /**
     * Placement, manual flag and visibility of a recording.
     *
     * @param int $id Recording id.
     * @return array [placement, placementmanual, visible]
     */
    private function state(int $id): array {
        global $DB;
        $row = $DB->get_record('googlemeet_recordings', ['id' => $id], 'placement, placementmanual, visible', MUST_EXIST);
        return [$row->placement, (int)$row->placementmanual, (int)$row->visible];
    }

    /**
     * The changed fields the recording_updated events of a sink name, in order.
     *
     * @param \phpunit_event_sink $sink Sink.
     * @param int $recordingid Expected objectid of every event.
     * @return string[]
     */
    private function updated_fields(\phpunit_event_sink $sink, int $recordingid): array {
        $fields = [];
        foreach ($sink->get_events() as $event) {
            if ($event instanceof recording_updated) {
                $this->assertSame($recordingid, (int)$event->objectid);
                $this->assertSame((int)$this->context->id, (int)$event->contextid);
                $fields[] = $event->other['field'];
            }
        }
        return $fields;
    }

    /**
     * Promoting a hidden extra shows it and marks the placement manual; demoting hides it again.
     * Each call logs the placement, and the visibility it changed.
     */
    public function test_teacher_promotes_and_demotes(): void {
        $sink = $this->redirectEvents();
        $result = $this->call((int)$this->extra->id, 'main');
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame(['placement' => 'main', 'visible' => true], $result['data']);
        $this->assertSame(['main', 1, 1], $this->state((int)$this->extra->id));
        $this->assertSame(['placement', 'visible'], $this->updated_fields($sink, (int)$this->extra->id));
        $sink->close();

        $sink = $this->redirectEvents();
        $result = $this->call((int)$this->extra->id, 'extra');
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame(['extra', 1, 0], $this->state((int)$this->extra->id));
        $this->assertSame(['placement', 'visible'], $this->updated_fields($sink, (int)$this->extra->id));
        $sink->close();

        // Demoting an already hidden extra changes no visibility: one event.
        $sink = $this->redirectEvents();
        $this->assertFalse($this->call((int)$this->extra->id, 'extra')['error']);
        $this->assertSame(['placement'], $this->updated_fields($sink, (int)$this->extra->id));
        $sink->close();
    }

    /**
     * Asking for the placement a recording already has keeps the teacher's own show or hide decision.
     */
    public function test_same_placement_keeps_a_hidden_recording_hidden(): void {
        global $DB;

        // The precondition: the promote call does show the extra (the force is on).
        $this->assertFalse($this->call((int)$this->extra->id, 'main')['error']);
        $this->assertSame(['main', 1, 1], $this->state((int)$this->extra->id));

        // The teacher hides that class recording by hand; a later "main" call must not show it again.
        $DB->set_field('googlemeet_recordings', 'visible', 0, ['id' => $this->extra->id]);
        $result = $this->call((int)$this->extra->id, 'main');
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame(['placement' => 'main', 'visible' => false], $result['data']);
        $this->assertSame(['main', 1, 0], $this->state((int)$this->extra->id));
    }

    /**
     * A student lacks mod/googlemeet:editrecording: refused, nothing written, nothing logged.
     */
    public function test_student_is_refused(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $sink = $this->redirectEvents();
        $result = $this->call((int)$this->extra->id, 'main');
        $this->assertTrue($result['error']);
        $this->assertSame('nopermissions', $result['exception']->errorcode);
        $this->assertSame(['extra', 0, 0], $this->state((int)$this->extra->id));
        $this->assertSame([], $this->updated_fields($sink, (int)$this->extra->id));
        $sink->close();
    }

    /**
     * A recording of another activity is not found through this activity's course module, even
     * for a teacher of both.
     */
    public function test_recording_of_another_activity_is_rejected(): void {
        $other = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $foreign = $this->generator->create_recording(['googlemeetid' => $other->id, 'placement' => 'extra', 'visible' => 0]);

        $result = $this->call((int)$foreign->id, 'main');
        $this->assertTrue($result['error']);
        $this->assertSame('recordingnotfound', $result['exception']->errorcode);
        $this->assertSame(['extra', 0, 0], $this->state((int)$foreign->id));

        // Control: through its own activity the same call succeeds.
        $othercm = get_coursemodule_from_instance('googlemeet', $other->id, $this->course->id, false, MUST_EXIST);
        $this->assertFalse($this->call((int)$foreign->id, 'main', (int)$othercm->id)['error']);
        $this->assertSame(['main', 1, 1], $this->state((int)$foreign->id));
    }

    /**
     * The guest, who may view the activity, is refused as the guest.
     */
    public function test_guest_is_refused(): void {
        $this->setGuestUser();
        // Precondition: the guest gets past validate_context(), so the refusal is the service's own.
        $this->assertTrue(has_capability('mod/googlemeet:view', $this->context));

        $sink = $this->redirectEvents();
        $result = $this->call((int)$this->extra->id, 'main');
        $this->assertTrue($result['error']);
        $this->assertSame('guestsarenotallowed', $result['exception']->errorcode);
        $this->assertSame(['extra', 0, 0], $this->state((int)$this->extra->id));
        $this->assertSame([], $this->updated_fields($sink, (int)$this->extra->id));
        $sink->close();
    }

    /**
     * A placement other than main or extra is refused before anything is written.
     */
    public function test_unknown_placement_is_refused(): void {
        $result = $this->call((int)$this->extra->id, 'trash');
        $this->assertTrue($result['error']);
        $this->assertSame('invalidparameter', $result['exception']->errorcode);
        $this->assertSame(['extra', 0, 0], $this->state((int)$this->extra->id));
    }
}
