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

use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\facts;
use mod_googlemeet\local\participation\table;

/**
 * An activity with classes, recordings and people, to say who did what in it.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait participation_fixture {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;

    /** @var \stdClass Course-module. */
    private \stdClass $cm;

    /** @var \context_module Context of the activity. */
    private \context_module $context;

    /** @var int Now: a Wednesday, 16 December 2026, 12:00 UTC. */
    private int $now = 1797422400;

    /**
     * Create the course and the activity, with the attendance on in the site and in the activity.
     *
     * @param array $course Fields of the course.
     * @return void
     */
    private function create_activity(array $course = []): void {
        global $DB;

        $this->resetAfterTest();
        $this->setTimezone('UTC');
        $this->mock_clock_with_frozen($this->now);
        set_config('attendanceenabled', 1, 'googlemeet');
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course($course);
        $module = $generator->create_module('googlemeet', ['course' => $this->course->id, 'name' => 'Live class']);
        $DB->set_field('googlemeet', 'attendanceenabled', 1, ['id' => $module->id]);
        // The classes the generator makes belong to today: each test says its own.
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $module->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $module->id, $this->course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
    }

    /**
     * Enrol somebody, 100 days before now unless said.
     *
     * @param string $name First and last name.
     * @param string $role Role in the course.
     * @param int|null $since When the enrolment was made.
     * @return \stdClass User.
     */
    private function enrol(string $name, string $role = 'student', ?int $since = null): \stdClass {
        global $DB;

        [$first, $last] = explode(' ', $name, 2);
        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role, [
            'firstname' => $first,
            'lastname' => $last,
            'email' => \core_text::strtolower($first) . '@example.com',
        ]);
        $DB->set_field('user_enrolments', 'timecreated', $since ?? $this->now - 100 * DAYSECS, ['userid' => $user->id]);
        return $user;
    }

    /**
     * Create a class of an hour.
     *
     * @param int $days How many days before now it started.
     * @param string|null $status State of the reading of its attendance, null for never asked.
     * @return int Session id.
     */
    private function session(int $days, ?string $status = service::STATUS_DONE): int {
        global $DB;

        $id = (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => $this->googlemeet->id, 'eventdate' => $this->now - $days * DAYSECS, 'duration' => HOURSECS,
            'timemodified' => $this->now,
        ]);
        if ($status !== null) {
            $DB->insert_record('googlemeet_attendance_sync', (object)[
                'googlemeetid' => $this->googlemeet->id, 'eventid' => $id, 'status' => $status, 'timemodified' => $this->now,
            ]);
        }
        return $id;
    }

    /**
     * Put somebody in a class.
     *
     * @param int $sessionid Session id.
     * @param int $userid User id, 0 for a participant nobody was matched to.
     * @param int $minutes Time in it.
     * @param int $late Minutes after its start.
     * @param string $matchedby How the participant was matched.
     * @return int Attendance id.
     */
    private function attend(int $sessionid, int $userid, int $minutes = 60, int $late = 0, string $matchedby = 'name'): int {
        global $DB;

        static $account = 0;
        $account++;
        $start = (int)$DB->get_field('googlemeet_events', 'eventdate', ['id' => $sessionid], MUST_EXIST) + $late * MINSECS;
        return (int)$DB->insert_record('googlemeet_attendance', (object)[
            'googlemeetid' => $this->googlemeet->id, 'eventid' => $sessionid, 'userid' => $userid,
            'displayname' => 'Account ' . $account, 'googleuserid' => 'users/' . $account, 'participanttype' => 'signedin',
            'matchedby' => $userid || $matchedby === service::MATCH_ERASED ? $matchedby : '', 'timejoined' => $start,
            'timeleft' => $start + $minutes * MINSECS, 'durationseconds' => $minutes * MINSECS, 'sessions' => 1,
            'timecreated' => $this->now, 'timemodified' => $this->now,
        ]);
    }

    /**
     * Create the recording of a class: ten minutes, of which six count as watched.
     *
     * @param int $sessionid Session id, 0 for none.
     * @param array $fields Other fields.
     * @return int Recording id.
     */
    private function recording(int $sessionid, array $fields = []): int {
        global $DB;

        $created = $sessionid ? (int)$DB->get_field('googlemeet_events', 'eventdate', ['id' => $sessionid], MUST_EXIST)
            : $this->now - 50 * DAYSECS;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $recording = $generator->create_recording($fields + [
            'googlemeetid' => $this->googlemeet->id, 'duration' => '00:10:00', 'createdtime' => $created,
        ]);
        $DB->set_field('googlemeet_recordings', 'sessionid', $sessionid ?: null, ['id' => $recording->id]);
        return (int)$recording->id;
    }

    /**
     * Store what somebody watched of a recording of ten minutes.
     *
     * @param int $recordingid Recording id.
     * @param int $userid User id.
     * @param int $seconds Seconds watched: 360 count.
     * @param int $days How many days before now it was.
     * @param bool $marked Whether they marked it as viewed.
     * @return void
     */
    private function watch(int $recordingid, int $userid, int $seconds = 360, int $days = 1, bool $marked = false): void {
        global $DB;

        $DB->insert_record('googlemeet_recording_progress', (object)[
            'recordingid' => $recordingid, 'userid' => $userid, 'watchedseconds' => $seconds,
            'completed' => (int)($seconds >= 360), 'markedviewed' => (int)$marked,
            'timecreated' => $this->now - $days * DAYSECS, 'timemodified' => $this->now - $days * DAYSECS,
        ]);
    }

    /**
     * The facts, as the current user reads them.
     *
     * @return facts
     */
    private function facts(): facts {
        return new facts($this->googlemeet, $this->cm, $this->context, $this->now);
    }

    /**
     * A table, as the current user reads it.
     *
     * @param array $params Request parameters.
     * @return table
     */
    private function table(array $params = []): table {
        return table::of($this->facts(), new criteria($params));
    }

    /**
     * Open a script of the plugin as a request would.
     *
     * @param string $script File name.
     * @param array $get Query parameters besides the id.
     * @param array $post Posted fields; the session key goes with them.
     * @return string The page.
     */
    private function open(string $script, array $get = [], array $post = []): string {
        // The script runs in the scope of this method and reads these as its globals.
        global $CFG, $DB, $OUTPUT, $PAGE, $SESSION, $SITE, $USER, $COURSE;

        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        $_GET = ['id' => $this->cm->id] + $get;
        $_POST = $post ? $post + ['sesskey' => sesskey()] : [];
        $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
        ob_start();
        try {
            require($CFG->dirroot . '/mod/googlemeet/' . $script);
            return ob_get_contents();
        } finally {
            ob_end_clean();
            $_GET = [];
            $_POST = [];
        }
    }

    /**
     * Whether a script of the plugin sends the reader elsewhere. Core tells a test that it does, and not where to.
     *
     * @param string $script File name.
     * @param array $get Query parameters besides the id.
     * @param array $post Posted fields.
     * @return bool
     */
    private function redirects(string $script, array $get = [], array $post = []): bool {
        try {
            $this->open($script, $get, $post);
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode, $e->getMessage());
            return true;
        }
        return false;
    }
}
