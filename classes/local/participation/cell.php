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
 * What a cell of the participation page shows, for the template mod_googlemeet/participation_cell.
 *
 * Every text is plain: the template escapes it once.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cell {
    /**
     * A text, with a quieter line under it.
     *
     * @param string $value Text.
     * @param string $sub Second line, '' for none.
     * @param string $url Where the text leads, '' for nowhere.
     * @return array
     */
    public static function text(string $value, string $sub = '', string $url = ''): array {
        return ['value' => $value, 'sub' => $sub, 'url' => $url];
    }

    /**
     * How many of a total, with a meter.
     *
     * @param int $n How many.
     * @param int $total Of how many.
     * @return array Nothing for a total of none: that is no figure.
     */
    public static function ratio(int $n, int $total): array {
        return $total ? ['value' => self::of($n, $total), 'strong' => true, 'meter' => ['percent' => self::percent($n, $total)]]
            : self::none(get_string('participation_nothing_counted', 'googlemeet'));
    }

    /**
     * A state, with a quieter line under it.
     *
     * @param string $label Name of the state.
     * @param string $tone brand, success, warning, danger, or '' for a neutral one.
     * @param string $sub Second line, '' for none.
     * @return array
     */
    public static function label(string $label, string $tone = '', string $sub = ''): array {
        return ['labels' => [['label' => $label, 'tone' => $tone]], 'sub' => $sub];
    }

    /**
     * Nothing to show.
     *
     * @param string $why Why, for whoever hears the page.
     * @return array
     */
    public static function none(string $why): array {
        return ['none' => $why];
    }

    /**
     * How many of a total, in words.
     *
     * Never "3/5": a spreadsheet reads that as a day.
     *
     * @param int $n How many.
     * @param int $total Of how many.
     * @return string
     */
    public static function of(int $n, int $total): string {
        return get_string('participation_of', 'googlemeet', ['n' => $n, 'total' => $total]);
    }

    /**
     * A share as a whole percentage.
     *
     * @param int $n How many.
     * @param int $total Of how many.
     * @return int
     */
    public static function percent(int $n, int $total): int {
        return $total ? max(0, min(100, (int)round($n * 100 / $total))) : 0;
    }

    /**
     * A length of time in whole minutes, or in hours and minutes.
     *
     * @param int $seconds Seconds.
     * @return string
     */
    public static function duration(int $seconds): string {
        $minutes = (int)round($seconds / MINSECS);
        return $minutes < 100 ? get_string('participation_minutes', 'googlemeet', $minutes)
            : get_string('participation_hours', 'googlemeet', [
                'h' => intdiv($minutes, 60),
                'min' => sprintf('%02d', $minutes % 60),
            ]);
    }
}
