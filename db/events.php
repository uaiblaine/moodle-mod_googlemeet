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

/**
 * Event observers of the plugin.
 *
 * Those of the guest lists of the meetings run after the transaction of the change.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\user_enrolment_created',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\user_enrolment_updated',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\user_enrolment_deleted',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\enrol_instance_updated',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\enrol_instance_deleted',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\role_assigned',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\role_unassigned',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\group_member_added',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\group_member_removed',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\group_deleted',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\grouping_group_assigned',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\grouping_group_unassigned',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\grouping_deleted',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\course_updated',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\course_section_updated',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::course_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\course_module_updated',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::module_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\user_updated',
        'callback' => '\mod_googlemeet\local\meeting_guests_observer::user_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\course_completion_updated',
        'callback' => '\mod_googlemeet\local\group_criteria::saved',
    ],
    [
        'eventname' => '\core\event\user_loggedin',
        'callback' => '\mod_googlemeet\local\google_account_observer::user_loggedin',
    ],
    [
        'eventname' => '\core\event\user_deleted',
        'callback' => '\mod_googlemeet\local\google_account_observer::user_deleted',
    ],
];
