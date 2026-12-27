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

use mod_googlemeet\local\attendance\report;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Exports carry what people wrote as text in every data format.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(table_export::class)]
#[CoversClass(report::class)]
#[CoversClass(report_builder::class)]
final class table_export_test extends \advanced_testcase {
    /** @var string A name that is markup, holds an ampersand and points at another server. */
    private const HOSTILE = 'Ana & <img src="https://attacker.example/x.png"><b>Bold</b>';

    /**
     * The two exports of the plugin, with hostile names in cells and headings.
     *
     * @return array[]
     */
    public static function table_provider(): array {
        return ['attendance' => ['attendance'], 'viewing report' => ['viewing']];
    }

    /**
     * Build one export table.
     *
     * @param string $which attendance or viewing.
     * @return array ['columns' => [...], 'rows' => [...]]
     */
    private function table(string $which): array {
        if ($which === 'attendance') {
            return report::export_table([['kind' => report::ROW_UNMATCHED, 'name' => self::HOSTILE, 'email' => '',
                'meetname' => self::HOSTILE, 'roles' => self::HOSTILE, 'timejoined' => 0, 'timeleft' => 0,
                'durationseconds' => 60, 'sessions' => 1]]);
        }
        $user = $this->getDataGenerator()->create_user();
        // As another writer than the profile form left them: an import, a directory sync, an older version.
        $user->firstname = $user->department = self::HOSTILE;
        return report_builder::export_table([
            'recordings' => [7 => (object)['id' => 7, 'name' => self::HOSTILE, 'createdtime' => 86400]],
            'rows' => [['user' => $user, 'completed' => 0, 'lastaccess' => 0, 'cells' => [7 => [
                'opened' => true, 'completed' => false, 'marked' => false, 'leftseconds' => 180, 'timemodified' => 0,
            ]]]],
        ], ['department']);
    }

    /**
     * What the plugin sends in a data format.
     *
     * @param string $which attendance or viewing.
     * @param string $dataformat Data format.
     * @return string
     */
    private function export(string $which, string $dataformat): string {
        $table = $this->table($which);
        ob_start();
        try {
            table_export::download('export', $dataformat, $table['columns'], $table['rows']);
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * No cell or heading is markup in the HTML export; the CSV one keeps the plain text.
     *
     * @param string $which attendance or viewing.
     */
    #[DataProvider('table_provider')]
    public function test_html_is_escaped_and_csv_is_plain(string $which): void {
        $this->resetAfterTest();
        $html = $this->export($which, 'html');
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('Ana &amp; &lt;img', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        if ($which === 'viewing') {
            $this->assertMatchesRegularExpression('~<th>Ana &amp; &lt;img[^<]*</th>~', $html);
        }

        $csv = $this->export($which, 'csv');
        $this->assertStringContainsString(str_replace('"', '""', self::HOSTILE), $csv);
        $this->assertStringNotContainsString('&lt;', $csv);
    }

    /**
     * The cells core's PDF writer is handed hold no markup; its headings, which it prints as plain text, stay plain.
     *
     * @param string $which attendance or viewing.
     */
    #[DataProvider('table_provider')]
    public function test_pdf_cells_are_escaped(string $which): void {
        $this->resetAfterTest();
        $table = $this->table($which);
        $pdf = new class extends \dataformat_pdf\writer {
            /** @var array Cells and headings received. */
            public $received = [];
            /**
             * Keep the cells.
             *
             * @param array $record Cells.
             * @param int $rownum Row number.
             */
            public function write_record($record, $rownum) {
                $this->received[] = $this->format_record($record);
            }
        };
        $this->assertTrue($pdf->supports_html(), 'Core writes PDF cells as HTML, or this escaping would show.');
        foreach ($table['rows'] as $i => $row) {
            $pdf->write_record(table_export::record($row, $pdf->supports_html()), $i);
        }
        $cells = implode("\n", array_merge(...array_map('array_values', $pdf->received)));
        $this->assertStringNotContainsString('<', $cells);
        $this->assertStringContainsString('Ana &amp; &lt;img', $cells);
        $this->assertSame($table['columns'], table_export::headings('pdf', $table['columns']));
    }

    /**
     * Every download of the plugin goes through {@see table_export}: no other file calls core's.
     */
    public function test_every_download_is_a_table_export(): void {
        $root = dirname(__DIR__, 2);
        $callers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || str_starts_with($path, 'tests/')) {
                continue;
            }
            if (preg_match('/dataformat::(download_data|write_data)/', file_get_contents($file->getPathname()))) {
                $callers[] = $path;
            }
        }
        $this->assertSame(['classes/local/table_export.php'], $callers);
    }
}
