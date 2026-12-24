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

use core_external\external_api;
use mod_googlemeet\event\recording_notes_reviewed;
use mod_googlemeet\external\review_recording_notes;
use mod_googlemeet\local\recording_notes;
use mod_googlemeet\local\recordings;
use mod_googlemeet\output\recording_hub;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/recording_locator_fake_drive_service.php');
require_once(__DIR__ . '/fixtures/recording_locator_fake_meet_source.php');
require_once(__DIR__ . '/fixtures/recording_locator_testable_client.php');
require_once(__DIR__ . '/fixtures/offline_issuer.php');

/**
 * What of a Gemini notes document students read, and when.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recording_notes::class)]
#[CoversClass(review_recording_notes::class)]
#[CoversClass(recording_notes_reviewed::class)]
#[CoversClass(client::class)]
#[CoversClass(recordings::class)]
#[CoversClass(recording_hub::class)]
final class recording_notes_test extends \advanced_testcase {
    use offline_issuer;

    /** @var string Notes as the plugin stores them. */
    private const NOTES = '<h3>Summary</h3><p>The class reviewed article 137.</p>';

    /** @var \stdClass Course. */
    private $course;
    /** @var \stdClass Activity. */
    private $googlemeet;
    /** @var \stdClass Course module. */
    private $cm;
    /** @var \context_module Module context. */
    private $context;
    /** @var \stdClass Editing teacher. */
    private $teacher;
    /** @var \stdClass Student. */
    private $student;

    /**
     * Course, activity, teacher and student.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $module = $generator->create_module('googlemeet', ['course' => $this->course->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $module->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $module->id, $this->course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->student = $generator->create_and_enrol($this->course, 'student');
    }

    /**
     * Create a recording of the activity.
     *
     * @param array $record Fields.
     * @return \stdClass
     */
    private function recording(array $record = []): \stdClass {
        return $this->getDataGenerator()->get_plugin_generator('mod_googlemeet')->create_recording(
            $record + ['googlemeetid' => $this->googlemeet->id, 'notestext' => self::NOTES]
        );
    }

    /**
     * The recording page as a user.
     *
     * @param \stdClass $user User.
     * @param int $id Recording id.
     * @return string HTML.
     */
    private function page_as(\stdClass $user, int $id): string {
        global $DB, $PAGE;
        $this->setUser($user);
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id, 'recording' => $id]);
        $PAGE->set_cm($this->cm);
        $PAGE->set_context($this->context);
        ob_start();
        recording_hub::print_recording_hub(
            $this->googlemeet,
            $this->cm,
            $this->context,
            $DB->get_record('googlemeet_recordings', ['id' => $id], '*', MUST_EXIST)
        );
        return ob_get_clean();
    }

    /**
     * Call the review service the way the AJAX layer does.
     *
     * @param int $id Recording id.
     * @param bool $release Release or withdraw.
     * @param string|null $seen Version seen (default: the stored notes).
     * @return array call_external_function() result.
     */
    private function call(int $id, bool $release, ?string $seen = null): array {
        global $DB;
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function('mod_googlemeet_review_recording_notes', [
            'coursemoduleid' => (int)$this->cm->id,
            'recordingid' => $id,
            'release' => $release,
            'seen' => $seen ?? recording_notes::version(
                (string)$DB->get_field('googlemeet_recordings', 'notestext', ['id' => $id])
            ),
        ]);
    }

    /**
     * Released flag of a recording.
     *
     * @param int $id Recording id.
     * @return int
     */
    private function released(int $id): int {
        global $DB;
        return (int)$DB->get_field('googlemeet_recordings', 'notesreviewed', ['id' => $id], MUST_EXIST);
    }

    /**
     * Exported notes documents: what the reader keeps and what never reaches one.
     *
     * @return array
     */
    public static function document_provider(): array {
        $turns = '<p>Ana Souza: my phone is 9999-1234</p><p>Rui: ok</p>';
        return [
            'english' => [
                '<p>📝 Notes</p><h2>Class 7</h2><p>Invited <a href="mailto:ana@example.com">Ana Souza</a></p>'
                    . '<h3>Summary</h3><p>Kept text</p><h3>Details</h3><ul><li><b>Topic:</b> kept detail (00:01:02)</li></ul>'
                    . '<p>📖 Transcript</p><h2>Class 7 - Transcript</h2><h3>00:00:00</h3>' . $turns,
                ['Kept text', 'kept detail'],
                ['Ana Souza', '9999', 'ana@example.com', 'Class 7'],
            ],
            'german, transcript under a heading' => [
                '<h2>Kurs</h2><p>Eingeladen Ana Souza ana@example.com</p><h3>Zusammenfassung</h3><p>Kept text</p>'
                    . '<h2>Kurs - Transkript</h2>' . $turns,
                ['Kept text'],
                ['Ana Souza', '9999', 'ana@example.com'],
            ],
            'unknown language, same document shape' => [
                '<h2>Курс</h2><p>Ana Souza ana@example.com</p><h3>Кратко</h3><p>Kept text</p><h2>Курс 2</h2>' . $turns,
                ['Kept text'],
                ['Ana Souza', '9999', 'ana@example.com'],
            ],
            'unknown language, every heading alike' => [
                '<h2>Πρώτο</h2><p>Kept text</p><h2>Δεύτερο</h2><p>Ana Souza: my phone is 9999-1234</p>',
                ['Kept text'],
                ['Ana Souza', '9999'],
            ],
            'known notes, unmarked turns' => [
                '<h3>Resumo</h3><p>Kept text</p><p>Importante: kept detail</p><p>Fim.</p>' . $turns,
                ['Kept text', 'kept detail'],
                ['Ana Souza', '9999'],
            ],
            'one speaker again and again' => [
                '<h3>Summary</h3><p>Kept text</p><p>Ana: my phone is 9999-1234</p><p>A pause.</p><p>Ana: bye</p>',
                ['Kept text'],
                ['Ana', '9999', 'pause'],
            ],
            'names on their own line' => [
                '<h3>Summary</h3><p>Kept text</p><p>Ana Souza</p><p>My phone is 9999-1234</p><p>Rui</p><p>Ok</p>'
                    . '<p>Ana Souza</p><p>Bye</p>',
                ['Kept text'],
                ['Ana Souza', '9999'],
            ],
            'times before the turns' => [
                '<h3>Summary</h3><p>Kept text</p><p>[00:00:12] Ana Souza my phone is 9999-1234</p>',
                ['Kept text'],
                ['Ana Souza', '9999'],
            ],
            'turns separated by line breaks' => [
                '<h3>Summary</h3><p>Kept text</p><p>Ana Souza: my phone is 9999-1234<br>Rui: ok<br>Ana Souza: bye</p>',
                ['Kept text'],
                ['Ana Souza', '9999'],
            ],
            'turns in a table' => [
                '<h3>Summary</h3><p>Kept text</p><table><tbody><tr><td>Ana Souza</td><td>9999-1234</td></tr>'
                    . '<tr><td>Ana Souza</td><td>bye</td></tr></tbody></table>',
                ['Kept text'],
                ['Ana Souza', '9999'],
            ],
            'turns in a list' => [
                '<h3>Summary</h3><p>Kept text</p><ul><li>Ana: my phone is 9999-1234</li><li>Ana: bye</li></ul>',
                ['Kept text'],
                ['Ana', '9999'],
            ],
            'another part of the document, without any other sign' => [
                '<h3>Summary</h3><p>Kept text</p><h2>Курс 2</h2><p>my phone is 9999-1234</p>',
                ['Kept text'],
                ['Курс', '9999'],
            ],
            'an address inside the notes' => [
                '<h3>Summary</h3><p>Kept text</p><ul><li>kept detail</li><li>Write to ana@example.com</li></ul>'
                    . '<p>With <a href="mailto:rui@example.com">Rui</a></p>',
                ['Kept text', 'kept detail'],
                ['ana@example.com', 'Rui'],
            ],
            'accents and entities survive' => [
                '<h3>Resumo</h3><p>A constituição &amp; os direitos &lt;fundamentais&gt; — 第一</p>',
                ['constituição &amp; os direitos &lt;fundamentais&gt; — 第一'],
                [],
            ],
        ];
    }

    /**
     * The notes are kept and everything that is, or may be, the transcript goes with the attendees and
     * the addresses; cleaning what is already clean changes nothing.
     *
     * @param string $body Exported document body.
     * @param string[] $kept Texts that stay.
     * @param string[] $dropped Texts that go.
     */
    #[DataProvider('document_provider')]
    public function test_only_the_notes_are_kept(string $body, array $kept, array $dropped): void {
        $client = (new \ReflectionClass(client::class))->newInstanceWithoutConstructor();
        $stored = (new \ReflectionMethod(client::class, 'sanitize_notes_html'))->invoke(
            $client,
            '<html><head><style>p{}</style></head><body>' . $body . '</body></html>'
        );
        foreach ($kept as $text) {
            $this->assertStringContainsString($text, $stored);
        }
        foreach ($dropped as $text) {
            $this->assertStringNotContainsString($text, $stored);
        }
        $this->assertSame($stored, recording_notes::only_notes($stored));
    }

    /**
     * The name search takes the document Gemini wrote for the class, never one that only mentions it.
     */
    public function test_notes_document_by_name(): void {
        $time = strtotime('2026-06-01 10:00:00 UTC');
        $select = function (string $video, array $names) use ($time): ?string {
            $docs = array_map(static fn($name) => (object)[
                'id' => $name, 'name' => $name, 'createdTime' => gmdate('Y-m-d\TH:i:s\Z', $time + HOURSECS),
            ], $names);
            return client::select_notes_candidate_for_recording($docs, $video, $time)->id ?? null;
        };
        $dated = 'Class - 2026/06/01 10:00 GMT-03:00';

        $this->assertNull($select('Class.mp4', [
            'Class ordinary doc',
            'Class',
            'Class - grades',
            'Masterclass - Notes by Gemini',
            'Class of 1998 - Notes by Gemini',
            'Class - Board meeting - Notes by Gemini',
            'Class - Notes for the board',
        ]));
        $this->assertNull($select($dated . ' - Recording', [$dated, $dated . ' - Exam answers', 'Notes by Gemini']));
        $names = ['Notes by Gemini', 'Anotações do Gemini', 'Notas de Gemini', 'Notizen von Gemini', 'Notas'];
        foreach ($names as $suffix) {
            $this->assertSame($dated . ' - ' . $suffix, $select($dated . ' - Recording', [$dated . ' - ' . $suffix]));
            $this->assertSame($dated . ' - ' . $suffix, $select('Class.mp4', [$dated . ' - ' . $suffix]));
        }
    }

    /**
     * With review required students get the tab only after the release; the teacher always gets the
     * notes, is told that they are not released, and can release them.
     */
    public function test_students_wait_for_the_release(): void {
        set_config('requireaireview', 1, 'googlemeet');
        $id = (int)$this->recording()->id;
        $pending = get_string('notes_pending_title', 'googlemeet');
        $released = get_string('notes_released_title', 'googlemeet');

        $html = $this->page_as($this->student, $id);
        $this->assertStringNotContainsString('article 137', $html);
        $this->assertStringNotContainsString('googlemeet-notes-tab', $html);
        $html = $this->page_as($this->teacher, $id);
        $this->assertStringContainsString('article 137', $html);
        $this->assertStringContainsString($pending, $html);
        $this->assertStringContainsString('data-release="1"', $html);
        $this->assertStringNotContainsString($released, $html);

        $result = $this->call($id, true);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame(['released' => true, 'changed' => false], $result['data']);
        $html = $this->page_as($this->student, $id);
        $this->assertStringContainsString('article 137', $html);
        $this->assertStringNotContainsString($released, $html);
        $this->assertStringNotContainsString('googlemeet-notes-review', $html);
        $html = $this->page_as($this->teacher, $id);
        $this->assertStringContainsString($released, $html);
        $this->assertStringContainsString('data-release="0"', $html);

        $this->call($id, false);
        $this->assertStringNotContainsString('article 137', $this->page_as($this->student, $id));

        // Without the review rule there is nothing to release.
        set_config('requireaireview', 0, 'googlemeet');
        $this->assertStringContainsString('article 137', $this->page_as($this->student, $id));
        $this->assertStringNotContainsString('googlemeet-notes-review', $this->page_as($this->teacher, $id));
    }

    /**
     * Notes stored before the cut knew their layout are cut when shown, to everybody.
     */
    public function test_stored_transcript_is_not_shown(): void {
        set_config('requireaireview', 0, 'googlemeet');
        $id = (int)$this->recording(['notestext' => self::NOTES . '<h2>Transkript</h2><p>Ana: 9999-1234</p>'])->id;
        foreach ([$this->student, $this->teacher] as $user) {
            $html = $this->page_as($user, $id);
            $this->assertStringContainsString('article 137', $html);
            $this->assertStringNotContainsString('9999', $html);
        }
        // Nothing but a transcript: no tab.
        $id = (int)$this->recording(['notestext' => '<p>📖 Transcript</p><p>Ana: 9999-1234</p>'])->id;
        $this->assertStringNotContainsString('googlemeet-notes-tab', $this->page_as($this->student, $id));
    }

    /**
     * Release and withdrawal are logged once each, with who did it; repeating one writes nothing.
     */
    public function test_release_and_withdrawal_are_logged(): void {
        $id = (int)$this->recording()->id;
        $this->setUser($this->teacher);
        $sink = $this->redirectEvents();
        foreach ([true, true, false, false] as $release) {
            $result = $this->call($id, $release);
            $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
            $this->assertSame($release, $result['data']['released']);
            $this->assertSame((int)$release, $this->released($id));
        }
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof recording_notes_reviewed
        ));
        $this->assertSame([true, false], array_map(static fn($event) => $event->other['released'], $events));
        foreach ($events as $event) {
            $this->assertEquals($id, $event->objectid);
            $this->assertEquals($this->teacher->id, $event->userid);
            $this->assertEquals($this->context->id, $event->contextid);
        }
    }

    /**
     * Without editrecording, for a recording of another activity or one in the trash the call is
     * refused and nothing changes; the teacher's own recording is the control.
     */
    public function test_refusals(): void {
        $id = (int)$this->recording()->id;
        $nonediting = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        foreach ([$this->student, $nonediting] as $user) {
            $this->setUser($user);
            $result = $this->call($id, true);
            $this->assertTrue($result['error']);
            $this->assertSame('nopermissions', $result['exception']->errorcode);
            $this->assertSame(0, $this->released($id));
        }

        $other = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $refused = [
            (int)$this->recording(['googlemeetid' => $other->id])->id,
            (int)$this->recording(['deleted' => 1, 'trashreason' => 'manual'])->id,
        ];
        $this->setUser($this->teacher);
        foreach ($refused as $recordingid) {
            $result = $this->call($recordingid, true);
            $this->assertTrue($result['error']);
            $this->assertSame('recordingnotfound', $result['exception']->errorcode);
            $this->assertSame(0, $this->released($recordingid));
        }
        $this->assertFalse($this->call($id, true)['error']);
        $this->assertSame(1, $this->released($id));
    }

    /**
     * Only the notes the teacher had on screen are released, and a recording without notes never is.
     */
    public function test_release_names_what_was_read(): void {
        global $DB;
        $id = (int)$this->recording()->id;
        $empty = (int)$this->recording(['notestext' => null])->id;
        $this->setUser($this->teacher);
        $seen = recording_notes::version(self::NOTES);
        $DB->set_field('googlemeet_recordings', 'notestext', '<h3>Summary</h3><p>Another text</p>', ['id' => $id]);

        $result = $this->call($id, true, $seen);
        $this->assertSame(['released' => false, 'changed' => true], $result['data']);
        $this->assertSame(0, $this->released($id));
        $result = $this->call($empty, true);
        $this->assertSame(['released' => false, 'changed' => false], $result['data']);
        $this->assertSame(0, $this->released($empty));

        $DB->set_field('googlemeet_recordings', 'notestext', self::NOTES, ['id' => $id]);
        $this->assertSame(['released' => true, 'changed' => false], $this->call($id, true, $seen)['data']);
        $this->assertSame(1, $this->released($id));
    }

    /**
     * Notes written after a release (the earlier ones were erased) wait for a teacher again,
     * whichever path writes them.
     */
    public function test_new_notes_are_not_released(): void {
        global $DB;
        set_config('makerecordingspublic', 0, 'googlemeet');
        set_config('ai_autogenerate', 0, 'googlemeet');
        // The texts are read with the organiser's account, so the activity needs one who may sync.
        $DB->set_field('user', 'email', 'organiser@example.com', ['id' => $this->teacher->id]);
        $this->googlemeet->creatoremail = 'organiser@example.com';
        $this->googlemeet->creatoruserid = $this->teacher->id;
        $DB->update_record('googlemeet', $this->googlemeet);
        $this->setUser($DB->get_record('user', ['id' => $this->teacher->id]));
        $erased = ['notestext' => null, 'notesdocid' => null, 'notesreviewed' => 1];

        // The deferred enrichment, from the document Meet named.
        $row = $this->recording(['notesdocid' => 'notes1', 'transcripttext' => 'x'] + $erased);
        $video = ['id' => $row->recordingid, 'name' => $this->googlemeet->name . ' - Recording', 'permissionIds' => ['owner'],
            'owners' => [['me' => true]], 'videoMediaMetadata' => ['durationMillis' => '2400000'],
            'createdTime' => gmdate('Y-m-d\TH:i:s\Z', (int)$row->createdtime), 'webViewLink' => $row->webviewlink];
        $drive = new recording_locator_fake_drive_service(['videos' => [], 'docs' => []], [$row->recordingid => $video], [
            'notes1|text/html' => '<html><body><h3>Summary</h3><p>New notes</p></body></html>',
        ]);
        recording_locator_testable_client::make($drive, new local\attendance\recording_locator_fake_meet_source([], []))
            ->enrich_recordings($this->googlemeet, [(int)$row->id]);
        $after = $DB->get_record('googlemeet_recordings', ['id' => $row->id]);
        $this->assertStringContainsString('New notes', $after->notestext);
        $this->assertSame('notes1', $after->notesdocid);
        $this->assertEquals(0, $after->notesreviewed);

        // The sync, on an active row and on one it takes back from its own trash.
        $active = $this->recording($erased);
        $trashed = $this->recording(['deleted' => 1, 'timedeleted' => 1, 'trashreason' => 'sync'] + $erased);
        $kept = $this->recording(['notesreviewed' => 1]);
        $file = static fn(\stdClass $row): \stdClass => (object)[
            'recordingId' => $row->recordingid, 'name' => $row->name, 'createdTime' => (int)$row->createdtime,
            'duration' => $row->duration, 'webViewLink' => $row->webviewlink,
            'notestext' => '<h3>Summary</h3><p>New notes</p>', 'notesdocid' => 'notes2',
        ];
        recordings::sync_recordings((int)$this->googlemeet->id, [$file($active), $file($trashed), $file($kept)]);
        foreach ([$active, $trashed] as $row) {
            $after = $DB->get_record('googlemeet_recordings', ['id' => $row->id]);
            $this->assertEquals(0, $after->deleted);
            $this->assertStringContainsString('New notes', $after->notestext);
            $this->assertSame('notes2', $after->notesdocid);
            $this->assertEquals(0, $after->notesreviewed);
        }
        // Control: notes that did not change stay released.
        $after = $DB->get_record('googlemeet_recordings', ['id' => $kept->id]);
        $this->assertSame(self::NOTES, $after->notestext);
        $this->assertEquals(1, $after->notesreviewed);
    }

    /**
     * No other surface gives a student the notes before the release: search finds nothing in them.
     */
    public function test_search_does_not_reach_the_notes(): void {
        $this->configure_offline_issuer();
        $id = (int)$this->recording()->id;
        $search = function (\stdClass $user) use ($id): bool {
            global $PAGE;
            $this->setUser($user);
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
            $PAGE->set_cm($this->cm);
            $PAGE->set_context($this->context);
            ob_start();
            output\recordings_list::print_recordings($this->googlemeet, $this->cm, $this->context, 0, null, 'article 137');
            return str_contains(ob_get_clean(), 'id="googlemeet-recording-' . $id . '"');
        };
        $this->assertFalse($search($this->student));
        $this->assertTrue($search($this->teacher));
    }
}
