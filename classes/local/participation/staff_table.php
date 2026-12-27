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

use mod_googlemeet\local\attendance\report;

/**
 * Who runs the classes of an activity, and how many of them each one was in.
 *
 * No group fence applies: the rows follow mod/googlemeet:viewstaffattendance, which {@see report::staff_summary()} asks.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class staff_table extends table {
    #[\Override]
    protected function make_rows(): array {
        global $USER;

        $rows = [];
        $summary = $this->facts->has_live()
            ? report::staff_summary($this->facts->googlemeet, $this->facts->now, (int)$USER->id) : [];
        foreach ($summary as $place => $person) {
            $rows[] = (object)($person + ['id' => $person['userid'], 'place' => $place]);
        }
        return $rows;
    }

    #[\Override]
    protected function make_columns(): array {
        return [new column(
            'name',
            get_string('attendance_col_name', 'googlemeet'),
            static fn(\stdClass $row): array => cell::text($row->name) + ['strong' => true, 'labels' => $row->organiser
                ? [['label' => get_string('attendance_organiser', 'googlemeet'), 'tone' => '']] : []],
            static fn(\stdClass $row): string => $row->name,
            static fn(\stdClass $row): int => $row->place,
            fixed: true
        ), new column(
            'role',
            get_string('attendance_col_role', 'googlemeet'),
            static fn(\stdClass $row): array => cell::text($row->roles),
            static fn(\stdClass $row): string => $row->roles,
            static fn(\stdClass $row): string => \core_text::strtolower($row->roles)
        ), new column(
            'attended',
            get_string('participation_col_attended', 'googlemeet'),
            static fn(\stdClass $row): array => cell::ratio($row->attended, $row->held),
            static fn(\stdClass $row): string => cell::of($row->attended, $row->held),
            static fn(\stdClass $row): int => $row->attended,
            'desc'
        ), new column(
            'time',
            get_string('participation_col_time', 'googlemeet'),
            static fn(\stdClass $row): array => cell::text(cell::duration($row->minutes * MINSECS)),
            static fn(\stdClass $row): int => $row->minutes,
            static fn(\stdClass $row): int => $row->minutes,
            'desc',
            numeric: true
        ), new column(
            'late',
            get_string('participation_col_late', 'googlemeet'),
            static fn(\stdClass $row): array => $row->avglate === null
                ? cell::none(get_string('participation_never_live', 'googlemeet'))
                : cell::text(get_string('participation_minutes', 'googlemeet', format_float($row->avglate, 1))),
            static fn(\stdClass $row): string => $row->avglate === null ? '' : format_float($row->avglate, 1),
            static fn(\stdClass $row): float => $row->avglate ?? -1.0,
            'desc',
            numeric: true
        )];
    }

    #[\Override]
    protected function make_facets(): array {
        return [];
    }

    #[\Override]
    protected function default_order(): array {
        return ['name', 'asc'];
    }

    #[\Override]
    protected function tie(\stdClass $row): int {
        return $row->place;
    }

    #[\Override]
    public function empty_text(): string {
        return get_string('participation_empty_staff', 'googlemeet');
    }

    #[\Override]
    public function count_text(int $count): string {
        return get_string($count === 1 ? 'participation_count_person' : 'participation_count_people', 'googlemeet', $count);
    }
}
