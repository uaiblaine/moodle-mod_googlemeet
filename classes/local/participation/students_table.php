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

namespace mod_googlemeet\local\participation;

/**
 * The students of an activity: who is falling behind, live and in the recordings.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class students_table extends table {
    /** @var int Classes of the strip. */
    public const STRIP_CLASSES = 10;

    /** @var int Classes of the map. */
    public const MAP_CLASSES = 30;

    #[\Override]
    protected function make_rows(): array {
        $students = $this->facts->students();
        $places = self::places(array_map(
            static fn(\stdClass $user): string => $user->lastname . ' ' . $user->firstname,
            $students
        ));
        $period = $this->period();
        return array_map(fn(\stdClass $user): \stdClass => (object)[
            'id' => (int)$user->id,
            'user' => $user,
            'name' => fullname($user),
            'place' => $places[$user->id],
            'groups' => $this->facts->groups_of((int)$user->id),
            'figures' => $this->facts->figures((int)$user->id, $period),
            'last' => $this->facts->last_activity((int)$user->id),
            'inactive' => $this->facts->is_inactive((int)$user->id),
            'practice' => $this->facts->practice()[$user->id] ?? null,
        ], $students);
    }

    #[\Override]
    protected function make_columns(): array {
        $live = $this->facts->has_live();
        $recorded = (bool)$this->facts->counted() && array_filter(array_column($this->facts->counted(), 'recordings'));
        $share = static fn(int $n, int $total): float => $total ? $n / $total : -1.0;

        $columns = [new column(
            'name',
            get_string('participation_col_student', 'googlemeet'),
            fn(\stdClass $row): array => $this->name_cell($row),
            static fn(\stdClass $row): string => $row->name,
            static fn(\stdClass $row): int => $row->place,
            fixed: true
        )];
        if ($this->facts->groups()) {
            $columns[] = new column(
                'group',
                get_string('group'),
                static fn(\stdClass $row): array => $row->groups ? cell::text(implode(', ', $row->groups))
                    : cell::none(get_string('groupsnone')),
                static fn(\stdClass $row): string => implode(', ', $row->groups),
                static fn(\stdClass $row): string => implode(', ', $row->groups)
            );
        }
        if ($this->facts->counted()) {
            $columns[] = new column(
                'strip',
                get_string('participation_col_strip', 'googlemeet', self::STRIP_CLASSES),
                fn(\stdClass $row): array => ['strip' => $this->strip($row->id), 'striptext' => $this->strip_text($row->id)],
                fn(\stdClass $row): string => $this->strip_text($row->id)
            );
        }
        if ($live) {
            $columns[] = new column(
                'followed',
                get_string('participation_col_followed', 'googlemeet'),
                static fn(\stdClass $row): array => cell::ratio($row->figures->followed, $row->figures->followedtotal),
                static fn(\stdClass $row): string => cell::of($row->figures->followed, $row->figures->followedtotal),
                static fn(\stdClass $row): float => $share($row->figures->followed, $row->figures->followedtotal),
                help: 'participation_col_followed'
            );
            $columns[] = new column(
                'live',
                get_string('participation_col_live', 'googlemeet'),
                static fn(\stdClass $row): array => cell::ratio($row->figures->live, $row->figures->livetotal),
                static fn(\stdClass $row): string => cell::of($row->figures->live, $row->figures->livetotal),
                static fn(\stdClass $row): float => $share($row->figures->live, $row->figures->livetotal)
            );
        }
        if ($recorded) {
            $columns[] = new column(
                'recordings',
                get_string('participation_col_recordings', 'googlemeet'),
                static fn(\stdClass $row): array => cell::ratio($row->figures->recordings, $row->figures->recordingstotal),
                static fn(\stdClass $row): string => cell::of($row->figures->recordings, $row->figures->recordingstotal),
                static fn(\stdClass $row): float => $share($row->figures->recordings, $row->figures->recordingstotal),
                help: 'participation_col_recordings'
            );
        }
        $columns[] = new column(
            'last',
            get_string('participation_col_last', 'googlemeet'),
            fn(\stdClass $row): array => $this->last_cell($row),
            static fn(\stdClass $row): string => $row->last
                ? userdate($row->last, get_string('strftimedatetimeshort', 'langconfig')) : get_string('never'),
            static fn(\stdClass $row): int => $row->last
        );
        if ($live) {
            $columns[] = new column(
                'time',
                get_string('participation_col_time', 'googlemeet'),
                static fn(\stdClass $row): array => $row->figures->seconds ? cell::text(cell::duration($row->figures->seconds))
                    : cell::none(get_string('participation_never_live', 'googlemeet')),
                static fn(\stdClass $row): int => (int)round($row->figures->seconds / MINSECS),
                static fn(\stdClass $row): int => $row->figures->seconds,
                'desc',
                default: false,
                numeric: true
            );
            $columns[] = new column(
                'late',
                get_string('participation_col_late', 'googlemeet'),
                static fn(\stdClass $row): array => $row->figures->late === null
                    ? cell::none(get_string('participation_never_live', 'googlemeet'))
                    : cell::text(get_string('participation_minutes', 'googlemeet', format_float($row->figures->late, 1))),
                static fn(\stdClass $row): string => $row->figures->late === null ? '' : format_float($row->figures->late, 1),
                static fn(\stdClass $row): float => $row->figures->late ?? -1.0,
                'desc',
                default: false,
                numeric: true
            );
        }
        if ($this->facts->practice()) {
            $correct = static fn(\stdClass $row): int => cell::percent(
                (int)($row->practice->correct ?? 0),
                (int)($row->practice->answers ?? 0)
            );
            $columns[] = new column(
                'practice',
                get_string('participation_col_practice', 'googlemeet'),
                static fn(\stdClass $row): array => $row->practice ? cell::text(
                    get_string('participation_correct', 'googlemeet', $correct($row)),
                    get_string('participation_answers', 'googlemeet', (int)$row->practice->answers)
                ) : cell::none(get_string('participation_never_practised', 'googlemeet')),
                static fn(\stdClass $row): string => $row->practice
                    ? cell::of((int)$row->practice->correct, (int)$row->practice->answers) : '',
                static fn(\stdClass $row): int => $row->practice ? $correct($row) : -1,
                default: false
            );
        }
        foreach ($this->facts->identity_fields() as $field) {
            $columns[] = new column(
                $field,
                \core_user\fields::get_display_name($field),
                static fn(\stdClass $row): array => cell::text((string)($row->user->$field ?? '')),
                static fn(\stdClass $row): string => (string)($row->user->$field ?? ''),
                static fn(\stdClass $row): string => \core_text::strtolower((string)($row->user->$field ?? '')),
                default: false
            );
        }
        return $columns;
    }

    #[\Override]
    protected function make_facets(): array {
        $facets = [];
        $groups = $this->facts->groups();
        if ($groups) {
            $facets[] = new facet(
                'group',
                get_string('group'),
                get_string('participation_any_group', 'googlemeet'),
                $groups,
                static fn(\stdClass $row, string $value): bool => isset($row->groups[(int)$value])
            );
        }
        $live = $this->facts->has_live();
        $everybody = get_string('participation_any_student', 'googlemeet');
        $attention = [
            'missed' => $live ? get_string('participation_attention_missed', 'googlemeet', facts::MISSED_CLASSES) : '',
            'inactive' => get_string('participation_attention_inactive', 'googlemeet', facts::INACTIVE_DAYS),
            'neverlive' => $live ? get_string('participation_attention_neverlive', 'googlemeet') : '',
            'neverrecording' => get_string('participation_attention_neverrecording', 'googlemeet'),
        ];
        $facets[] = new facet(
            'attention',
            get_string('participation_facet_attention', 'googlemeet'),
            $everybody,
            array_filter($attention),
            static fn(\stdClass $row, string $value): bool => match ($value) {
                'missed' => $row->figures->missed,
                'inactive' => $row->inactive,
                'neverlive' => $row->figures->livetotal && !$row->figures->live,
                default => $row->figures->recordingstotal && !$row->figures->recordings,
            }
        );
        if ($live) {
            $facets[] = new facet(
                'followed',
                get_string('participation_facet_followed', 'googlemeet'),
                $everybody,
                [
                    'most' => get_string('participation_followed_most', 'googlemeet'),
                    'half' => get_string('participation_followed_half', 'googlemeet'),
                    'few' => get_string('participation_followed_few', 'googlemeet'),
                ],
                static function (\stdClass $row, string $value): bool {
                    $figures = $row->figures;
                    return $figures->followedtotal && $value === match (true) {
                        4 * $figures->followed >= 3 * $figures->followedtotal => 'most',
                        2 * $figures->followed >= $figures->followedtotal => 'half',
                        default => 'few',
                    };
                }
            );
        }
        $facets[] = new facet(
            'period',
            get_string('participation_facet_period', 'googlemeet'),
            get_string('participation_period_all', 'googlemeet'),
            [
                'last10' => get_string('participation_period_last10', 'googlemeet'),
                'weeks4' => get_string('participation_period_weeks4', 'googlemeet'),
                'month' => get_string('participation_period_month', 'googlemeet'),
            ]
        );
        return $facets;
    }

    #[\Override]
    protected function default_order(): array {
        $columns = $this->columns();
        return [isset($columns['followed']) ? 'followed' : (isset($columns['recordings']) ? 'recordings' : 'name'), 'asc'];
    }

    #[\Override]
    protected function tie(\stdClass $row): int {
        return $row->place;
    }

    #[\Override]
    protected function search_text(\stdClass $row): string {
        return $row->name;
    }

    #[\Override]
    public function search_label(): string {
        return get_string('participation_search_student', 'googlemeet');
    }

    #[\Override]
    public function empty_text(): string {
        return get_string('participation_empty_students', 'googlemeet');
    }

    #[\Override]
    public function count_text(int $count): string {
        return get_string($count === 1 ? 'participation_count_student' : 'participation_count_students', 'googlemeet', $count);
    }

    #[\Override]
    public function band(): array {
        $listed = $this->matching();
        // Under every other filter, as the options are counted: the tile and the list it opens never disagree.
        $all = $this->matching('attention');
        $figures = array_column($listed, 'figures');
        $sum = static fn(string $name): int => (int)array_sum(array_column($figures, $name));
        $most = static fn(string $name): int => $figures ? max(array_column($figures, $name)) : 0;
        $tiles = [];
        if ($this->facts->has_live()) {
            $missed = count(array_filter($all, static fn(\stdClass $row): bool => $row->figures->missed));
            $tiles[] = [
                'label' => get_string('participation_tile_missed', 'googlemeet', facts::MISSED_CLASSES),
                'value' => (string)$missed,
                'warning' => $missed > 0,
                'filter' => ['attention', 'missed'],
            ];
        }
        $inactive = count(array_filter($all, static fn(\stdClass $row): bool => $row->inactive));
        $tiles[] = [
            'label' => get_string('participation_attention_inactive', 'googlemeet', facts::INACTIVE_DAYS),
            'value' => (string)$inactive,
            'warning' => $inactive > 0,
            'filter' => ['attention', 'inactive'],
        ];
        if ($this->facts->has_live()) {
            $tiles[] = [
                'label' => get_string('participation_col_followed', 'googlemeet'),
                'value' => cell::percent($sum('followed'), $sum('followedtotal')) . '%',
                'sub' => get_string('participation_tile_followed', 'googlemeet'),
                'percent' => cell::percent($sum('followed'), $sum('followedtotal')),
            ];
            $tiles[] = [
                'label' => get_string('participation_col_live', 'googlemeet'),
                'value' => cell::percent($sum('live'), $sum('livetotal')) . '%',
                'sub' => self::of_classes($most('livetotal')),
            ];
        }
        if (isset($this->columns()['recordings'])) {
            $tiles[] = [
                'label' => get_string('participation_tile_recordings_title', 'googlemeet'),
                'value' => cell::percent($sum('recordings'), $sum('recordingstotal')) . '%',
                'sub' => get_string(
                    $most('recordingstotal') === 1 ? 'participation_tile_recordings_one' : 'participation_tile_recordings',
                    'googlemeet',
                    $most('recordingstotal')
                ),
            ];
        }
        return $tiles;
    }

    /**
     * The file: the table, or one column per class where the map is shown.
     *
     * @return array As {@see table::file()}. Every class of the period is in it, also the ones the page has no room for.
     */
    #[\Override]
    public function file(): array {
        if (!$this->criteria->map) {
            return parent::file();
        }
        $columns = [
            'name' => get_string('participation_col_student', 'googlemeet'),
            'total' => $this->map_total_title(),
        ];
        $classes = $this->facts->counted($this->period());
        foreach ($classes as $class) {
            $title = $this->facts->title($class);
            $columns[$class->key] = userdate($class->time, get_string('strftimedatetimeshort', 'langconfig'))
                . ($title === '' ? '' : ' · ' . $title);
        }
        $rows = [];
        foreach ($this->sorted() as $row) {
            $line = ['name' => $row->name, 'total' => $this->map_total($row)];
            foreach ($classes as $class) {
                $line[$class->key] = $this->state_text($row->id, $class);
            }
            $rows[] = $line;
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * The classes of the map, newest first.
     *
     * @return \stdClass[] As {@see facts::counted()}.
     */
    public function map_classes(): array {
        return array_slice($this->facts->counted($this->period()), 0, self::MAP_CLASSES, true);
    }

    /**
     * How many classes the period has.
     *
     * @return int
     */
    public function class_count(): int {
        return count($this->facts->counted($this->period()));
    }

    /**
     * The title of a class of the map.
     *
     * @param \stdClass $class A class of {@see self::map_classes()}.
     * @return string Plain text, '' without a recording.
     */
    public function class_title(\stdClass $class): string {
        return $this->facts->title($class);
    }

    /**
     * Whether attendance was read in this activity ({@see facts::has_live()}).
     *
     * @return bool
     */
    public function has_live(): bool {
        return $this->facts->has_live();
    }

    /**
     * Heading of the column of the map that adds up a student.
     *
     * @return string
     */
    public function map_total_title(): string {
        return get_string(
            $this->facts->has_live() ? 'participation_col_followed' : 'participation_col_recordings',
            'googlemeet'
        );
    }

    /**
     * How many classes of the map a student followed.
     *
     * @param \stdClass $row Row.
     * @return string
     */
    public function map_total(\stdClass $row): string {
        return $this->facts->has_live() ? cell::of($row->figures->followed, $row->figures->followedtotal)
            : cell::of($row->figures->recordings, $row->figures->recordingstotal);
    }

    /**
     * The mark of a class for a student.
     *
     * @param int $userid User id.
     * @param \stdClass $class A class of {@see facts::counted()}.
     * @return array 'state' (one of facts::STATE_*) and 'text', what it means.
     */
    public function mark(int $userid, \stdClass $class): array {
        return ['state' => $this->facts->state($userid, $class)['state'], 'text' => $this->state_text($userid, $class)];
    }

    /**
     * What a student did in a class, in words.
     *
     * @param int $userid User id.
     * @param \stdClass $class A class of {@see facts::counted()}.
     * @return string
     */
    private function state_text(int $userid, \stdClass $class): string {
        return class_text::of($this->facts, $userid, $class);
    }

    /**
     * The last classes of the period, newest first.
     *
     * @return \stdClass[]
     */
    private function strip_classes(): array {
        return array_slice($this->facts->counted($this->period()), 0, self::STRIP_CLASSES, true);
    }

    /**
     * The marks of the last classes of a student.
     *
     * @param int $userid User id.
     * @return array[] Each: state.
     */
    private function strip(int $userid): array {
        return array_values(array_map(
            fn(\stdClass $class): array => ['state' => $this->facts->state($userid, $class)['state']],
            $this->strip_classes()
        ));
    }

    /**
     * The marks of the last classes of a student, in words.
     *
     * @param int $userid User id.
     * @return string
     */
    private function strip_text(int $userid): string {
        $counts = array_count_values(array_column($this->strip($userid), 'state'));
        $parts = [];
        foreach ($counts as $state => $n) {
            $parts[] = class_text::state_name($state) . ': ' . $n;
        }
        return implode('. ', $parts);
    }

    /**
     * The first cell of a row.
     *
     * @param \stdClass $row Row.
     * @return array
     */
    private function name_cell(\stdClass $row): array {
        $url = new \moodle_url('/user/view.php', ['id' => $row->id, 'course' => $this->facts->cm->course]);
        return cell::text($row->name, '', $url->out(false)) + [
            'strong' => true,
            'labels' => $row->figures->missed ? [[
                'label' => get_string('participation_badge_missed', 'googlemeet', facts::MISSED_CLASSES),
                'tone' => 'warning',
            ]] : [],
            'action' => [
                'label' => get_string('participation_see_classes', 'googlemeet'),
                'of' => $row->name,
                'url' => page_url::of($this->facts->cm, $this->criteria->params() + ['student' => $row->id])->out(false),
            ],
        ];
    }

    /**
     * The cell of the last activity.
     *
     * @param \stdClass $row Row.
     * @return array
     */
    private function last_cell(\stdClass $row): array {
        if (!$row->last) {
            return cell::label(get_string('never'), 'warning');
        }
        $days = (int)round((usergetmidnight($this->facts->now) - usergetmidnight($row->last)) / DAYSECS);
        $ago = match (true) {
            $days <= 0 => get_string('today', 'calendar'),
            $days === 1 => get_string('yesterday', 'calendar'),
            default => get_string('participation_days_ago', 'googlemeet', $days),
        };
        $date = userdate($row->last, get_string('strftimedatetimeshort', 'langconfig'));
        return $row->inactive ? ['value' => $date, 'labels' => [['label' => $ago, 'tone' => 'warning']], 'below' => true]
            : cell::text($date, $ago);
    }

    /**
     * The period in force.
     *
     * @return string One of facts::PERIODS.
     */
    private function period(): string {
        // Asked while the rows are made: the filters need no row, so this never turns in circles.
        return $this->chosen('period');
    }
}
