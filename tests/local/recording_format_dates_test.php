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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Short weekday/month dates never show a doubled dot ("Qua.. 21 Out" on a pt_BR site).
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_format::class)]
final class recording_format_dates_test extends \advanced_testcase {
    /**
     * Cases for collapse_dots().
     *
     * @return array
     */
    public static function dots_provider(): array {
        return [
            'locale abbreviation plus format dot' => ['qua.. 21 out.', 'qua. 21 out.'],
            'both abbreviations doubled' => ['qua.. 21 out.. 2026', 'qua. 21 out. 2026'],
            'three dots' => ['Wed... 21', 'Wed. 21'],
            'single dots kept' => ['Wed. 21 Oct.', 'Wed. 21 Oct.'],
            'no dot' => ['21 de outubro', '21 de outubro'],
        ];
    }

    /**
     * A run of dots becomes one; single dots stay.
     *
     * @param string $input Formatted date.
     * @param string $expected Result.
     */
    #[DataProvider('dots_provider')]
    public function test_collapse_dots(string $input, string $expected): void {
        $this->assertSame($expected, recording_format::collapse_dots($input));
    }

    /**
     * short_date() formats with the plugin's string and collapses the dots.
     */
    public function test_short_date(): void {
        $this->resetAfterTest();
        // 2026-10-21 13:57 UTC, a Wednesday.
        $time = 1792591062;
        $expected = recording_format::collapse_dots(userdate($time, get_string('strftimedmy', 'googlemeet'), 'UTC'));
        $this->assertSame($expected, recording_format::short_date($time, 'strftimedmy', 'UTC'));
        $this->assertStringNotContainsString('..', recording_format::short_date($time, 'strftimedmy', 'UTC'));
        $this->assertStringContainsString('21', recording_format::short_date($time, 'strftimedm', 'UTC'));
    }
}
