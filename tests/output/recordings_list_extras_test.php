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

namespace mod_googlemeet\output;

use mod_googlemeet\local\recording_span;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The recordings list puts the other videos of the meeting in their own collapsed section.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recordings_list::class)]
#[CoversClass(recording_span::class)]
final class recordings_list_extras_test extends \advanced_testcase {
    /** @var \stdClass Activity record. */
    private $googlemeet;
    /** @var \stdClass Course module. */
    private $cm;
    /** @var \context_module Module context. */
    private $context;
    /** @var \stdClass Editing teacher. */
    private $teacher;
    /** @var \stdClass Student. */
    private $student;
    /** @var int[] Recording ids by name. */
    private $ids = [];

    /**
     * Configure a Google OAuth issuer without network access so the list renders (client enabled).
     *
     * @return void
     */
    private function configure_issuer(): void {
        // Persisted directly: api::create_issuer() would run endpoint discovery over HTTP.
        $issuer = new \core\oauth2\issuer(0, (object)[
            'name' => 'Google',
            'image' => '',
            'baseurl' => 'https://accounts.google.com',
            'clientid' => 'client',
            'clientsecret' => 'secret',
            'loginscopes' => 'openid profile email',
            'loginscopesoffline' => 'openid profile email',
            'loginparams' => '',
            'loginparamsoffline' => 'access_type=offline&prompt=consent',
            'showonloginpage' => 0,
        ]);
        $issuer->create();
        foreach (
            [
            'authorization_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_endpoint' => 'https://oauth2.googleapis.com/token',
            'userinfo_endpoint' => 'https://openidconnect.googleapis.com/v1/userinfo',
            ] as $name => $url
        ) {
            (new \core\oauth2\endpoint(0, (object)['issuerid' => $issuer->get('id'), 'name' => $name, 'url' => $url]))->create();
        }
        set_config('issuerid', $issuer->get('id'), 'googlemeet');
    }

    /**
     * An activity with one session, a class recording of it and two extras: one hidden (as the sync
     * adds them) and one a teacher showed. Paginated one per page, so a paginated extra would show.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->configure_issuer();

        $course = $this->getDataGenerator()->create_course();
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $course->id]);
        $DB->set_field('googlemeet', 'maxrecordings', 1, ['id' => $gm->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $gm->id], '*', MUST_EXIST);
        $this->cm = get_coursemodule_from_instance('googlemeet', $gm->id, $course->id, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $t0 = 1792490400;
        $sessionid = (int)$DB->insert_record('googlemeet_events', (object)[
            'googlemeetid' => $gm->id,
            'eventdate' => $t0,
            'duration' => HOURSECS,
            'timemodified' => $t0,
        ]);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $rows = [
            'Class recording' => ['placement' => 'main', 'visible' => 1, 'start' => $t0 + 5 * MINSECS],
            'Wrong link' => ['placement' => 'extra', 'visible' => 0, 'start' => $t0 + 2 * HOURSECS],
            'Camera left on' => ['placement' => 'extra', 'visible' => 1, 'start' => $t0 + 3 * HOURSECS],
        ];
        foreach ($rows as $name => $row) {
            $this->ids[$name] = (int)$generator->create_recording([
                'googlemeetid' => $gm->id,
                'name' => $name,
                'createdtime' => $row['start'],
                'placement' => $row['placement'],
                'visible' => $row['visible'],
                'sessionid' => $sessionid,
                'recordingstart' => $row['start'],
                'recordingend' => $row['start'] + 40 * MINSECS,
            ])->id;
        }
    }

    /**
     * Render the recordings list as a user.
     *
     * @param \stdClass $user User.
     * @return \DOMXPath
     */
    private function render_as(\stdClass $user): \DOMXPath {
        global $PAGE;
        $this->setUser($user);
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
        $PAGE->set_cm($this->cm);
        $PAGE->set_context($this->context);
        ob_start();
        recordings_list::print_recordings($this->googlemeet, $this->cm, $this->context);
        $html = ob_get_clean();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        return new \DOMXPath($dom);
    }

    /**
     * Ids of the recording rows under an element.
     *
     * @param \DOMXPath $xpath Page.
     * @param string $container XPath of the container.
     * @return int[]
     */
    private function row_ids(\DOMXPath $xpath, string $container): array {
        $ids = [];
        foreach ($xpath->query($container . '//*[@data-recordingid][starts-with(@id, "googlemeet-recording-")]') as $node) {
            $ids[] = (int)$node->getAttribute('data-recordingid');
        }
        sort($ids);
        return $ids;
    }

    /**
     * XPath of the extras section.
     *
     * @return string
     */
    private static function extras(): string {
        return '//details[contains(concat(" ", @class, " "), " googlemeet-recording-extras ")]';
    }

    /**
     * XPath of the class recordings list (list view, the default).
     *
     * @return string
     */
    private static function mainlist(): string {
        return '//div[contains(concat(" ", @class, " "), " googlemeet-recordings-listview ")]';
    }

    /**
     * A teacher gets the class recording in the paginated list and both extras, hidden one
     * included, in the collapsed section with the threshold help, each with its placement action.
     */
    public function test_teacher_sees_main_and_every_extra(): void {
        $xpath = $this->render_as($this->teacher);

        $this->assertSame([$this->ids['Class recording']], $this->row_ids($xpath, self::mainlist()));
        $extras = [$this->ids['Wrong link'], $this->ids['Camera left on']];
        sort($extras);
        $this->assertSame($extras, $this->row_ids($xpath, self::extras()));
        $this->assertSame(1, $xpath->query(self::extras() . '[not(@open)]')->length, 'Collapsed.');
        $help = get_string('recordingextras_help', 'googlemeet', 2);
        $this->assertStringContainsString($help, $xpath->query(self::extras())->item(0)->textContent);
        // Three recordings at one per page would paginate: the extras are not paginated with the class recordings.
        $this->assertSame(0, $xpath->query('//nav[contains(@class, "googlemeet-pagination")]')->length);

        $promote = '//button[contains(@class, "googlemeet-recording-placement")][@data-placement="main"]/@data-id';
        $demote = '//button[contains(@class, "googlemeet-recording-placement")][@data-placement="extra"]/@data-id';
        $this->assertSame((string)$this->ids['Class recording'], $xpath->query(self::mainlist() . $demote)->item(0)->nodeValue);
        $this->assertSame(2, $xpath->query(self::extras() . $promote)->length);
        $this->assertSame(0, $xpath->query(self::extras() . $demote)->length);
    }

    /**
     * A student gets only the extra a teacher showed; with none visible the section is absent.
     */
    public function test_student_sees_only_visible_extras(): void {
        global $DB;
        $xpath = $this->render_as($this->student);
        $this->assertSame([$this->ids['Class recording']], $this->row_ids($xpath, self::mainlist()));
        $this->assertSame([$this->ids['Camera left on']], $this->row_ids($xpath, self::extras()));
        $this->assertSame(0, $xpath->query('//*[@id="googlemeet-recording-' . $this->ids['Wrong link'] . '"]')->length);
        $placementbuttons = self::extras() . '//button[contains(@class, "googlemeet-recording-placement")]';
        $this->assertSame(0, $xpath->query($placementbuttons)->length);

        $DB->set_field('googlemeet_recordings', 'visible', 0, ['id' => $this->ids['Camera left on']]);
        $this->assertSame(0, $this->render_as($this->student)->query(self::extras())->length);
        // Control: the teacher still gets the section.
        $this->assertSame(1, $this->render_as($this->teacher)->query(self::extras())->length);
    }

    /**
     * Each row with a recorded span shows the span line; the bar draws it against the session.
     */
    public function test_rows_show_the_recorded_span(): void {
        $xpath = $this->render_as($this->teacher);
        $rowspan = '//*[@id="googlemeet-recording-%d"]//div[contains(@class, "googlemeet-span-bar")][@aria-hidden="true"]';
        foreach ($this->ids as $name => $id) {
            $this->assertSame(1, $xpath->query(sprintf($rowspan, $id))->length, $name);
        }
        // The extra recorded 3 h after the start ran 160 min past the scheduled end.
        $late = get_string('recordingrunspastend', 'googlemeet', 160);
        $row = $xpath->query('//*[@id="googlemeet-recording-' . $this->ids['Camera left on'] . '"]')->item(0);
        $this->assertStringContainsString($late, $row->textContent);
    }

    /**
     * split_by_placement() keeps the order and treats a row without a placement as a class recording.
     */
    public function test_split_by_placement(): void {
        $rows = [
            (object)['id' => 1, 'placement' => 'extra'],
            (object)['id' => 2, 'placement' => 'main'],
            (object)['id' => 3],
            (object)['id' => 4, 'placement' => 'extra'],
        ];
        [$main, $extras] = recordings_list::split_by_placement($rows);
        $this->assertSame([2, 3], array_column($main, 'id'));
        $this->assertSame([1, 4], array_column($extras, 'id'));
    }
}
