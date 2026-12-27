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
 * A filter of a table of the participation page: one choice from a list.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class facet {
    /**
     * Constructor.
     *
     * @param string $key Its name in the address.
     * @param string $title Label, plain text.
     * @param string $any What no choice is called.
     * @param string[] $options Value => label, plain text.
     * @param \Closure|null $test (Row, value) => whether the row has it. Null for a choice that changes what is counted
     *     and not who is listed.
     */
    public function __construct(
        /** @var string Its name in the address. */
        public readonly string $key,
        /** @var string Label. */
        public readonly string $title,
        /** @var string What no choice is called. */
        public readonly string $any,
        /** @var string[] Value => label. */
        public readonly array $options,
        /** @var \Closure|null (Row, value) => bool. */
        public readonly ?\Closure $test = null
    ) {
    }
}
