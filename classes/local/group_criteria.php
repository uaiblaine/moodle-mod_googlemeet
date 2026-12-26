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
 * The conditions for completing a course, when they ask for the activities of groups.
 *
 * Core counts an activity somebody can never enter: a condition that asks everybody for the activity of one group keeps
 * all the other people of the course from completing it. Nothing is changed here; who may change the conditions is told.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_criteria {
    /**
     * Tell whoever just saved the conditions of a course that some people can never meet them.
     *
     * @param \core\event\course_completion_updated $event Event.
     * @return void
     */
    public static function saved(\core\event\course_completion_updated $event): void {
        global $OUTPUT;
        $warning = self::warning((int)$event->courseid);
        if ($warning) {
            \core\notification::warning($OUTPUT->render_from_template('mod_googlemeet/group_criteria', $warning));
        }
    }

    /**
     * What is wrong with the conditions of a course, for the current user.
     *
     * @param int $courseid Course.
     * @return array Context of the template mod_googlemeet/group_criteria, empty when the people of every group with an
     *     activity can meet them, or the user may not know of the activities.
     */
    public static function warning(int $courseid): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $activities = self::of_groups($courseid);
        $completion = $activities ? new \completion_info(get_course($courseid)) : null;
        if (!$completion || !$completion->is_enabled()) {
            return [];
        }
        $asked = [];
        $foreverybody = false;
        $others = false;
        foreach ($completion->get_criteria() as $criterion) {
            if ((int)$criterion->criteriatype !== COMPLETION_CRITERIA_TYPE_ACTIVITY) {
                $others = true;
            } else if (isset($activities[$criterion->moduleinstance])) {
                $asked[(int)$criterion->moduleinstance] = $activities[$criterion->moduleinstance];
            } else {
                $foreverybody = true;
            }
        }
        if (!$asked || ($others && (int)$completion->get_aggregation_method() === COMPLETION_AGGREGATION_ANY)) {
            return [];
        }

        $isany = (int)$completion->get_aggregation_method(COMPLETION_CRITERIA_TYPE_ACTIVITY) === COMPLETION_AGGREGATION_ANY;
        $groups = array_column($asked, 'groupid');
        $ofnobody = array_filter($asked, static fn(\stdClass $activity): bool => !$activity->isingroup);
        if ($isany && $foreverybody) {
            return [];
        }
        if ($isany ? count($ofnobody) === count($asked) : $ofnobody) {
            $case = 'closed';
            $listed = $ofnobody;
        } else if ($isany) {
            $case = 'left';
            $listed = array_filter(
                $activities,
                static fn(\stdClass $activity): bool => $activity->isingroup && !in_array($activity->groupid, $groups)
            );
        } else {
            $case = count($asked) > 1 ? 'many' : 'one';
            $listed = $asked;
        }
        $names = self::names($courseid, array_keys($listed));
        // With two activities of one group among them, "any" would let people through with half of what is asked.
        $mayany = !$foreverybody && count(array_unique($groups)) === count($groups)
            && count(array_unique(array_filter(array_column($activities, 'isingroup')))) > 1;
        return $names ? self::texts($courseid, $names, $case, $mayany) + ['islocked' => $completion->is_course_locked()] : [];
    }

    /**
     * The activities of a course that are for a group.
     *
     * @param int $courseid Course.
     * @return \stdClass[] Course module id => groupid, and isingroup, null when its group is not in the course.
     */
    private static function of_groups(int $courseid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT cm.id, g.groupid, gr.id AS isingroup
               FROM {googlemeet} g
               JOIN {course_modules} cm ON cm.instance = g.id AND cm.course = g.course
               JOIN {modules} m ON m.id = cm.module AND m.name = 'googlemeet'
          LEFT JOIN {groups} gr ON gr.id = g.groupid AND gr.courseid = g.course
              WHERE g.course = :courseid AND g.groupid <> 0 AND cm.deletioninprogress = 0",
            ['courseid' => $courseid]
        );
    }

    /**
     * The names of activities, for who sees them. Core shows all of them to who changes the conditions.
     *
     * @param int $courseid Course.
     * @param int[] $cmids Course modules.
     * @return string[] As plain text, in the order of the course page.
     */
    private static function names(int $courseid, array $cmids): array {
        $all = has_capability('moodle/course:update', \context_course::instance($courseid));
        $names = [];
        foreach (get_fast_modinfo($courseid)->get_cms() as $cm) {
            if (in_array((int)$cm->id, $cmids) && ($all || $cm->uservisible)) {
                $names[] = $cm->get_formatted_name(['escape' => false]);
            }
        }
        return $names;
    }

    /**
     * What the user reads.
     *
     * @param int $courseid Course.
     * @param string[] $names Names of the activities.
     * @param string $case closed, left, many or one.
     * @param bool $mayany Whether asking for any one of the activities is an answer.
     * @return string[] Part of the context of the template mod_googlemeet/group_criteria.
     */
    private static function texts(int $courseid, array $names, string $case, bool $mayany): array {
        $list = implode(', ', $names);
        $any = get_string('activityaggregation_any', 'completion');
        $url = new \moodle_url('/course/completion.php', ['id' => $courseid]);
        return [
            'text' => match ($case) {
                'closed' => get_string('groupset_criteria_closed', 'googlemeet', $list),
                'left' => get_string('groupset_criteria_left', 'googlemeet', $list),
                'many' => get_string('groupset_criteria_many', 'googlemeet', $list),
                'one' => get_string('groupset_criteria_one', 'googlemeet', $list),
            },
            'advice' => match (true) {
                $case === 'closed' => get_string('groupset_criteria_reopen', 'googlemeet'),
                $case === 'left' => get_string('groupset_criteria_select', 'googlemeet'),
                $mayany => get_string('groupset_criteria_any', 'googlemeet', $any),
                default => get_string('groupset_criteria_remove', 'googlemeet'),
            },
            'url' => has_capability('moodle/course:update', \context_course::instance($courseid)) ? $url->out(false) : '',
        ];
    }
}
