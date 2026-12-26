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

namespace mod_googlemeet\output;

use mod_googlemeet\local\activity_state;
use mod_googlemeet\local\group_changes;
use mod_googlemeet\local\group_set;
use mod_googlemeet\local\recording_format;
use mod_googlemeet\local\reminders;
use mod_googlemeet\local\schedule_zone;
use stdClass;

/**
 * The two steps of applying a change to the activities of the other groups: which one, and what happens in each activity.
 *
 * Nothing is written here. Every value is plain text, but for the description.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_change {
    /** @var int Classes that are named one by one. */
    private const CLASSES_NAMED = 6;

    /** @var int Characters shown of the description somebody else wrote. */
    private const DESCRIPTION_LENGTH = 120;

    /**
     * Context of the template mod_googlemeet/group_change_list.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @return array
     */
    public static function list_context(stdClass $googlemeet, \context_module $context): array {
        [$from, $others] = self::states($googlemeet, $context);
        $lists = ['here' => [], 'elsewhere' => []];
        foreach (group_changes::offered($from, $others) as $key => $change) {
            $lists[str_ends_with($change['kind'], 'out') ? 'elsewhere' : 'here'][] = [
                'label' => self::label($change, $from),
                'count' => get_string('groupset_change_count', 'googlemeet', $change['count']),
                'url' => self::url($context, $key)->out(false),
            ];
        }
        return $lists + [
            'activity' => format_string($googlemeet->name, true, ['context' => $context, 'escape' => false]),
            'hashere' => (bool)$lists['here'],
            'haselsewhere' => (bool)$lists['elsewhere'],
            'nothing' => !$lists['here'] && !$lists['elsewhere'],
        ];
    }

    /**
     * Context of the template mod_googlemeet/group_change.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param string $key Change ({@see group_changes::all()}).
     * @return array|null Null when no other activity would get the change any more.
     */
    public static function change_context(stdClass $googlemeet, \context_module $context, string $key): ?array {
        global $DB;
        [$from, $others] = self::states($googlemeet, $context);
        $change = group_changes::offered($from, $others)[$key] ?? null;
        if (!$change) {
            return null;
        }
        $groups = $DB->get_records('groups', ['courseid' => $googlemeet->course], '', 'id, name, visibility');
        $rows = [];
        foreach ($others as $cmid => $to) {
            $plan = group_changes::plan($change, $from, $to);
            $gives = $plan->state === group_changes::GIVES;
            $rows[] = [
                'cmid' => $cmid,
                'group' => group_panel::group_name($to->record, $groups, $context),
                'activity' => format_string($to->record->name, true, ['context' => $context, 'escape' => false]),
                'url' => (new \moodle_url('/mod/googlemeet/view.php', ['id' => $cmid]))->out(false),
                'gives' => $gives,
                // What somebody else wrote or chose is only replaced by who read it and ticked it.
                'ticked' => $gives && !$plan->replaces,
                'seen' => $gives ? group_changes::seen($change, $from, $to) : '',
                'lines' => self::lines($change, $plan, $from, $to),
            ];
        }
        $gives = array_filter(array_column($rows, 'gives'));
        $isschedule = in_array($change['kind'], ['period', 'periodout', 'cancelled', 'until'], true);
        return [
            'id' => $context->instanceid,
            'key' => $key,
            'sesskey' => sesskey(),
            'formaction' => (new \moodle_url('/mod/googlemeet/groups_change.php'))->out(false),
            'backurl' => self::url($context)->out(false),
            'label' => self::label($change, $from),
            'description' => $change['kind'] === 'intro'
                ? format_module_intro('googlemeet', $googlemeet, $context->instanceid) : '',
            'timezone' => $isschedule && $from->timezone !== schedule_zone::of_user()
                ? get_string('scheduletimezone', 'googlemeet', (object)[
                    'schedule' => \core_date::get_localised_timezone($from->timezone),
                    'yours' => \core_date::get_localised_timezone(schedule_zone::of_user()),
                ]) : '',
            'rows' => $rows,
            'allticked' => count($gives) === count(array_filter(array_column($rows, 'ticked'))),
            'isschedule' => $isschedule,
            'hidden' => count(group_set::visible($googlemeet)) > count($others) + 1,
        ];
    }

    /**
     * Address of one of the steps.
     *
     * @param \context_module $context Context of the activity.
     * @param string $key Change, '' for the list.
     * @return \moodle_url
     */
    public static function url(\context_module $context, string $key = ''): \moodle_url {
        $params = ['id' => $context->instanceid] + ($key === '' ? [] : ['change' => $key]);
        return new \moodle_url('/mod/googlemeet/groups_change.php', $params);
    }

    /**
     * What an activity and the ones the user may change have.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @return array The state of the activity, and the ones of the others by course module id.
     */
    private static function states(stdClass $googlemeet, \context_module $context): array {
        $cmid = (int)$context->instanceid;
        $states = activity_state::read([$cmid => $googlemeet] + group_changes::targets($googlemeet));
        return [$states[$cmid], array_diff_key($states, [$cmid => true])];
    }

    /**
     * What a change is called.
     *
     * @param array $change The change.
     * @param activity_state $from The activity it is of.
     * @return string
     */
    private static function label(array $change, activity_state $from): string {
        $day = static fn(string $day): string => recording_format::short_date(
            schedule_zone::at($day, 12, 0, $from->timezone),
            'strftimedmy',
            $from->timezone
        );
        $period = static function () use ($change, $day): string {
            $days = $change['first'] === $change['last'] ? $day($change['first']) : get_string(
                'groupset_change_days',
                'googlemeet',
                (object)['first' => $day($change['first']), 'last' => $day($change['last'])]
            );
            return $change['name'] === '' || $change['kind'] === 'periodout' ? $days : $change['name'] . ', ' . $days;
        };
        return match ($change['kind']) {
            'period' => get_string('groupset_change_period', 'googlemeet', $period()),
            // Each activity may call it something else.
            'periodout' => get_string('groupset_change_periodout', 'googlemeet', $period()),
            'cancelled' => get_string(
                'groupset_change_cancelled',
                'googlemeet',
                $day($change['day']) . ($change['reason'] === '' ? '' : ' (' . $change['reason'] . ')')
            ),
            'until' => get_string('groupset_change_until', 'googlemeet', $day($change['day'])),
            'intro' => get_string('groupset_change_intro', 'googlemeet'),
            'file' => get_string('groupset_change_file', 'googlemeet', $change['name']),
            'fileout' => get_string('groupset_change_fileout', 'googlemeet', $change['name']),
            'reminders' => get_string('groupset_change_reminders', 'googlemeet', self::values('reminders', $from)),
            'lists' => get_string('groupset_change_lists', 'googlemeet', self::values('lists', $from)),
            'search' => get_string('groupset_change_search', 'googlemeet', self::values('search', $from)),
        };
    }

    /**
     * What happens in an activity.
     *
     * @param array $change The change.
     * @param stdClass $plan What it does ({@see group_changes::plan()}).
     * @param activity_state $from The activity it is of.
     * @param activity_state $to The other activity.
     * @return string[]
     */
    private static function lines(array $change, stdClass $plan, activity_state $from, activity_state $to): array {
        if ($plan->state !== group_changes::GIVES) {
            return [match (true) {
                $plan->state === group_changes::SAME => get_string('groupset_change_same', 'googlemeet'),
                $plan->why === 'closed' => get_string('groupset_change_closed', 'googlemeet'),
                $plan->why === 'single' => get_string('groupset_change_single', 'googlemeet'),
                $plan->why === 'noclass' => get_string('groupset_change_noclass', 'googlemeet'),
                default => get_string('groupset_change_wrong', 'googlemeet', $plan->why),
            }];
        }
        switch ($change['kind']) {
            case 'intro':
                $text = trim(html_to_text(format_module_intro('googlemeet', $to->record, $to->cmid), 0, false));
                $start = recording_format::truncate_summary($text, self::DESCRIPTION_LENGTH);
                return [$plan->replaces ? get_string('groupset_change_hasintro', 'googlemeet', $start)
                    : get_string('groupset_change_nointro', 'googlemeet')];
            case 'file':
                return [$plan->replaces ? get_string('groupset_change_hasfile', 'googlemeet')
                    : get_string('groupset_change_nofile', 'googlemeet')];
            case 'fileout':
                return [get_string('groupset_change_filegoes', 'googlemeet')];
            case 'cancelled':
                return [get_string('groupset_change_cancels', 'googlemeet', self::classes($plan->cancels, $to))];
            case 'period':
            case 'periodout':
            case 'until':
                return self::classes_lines($change, $plan, $to);
            default:
                return [get_string('groupset_change_now', 'googlemeet', self::values($change['kind'], $to, $from))];
        }
    }

    /**
     * The classes a series gains and loses.
     *
     * @param array $change The change.
     * @param stdClass $plan What it does.
     * @param activity_state $to The activity.
     * @return string[]
     */
    private static function classes_lines(array $change, stdClass $plan, activity_state $to): array {
        $lines = [];
        $name = $change['kind'] === 'periodout' ? $to->holidays[$change['first'] . '/' . $change['last']]->name : '';
        if ($name !== '') {
            $lines[] = get_string('groupset_change_hasperiod', 'googlemeet', $name);
        }
        if ($change['kind'] === 'until') {
            $lines[] = get_string('groupset_change_hasuntil', 'googlemeet', recording_format::short_date(
                (int)$to->record->eventenddate,
                'strftimedmy',
                $to->timezone
            ));
        }
        if ($plan->leaves) {
            $lines[] = get_string('groupset_change_leaves', 'googlemeet', self::classes($plan->leaves, $to));
        }
        if ($plan->enters) {
            $lines[] = get_string('groupset_change_enters', 'googlemeet', self::classes($plan->enters, $to));
        }
        if (!$plan->leaves && !$plan->enters) {
            $lines[] = get_string('groupset_change_noclasses', 'googlemeet');
        }
        return $lines;
    }

    /**
     * When some classes are.
     *
     * @param int[] $starts Starts, in order.
     * @param activity_state $to Their activity.
     * @return string
     */
    private static function classes(array $starts, activity_state $to): string {
        $names = array_map(
            static fn(int $start): string => recording_format::short_date($start, 'strftimedmyhm', $to->timezone),
            $starts
        );
        if (count($names) <= self::CLASSES_NAMED) {
            return implode('; ', $names);
        }
        // The last one says how far it goes.
        return get_string('groupset_change_more', 'googlemeet', (object)[
            'classes' => implode('; ', array_slice($names, 0, self::CLASSES_NAMED - 1)),
            'count' => count($names) - self::CLASSES_NAMED + 1,
            'last' => end($names),
        ]);
    }

    /**
     * Settings with the names the form gives them.
     *
     * @param string $kind Key of {@see group_changes::COLUMNS}.
     * @param activity_state $state Activity.
     * @param activity_state|null $than Only the ones that differ from this activity.
     * @return string
     */
    private static function values(string $kind, activity_state $state, ?activity_state $than = null): string {
        $values = group_changes::columns($kind, $state);
        if ($than) {
            $values = array_udiff_assoc($values, group_changes::columns($kind, $than), static fn($a, $b): int => $a <=> $b);
        }
        $texts = [];
        foreach ($values as $column => $value) {
            [$name, $text] = match ($column) {
                'notify' => [get_string('notify', 'googlemeet'), $value ? get_string('yes') : get_string('no')],
                'minutesbefore' => [get_string('minutesbefore', 'googlemeet'), $value],
                'notifyhoursbefore' => [get_string('notifyhoursbefore', 'googlemeet'),
                    reminders::hours_options()[(int)$value] ?? $value],
                'maxupcomingevents' => [get_string('maxupcomingevents', 'googlemeet'), $value],
                'maxrecordings' => [get_string('maxrecordings', 'googlemeet'), $value],
                'recordingsorder' => [get_string('recordingsorder', 'googlemeet'), $value === 'ASC'
                    ? get_string('recordingsorder_asc', 'googlemeet') : get_string('recordingsorder_desc', 'googlemeet')],
                'autosynchours' => [get_string('autosynchours', 'googlemeet'), $value],
                'sessionwindowbefore' => [get_string('sessionwindowbefore_activity', 'googlemeet'),
                    $value ?? get_string('groupset_change_sitevalue', 'googlemeet')],
                'sessionwindowafter' => [get_string('sessionwindowafter_activity', 'googlemeet'),
                    $value ?? get_string('groupset_change_sitevalue', 'googlemeet')],
            };
            $texts[] = $name . ': ' . $text;
        }
        return implode('; ', $texts);
    }

    /**
     * Tell the current user how it ended.
     *
     * @param string[][] $results As {@see group_changes::give()} gives them.
     * @return void
     */
    public static function tell(array $results): void {
        foreach (array_filter($results) as $how => $activities) {
            $names = s(implode(', ', $activities));
            match ($how) {
                'gives' => \core\notification::success(get_string('groupset_change_given', 'googlemeet', $names)),
                'same' => \core\notification::info(get_string('groupset_change_hadit', 'googlemeet', $names)),
                'stale' => \core\notification::warning(get_string('groupset_change_stale', 'googlemeet', $names)),
                'failed' => \core\notification::error(get_string('groupset_change_failed', 'googlemeet', $names)),
            };
        }
    }
}
