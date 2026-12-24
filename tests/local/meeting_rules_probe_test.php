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

use mod_googlemeet\local\attendance\meet_api_source;
use mod_googlemeet\local\attendance\meet_rest;
use mod_googlemeet\rest_fake_curl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/rest_fake_curl.php');

/**
 * What the read-only probe of the room settings asks Google and reports.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_rules_probe::class)]
#[CoversClass(meet_api_source::class)]
#[CoversClass(meet_rest::class)]
final class meeting_rules_probe_test extends \basic_testcase {
    /** @var string Room address of the activities. */
    private const URL = 'https://meet.google.com/ABC-defg-hij';

    /**
     * Read a room for which Google answers a status and a body.
     *
     * @param int $status HTTP status.
     * @param array|string $body Body, encoded when an array.
     * @param array $fields Fields of the activity.
     * @return array [result, addresses asked for]
     */
    private function read(int $status, array|string $body, array $fields = []): array {
        $curl = new rest_fake_curl($status, is_array($body) ? json_encode($body) : $body);
        $googlemeet = (object)($fields + ['id' => '7', 'eventid' => 'ZXZlbnQ', 'url' => self::URL]);
        return [meeting_rules_probe::read($googlemeet, new meet_api_source(new meet_rest($curl))), $curl->urls];
    }

    /**
     * One GET of the room by its code, and every setting Google returns, also one the script does not know.
     */
    public function test_a_room_that_answers(): void {
        [$room, $urls] = $this->read(200, ['name' => 'spaces/jQCFfuBOdN5z', 'meetingCode' => 'abc-defg-hij', 'config' => [
            'accessType' => 'TRUSTED',
            'artifactConfig' => ['recordingConfig' => ['autoRecordingGeneration' => 'OFF']],
            'somethingNew' => ['deep' => true],
        ]]);
        $this->assertSame(['https://meet.googleapis.com/v2/spaces/abc-defg-hij'], $urls);
        $this->assertSame([7, true, true, '', true], [$room['id'], $room['fromcalendar'], $room['answered'], $room['error'],
            $room['ownname']]);
        $this->assertSame(['accessType' => 'TRUSTED', 'artifactConfig.recordingConfig.autoRecordingGeneration' => 'OFF',
            'somethingNew.deep' => 'true'], $room['settings']);

        $text = meeting_rules_probe::render([$room]);
        $this->assertMatchesRegularExpression('/^  accessType +TRUSTED$/m', $text);
        $this->assertMatchesRegularExpression('/^  moderation +\(not returned\)$/m', $text);
        $this->assertMatchesRegularExpression('/^  somethingNew\.deep +true \(new to this script\)$/m', $text);
        $this->assertStringContainsString('created from Google Calendar that answered: 1 of 1.', $text);
    }

    /**
     * A room without settings, and one Google still names by its code.
     */
    public function test_a_room_without_settings(): void {
        [$room] = $this->read(200, ['name' => 'spaces/abc-defg-hij'], ['eventid' => null]);
        $this->assertSame([false, true, false, []], [$room['fromcalendar'], $room['answered'], $room['ownname'],
            $room['settings']]);
        $text = meeting_rules_probe::render([$room]);
        $this->assertStringContainsString('no Calendar event of its own', $text);
        $this->assertStringContainsString('that answered: 0 of 0.', $text);
        $this->assertStringContainsString('Settings returned for some room: none.', $text);
    }

    /**
     * An error is reported in one line, and nothing of the report names the room.
     *
     * @param int $status HTTP status.
     * @param string $body Body.
     * @param string $expected Part of the error.
     */
    #[DataProvider('errors')]
    public function test_errors_are_reported_without_the_room(int $status, string $body, string $expected): void {
        [$room] = $this->read($status, $body);
        $this->assertFalse($room['answered']);
        $this->assertStringContainsString($expected, $room['error']);
        $this->assertStringNotContainsString("\n", $room['error']);
        $text = meeting_rules_probe::render([$room]);
        $this->assertStringContainsString('  no answer: ', $text);
        $this->assertStringContainsString('that answered: 0 of 1.', $text);
        $this->assertStringNotContainsStringIgnoringCase('abc-defg-hij', $text);
    }

    /**
     * Answers that are no room.
     *
     * @return array
     */
    public static function errors(): array {
        $error = static fn(int $code, string $message): string => json_encode(
            ['error' => ['code' => $code, 'message' => $message]]
        );
        return [
            'no permission' => [403, $error(403, 'Request had insufficient authentication scopes.'), 'did not grant'],
            'not found' => [404, $error(404, "Space spaces/ABC-defg-hij\nwas not found"), 'Space spaces/(code) was not found'],
            'API switched off' => [403, $error(403, 'Google Meet API has not been used in project 1 before'), 'has not been used'],
            'not JSON' => [502, '<html>Bad gateway</html>', 'did not answer with JSON'],
        ];
    }

    /**
     * An activity without a Meet address, and a text that is no meeting code, never reach Google.
     */
    public function test_nothing_but_a_meeting_code_is_asked_for(): void {
        [$room, $urls] = $this->read(200, [], ['url' => 'https://example.com/room']);
        $this->assertSame([false, 'the activity has no Google Meet address', []], [$room['answered'], $room['error'], $urls]);

        $curl = new rest_fake_curl(200, '{}');
        foreach (['', 'abc-defg-hij/members', "abc-defg-hij\n", '../conferenceRecords'] as $code) {
            try {
                (new meet_api_source(new meet_rest($curl)))->get_space($code);
                $this->fail('Asked for: ' . $code);
            } catch (\coding_exception $e) {
                $this->assertStringContainsString('Not a Google Meet meeting code', $e->getMessage());
            }
        }
        $this->assertSame([], $curl->urls);
    }
}
