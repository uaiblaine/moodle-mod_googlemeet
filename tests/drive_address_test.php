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

use mod_googlemeet\local\calendar_export;
use mod_googlemeet\local\recording_media;
use mod_googlemeet\output\mobile;
use mod_googlemeet\output\recording_hub;
use mod_googlemeet\output\recordings_list;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/fixtures/offline_issuer.php');

/**
 * A stored recording link is printed as a Google Drive address or not at all, wherever it came from.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_media::class)]
#[CoversClass(recording_hub::class)]
#[CoversClass(recordings_list::class)]
#[CoversClass(mobile::class)]
final class drive_address_test extends \advanced_testcase {
    use offline_issuer;

    /** @var string A link that passes for a Drive file and runs script when followed. */
    private const SCRIPT = 'javascript:alert(document.domain)//file/d/?';

    /** @var string A foreign address with the path of a Drive file. */
    private const FOREIGN = 'https://evil.example/file/d/AbC/view';

    /** @var string A real link, as the Drive API returns it. */
    private const REAL = 'https://drive.google.com/file/d/AbC_123-x/view?usp=drivesdk';

    /** @var \stdClass Course. */
    private $course;
    /** @var \stdClass Activity. */
    private $googlemeet;
    /** @var \stdClass Course module. */
    private $cm;
    /** @var \context_module Module context. */
    private $context;

    /**
     * Course and activity.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->configure_offline_issuer();
        $this->course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $module->id, $this->course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
    }

    /**
     * Create a recording with a stored link and a chapter.
     *
     * @param string $link Stored link.
     * @return \stdClass
     */
    private function recording(string $link): \stdClass {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $recording = $generator->create_recording(['googlemeetid' => $this->googlemeet->id, 'webviewlink' => $link]);
        $generator->create_ai_analysis([
            'recordingid' => $recording->id,
            'reviewed' => 1,
            'chapters' => json_encode([['title' => 'Start', 'start' => '1:30']]),
        ]);
        return $recording;
    }

    /**
     * Page set up for a render.
     *
     * @return void
     */
    private function new_page(): void {
        global $PAGE;
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
        $PAGE->set_cm($this->cm);
        $PAGE->set_context($this->context);
    }

    /**
     * Every href and src of a page.
     *
     * @param string $html HTML.
     * @return string[]
     */
    private static function addresses(string $html): array {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $found = [];
        foreach ((new \DOMXPath($dom))->query('//@href | //@src | //@data-embed-base') as $attribute) {
            $found[] = $attribute->nodeValue;
        }
        return $found;
    }

    /**
     * Stored links and the address printed for each.
     *
     * @return array
     */
    public static function link_provider(): array {
        $clean = 'https://drive.google.com/file/d/AbC_123-x/view';
        return [
            'as the API returns it' => [self::REAL, $clean],
            'another account' => ['https://drive.google.com/u/1/file/d/AbC_123-x/edit#t=1', $clean],
            'open by id' => ['https://drive.google.com/open?id=AbC_123-x', $clean],
            'script' => [self::SCRIPT, ''],
            'script with a host' => ['javascript://drive.google.com/file/d/AbC/view%0Aalert(1)', ''],
            'data' => ['data:text/html,<script>/file/d/x/</script>', ''],
            'foreign' => [self::FOREIGN, ''],
            'foreign behind user info' => ['https://drive.google.com@evil.example/file/d/AbC/view', ''],
            'foreign subdomain' => ['https://drive.google.com.evil.example/file/d/AbC/view', ''],
            'no file' => ['https://drive.google.com/file/d/?', ''],
            'markup in the id' => ['https://drive.google.com/file/d/a"onload=x/view', ''],
            'relative' => ['/file/d/AbC/view', ''],
            'empty' => ['', ''],
        ];
    }

    /**
     * One function decides what a stored link becomes; the player addresses are built from its answer.
     *
     * @param string $stored Stored link.
     * @param string $expected Address printed.
     */
    #[DataProvider('link_provider')]
    public function test_stored_link(string $stored, string $expected): void {
        $this->assertSame($expected, recording_media::drive_url($stored));
        $this->assertSame($expected !== '', recording_media::recording_can_embed($stored));
        $preview = $expected === '' ? '' : 'https://drive.google.com/file/d/AbC_123-x/preview';
        $this->assertSame($preview, recording_media::get_recording_embed_url($stored));
        $this->assertSame($preview === '' ? '' : $preview . '?t=90', recording_media::get_recording_seek_url($stored, 90));
    }

    /**
     * The recording page prints neither a script nor a foreign address in the player or a link, for
     * teacher and student; a real link is printed.
     */
    public function test_recording_page(): void {
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $render = function (\stdClass $recording): string {
            $this->new_page();
            ob_start();
            recording_hub::print_recording_hub($this->googlemeet, $this->cm, $this->context, $recording);
            return ob_get_clean();
        };
        $bad = [$this->recording(self::SCRIPT), $this->recording(self::FOREIGN)];
        $good = $this->recording(self::REAL);
        foreach ([$teacher, $student] as $user) {
            $this->setUser($user);
            foreach ($bad as $recording) {
                $html = $render($recording);
                $this->assertStringNotContainsString('javascript:alert', $html);
                $this->assertStringNotContainsString('evil.example', $html);
                $this->assertStringNotContainsString('<iframe', $html);
                $this->assertNotContains('', self::addresses($html), 'No link to nowhere either.');
            }
            $addresses = self::addresses($render($good));
            $this->assertContains('https://drive.google.com/file/d/AbC_123-x/preview', $addresses);
            $this->assertContains('https://drive.google.com/file/d/AbC_123-x/view', $addresses);
        }
    }

    /**
     * The same on the list, in both views, for teacher and student, extras included.
     */
    public function test_list(): void {
        global $DB;
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->recording(self::SCRIPT);
        $this->recording(self::FOREIGN);
        $DB->set_field('googlemeet_recordings', 'placement', 'extra', ['id' => $this->recording(self::SCRIPT)->id]);
        $this->recording(self::REAL);
        foreach ([$teacher, $student] as $user) {
            $this->setUser($user);
            foreach (['list', 'cards'] as $view) {
                set_user_preference(privacy\provider::RECORDINGSVIEW_PREFERENCE, $view);
                $this->new_page();
                ob_start();
                recordings_list::print_recordings($this->googlemeet, $this->cm, $this->context);
                $html = ob_get_clean();
                $this->assertStringNotContainsString('javascript:alert', $html);
                $this->assertStringNotContainsString('evil.example', $html);
                $addresses = self::addresses($html);
                $this->assertNotContains('', $addresses);
                $this->assertSame(1, count(array_keys($addresses, 'https://drive.google.com/file/d/AbC_123-x/view')));
            }
        }
    }

    /**
     * The app gets the clean address, or none and no button to open it.
     */
    public function test_app(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $args = ['cmid' => $this->cm->id, 'courseid' => $this->course->id];

        $view = mobile::mobile_recording_view($args + ['recordingid' => $this->recording(self::REAL)->id]);
        $this->assertSame('https://drive.google.com/file/d/AbC_123-x/view', $view['otherdata']['webviewlink']);
        $this->assertSame(
            ['https://drive.google.com/file/d/AbC_123-x/preview?t=90'],
            json_decode($view['otherdata']['chapterurls'])
        );
        $this->assertStringContainsString('CONTENT_OTHERDATA.webviewlink', $view['templates'][0]['html']);

        foreach ([self::SCRIPT, self::FOREIGN] as $link) {
            $view = mobile::mobile_recording_view($args + ['recordingid' => $this->recording($link)->id]);
            $this->assertSame('', $view['otherdata']['webviewlink']);
            $this->assertSame([''], json_decode($view['otherdata']['chapterurls']));
            $this->assertStringNotContainsString('CONTENT_OTHERDATA.webviewlink', $view['templates'][0]['html']);
        }
    }

    /**
     * A restored activity stores only addresses the plugin would print and values it writes itself.
     */
    public function test_restore_cleans_addresses(): void {
        global $DB;
        $bad = $this->recording(self::SCRIPT);
        $good = $this->recording(self::REAL);
        $DB->update_record('googlemeet_recordings', (object)['id' => $bad->id, 'placement' => 'x', 'visible' => 7]);
        $DB->set_field('googlemeet', 'url', 'javascript:alert(1)//meet', ['id' => $this->googlemeet->id]);

        $copy = \core_courseformat\formatactions::cm((int)$this->course->id)->duplicate((int)$this->cm->id);

        $links = $DB->get_records_menu(
            'googlemeet_recordings',
            ['googlemeetid' => $copy->instance],
            '',
            'recordingid, webviewlink'
        );
        $this->assertSame('', $links[$bad->recordingid]);
        $this->assertSame('https://drive.google.com/file/d/AbC_123-x/view', $links[$good->recordingid]);
        $row = $DB->get_record('googlemeet_recordings', ['googlemeetid' => $copy->instance, 'recordingid' => $bad->recordingid]);
        $this->assertSame('main', $row->placement);
        $this->assertEquals(1, $row->visible);
        $this->assertSame('', $DB->get_field('googlemeet', 'url', ['id' => $copy->instance]));

        // A room link is kept as the add form stores it.
        $DB->set_field('googlemeet', 'url', 'https://meet.google.com/abc-defg-hij?authuser=0', ['id' => $this->googlemeet->id]);
        $copy = \core_courseformat\formatactions::cm((int)$this->course->id)->duplicate((int)$this->cm->id);
        $this->assertSame(
            'https://meet.google.com/abc-defg-hij',
            $DB->get_field('googlemeet', 'url', ['id' => $copy->instance])
        );
    }

    /**
     * The calendar export and the Google Calendar link name the room only when it is a Meet room.
     */
    public function test_calendar_room_address(): void {
        $event = (object)['id' => 1, 'eventdate' => 1792490400, 'duration' => HOURSECS];
        $this->googlemeet->url = 'https://meet.google.com/abc-defg-hij';
        $this->assertStringContainsString(
            'meet.google.com%2Fabc-defg-hij',
            calendar_export::google_calendar_url($this->googlemeet, (int)$this->cm->id, $event)
        );
        $this->googlemeet->url = self::FOREIGN;
        $this->assertStringNotContainsString(
            'evil.example',
            calendar_export::google_calendar_url($this->googlemeet, (int)$this->cm->id, $event)
        );

        // The downloaded calendar, whose long lines are folded.
        $ics = function (string $url) use ($event): string {
            $this->googlemeet->url = $url;
            $text = calendar_export::build_ics($this->googlemeet, (int)$this->cm->id, 'Course', [$event], 1792490000, 'UTC');
            return str_replace("\r\n ", '', $text);
        };
        $this->assertStringContainsString('https://meet.google.com/abc-defg-hij', $ics('https://meet.google.com/abc-defg-hij'));
        $this->assertStringNotContainsString('evil.example', $ics(self::FOREIGN));
    }
}
