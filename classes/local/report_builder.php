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

namespace mod_googlemeet\local;

use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');

/**
 * Who the students of an activity are for the current user, and which recordings are its classes.
 *
 * Every page that says what students did starts here: {@see \mod_googlemeet\local\participation\facts} and the counts
 * shown outside it.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_builder {
    /** @var stdClass Activity record. */
    protected $googlemeet;

    /** @var stdClass Course-module record. */
    protected $cm;

    /** @var \context_module Module context. */
    protected $context;

    /**
     * Constructor.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     */
    public function __construct(stdClass $googlemeet, stdClass $cm, \context_module $context) {
        $this->googlemeet = $googlemeet;
        $this->cm = $cm;
        $this->context = $context;
    }

    /**
     * Class recordings of the activity, the hidden ones included, oldest first.
     *
     * @return stdClass[] keyed by id
     */
    public function get_recordings(): array {
        global $DB;

        return $DB->get_records(
            'googlemeet_recordings',
            class_recordings::conditions((int)$this->googlemeet->id, true),
            'createdtime ASC, id ASC',
            'id, name, duration, visible, createdtime, deleted, placement, sessionid'
        );
    }

    /**
     * Identity fields (e.g. email) the current user may see, limited to standard user columns.
     *
     * @return string[]
     */
    public function get_identity_fields(): array {
        if (!has_capability('moodle/site:viewuseridentity', $this->context)) {
            return [];
        }
        return \core_user\fields::get_identity_fields($this->context, false);
    }

    /**
     * Whether the course is in separate groups mode and the user lacks moodle/site:accessallgroups.
     *
     * The activity does not support group mode or groupings (FEATURE_GROUPS and FEATURE_GROUPINGS are
     * false, so the course module never carries its own mode), hence the COURSE group mode is the one
     * that applies, forced or not.
     *
     * @param stdClass $course Course record.
     * @param int $userid User id.
     * @return bool
     */
    protected function is_fenced(stdClass $course, int $userid): bool {
        return (int)$course->groupmode === SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $this->context, $userid);
    }

    /**
     * Group ids the current user is fenced to, or null when the user is not fenced.
     *
     * A fenced user ({@see self::is_fenced()}) may only list students of their own course groups, and an
     * empty array (a user in no group) means nobody.
     *
     * @return int[]|null
     */
    protected function get_fenced_groupids(): ?array {
        global $USER;

        $course = get_course($this->cm->course);
        if (!$this->is_fenced($course, (int)$USER->id)) {
            return null;
        }
        return array_map('intval', array_keys(groups_get_all_groups($course->id, (int)$USER->id, 0, 'g.id')));
    }

    /**
     * Students: active enrolments that can view the activity, minus report viewers (teachers).
     *
     * Whoever is not in the group of the activity ({@see group_fence::only_members()}), or is kept out by its restrictions
     * ({@see access_list::narrow()}), is not one of them: what they did here before is still stored, and is back with
     * their access.
     *
     * A fenced user ({@see self::is_fenced()}) only gets students of their own course groups, whatever
     * group id is requested.
     *
     * @param int $groupid Group id, 0 for all (for a fenced user: all of their groups).
     * @return stdClass[] keyed by user id
     */
    public function get_students(int $groupid = 0): array {
        $fenced = $this->get_fenced_groupids();
        $groupids = $groupid;
        if ($fenced !== null) {
            if ($groupid && !in_array($groupid, $fenced, true)) {
                return [];
            }
            if (!$fenced) {
                return [];
            }
            $groupids = $groupid ?: $fenced;
        }
        $names = array_unique(array_merge(['id'], \core_user\fields::get_name_fields(), $this->get_identity_fields()));
        $fields = implode(', ', array_map(static function ($f) {
            return 'u.' . $f;
        }, $names));
        $users = get_enrolled_users(
            $this->context,
            'mod/googlemeet:view',
            $groupids,
            $fields,
            'u.lastname ASC, u.firstname ASC, u.id ASC',
            0,
            0,
            true
        );
        $staff = get_users_by_capability($this->context, 'mod/googlemeet:viewreports', 'u.id');
        return access_list::narrow(
            get_fast_modinfo($this->cm->course)->get_cm($this->cm->id),
            group_fence::only_members($this->googlemeet, array_diff_key($users, $staff))
        );
    }

    /**
     * Ids of the students the counts shown outside the participation page are made of.
     *
     * @return int[]|null Null when everybody counts: the activity is for no group and the user is not fenced
     *     ({@see self::is_fenced()}). An empty array means nobody.
     */
    public function get_fenced_student_ids(): ?array {
        if (group_fence::group_of($this->googlemeet) === group_fence::EVERYBODY && $this->get_fenced_groupids() === null) {
            return null;
        }
        return array_map('intval', array_keys($this->get_students()));
    }

    /**
     * Groups the current user may filter by.
     *
     * The activity does not support group mode, so course groups are used; users without
     * moodle/site:accessallgroups in a SEPARATEGROUPS course only see their own groups, see {@see self::is_fenced()}
     * for why the course mode is the one read. An activity for a group has no other to choose.
     *
     * @param stdClass $course Course record.
     * @param int $userid Current user id.
     * @return array groupid => plain-text name, escaped by the template ([] when the course has no groups)
     */
    public function get_allowed_groups(stdClass $course, int $userid): array {
        if (group_fence::group_of($this->googlemeet) !== group_fence::EVERYBODY) {
            return [];
        }
        $groups = groups_get_all_groups($course->id, $this->is_fenced($course, $userid) ? $userid : 0);
        $out = [];
        foreach ($groups as $group) {
            $out[(int)$group->id] = format_string($group->name, true, ['context' => $this->context, 'escape' => false]);
        }
        return $out;
    }
}
