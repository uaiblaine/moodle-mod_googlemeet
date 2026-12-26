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

/**
 * The settings of the room of an activity, for the organiser who may not edit the activity.
 *
 * They are the meeting rules ({@see meeting_rules_form}) and nothing else: neither the schedule nor who organises the
 * room is changed here.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class room_settings {
    /**
     * Whether the current user may open the settings of the room.
     *
     * They act on the room in the organiser's Google account, so they are for who may change that room and could
     * organise it today: an organiser who left the group of the activity decides nothing about it any more.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return bool
     */
    public static function may_open(\stdClass $googlemeet): bool {
        global $USER;
        return meeting_rules::offered($googlemeet) && creator::may_change_source($googlemeet)
            && creator::problem($googlemeet, $USER) === '';
    }

    /**
     * Where the settings are, for somebody who may open them and has no other way to the meeting rules.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @return \moodle_url|null Null for who may not, and for who has them in the settings of the activity.
     */
    public static function url(\stdClass $googlemeet, \context_module $context): ?\moodle_url {
        return !has_capability('moodle/course:manageactivities', $context) && self::may_open($googlemeet)
            ? new \moodle_url('/mod/googlemeet/room.php', ['id' => $context->instanceid]) : null;
    }

    /**
     * What a save may not do, as the current user.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param array $posted What the form posts.
     * @return string[] Field => why, as plain text.
     */
    public static function denied(\stdClass $googlemeet, array $posted): array {
        $denied = array_fill_keys(
            meeting_rules::denied($googlemeet, $posted),
            get_string('meetingrules_changedenied', 'googlemeet')
        );
        // Neither the group nor the room is saved here, whatever is sent.
        $guests = array_intersect_key($posted, ['guestallgroups' => true]);
        return $denied + group_choice::denied($googlemeet, $guests, (int)$googlemeet->course);
    }

    /**
     * Save them. Nothing else that is sent is written.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param array $posted What the form posts.
     * @return void
     * @throws \moodle_exception When the current user may not.
     */
    public static function save(\stdClass $googlemeet, \context_module $context, array $posted): void {
        global $DB;
        if (!self::may_open($googlemeet) || self::denied($googlemeet, $posted)) {
            throw new \moodle_exception('meetingrules_changedenied', 'googlemeet');
        }
        if (isset($posted['guestallgroups'])) {
            $DB->set_field('googlemeet', 'guestallgroups', empty($posted['guestallgroups']) ? 0 : 1, ['id' => $googlemeet->id]);
        }
        meeting_rules::save((int)$googlemeet->id, $posted);
        // As after a save of the activity: it is logged, and whoever follows its changes hears of this one.
        $cm = get_coursemodule_from_id('googlemeet', $context->instanceid, 0, false, MUST_EXIST);
        \core\event\course_module_updated::create_from_cm($cm, $context)->trigger();
    }
}
