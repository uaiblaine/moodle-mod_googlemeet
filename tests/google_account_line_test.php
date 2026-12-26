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

use mod_googlemeet\local\google_account_access;
use mod_googlemeet\local\google_accounts;
use mod_googlemeet\local\meeting_guests;
use mod_googlemeet\output\google_account_line;
use mod_googlemeet\output\hero;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/offline_issuer.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/google_people.php');
/**
 * The line under the join button and the way from a profile: who reads what of whom.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(google_account_line::class)]
#[CoversClass(google_account_access::class)]
#[CoversClass(hero::class)]
final class google_account_line_test extends \advanced_testcase {
    use google_people;

    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Activity record. */
    private \stdClass $googlemeet;
    /** @var \stdClass Course module. */
    private \stdClass $cm;
    /** @var \stdClass Student. */
    private \stdClass $pat;
    /** @var \stdClass Organiser. */
    private \stdClass $organiser;

    /**
     * An activity with a room and attendance.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_attendance_site();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->pat = $gen->create_and_enrol($this->course, 'student');
        $this->organiser = $gen->create_and_enrol($this->course, 'editingteacher');
        $module = $gen->create_module('googlemeet', ['course' => $this->course->id]);
        $DB->update_record('googlemeet', (object)['id' => $module->id, 'attendanceenabled' => 1,
            'url' => 'https://meet.google.com/abc-defg-hij', 'creatoruserid' => $this->organiser->id]);
        $this->googlemeet = $DB->get_record('googlemeet', ['id' => $module->id]);
        $this->cm = get_coursemodule_from_instance('googlemeet', $module->id);
        $this->setUser($this->pat);
    }

    /**
     * Ask the login plugin of the site again.
     */
    protected function tearDown(): void {
        google_accounts::set_loginsteps(null);
        parent::tearDown();
    }

    /**
     * The button of the activity page as the current user gets it.
     *
     * @return string HTML.
     */
    private function button(): string {
        global $OUTPUT, $PAGE;
        $PAGE->set_url('/mod/googlemeet/view.php', ['id' => $this->cm->id]);
        $soon = (object)['timestamp' => time() + 600, 'issoon' => true];
        return $OUTPUT->render_from_template('mod_googlemeet/hero', hero::get_room_cta_context(
            $this->googlemeet,
            \context_module::instance($this->cm->id),
            $soon,
            true
        ));
    }

    /**
     * People read by which of their accounts they are recognised, or how to connect one, and join all the same.
     */
    public function test_what_the_line_says(): void {
        $say = static fn(string $string, $a = null): string => s(get_string('googleaccount_' . $string, 'googlemeet', $a));
        $html = $this->button();
        $this->assertStringContainsString($say('line_unknown'), $html);
        $this->assertStringContainsString('/mod/googlemeet/accounts.php?cmid=' . $this->cm->id, $html);
        $this->assertStringContainsString($say('connect'), $html);
        $this->assertStringContainsString('/mod/googlemeet/enter.php', $html);

        $this->give_account((int)$this->pat->id, '501', ['email' => 'pat&co@example.com']);
        $html = $this->button();
        $this->assertStringContainsString($say('line_known', 'pat&co@example.com'), $html);
        $this->assertStringNotContainsString('pat&co', $html);
        $this->assertStringContainsString($say('manage'), $html);
        $this->assertStringNotContainsString($say('line_unknown'), $html);

        $this->give_account((int)$this->pat->id, '502');
        $this->assertStringContainsString($say('line_known', 'pat&co@example.com, account502@example.com'), $this->button());

        // One that somebody else has too does not recognise anybody.
        $this->give_account((int)$this->organiser->id, '501');
        $this->assertStringContainsString($say('line_known', 'account502@example.com'), $this->button());
        $GLOBALS['DB']->delete_records(google_accounts::TABLE, ['googleid' => '502']);
        $html = $this->button();
        $this->assertStringContainsString($say('line_unused'), $html);
        $this->assertStringContainsString($say('manage'), $html);
    }

    /**
     * Invited to the room with one account and known by another, the person reads that they need both.
     */
    public function test_the_line_of_who_is_invited_with_another_account(): void {
        global $DB;
        $DB->set_field('googlemeet', 'eventid', 'event', ['id' => $this->googlemeet->id]);
        $this->googlemeet->eventid = 'event';
        $list = $DB->insert_record('googlemeet_guestlists', (object)['googlemeetid' => $this->googlemeet->id, 'eventid' => 'event',
            'url' => 'https://meet.google.com/abc-defg-hij', 'creatoruserid' => $this->organiser->id,
            'creatoremail' => 'organiser@example.com', 'timecreated' => time()]);
        $hash = new \ReflectionMethod(meeting_guests::class, 'hash');
        $guest = $DB->insert_record('googlemeet_guests', (object)['listid' => $list, 'userid' => $this->pat->id,
            'addresshash' => $hash->invoke(null, $this->pat->email), 'status' => 'in', 'timecreated' => time()]);
        $say = static fn(string $string, $a = null): string => s(get_string('googleaccount_' . $string, 'googlemeet', $a));
        $this->give_account((int)$this->pat->id, '501');
        $html = $this->button();
        $another = $say('line_another', (object)['known' => 'account501@example.com', 'invited' => $this->pat->email]);
        $this->assertStringContainsString($another, $html);
        $this->assertStringContainsString($say('connect'), $html);

        // With both connected, or with no invitation, there is one thing to say.
        $second = $this->give_account((int)$this->pat->id, '502', ['email' => $this->pat->email]);
        $this->assertStringContainsString($say('line_known', 'account501@example.com, ' . $this->pat->email), $this->button());
        $DB->delete_records(google_accounts::TABLE, ['id' => $second]);
        $this->assertStringContainsString($another, $this->button());
        $DB->delete_records('googlemeet_guests', ['id' => $guest]);
        $this->assertStringContainsString($say('line_known', 'account501@example.com'), $this->button());
    }

    /**
     * Somebody known by the login of the site only reads so.
     */
    public function test_the_line_of_who_logs_in_with_it(): void {
        $pat = (int)$this->pat->id;
        google_accounts::set_loginsteps(static fn(array $subs): array => array_intersect_key(
            ['501' => $pat],
            array_flip($subs)
        ), static fn(int $userid): array => $userid === $pat ? ['501'] : []);
        $this->assertStringContainsString(get_string('googleaccount_line_login', 'googlemeet'), $this->button());
    }

    /**
     * Nothing is said where it does not apply: no attendance, no service, a guest, another's session, the organiser.
     */
    public function test_where_there_is_no_line(): void {
        global $DB;
        $this->give_account((int)$this->pat->id, '501');
        $line = fn(): ?array => google_account_line::context(
            $DB->get_record('googlemeet', ['id' => $this->googlemeet->id]),
            (int)$this->cm->id
        );
        $this->assertNotNull($line());
        foreach (
            [['googlemeet', 'attendanceenabled', ['id' => $this->googlemeet->id]],
            ['oauth2_issuer', 'enabled', ['id' => get_config('googlemeet', 'issuerid')]]] as [$table, $field, $where]
        ) {
            $DB->set_field($table, $field, 0, $where);
            $this->assertNull($line(), $table);
            $DB->set_field($table, $field, 1, $where);
            $this->assertNotNull($line());
        }
        $this->setUser($this->organiser);
        $this->assertNull($line());
        $this->setGuestUser();
        $this->assertNull($line());
        $this->setUser(null);
        $this->assertNull($line());
        $this->setAdminUser();
        $this->assertNotNull($line());
        \core\session\manager::loginas((int)$this->pat->id, \context_system::instance());
        $this->assertNull($line());
    }

    /**
     * The nodes a profile has of the plugin, through core's callback.
     *
     * @param \stdClass $user Whose profile.
     * @return string[] Category and address of each.
     */
    private function nodes(\stdClass $user): array {
        global $CFG, $USER;
        require_once($CFG->libdir . '/myprofilelib.php');
        $tree = new \core_user\output\myprofile\tree();
        foreach (get_plugins_with_function('myprofile_navigation', 'lib.php')['mod'] as $name => $callback) {
            if ($name === 'googlemeet') {
                $callback($tree, $user, (int)$user->id === (int)$USER->id, null);
            }
        }
        return array_values(array_map(static fn($node): string =>
            $node->parentcat . ' ' . $node->url->out_as_local_url(false), $tree->nodes));
    }

    /**
     * One's own profile leads to the page; somebody else's only for who edits accounts, and once there is one to see.
     */
    public function test_the_way_from_a_profile(): void {
        $sam = $this->getDataGenerator()->create_user();
        $own = ['miscellaneous /mod/googlemeet/accounts.php'];
        $this->assertSame($own, $this->nodes($this->pat));
        $this->give_account((int)$sam->id, '502');
        $this->assertSame([], $this->nodes($sam));
        set_config('attendanceenabled', 0, 'googlemeet');
        $this->assertSame([], $this->nodes($this->pat));
        $this->give_account((int)$this->pat->id, '501');
        $this->assertSame($own, $this->nodes($this->pat), 'What is stored can always be removed.');

        $this->setAdminUser();
        $this->assertSame(['administration /mod/googlemeet/accounts.php?userid=' . $sam->id], $this->nodes($sam));
        $this->assertSame([], $this->nodes($this->organiser));
        \core\session\manager::loginas((int)$this->pat->id, \context_system::instance());
        $this->assertSame([], $this->nodes($this->pat));
    }
}
