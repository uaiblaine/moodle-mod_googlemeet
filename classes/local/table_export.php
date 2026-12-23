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
 * Download of a table of plain text values in any data format of the site.
 *
 * Core prints the cells of the formats that support HTML (HTML and PDF) as markup and leaves the
 * escaping to its caller. The values here are plain text that participants, students and teachers
 * write, so they are escaped for those formats alone.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class table_export {
    /**
     * Send the table to the browser.
     *
     * @param string $filename File name without extension.
     * @param string $dataformat Data format plugin (csv, excel, html, ods, pdf...).
     * @param string[] $columns Column headings, plain text.
     * @param iterable $rows Rows of plain text or numeric cells.
     * @return void
     */
    public static function download(string $filename, string $dataformat, array $columns, iterable $rows): void {
        \core\dataformat::download_data(
            $filename,
            $dataformat,
            self::headings($dataformat, $columns),
            $rows,
            [self::class, 'record']
        );
    }

    /**
     * The column headings as a data format needs them.
     *
     * Core's PDF writer prints headings as plain text, unlike its cells; every other format that supports
     * HTML is taken to print them as markup.
     *
     * @param string $dataformat Data format plugin.
     * @param string[] $columns Column headings, plain text.
     * @return string[]
     */
    public static function headings(string $dataformat, array $columns): array {
        $html = $dataformat !== 'pdf' && \core\dataformat::get_format_instance($dataformat)->supports_html();
        return self::record($columns, $html);
    }

    /**
     * One row as a data format needs it, called by core for each one.
     *
     * @param array $record Cells, plain text or numbers.
     * @param bool $supportshtml Whether the format prints cells as markup.
     * @return array
     */
    public static function record(array $record, bool $supportshtml): array {
        return $supportshtml ? array_map(static fn($cell) => is_string($cell) ? s($cell) : $cell, $record) : $record;
    }
}
