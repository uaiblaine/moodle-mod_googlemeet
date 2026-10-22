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

namespace mod_googlemeet;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/backup_restore_testable_client.php');

/**
 * The Drive name search takes an activity's recordings, not those of an activity whose name extends it
 * (stage M4 of docs/recording-lookup-plan.md).
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(client::class)]
final class name_search_test extends \advanced_testcase {
    /**
     * File names and whether they belong to the activity "Bate-papo Moodle".
     *
     * @return array
     */
    public static function names_provider(): array {
        return [
            'meet recording' => ['Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Recording', true],
            'meet notes' => ['Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Anotações do Gemini', true],
            'legacy parenthesis' => ['Bate-papo Moodle (2024-01-15 10:00).mp4', true],
            'name and extension only' => ['Bate-papo Moodle.mp4', true],
            'name only' => ['Bate-papo Moodle', true],
            'prefix before the name' => ['Turma A Bate-papo Moodle - 2026/10/20 - Recording', true],
            'longer activity name' => ['Bate-papo Moodle 2 - 2026/10/20 17:06 GMT-03:00 - Recording', false],
            'name inside a word' => ['XBate-papo Moodle - 2026/10/20 - Recording', false],
            'other activity' => ['Plantão de dúvidas - 2026/10/20 - Recording', false],
        ];
    }

    /**
     * The activity name must stand whole in the file name.
     *
     * @param string $filename Drive file name.
     * @param bool $expected Whether it belongs to the activity.
     */
    #[DataProvider('names_provider')]
    public function test_name_marks_activity(string $filename, bool $expected): void {
        $this->assertSame(
            $expected,
            client::name_marks_activity(\core_text::strtolower($filename), \core_text::strtolower('Bate-papo Moodle'))
        );
    }

    /**
     * Through the filter: "Bate-papo Moodle" leaves "Bate-papo Moodle 2"'s recording alone, which the
     * activity "Bate-papo Moodle 2" takes (the control).
     */
    public function test_filter_leaves_the_longer_name_to_its_activity(): void {
        $this->resetAfterTest();
        $reflection = new \ReflectionClass(backup_restore_testable_client::class);
        /** @var backup_restore_testable_client $client */
        $client = $reflection->newInstanceWithoutConstructor();
        $drive = [
            (object)['id' => 'one', 'name' => 'Bate-papo Moodle - 2026/10/20 17:06 GMT-03:00 - Recording'],
            (object)['id' => 'two', 'name' => 'Bate-papo Moodle 2 - 2026/10/20 18:06 GMT-03:00 - Recording'],
        ];

        $ids = array_map(static fn($r) => $r->id, $client->filter_for_test($drive, '', 'Bate-papo Moodle', 1001));
        $this->assertSame(['one'], $ids);
        $ids = array_map(static fn($r) => $r->id, $client->filter_for_test($drive, '', 'Bate-papo Moodle 2', 1002));
        $this->assertSame(['two'], $ids);
    }
}
