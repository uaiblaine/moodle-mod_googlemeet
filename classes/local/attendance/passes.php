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

namespace mod_googlemeet\local\attendance;

/**
 * The time a participant was in the room, pass by pass, as googlemeet_attendance.spans keeps it.
 *
 * The text is "start-end" pairs separated by commas, in seconds from the row's own timejoined ("0-1200,1290-3610"),
 * so that whatever moves the row in time (a restore, a course reset) moves its passes too. Time on two devices at once
 * is one pass. Only this class knows the format.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passes {
    /**
     * The text of a participant's passes.
     *
     * @param array $intervals [[start, end], ...] in Unix time, in any order; the first start is the row's timejoined.
     * @return string|null Null when there is none.
     */
    public static function encode(array $intervals): ?string {
        $intervals = self::merge($intervals);
        if (!$intervals) {
            return null;
        }
        $origin = $intervals[0][0];
        return implode(',', array_map(
            static fn(array $pass): string => ($pass[0] - $origin) . '-' . ($pass[1] - $origin),
            $intervals
        ));
    }

    /**
     * The passes a stored text says.
     *
     * @param string|null $text The column.
     * @param int $timejoined The row's timejoined.
     * @return array|null [[start, end], ...] in Unix time, oldest first; null when they are not known: never kept,
     *     emptied, or not a text {@see self::encode()} writes.
     */
    public static function decode(?string $text, int $timejoined): ?array {
        if ($text === null || !preg_match('/^\d{1,9}-\d{1,9}(,\d{1,9}-\d{1,9})*$/D', $text)) {
            return null;
        }
        $passes = [];
        foreach (explode(',', $text) as $pass) {
            [$start, $end] = array_map('intval', explode('-', $pass));
            if ($end < $start) {
                return null;
            }
            $passes[] = [$timejoined + $start, $timejoined + $end];
        }
        return self::encode($passes) === $text ? $passes : null;
    }

    /**
     * A text that comes from outside (a backup), null unless {@see self::encode()} could have written it for that row.
     *
     * @param mixed $text Text.
     * @param int $timejoined The row's timejoined.
     * @param int $timeleft The row's timeleft, where its last pass ends.
     * @return string|null
     */
    public static function clean($text, int $timejoined, int $timeleft): ?string {
        $passes = is_string($text) && $timejoined > 0 ? self::decode($text, $timejoined) : null;
        return $passes && end($passes)[1] === $timeleft ? $text : null;
    }

    /**
     * Intervals in order, with the ones that touch or overlap joined.
     *
     * @param array $intervals [[start, end], ...].
     * @return array
     */
    private static function merge(array $intervals): array {
        usort($intervals, static fn(array $a, array $b): int => $a <=> $b);
        $merged = [];
        foreach ($intervals as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }
        return $merged;
    }
}
