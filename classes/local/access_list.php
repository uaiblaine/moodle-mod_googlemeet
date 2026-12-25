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

/**
 * Whom the access restrictions of an activity let in, for a list of users.
 *
 * Moodle decides for one person at a time; for a list it only filters by the conditions that say who somebody is.
 * {@see self::certain()} answers only when that is the whole answer, {@see self::narrow()} as well as it can.
 * Neither looks at whether the activity is hidden.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class access_list {
    /** @var string[] Conditions left out of core's lists that only say when, never who, as long as all must hold. */
    private const PASSING_CONDITIONS = ['date', 'completion', 'grade'];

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
    public static function chain(\cm_info $cm): ?array {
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
     * The users whom the restrictions let in, or null when core's lists do not say.
     *
     * For what must not be decided over a doubtful list, such as closing a room to everybody else.
     *
     * @param \cm_info[] $chain As {@see self::chain()}.
     * @param \stdClass[] $users id => user.
     * @return \stdClass[]|null
     */
    public static function certain(array $chain, array $users): ?array {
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
     * The users without the ones the restrictions keep out, as far as core's lists say.
     *
     * For showing who takes part: a condition no list applies (a date, a grade) leaves its users in, as in core's own
     * reports, and so does a restriction that cannot be read. A group whose members the current user may not see
     * would leave out people who may enter, so the restrictions it is part of are not applied.
     *
     * @param \cm_info $cm Course module of the activity.
     * @param \stdClass[] $users id => user.
     * @return \stdClass[] In the same order.
     */
    public static function narrow(\cm_info $cm, array $users): array {
        global $CFG;

        if (!$users || empty($CFG->enableavailability)) {
            return $users;
        }
        try {
            foreach (self::chain($cm) ?? [$cm] as $link) {
                $section = $link->get_section_info();
                $info = new info_module($link);
                if (
                    self::sees_all_members($info, $link->availability)
                        && self::sees_all_members(new info_section($section), $section->availability)
                ) {
                    $users = $info->filter_user_list($users);
                }
            }
        } catch (\coding_exception | \Error $e) {
            // A malformed tree restricts the page, not the list. A database failure is not one and goes up.
            return $users;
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
            if (
                !$conditions[$index]->is_applied_to_user_lists()
                    && (!$binding || !in_array($leaf->type, self::PASSING_CONDITIONS, true))
            ) {
                return false;
            }
        }
        return self::sees_all_members($info, $availability);
    }

    /**
     * Whether the current user sees every member of the groups a set of restrictions names.
     *
     * The group condition filters a list with groups_get_members(), which leaves out the members the current
     * user may not see, while entry is decided with all of them. A restriction to everybody outside such a
     * group would let its members in. "Any group" is read by core without regard to visibility.
     *
     * @param info $info Whose restrictions they are.
     * @param string|null $availability Its availability JSON.
     * @return bool
     * @throws \coding_exception When the tree is malformed.
     */
    private static function sees_all_members(info $info, ?string $availability): bool {
        if ($availability === null) {
            return true;
        }
        // Core validates the structure the leaves are then read from.
        $info->get_availability_tree();
        $context = \context_course::instance($info->get_course()->id);
        foreach (self::leaves(json_decode($availability), true) as [$leaf]) {
            $group = $leaf->type === 'group' && !empty($leaf->id) ? groups_get_group($leaf->id, 'id, visibility') : null;
            if (
                $group && (int)$group->visibility !== GROUPS_VISIBILITY_ALL
                    && !has_capability('moodle/course:viewhiddengroups', $context)
            ) {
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
}
