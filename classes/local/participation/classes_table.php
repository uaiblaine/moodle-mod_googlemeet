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

use mod_googlemeet\local\attendance\presence;
use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\recording_format;

/**
 * The classes of an activity: how each one went, and what is left to resolve.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class classes_table extends table {
    #[\Override]
    protected function make_rows(): array {
        $facts = $this->facts;
        $students = array_map('intval', array_keys($facts->students_of((int)$this->chosen('group'))));
        $presence = $facts->presence();
        $rows = [];
        foreach ($facts->classes() as $class) {
            $read = $presence->is_read($class->sessionid);
            $row = (object)[
                'id' => $class->key,
                'class' => $class,
                'title' => $facts->title($class),
                'read' => $read,
                'came' => 0,
                'expected' => 0,
                'followed' => 0,
                'followedtotal' => 0,
                'watched' => 0,
                'students' => count($students),
                'median' => null,
                'unmatched' => $read && $this->manages() ? $presence->unmatched($class->sessionid) : 0,
            ];
            $times = [];
            foreach ($students as $userid) {
                $watched = $facts->watched($userid, $class)['state'] === facts::WATCHED;
                $row->watched += $watched ? 1 : 0;
                if (!$read) {
                    continue;
                }
                $live = $facts->live($userid, $class);
                $came = $live === presence::PRESENT || $live === presence::PART;
                if ($came) {
                    $times[] = $presence->stay($userid, $class->sessionid)['seconds'];
                }
                $row->came += $came ? 1 : 0;
                $row->expected += $live !== presence::BEFORE ? 1 : 0;
                $row->followed += $came || $watched ? 1 : 0;
                $row->followedtotal += $live !== presence::BEFORE || $watched ? 1 : 0;
            }
            sort($times);
            $row->median = $times ? $times[intdiv(count($times), 2)] : null;
            $rows[$class->key] = $row;
        }
        return $rows;
    }

    #[\Override]
    protected function make_columns(): array {
        $live = $this->facts->has_live();
        $share = static fn(int $n, int $total): float => $total ? $n / $total : -1.0;
        $unread = static fn(): array => cell::none(get_string('participation_state_unread', 'googlemeet'));

        $columns = [new column(
            'class',
            get_string('participation_col_class', 'googlemeet'),
            fn(\stdClass $row): array => $this->class_cell($row),
            static fn(\stdClass $row): string => userdate($row->class->time, get_string('strftimedatetimeshort', 'langconfig')),
            static fn(\stdClass $row): int => $row->class->time,
            'desc',
            fixed: true
        ), new column(
            // The first cell has it on the page; a file needs a column for it.
            'title',
            get_string('participation_col_title', 'googlemeet'),
            static fn(\stdClass $row): array => $row->title === ''
                ? cell::none(get_string('participation_no_recording', 'googlemeet')) : cell::text($row->title),
            static fn(\stdClass $row): string => $row->title,
            static fn(\stdClass $row): string => \core_text::strtolower($row->title),
            default: false
        )];
        if ($live) {
            $columns[] = new column(
                'followed',
                get_string('participation_col_followed', 'googlemeet'),
                static fn(\stdClass $row): array => $row->read ? cell::ratio($row->followed, $row->followedtotal) : $unread(),
                static fn(\stdClass $row): string => $row->read ? cell::of($row->followed, $row->followedtotal) : '',
                static fn(\stdClass $row): float => $row->read ? $share($row->followed, $row->followedtotal) : -1.0,
                help: 'participation_col_followed'
            );
        }
        if (scope::site_enabled()) {
            $columns[] = new column(
                'came',
                get_string('participation_col_came', 'googlemeet'),
                fn(\stdClass $row): array => $this->came_cell($row),
                fn(\stdClass $row): string => $row->read ? cell::of($row->came, $row->expected) : $this->reading_name($row),
                static fn(\stdClass $row): float => $row->read ? $share($row->came, $row->expected) : -1.0
            );
        }
        if ($live) {
            $columns[] = new column(
                'median',
                get_string('participation_col_median', 'googlemeet'),
                fn(\stdClass $row): array => $row->median === null ? $unread() : cell::text(
                    cell::duration($row->median),
                    get_string('participation_of_length', 'googlemeet', cell::duration($this->length($row)))
                ) + ['strong' => true],
                static fn(\stdClass $row): string|int => $row->median === null ? '' : (int)round($row->median / MINSECS),
                static fn(\stdClass $row): int => $row->median ?? -1
            );
            if ($this->manages()) {
                $columns[] = new column(
                    'unmatched',
                    get_string('participation_col_unmatched', 'googlemeet'),
                    fn(\stdClass $row): array => $this->unmatched_cell($row),
                    static fn(\stdClass $row): string|int => $row->read ? $row->unmatched : '',
                    static fn(\stdClass $row): int => $row->read ? $row->unmatched : -1,
                    'desc'
                );
            }
        }
        $columns[] = new column(
            'watched',
            get_string('participation_col_watched', 'googlemeet'),
            static fn(\stdClass $row): array => match (true) {
                (bool)$row->class->recordings => cell::ratio($row->watched, $row->students),
                (bool)$row->class->hidden => cell::label(get_string('hiddenfromstudents'), 'danger'),
                default => cell::text(get_string('participation_no_recording', 'googlemeet')),
            },
            static fn(\stdClass $row): string => match (true) {
                (bool)$row->class->recordings => cell::of($row->watched, $row->students),
                (bool)$row->class->hidden => get_string('hiddenfromstudents'),
                default => get_string('participation_no_recording', 'googlemeet'),
            },
            static fn(\stdClass $row): float => $row->class->recordings ? $share($row->watched, $row->students) : -1.0,
            help: 'participation_col_recordings'
        );
        $columns[] = new column(
            'length',
            get_string('participation_col_length', 'googlemeet'),
            fn(\stdClass $row): array => $this->recorded($row) ? cell::text(cell::duration($this->recorded($row)))
                : cell::none(get_string('participation_no_recording', 'googlemeet')),
            fn(\stdClass $row): string|int => $this->recorded($row) ? (int)round($this->recorded($row) / MINSECS) : '',
            fn(\stdClass $row): int => $this->recorded($row),
            'desc',
            default: false,
            numeric: true
        );
        return $columns;
    }

    #[\Override]
    protected function make_facets(): array {
        $facets = [];
        $groups = $this->facts->groups();
        if ($groups) {
            $facets[] = new facet(
                'group',
                get_string('participation_facet_students', 'googlemeet'),
                get_string('participation_any_group', 'googlemeet'),
                $groups
            );
        }
        if (scope::site_enabled()) {
            $facets[] = new facet(
                'reading',
                get_string('participation_facet_reading', 'googlemeet'),
                get_string('participation_any_class', 'googlemeet'),
                [
                    'done' => get_string('attendance_status_done', 'googlemeet'),
                    'pending' => get_string('attendance_status_pending', 'googlemeet'),
                    'failed' => get_string('participation_reading_failed', 'googlemeet'),
                    'nodata' => get_string('participation_reading_nodata', 'googlemeet'),
                    'none' => get_string('attendance_status_none', 'googlemeet'),
                ],
                fn(\stdClass $row, string $value): bool => $value === $this->reading($row)
            );
        }
        $facets[] = new facet(
            'recording',
            get_string('participation_facet_recording', 'googlemeet'),
            get_string('participation_any_class', 'googlemeet'),
            [
                'visible' => get_string('participation_recording_visible', 'googlemeet'),
                'hidden' => get_string('hiddenfromstudents'),
                'none' => get_string('participation_no_recording', 'googlemeet'),
            ],
            static fn(\stdClass $row, string $value): bool => $value === ($row->class->recordings ? 'visible'
                : ($row->class->hidden ? 'hidden' : 'none'))
        );
        if ($this->facts->has_live()) {
            $facets[] = new facet(
                'pending',
                get_string('participation_facet_pending', 'googlemeet'),
                get_string('participation_any_class', 'googlemeet'),
                array_filter([
                    'unmatched' => $this->manages() ? get_string('participation_pending_unmatched', 'googlemeet') : '',
                    'few' => get_string('participation_pending_few', 'googlemeet'),
                ]),
                static fn(\stdClass $row, string $value): bool => $value === 'unmatched' ? $row->unmatched > 0
                    : $row->read && $row->followedtotal && 2 * $row->followed < $row->followedtotal
            );
        }
        $now = $this->facts->now;
        $month = make_timestamp((int)userdate($now, '%Y'), (int)userdate($now, '%m'));
        $before = make_timestamp((int)userdate($month - 1, '%Y'), (int)userdate($month - 1, '%m'));
        $facets[] = new facet(
            'period',
            get_string('participation_facet_when', 'googlemeet'),
            get_string('participation_any_class', 'googlemeet'),
            [
                'weeks4' => get_string('participation_period_weeks4', 'googlemeet'),
                'month' => get_string('participation_period_month', 'googlemeet'),
                'lastmonth' => get_string('participation_period_lastmonth', 'googlemeet'),
            ],
            static fn(\stdClass $row, string $value): bool => match ($value) {
                'weeks4' => $row->class->time >= $now - 4 * WEEKSECS,
                'month' => $row->class->time >= $month,
                default => $row->class->time >= $before && $row->class->time < $month,
            }
        );
        return $facets;
    }

    #[\Override]
    protected function default_order(): array {
        return ['class', 'desc'];
    }

    #[\Override]
    protected function tie(\stdClass $row): int {
        return -$row->class->time;
    }

    #[\Override]
    protected function search_text(\stdClass $row): string {
        return $row->title . ' ' . recording_format::short_date($row->class->time, 'strftimedmyhm');
    }

    #[\Override]
    public function search_label(): string {
        return get_string('participation_search_class', 'googlemeet');
    }

    #[\Override]
    public function empty_text(): string {
        return get_string('participation_empty_classes', 'googlemeet');
    }

    #[\Override]
    public function count_text(int $count): string {
        return get_string($count === 1 ? 'participation_count_class' : 'participation_count_classes', 'googlemeet', $count);
    }

    #[\Override]
    public function band(): array {
        $listed = $this->matching();
        $read = array_filter($listed, static fn(\stdClass $row): bool => $row->read);
        $recorded = array_filter($listed, static fn(\stdClass $row): bool => (bool)$row->class->recordings);
        $sum = static fn(array $rows, string $name): int => (int)array_sum(array_column($rows, $name));
        $tiles = [];
        if ($this->facts->has_live()) {
            $came = cell::percent($sum($read, 'came'), $sum($read, 'expected'));
            $tiles[] = [
                'label' => get_string('participation_tile_came', 'googlemeet'),
                'value' => $came . '%',
                'sub' => self::of_classes(count($read)),
                'percent' => $came,
            ];
        }
        if ($recorded) {
            $tiles[] = [
                'label' => get_string('participation_tile_watched', 'googlemeet'),
                'value' => cell::percent($sum($recorded, 'watched'), $sum($recorded, 'students')) . '%',
                'sub' => get_string('participation_tile_watched_sub', 'googlemeet'),
            ];
        }
        if ($this->facts->has_live()) {
            $unread = count(array_filter($listed, static fn(\stdClass $row): bool => $row->class->sessionid && !$row->read));
            $tiles[] = [
                'label' => get_string('participation_tile_unread', 'googlemeet'),
                'value' => (string)$unread,
                'sub' => get_string($unread ? 'participation_tile_unread_some' : 'participation_tile_unread_none', 'googlemeet'),
            ];
            if ($this->manages()) {
                $unmatched = $sum($this->matching('pending'), 'unmatched');
                $tiles[] = [
                    'label' => get_string('participation_tile_unmatched', 'googlemeet'),
                    'value' => (string)$unmatched,
                    'warning' => $unmatched > 0,
                    'filter' => ['pending', 'unmatched'],
                ];
            }
        }
        return $tiles;
    }

    /**
     * Whether the viewer is told of the participants nobody was matched to: whoever may match them.
     *
     * @return bool
     */
    private function manages(): bool {
        return has_capability('mod/googlemeet:manageattendance', $this->facts->context);
    }

    /**
     * How the reading of the attendance of a class went.
     *
     * @param \stdClass $row Row.
     * @return string done, pending, failed, nodata or none; '' for a recording of no session.
     */
    private function reading(\stdClass $row): string {
        return match (true) {
            $row->read => 'done',
            !$row->class->sessionid => '',
            $row->class->status === service::STATUS_PENDING => 'pending',
            in_array($row->class->status, [service::STATUS_ERROR, service::STATUS_SCOPE], true) => 'failed',
            $row->class->status === service::STATUS_NODATA => 'nodata',
            default => 'none',
        };
    }

    /**
     * How the reading of the attendance of a class went, in words.
     *
     * @param \stdClass $row Row.
     * @return string
     */
    private function reading_name(\stdClass $row): string {
        $reading = $this->reading($row);
        return $reading === '' ? '' : $this->facets()['reading']->options[$reading];
    }

    /**
     * The page of the attendance of a class, or its recording when it has no session.
     *
     * @param \stdClass $row Row.
     * @return string
     */
    private function url(\stdClass $row): string {
        $id = $this->facts->cm->id;
        $class = $row->class;
        $recordings = $class->recordings + $class->hidden;
        $url = scope::site_enabled() && $class->sessionid || !$recordings
            ? new \moodle_url('/mod/googlemeet/attendance.php', ['id' => $id, 'session' => $class->sessionid])
            : new \moodle_url('/mod/googlemeet/view.php', ['id' => $id, 'recording' => array_key_first($recordings)]);
        return $url->out(false);
    }

    /**
     * The first cell of a row.
     *
     * @param \stdClass $row Row.
     * @return array
     */
    private function class_cell(\stdClass $row): array {
        $date = recording_format::short_date($row->class->time, 'strftimedmyhm');
        return cell::text($date, $row->title, $this->url($row)) + [
            'action' => ['label' => get_string('participation_open', 'googlemeet'), 'of' => $date, 'url' => $this->url($row)],
        ];
    }

    /**
     * How many came to a class, or why that is not known.
     *
     * @param \stdClass $row Row.
     * @return array
     */
    private function came_cell(\stdClass $row): array {
        if ($row->read) {
            return cell::ratio($row->came, $row->expected);
        }
        $reading = $this->reading($row);
        return $reading === '' ? cell::none(get_string('participation_not_a_session', 'googlemeet'))
            : cell::label($this->reading_name($row), ['pending' => 'brand', 'failed' => 'danger'][$reading] ?? '');
    }

    /**
     * The participants of a class nobody was matched to.
     *
     * @param \stdClass $row Row.
     * @return array
     */
    private function unmatched_cell(\stdClass $row): array {
        if (!$row->unmatched) {
            return cell::none(get_string('none'));
        }
        return cell::label(get_string(
            $row->unmatched === 1 ? 'participation_participant' : 'participation_participants',
            'googlemeet',
            $row->unmatched
        ), 'warning');
    }

    /**
     * How long a class was.
     *
     * @param \stdClass $row Row.
     * @return int Seconds.
     */
    private function length(\stdClass $row): int {
        return $this->facts->presence()->length($row->class->sessionid, $row->class->duration);
    }

    /**
     * How long the recordings of a class are.
     *
     * @param \stdClass $row Row.
     * @return int Seconds.
     */
    private function recorded(\stdClass $row): int {
        return array_sum(array_map(
            static fn(\stdClass $recording): int => recording_format::recording_duration_to_seconds($recording->duration),
            $row->class->recordings + $row->class->hidden
        ));
    }
}
