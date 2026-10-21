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

use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\recordings;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The sync places each recording as a class recording or another video of the meeting (stage M8).
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recordings::class)]
#[CoversClass(recording_locator::class)]
final class recording_placement_sync_test extends \advanced_testcase {
    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var int Session start, two days ago on the hour. */
    private $t0;

    /** @var int The one-hour session's id. */
    private $sessionid;

    /**
     * An activity with one past one-hour session; the admin syncs.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ai_autogenerate', 0, 'googlemeet');

        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $this->t0 = intdiv(time() - 2 * DAYSECS, HOURSECS) * HOURSECS;
        $this->sessionid = (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => $gm->id,
            'eventdate' => $this->t0,
            'duration' => HOURSECS,
            'timemodified' => $this->t0,
        ]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
    }

    /**
     * A Drive file as the sync pipeline hands it to sync_recordings().
     *
     * @param string $id Drive id.
     * @param int $start Recorded start (0 = unknown, a name-search file).
     * @param int $end Recorded end.
     * @return \stdClass
     */
    private function file(string $id, int $start = 0, int $end = 0): \stdClass {
        $file = (object)[
            'recordingId' => $id,
            'name' => 'Class - ' . $id,
            'createdTime' => $start ?: $this->t0,
            'duration' => '40:00',
            'webViewLink' => "https://drive.google.com/file/d/{$id}/view",
        ];
        if ($start > 0) {
            $file->source = recording_locator::SOURCE_MEETAPI;
            $file->sessionid = $this->sessionid;
            $file->conferencerecord = 'conferenceRecords/' . $id;
            $file->recordingstart = $start;
            $file->recordingend = $end;
        }
        return $file;
    }

    /**
     * Stored row of a Drive id.
     *
     * @param string $id Drive id.
     * @return \stdClass
     */
    private function row(string $id): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet_recordings', ['recordingid' => $id], '*', MUST_EXIST);
    }

    /**
     * A recording inside the schedule is inserted as a visible class recording; one after the
     * schedule and one too short are inserted as hidden extras; a name-search file without a span
     * stays a visible class recording.
     */
    public function test_sync_stores_an_extra_hidden_and_a_main_visible(): void {
        $t0 = $this->t0;
        recordings::sync_recordings($this->googlemeet->id, [
            $this->file('in', $t0 + 5 * MINSECS, $t0 + 50 * MINSECS),
            $this->file('after', $t0 + 2 * HOURSECS, $t0 + 2 * HOURSECS + 20 * MINSECS),
            $this->file('short', $t0 + 10 * MINSECS, $t0 + 10 * MINSECS + 40),
            $this->file('byname'),
        ]);

        $this->assertSame(['main', 1], [$this->row('in')->placement, (int)$this->row('in')->visible]);
        $this->assertSame(['extra', 0], [$this->row('after')->placement, (int)$this->row('after')->visible]);
        $this->assertSame(['extra', 0], [$this->row('short')->placement, (int)$this->row('short')->visible]);
        $this->assertSame(['main', 1], [$this->row('byname')->placement, (int)$this->row('byname')->visible]);
        $this->assertSame(0, (int)$this->row('after')->placementmanual);
    }

    /**
     * The threshold comes from googlemeet/extraminutes.
     */
    public function test_sync_reads_the_extra_minutes_setting(): void {
        set_config('extraminutes', 0, 'googlemeet');
        recordings::sync_recordings($this->googlemeet->id, [
            $this->file('short', $this->t0 + 10 * MINSECS, $this->t0 + 10 * MINSECS + 40),
        ]);
        $this->assertSame('main', $this->row('short')->placement);
    }

    /**
     * An existing name-search row that a later Meet match gives a span outside the schedule
     * becomes an extra; its visibility is left as it was (only an insert starts hidden).
     */
    public function test_filled_span_recomputes_the_placement(): void {
        recordings::sync_recordings($this->googlemeet->id, [$this->file('late')]);
        $this->assertSame(['main', 1], [$this->row('late')->placement, (int)$this->row('late')->visible]);

        recordings::sync_recordings($this->googlemeet->id, [
            $this->file('late', $this->t0 + 3 * HOURSECS, $this->t0 + 3 * HOURSECS + 30 * MINSECS),
        ]);
        $row = $this->row('late');
        $this->assertSame((int)$this->t0 + 3 * HOURSECS, (int)$row->recordingstart);
        $this->assertSame('extra', $row->placement);
        $this->assertSame(1, (int)$row->visible);
    }

    /**
     * A row a teacher placed is never recomputed, while the same row without the manual flag is.
     */
    public function test_teacher_placement_is_never_recomputed(): void {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        foreach (['placed' => 1, 'control' => 0] as $id => $manual) {
            $generator->create_recording([
                'googlemeetid' => $this->googlemeet->id,
                'recordingid' => $id,
                'placement' => 'main',
                'placementmanual' => $manual,
            ]);
        }
        $span = [$this->t0 + 3 * HOURSECS, $this->t0 + 3 * HOURSECS + 30 * MINSECS];
        recordings::sync_recordings($this->googlemeet->id, [
            $this->file('placed', ...$span),
            $this->file('control', ...$span),
        ]);

        $this->assertSame('extra', $this->row('control')->placement, 'Control: the incoming span demotes an unplaced row.');
        $this->assertSame('main', $this->row('placed')->placement);
        $this->assertSame(1, (int)$this->row('placed')->placementmanual);
    }

    /**
     * placement_update() changes nothing unless the session or the span is being filled.
     */
    public function test_placement_update_needs_a_lookup_change(): void {
        $sessions = [$this->sessionid => ['start' => $this->t0, 'end' => $this->t0 + HOURSECS]];
        $existing = (object)[
            'placement' => 'main',
            'placementmanual' => 0,
            'sessionid' => $this->sessionid,
            'recordingstart' => $this->t0 + 3 * HOURSECS,
            'recordingend' => $this->t0 + 4 * HOURSECS,
        ];
        $this->assertSame([], recordings::placement_update($existing, ['notestext' => 'x'], $sessions, 2));
        $this->assertSame(
            ['placement' => 'extra'],
            recordings::placement_update($existing, ['recordingend' => $this->t0 + 4 * HOURSECS + 1], $sessions, 2)
        );
        $existing->placementmanual = 1;
        $this->assertSame([], recordings::placement_update($existing, ['recordingend' => $this->t0 + 5 * HOURSECS], $sessions, 2));
    }
}
