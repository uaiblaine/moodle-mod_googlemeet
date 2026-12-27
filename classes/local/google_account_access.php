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

use core_user\output\myprofile\node;
use core_user\output\myprofile\tree;

/**
 * Who sees and changes the Google accounts of whom (accounts.php), and the ways to that page.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class google_account_access {
    /**
     * The page.
     *
     * @param int $cmid Activity it leads back to, 0 for none.
     * @param int $userid Whose accounts, 0 for the viewer's own.
     * @return \moodle_url
     */
    public static function page_url(int $cmid = 0, int $userid = 0): \moodle_url {
        return new \moodle_url('/mod/googlemeet/accounts.php', array_filter(['userid' => $userid, 'cmid' => $cmid]));
    }

    /**
     * Whether whoever is at the keyboard is the person of the session.
     *
     * A Google account says who somebody is, so nothing about it is shown or done in the session of somebody else.
     *
     * @return bool False for a guest, and under "Log in as".
     */
    public static function in_own_session(): bool {
        return isloggedin() && !isguestuser() && !\core\session\manager::is_loggedinas();
    }

    /**
     * Whether the current user may see and remove the accounts of a person: their own, or anybody's for who edits accounts.
     *
     * As core does with the profile, only an administrator touches the account of an administrator.
     *
     * @param int $userid The person.
     * @return bool
     */
    public static function may_manage(int $userid): bool {
        global $USER;
        if (!self::in_own_session()) {
            return false;
        }
        return $userid === (int)$USER->id
            || (has_capability('moodle/user:update', \context_system::instance()) && (is_siteadmin() || !is_siteadmin($userid)));
    }

    /**
     * Refuse the page to who may not see the accounts of a person.
     *
     * @param int $userid The person.
     * @return void
     * @throws \moodle_exception noguest, googleaccount_loggedinas, or the missing capability, whether the person exists or not.
     */
    public static function require_page(int $userid): void {
        if (isguestuser()) {
            throw new \moodle_exception('noguest');
        }
        if (!self::in_own_session()) {
            throw new \moodle_exception('googleaccount_loggedinas', 'googlemeet');
        }
        if (!self::may_manage($userid)) {
            throw new \required_capability_exception(\context_system::instance(), 'moodle/user:update', 'nopermissions', '');
        }
    }

    /**
     * The activity to go back to, for who may see it.
     *
     * Entering its course is never tried: it could enrol the person. An activity they may not see reads as one that is not
     * there.
     *
     * @param int $cmid Course module.
     * @return \stdClass|null name (plain) and url.
     */
    public static function back_link(int $cmid): ?\stdClass {
        $cm = $cmid > 0 ? get_coursemodule_from_id('googlemeet', $cmid) : false;
        if (!$cm) {
            return null;
        }
        $context = \context_course::instance($cm->course);
        if (!is_enrolled($context, null, '', true) && !is_viewing($context)) {
            return null;
        }
        $course = get_course($cm->course);
        if (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context)) {
            return null;
        }
        $info = get_fast_modinfo($course)->cms[$cmid] ?? null;
        return $info && $info->uservisible
            ? (object)['name' => $info->get_formatted_name(['escape' => false]), 'url' => $info->url->out(false)] : null;
    }

    /**
     * The way to the page from a profile.
     *
     * @param tree $tree Profile.
     * @param \stdClass $user Whose profile it is.
     * @return void
     */
    public static function add_to_profile(tree $tree, \stdClass $user): void {
        global $USER;
        $userid = (int)$user->id;
        if (!self::may_manage($userid)) {
            return;
        }
        $own = $userid === (int)$USER->id;
        if (!($own && google_accounts::available()) && !google_accounts::of_user($userid)) {
            return;
        }
        $tree->add_node(new node(
            $own ? 'miscellaneous' : 'administration',
            'googlemeetaccounts',
            get_string('googleaccount_title', 'googlemeet'),
            null,
            self::page_url(0, $own ? 0 : $userid)
        ));
    }
}
