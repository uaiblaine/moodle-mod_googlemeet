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

use mod_googlemeet\local\attendance\recording_locator_fake_meet_source;
use mod_googlemeet\local\recording_cleanup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/rest_fake_curl.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_fake_meet_source.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/recording_locator_testable_client.php');

/**
 * A failed download is an error, never the text of a transcript or of the notes.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(rest::class)]
#[CoversClass(client::class)]
#[CoversClass(helper::class)]
#[CoversClass(recording_cleanup::class)]
final class google_error_body_test extends \advanced_testcase {
    /** @var string What Google answers to a refused download. */
    private const ERROR = <<<'JSON'
{
  "error": {
    "errors": [{"domain": "global", "reason": "%s", "message": "It is \"%s\""}],
    "code": %d,
    "message": "It is \"%s\""
  }
}
JSON;

    /**
     * Google's error body.
     *
     * @param int $status HTTP status.
     * @param string $reason Reason.
     * @return string
     */
    private static function error(int $status, string $reason = 'notFound'): string {
        return sprintf(self::ERROR, $reason, $reason, $status, $reason);
    }

    /**
     * An error status throws with its number, for raw and JSON calls and for a body that is not JSON.
     *
     * @param string $api API name.
     * @param int $status HTTP status.
     * @param string $body Body.
     * @param bool $infrastructure Whether the exception says that Google is out of reach.
     */
    #[DataProvider('error_provider')]
    public function test_error_status_throws(string $api, int $status, string $body, bool $infrastructure): void {
        $service = new rest(new rest_fake_curl($status, $body));
        try {
            $service->call($api, ['fileid' => 'x', 'mimeType' => 'text/html', 'alt' => 'media']);
            $this->fail('An error was returned as content.');
        } catch (\core\oauth2\rest_exception $e) {
            $this->assertMatchesRegularExpression("/^\\s*{$status}: /", $e->getMessage());
            $this->assertStringNotContainsString('<html', $e->getMessage());
            $this->assertSame($infrastructure, helper::is_infrastructure_error($e));
        }
        // The control: the same call with an answer.
        $ok = (new rest(new rest_fake_curl(200, '{"a": 1}')))->call($api, ['fileid' => 'x']);
        $this->assertNotEmpty($ok);
    }

    /**
     * Error answers.
     *
     * @return array
     */
    public static function error_provider(): array {
        return [
            'export refused' => ['export', 403, self::error(403, 'forbidden'), false],
            'export missing' => ['export', 404, self::error(404), false],
            'export rate limit' => ['export', 403, self::error(403, 'userRateLimitExceeded'), true],
            'download out of order' => ['get', 503, '<html>Service unavailable</html>', true],
            'list out of order' => ['list', 502, '<html>Bad gateway</html>', true],
        ];
    }

    /**
     * Through the enrichment: neither text is stored when Google refuses the documents.
     */
    public function test_refused_documents_are_not_stored(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id, 'name' => 'Room',
            'creatoremail' => 'organiser@example.com']);
        $recording = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording([
            'googlemeetid' => $gm->id, 'recordingid' => 'vid', 'trashreason' => '', 'source' => 'meetapi',
            'transcriptfileid' => 'doc', 'notesdocid' => 'notes']);
        // Metadata answers; the exports go through the real rest class.
        $drive = new class (self::error(403)) {
            /** @var string Body of every export. */
            public string $body;
            /**
             * Constructor.
             *
             * @param string $body Body of every export.
             */
            public function __construct(string $body) {
                $this->body = $body;
            }
            /**
             * Answer a call.
             *
             * @param string $api API name.
             * @param array $params Params.
             * @param mixed $rawpost Unused.
             * @return mixed
             */
            public function call($api, $params, $rawpost = false) {
                $status = $this->body[0] === '{' ? 403 : 200;
                return match ($api) {
                    'filemetadata' => (object)['id' => 'vid', 'name' => 'Room', 'owners' => [(object)['me' => true]]],
                    'export' => (new rest(new rest_fake_curl($status, $this->body)))->call($api, $params),
                    default => (object)['files' => []],
                };
            }
        };
        $client = recording_locator_testable_client::make($drive, new recording_locator_fake_meet_source([], []));
        $googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id]);

        $client->enrich_recordings($googlemeet, [(int)$recording->id]);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $recording->id]);
        $this->assertNull($row->transcripttext);
        $this->assertNull($row->notestext);
        $this->resetDebugging();

        $drive->body = 'Good morning';
        $client->enrich_recordings($googlemeet, [(int)$recording->id]);
        $row = $DB->get_record('googlemeet_recordings', ['id' => $recording->id]);
        $this->assertSame('Good morning', $row->transcripttext);
        $this->assertSame('Good morning', $row->notestext);
    }

    /**
     * Rows that already hold an error body are emptied once, by the daily task, and nothing that merely looks like
     * one is touched.
     */
    public function test_stored_error_bodies_are_emptied(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $ids = [];
        $texts = [
            'raw' => self::error(404),
            'as notes html' => clean_text(self::error(403), FORMAT_HTML),
            'as caption' => implode(' ', array_map('trim', explode("\n", self::error(500)))),
            'mentions an error' => '{"error": "a class about JSON"}',
            'more than the error' => '{"error": {"code": 404, "message": "x"}, "lesson": "http"}',
            'ordinary' => 'We saw the error 404 {today}',
        ];
        foreach ($texts as $name => $text) {
            $ids[$name] = $generator->create_recording(['googlemeetid' => 1, 'trashreason' => '', 'transcripttext' => $text,
                'notestext' => $text, 'notesdocid' => 'doc', 'notesreviewed' => 1])->id;
        }

        $run = static function (): void {
            ob_start();
            (new task\purge_trash())->execute();
            ob_end_clean();
        };
        $run();
        foreach ($ids as $name => $id) {
            $row = $DB->get_record('googlemeet_recordings', ['id' => $id]);
            $broken = in_array($name, ['raw', 'as notes html', 'as caption'], true);
            $this->assertSame($broken ? null : $texts[$name], $row->transcripttext, $name);
            $this->assertSame($broken ? null : $texts[$name], $row->notestext, $name);
            $this->assertSame($broken ? 0 : 1, (int)$row->notesreviewed, $name);
            $this->assertSame('doc', $row->notesdocid);
        }

        // Once: the scan of every text is not repeated every day.
        $DB->set_field('googlemeet_recordings', 'transcripttext', $texts['raw'], ['id' => $ids['ordinary']]);
        $run();
        $this->assertSame($texts['raw'], $DB->get_field('googlemeet_recordings', 'transcripttext', ['id' => $ids['ordinary']]));
    }

    /**
     * A change made from a read says which one, and only that change does.
     */
    public function test_a_write_carries_the_version_it_was_made_from(): void {
        $curl = new rest_fake_curl(200, '{"id": "x"}');
        $service = new rest($curl);
        $event = ['calendarid' => 'primary', 'eventid' => 'x', 'sendUpdates' => 'none'];
        $service->patch_if_unchanged('updateevent', $event, '"7"', '{}');
        $this->assertContains('If-Match: "7"', $curl->sent);
        $service->call('updateevent', $event, '{}');
        $this->assertNotContains('If-Match: "7"', $curl->sent);
    }
}
