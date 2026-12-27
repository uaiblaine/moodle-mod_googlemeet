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
 * A column of a table of the participation page.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class column {
    /**
     * Constructor.
     *
     * @param string $key Its name in the address and in the preference.
     * @param string $title Heading, plain text.
     * @param \Closure $cell Row => cell for the template, from {@see cell}.
     * @param \Closure $file Row => plain text or number for the file.
     * @param \Closure|null $sort Row => value to sort by, null for a column with no order.
     * @param string $first Direction of the first press of its heading: asc or desc.
     * @param bool $default Whether it is shown until the reader chooses columns.
     * @param bool $fixed Whether it is always shown.
     * @param bool $numeric Whether its values line up at the end.
     * @param string $help Help string identifier of the plugin, '' for none.
     */
    public function __construct(
        /** @var string Its name in the address and in the preference. */
        public readonly string $key,
        /** @var string Heading, plain text. */
        public readonly string $title,
        /** @var \Closure Row => cell for the template. */
        public readonly \Closure $cell,
        /** @var \Closure Row => value for the file. */
        public readonly \Closure $file,
        /** @var \Closure|null Row => value to sort by. */
        public readonly ?\Closure $sort = null,
        /** @var string Direction of the first press of its heading. */
        public readonly string $first = 'asc',
        /** @var bool Whether it is shown until the reader chooses columns. */
        public readonly bool $default = true,
        /** @var bool Whether it is always shown. */
        public readonly bool $fixed = false,
        /** @var bool Whether its values line up at the end. */
        public readonly bool $numeric = false,
        /** @var string Help string identifier, '' for none. */
        public readonly string $help = ''
    ) {
    }
}
