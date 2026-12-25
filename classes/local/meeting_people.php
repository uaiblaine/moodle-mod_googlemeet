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

use core_availability\condition;
use core_availability\info;
use core_availability\info_module;
use core_availability\info_section;
use core_availability\tree;
use core_courseformat\sectiondelegatemodule;
use mod_googlemeet\local\attendance\report;

/**
 * The people of an activity who may be invited to its Google Meet room, and the address of each.
 *
 * A room closed to everybody but its guests must have the right guests, so this class prefers no answer to
 * a doubtful one: when Moodle cannot say who may enter, the list is empty and says why. It only reads
 * Moodle and never calls Google.
 *
 * Capabilities are read in bulk, from roles: a site administrator counts for what their role in the course gives.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_people {
    /** @var string The activity is on the site home, where every account counts as enrolled. */
    public const REASON_SITE = 'site';

    /** @var string The activity has a restriction core cannot turn into a list. */
    public const REASON_RESTRICTION = 'restriction';

    /** @var string The activity or its course is hidden, or gone: students cannot reach it. */
    public const REASON_HIDDEN = 'hidden';

    /** @var string Nobody but staff would be on the list. */
    public const REASON_EMPTY = 'empty';

    /** @var string[] Conditions left out of core's lists that only say when, never who, as long as all must hold. */
    private const PASSING_CONDITIONS = ['date', 'completion', 'grade'];

    /** @var int Most ids in one IN list. */
    private const CHUNK = 1000;

    /**
     * Who may be invited to the room of an activity.
     *
     * The people are {userid (int), address (string, normalised), staff (bool)}, staff first and each part in
     * the site's name order. Two people may share an address. The organiser is never among them.
     *
     * @param \stdClass $googlemeet Activity record (id, course, creatoruserid, creatoremail).
     * @return \stdClass reason (string, '' when the room may be closed over this list), people (array),
     *     unusable (int, people left out because their address cannot be invited).
     */
    public static function of(\stdClass $googlemeet): \stdClass {
        global $DB;

        // Not get_course(): it may answer with the $COURSE of a long cron run, hidden since.
        $course = $DB->get_record('course', ['id' => (int)($googlemeet->course ?? 0)]);
        if ($course && (int)$course->id === (int)SITEID) {
            return self::result(self::REASON_SITE);
        }
        $cm = $course ? get_fast_modinfo($course)->get_instance_of('googlemeet', (int)$googlemeet->id) : null;
        $context = $cm ? \context_module::instance($cm->id, IGNORE_MISSING) : null;
        if (!$context || $cm->deletioninprogress) {
            return self::result(self::REASON_HIDDEN);
        }

        $chain = self::chain($cm);
        $users = $chain ? self::unrestricted(self::enrolled($context), $chain) : null;
        if ($users === null) {
            return self::result(self::REASON_RESTRICTION);
        }

        $hidden = false;
        foreach ($chain as $link) {
            // A subsection hides its activities by hiding each one, and an activity may be shown again on its own.
            if (!$link->visible || $link->deletioninprogress) {
                $hidden = true;
                $linkcontext = \context_module::instance($link->id);
                $users = array_intersect_key($users, self::holders($linkcontext, 'moodle/course:viewhiddenactivities'));
            }
        }
        if (!$course->visible) {
            $hidden = true;
            $coursecontext = \context_course::instance($course->id);
            $users = array_intersect_key($users, self::holders($coursecontext, 'moodle/course:viewhiddencourses'));
        }

        return self::with_addresses($googlemeet, $users, self::holders($context, report::STAFF_CAPABILITIES), $hidden);
    }

    /**
     * The address somebody is invited with.
     *
     * The confirmed Google account they linked to Moodle with the plugin's issuer: the one equal to their Moodle
     * e-mail, else the newest. Without one, their Moodle e-mail.
     *
     * @param int $userid User id.
     * @param string $moodleemail Their Moodle e-mail.
     * @return string Normalised; not checked to be an address that can be invited.
     */
    public static function address(int $userid, string $moodleemail): string {
        return self::pick(self::linked_accounts([$userid])[$userid] ?? [], self::normalise($moodleemail));
    }

    /**
     * Every address the person may have been invited with.
     *
     * @param int $userid User id.
     * @param string $moodleemail Their Moodle e-mail.
     * @return string[] Normalised, without repetition: confirmed linked Google accounts of the issuer, then the Moodle e-mail.
     */
    public static function addresses(int $userid, string $moodleemail): array {
        return self::all_addresses(self::linked_accounts([$userid])[$userid] ?? [], self::normalise($moodleemail));
    }

    /**
     * The one spelling addresses are compared in, the rule of {@see creator::same_email()}.
     *
     * @param string $address Address as typed or stored.
     * @return string
     */
    public static function normalise(string $address): string {
        return \core_text::strtolower(trim($address));
    }

    /**
     * An answer of {@see self::of()}.
     *
     * @param string $reason A REASON_* constant, or ''.
     * @param array $people The people.
     * @param int $unusable How many were left out because of their address.
     * @return \stdClass
     */
    private static function result(string $reason, array $people = [], int $unusable = 0): \stdClass {
        return (object)['reason' => $reason, 'people' => $people, 'unusable' => $unusable];
    }

    /**
     * The activity and, when it is in a subsection, the module that owns the subsection.
     *
     * Core refuses entry by the restrictions of that module and of its section too
     * (section_info::check_delegated_available()), but {@see info_module::filter_user_list()} stops at the
     * activity's own section.
     *
     * @param \cm_info $cm Course module of the activity.
     * @return \cm_info[]|null cmid => course module, null when a section or the owner of one cannot be read
     *     (a subsection whose plugin is disabled), and with it what it restricts.
     */
    private static function chain(\cm_info $cm): ?array {
        $chain = [];
        while (!isset($chain[$cm->id])) {
            $chain[$cm->id] = $cm;
            $section = $cm->get_section_info();
            if (!$section) {
                return null;
            }
            if (!$section->is_delegated()) {
                break;
            }
            $delegate = $section->get_component_instance();
            if (!$delegate) {
                return null;
            }
            if (!$delegate instanceof sectiondelegatemodule) {
                break;
            }
            $cm = $delegate->get_cm();
        }
        return $chain;
    }

    /**
     * Who has an active place in the course, may see the activity and has an account that can log in.
     *
     * @param \context_module $context Context of the activity.
     * @return \stdClass[] id => user (id, email, auth, suspended, confirmed), in the site's name order.
     */
    private static function enrolled(\context_module $context): array {
        $fields = 'u.id, u.email, u.auth, u.suspended, u.confirmed';
        $users = get_enrolled_users($context, 'mod/googlemeet:view', 0, $fields, null, 0, 0, true);
        return array_filter($users, static fn(\stdClass $user): bool => !$user->suspended && $user->confirmed
            && $user->auth !== 'nologin' && !isguestuser($user));
    }

    /**
     * The ids of the actively enrolled users who hold a capability.
     *
     * @param \context $context Context the capability is asked in.
     * @param string|string[] $capability Capability, or several of which one is enough.
     * @return array id => user (id only).
     */
    private static function holders(\context $context, string|array $capability): array {
        return get_enrolled_users($context, $capability, 0, 'u.id', 'u.id', 0, 0, true);
    }

    /**
     * The users whom the restrictions let in, or null when core's lists do not say.
     *
     * @param \stdClass[] $users id => user.
     * @param \cm_info[] $chain As {@see self::chain()}.
     * @return \stdClass[]|null
     */
    private static function unrestricted(array $users, array $chain): ?array {
        global $CFG;

        if (empty($CFG->enableavailability)) {
            return $users;
        }
        try {
            foreach ($chain as $cm) {
                $section = $cm->get_section_info();
                if (
                    !self::is_listable(new info_module($cm), $cm->availability)
                        || !self::is_listable(new info_section($section), $section->availability)
                ) {
                    return null;
                }
                $users = (new info_module($cm))->filter_user_list($users);
            }
        } catch (\coding_exception | \Error $e) {
            // How core and its conditions answer a malformed tree. A database failure is not one and goes up.
            return null;
        }
        return $users;
    }

    /**
     * Whether core's filter of a user list says who a set of restrictions lets in.
     *
     * The filter skips each condition that does not apply to lists, and lets everybody through a set where any
     * is enough and one was skipped. What was skipped is harmless only when it must hold besides everything else
     * and says when somebody enters, not who.
     *
     * @param info $info Whose restrictions they are.
     * @param string|null $availability Its availability JSON.
     * @return bool
     * @throws \coding_exception When the tree is malformed.
     */
    private static function is_listable(info $info, ?string $availability): bool {
        if ($availability === null) {
            return true;
        }
        $conditions = $info->get_availability_tree()->get_all_children(condition::class);
        // The tree hides its sets, so where each condition sits is read from the JSON, in the same order.
        $leaves = self::leaves(json_decode($availability), true);
        if (count($conditions) !== count($leaves)) {
            // Core drops a condition whose plugin is missing or disabled without a word.
            return false;
        }
        foreach ($leaves as $index => [$leaf, $binding]) {
            if (!$conditions[$index]->is_applied_to_user_lists()) {
                if (!$binding || !in_array($leaf->type, self::PASSING_CONDITIONS, true)) {
                    return false;
                }
            } else if ($leaf->type === 'group' && !self::sees_members((int)($leaf->id ?? 0), (int)$info->get_course()->id)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The conditions of an availability structure, depth first as {@see tree::get_all_children()} returns them.
     *
     * @param \stdClass $node Decoded set, already validated by {@see tree}.
     * @param bool $binding Whether everything above the set must hold.
     * @return array[] [condition (\stdClass), whether it must hold for anybody to enter (bool)].
     */
    private static function leaves(\stdClass $node, bool $binding): array {
        $binding = $binding && $node->op === tree::OP_AND;
        $leaves = [];
        foreach ($node->c as $child) {
            $leaves = array_merge($leaves, isset($child->type) ? [[$child, $binding]] : self::leaves($child, $binding));
        }
        return $leaves;
    }

    /**
     * Whether the current user sees every member of the group of a condition.
     *
     * The group condition filters a list with groups_get_members(), which leaves out the members the current
     * user may not see, while entry is decided with all of them. A restriction to everybody outside such a
     * group would let its members in.
     *
     * @param int $groupid Group id, 0 for "any group", which core reads without regard to visibility.
     * @param int $courseid Course id.
     * @return bool
     */
    private static function sees_members(int $groupid, int $courseid): bool {
        $group = $groupid ? groups_get_group($groupid, 'id, visibility') : null;
        return !$group || (int)$group->visibility === GROUPS_VISIBILITY_ALL
            || has_capability('moodle/course:viewhiddengroups', \context_course::instance($courseid));
    }

    /**
     * The answer for the users left, with the address of each and without the organiser.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass[] $users id => user (email), in name order.
     * @param array $staff id => anything, the staff of the activity.
     * @param bool $hidden Whether students cannot reach the activity.
     * @return \stdClass As {@see self::of()}.
     */
    private static function with_addresses(\stdClass $googlemeet, array $users, array $staff, bool $hidden): \stdClass {
        $organiserid = (int)($googlemeet->creatoruserid ?? 0);
        $organiseremail = self::normalise((string)($googlemeet->creatoremail ?? ''));
        $linked = self::linked_accounts(array_keys($users));
        $people = [true => [], false => []];
        $unusable = 0;
        foreach ($users as $user) {
            $userid = (int)$user->id;
            $accounts = $linked[$userid] ?? [];
            $own = self::normalise((string)$user->email);
            if ($userid === $organiserid || in_array($organiseremail, self::all_addresses($accounts, $own), true)) {
                continue;
            }
            $address = self::pick($accounts, $own);
            if (!self::is_invitable($address)) {
                $unusable++;
                continue;
            }
            $isstaff = isset($staff[$userid]);
            $people[$isstaff][] = (object)['userid' => $userid, 'address' => $address, 'staff' => $isstaff];
        }
        $reason = $hidden ? self::REASON_HIDDEN : ($people[false] ? '' : self::REASON_EMPTY);
        return self::result($reason, array_merge($people[true], $people[false]), $unusable);
    }

    /**
     * The confirmed Google accounts users linked to their Moodle account with the plugin's issuer.
     *
     * Read from the table: \auth_oauth2\api answers for the current user only.
     *
     * @param int[] $userids User ids.
     * @return array[] userid => normalised addresses, newest first; users without one are absent.
     */
    private static function linked_accounts(array $userids): array {
        global $DB;

        $issuerid = (int)get_config('googlemeet', 'issuerid');
        // The table goes away with auth_oauth2, which the plugin does not depend on.
        if ($issuerid <= 0 || !$userids || !$DB->get_manager()->table_exists('auth_oauth2_linked_login')) {
            return [];
        }
        $accounts = [];
        foreach (array_chunk($userids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $rows = $DB->get_records_select(
                'auth_oauth2_linked_login',
                "issuerid = :issuerid AND confirmtoken = :confirmed AND userid $insql",
                $params + ['issuerid' => $issuerid, 'confirmed' => ''],
                'timecreated DESC, id DESC',
                'id, userid, email'
            );
            foreach ($rows as $row) {
                $address = self::normalise((string)$row->email);
                if ($address !== '') {
                    $accounts[(int)$row->userid][] = $address;
                }
            }
        }
        return $accounts;
    }

    /**
     * The address to invite somebody with, among theirs.
     *
     * @param string[] $accounts Linked accounts, normalised, newest first.
     * @param string $own Moodle e-mail, normalised.
     * @return string
     */
    private static function pick(array $accounts, string $own): string {
        return !$accounts || in_array($own, $accounts, true) ? $own : reset($accounts);
    }

    /**
     * Every address of somebody.
     *
     * @param string[] $accounts Linked accounts, normalised.
     * @param string $own Moodle e-mail, normalised.
     * @return string[] Without repetition nor the empty one.
     */
    private static function all_addresses(array $accounts, string $own): array {
        return array_values(array_unique(array_filter(
            [...$accounts, $own],
            static fn(string $address): bool => $address !== ''
        )));
    }

    /**
     * Whether Google could deliver an invitation to an address.
     *
     * The top-level domain .invalid never exists (RFC 2606): sites give it to accounts without an e-mail.
     *
     * @param string $address Normalised address.
     * @return bool
     */
    private static function is_invitable(string $address): bool {
        return validate_email($address) && !str_ends_with($address, '.invalid');
    }
}
