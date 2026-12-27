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
 * The columns a reader chose for each table of the participation page, one user preference for the whole site.
 *
 * What is stored is a wish too: a table shows the columns it has for this reader, so a column of a field they may no
 * longer see is not shown.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class column_choice {
    /** @var string Name of the user preference. */
    public const PREFERENCE = 'mod_googlemeet_participation_columns';

    /** @var int Most columns kept for one table. */
    private const LIMIT = 30;

    /**
     * The columns the current user chose for a table.
     *
     * @param string $tab One of criteria::TABS.
     * @return string[]|null Column keys, null for the default ones.
     */
    public static function get(string $tab): ?array {
        $stored = self::stored()[$tab] ?? null;
        return is_array($stored) ? self::clean($stored) : null;
    }

    /**
     * Store the columns the current user chose for a table.
     *
     * @param string $tab One of criteria::TABS.
     * @param string[]|null $keys Column keys, null for the default ones.
     * @return void
     */
    public static function set(string $tab, ?array $keys): void {
        $stored = array_intersect_key(self::stored(), array_flip(criteria::TABS));
        unset($stored[$tab]);
        if ($keys !== null) {
            $stored[$tab] = self::clean($keys);
        }
        if ($stored) {
            set_user_preference(self::PREFERENCE, json_encode($stored));
        } else {
            unset_user_preference(self::PREFERENCE);
        }
    }

    /**
     * The stored choice of every table.
     *
     * @return array Tab => column keys.
     */
    private static function stored(): array {
        $stored = json_decode((string)get_user_preferences(self::PREFERENCE, ''), true);
        return is_array($stored) ? $stored : [];
    }

    /**
     * Keep what can be the key of a column.
     *
     * @param array $keys Values.
     * @return string[]
     */
    private static function clean(array $keys): array {
        $keys = array_filter($keys, static fn($key): bool => is_string($key) && preg_match('/^[a-z0-9_]{1,30}$/', $key));
        return array_slice(array_values(array_unique($keys)), 0, self::LIMIT);
    }
}
