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

/**
 * A course with two groups and the activity of one of them.
 *
 * The people, by their key in {@see self::$people}: student and teacher (who edits nothing) are in the group Morning, for
 * which the activity is; otherstudent and otherteacher are in the group Evening; editing is an editing teacher in no
 * group, who sees all of them.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait group_activity {
    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass[] morning, evening. */
    private $groups = [];

    /** @var \stdClass[] Key => user. */
    private $people = [];

    /** @var \stdClass Activity record. */
    private $googlemeet;

    /** @var \stdClass Its course module. */
    private $cm;

    /** @var \context_module Its context. */
    private $context;

    /**
     * Make them. The administrator is the current user afterwards.
     *
     * @param array $activity Fields of the activity over the ones of a room typed by hand and a class tomorrow.
     * @return void
     */
    protected function build_group_activity(array $activity = []): void {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        foreach (['morning', 'evening'] as $name) {
            $this->groups[$name] = $gen->create_group(['courseid' => $this->course->id, 'name' => ucfirst($name)]);
        }
        $places = [
            'student' => ['student', 'morning'],
            'otherstudent' => ['student', 'evening'],
            'teacher' => ['teacher', 'morning'],
            'otherteacher' => ['teacher', 'evening'],
            'editing' => ['editingteacher', null],
        ];
        foreach ($places as $key => [$role, $group]) {
            $fields = ['email' => "{$key}@example.com", 'firstname' => $key];
            $this->people[$key] = $gen->create_and_enrol($this->course, $role, $fields);
            if ($group) {
                $gen->create_group_member(['groupid' => $this->groups[$group]->id, 'userid' => $this->people[$key]->id]);
            }
        }
        $this->googlemeet = $this->add_activity($activity + ['groupid' => $this->groups['morning']->id]);
        $this->cm = get_coursemodule_from_instance('googlemeet', $this->googlemeet->id, $this->course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
    }

    /**
     * Add an activity to the course as the current user, with one class tomorrow.
     *
     * @param array $fields Its fields. Each one has a room of its own unless they say otherwise.
     * @return \stdClass Activity record.
     */
    protected function add_activity(array $fields = []): \stdClass {
        global $DB;
        static $rooms = 0;
        $fields += ['course' => $this->course->id, 'name' => 'Class', 'creatoremail' => '',
            'url' => 'https://meet.google.com/abc-defg-' . strtr(sprintf('%03d', $rooms++), '0123456789', 'abcdefghij')];
        $id = (int)$this->getDataGenerator()->create_module('googlemeet', $fields)->id;
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $id]);
        $this->add_class($id, time() + DAYSECS);
        return $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Add a class of one hour.
     *
     * @param int $googlemeetid Activity id.
     * @param int $start When it starts.
     * @return int Session id.
     */
    protected function add_class(int $googlemeetid, int $start): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_events', (object)['googlemeetid' => $googlemeetid, 'eventdate' => $start,
            'duration' => HOURSECS, 'timemodified' => time()]);
    }

    /**
     * The activity as it is stored now.
     *
     * @return \stdClass
     */
    protected function stored(): \stdClass {
        global $DB;
        return $DB->get_record('googlemeet', ['id' => $this->googlemeet->id], '*', MUST_EXIST);
    }

    /**
     * Change fields of the activity behind the back of its form, with what the course remembers of it.
     *
     * @param array $fields Fields.
     * @return void
     */
    protected function store(array $fields): void {
        global $DB;
        $DB->update_record('googlemeet', (object)($fields + ['id' => $this->googlemeet->id]));
        $this->googlemeet = $this->stored();
        rebuild_course_cache($this->course->id, true);
    }

    /**
     * What core tells somebody about the activity, read as in a request of its own.
     *
     * @param string|int $who Key of a person, or a user id.
     * @return \cm_info
     */
    protected function cm_for(string|int $who): \cm_info {
        get_fast_modinfo(0, 0, true);
        return get_fast_modinfo($this->course->id, is_int($who) ? $who : (int)$this->people[$who]->id)->get_cm($this->cm->id);
    }

    /**
     * The people of the test who may enter the activity, as core answers.
     *
     * @return string[] Keys, in alphabetical order.
     */
    protected function who_enters(): array {
        $keys = array_filter(array_keys($this->people), fn(string $key): bool => $this->cm_for($key)->uservisible);
        sort($keys);
        return $keys;
    }

    /**
     * Give the activity a recording.
     *
     * @param array $fields Its fields.
     * @return \stdClass
     */
    protected function add_recording(array $fields = []): \stdClass {
        return $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')
            ->create_recording($fields + ['googlemeetid' => $this->googlemeet->id]);
    }

    /**
     * Change what a role may do in the course.
     *
     * @param string $role Short name.
     * @param string $capability Capability.
     * @param int $permission CAP_ALLOW or CAP_PROHIBIT.
     * @return void
     */
    protected function set_permission(string $role, string $capability, int $permission): void {
        global $DB;
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
        assign_capability($capability, $permission, $roleid, \context_course::instance($this->course->id)->id, true);
        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * Take somebody out of their group.
     *
     * @param string $key Person.
     * @param string $group Group.
     * @return void
     */
    protected function leave(string $key, string $group = 'morning'): void {
        groups_remove_member($this->groups[$group]->id, $this->people[$key]->id);
    }
}
