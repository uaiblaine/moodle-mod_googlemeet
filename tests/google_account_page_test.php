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

use mod_googlemeet\event\google_account_connected;
use mod_googlemeet\event\google_account_refused;
use mod_googlemeet\event\google_account_removed;
use mod_googlemeet\local\google_account_access;
use mod_googlemeet\local\google_account_links;
use mod_googlemeet\local\google_account_proof;
use mod_googlemeet\local\google_accounts;
use mod_googlemeet\output\accounts_page;
use mod_googlemeet\task\recognise_account;
use mod_googlemeet\tests\impatient_file_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/page_request.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/offline_issuer.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/google_people.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/impatient_file_lock_factory.php');

/**
 * accounts.php: what stores a Google account, what takes it away, and who may do either.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(google_account_access::class)]
#[CoversClass(google_account_links::class)]
#[CoversClass(google_account_proof::class)]
#[CoversClass(accounts_page::class)]
#[CoversClass(google_account_connected::class)]
#[CoversClass(google_account_refused::class)]
#[CoversClass(google_account_removed::class)]
final class google_account_page_test extends \advanced_testcase {
    use google_people;
    use page_request;

    /** @var \stdClass Course module of an activity. */
    private \stdClass $cm;
    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Student of the course. */
    private \stdClass $pat;
    /** @var \stdClass Somebody else. */
    private \stdClass $sam;
    /** @var int The plugin's service. */
    private int $issuerid;
    /** @var \frozen_clock */
    private $clock;

    /**
     * A course with a live class, its student, and somebody who is not in it.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->issuerid = $this->configure_attendance_site();
        $this->clock = $this->mock_clock_with_frozen();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $googlemeet = $gen->create_module('googlemeet', ['course' => $this->course->id, 'name' => 'Q&A < 3 live']);
        $this->cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id);
        $this->pat = $gen->create_and_enrol($this->course, 'student');
        $this->sam = $gen->create_user();
        $this->setUser($this->pat);
    }

    /**
     * Leave no answer nor service of a test to the next.
     */
    protected function tearDown(): void {
        $this->answers_left();
        google_accounts::set_loginsteps(null);
        parent::tearDown();
    }

    /**
     * Post to the page.
     *
     * @param array $fields Fields besides the key of the session.
     * @return string|null HTML, null when it redirected.
     */
    private function post(array $fields): ?string {
        return $this->open('accounts.php', $fields + ['sesskey' => sesskey()]);
    }

    /**
     * Come back from Google, through core's callback.
     *
     * @param array $answer What Google adds to the address.
     * @return string|null HTML, null when it redirected.
     */
    private function back(array $answer = ['oauth2code' => 'code']): ?string {
        return $this->open('accounts.php', [], $answer + ['sesskey' => sesskey()]);
    }

    /**
     * Ask Google and come back with an account.
     *
     * @param string $sub Id.
     * @param string $email Address.
     * @return string The key of the confirmation.
     */
    private function prove(string $sub, string $email = 'pat.home@example.com'): string {
        $this->post(['action' => 'connect']);
        $this->google_answers(['sub' => $sub, 'email' => $email]);
        $this->back();
        return google_account_proof::pending()->key;
    }

    /**
     * What a request is refused with.
     *
     * @param callable $request Request.
     * @return string Error code, '' when it is not refused.
     */
    private function refusal(callable $request): string {
        try {
            $request();
            return '';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * An account is stored only when the person confirms the address Google answered, and then it is theirs.
     */
    public function test_only_the_confirmation_stores_an_account(): void {
        global $SESSION;
        $this->assertStringContainsString(get_string('googleaccount_none', 'googlemeet'), $this->open('accounts.php'));

        $this->assertNull($this->post(['action' => 'connect']));
        $this->google_answers(['sub' => '501', 'email' => "Pat.O'Hara&Co@example.com"]);
        $this->assertNull($this->back());
        $this->assertSame([], $this->accounts_of((int)$this->pat->id));
        $html = $this->open('accounts.php');
        $this->assertStringContainsString('pat.o&#039;hara&amp;co@example.com', $html);
        $this->assertStringNotContainsString('value="connect"', $html, 'One question at a time.');

        $sink = $this->redirectEvents();
        $messages = $this->redirectMessages();
        $this->assertNull($this->post(['action' => 'confirm', 'proof' => google_account_proof::pending()->key]));
        $this->assertSame(
            [['501', "pat.o'hara&co@example.com", google_accounts::SOURCE_CONNECT, 0, false]],
            $this->accounts_of((int)$this->pat->id)
        );
        $this->assertSame(['users/501' => (int)$this->pat->id], google_accounts::owners(['users/501']));
        $events = array_values(array_filter($sink->get_events(), static fn($event) => $event instanceof google_account_connected));
        $this->assertCount(1, $events);
        $this->assertSame((int)$this->pat->id, (int)$events[0]->relateduserid);
        $this->assertStringNotContainsString('501', json_encode($events[0]->get_data()['other']) . $events[0]->get_description());
        $this->assertStringNotContainsString('example.com', json_encode($events[0]->get_data()));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(recognise_account::class));
        $this->assertObjectNotHasProperty('mod_googlemeet_account', $SESSION);
        // The person is told, in case it was somebody at a session they left open.
        [$told] = $messages->get_messages_by_component_and_type('mod_googlemeet', 'googleaccount');
        $this->assertSame((int)$this->pat->id, (int)$told->useridto);
        $this->assertStringContainsString("pat.o'hara&co@example.com", $told->fullmessage);
        $this->assertStringContainsString('hara&amp;co@example.com', $told->fullmessagehtml);

        $html = $this->open('accounts.php');
        $this->assertStringContainsString('pat.o&#039;hara&amp;co@example.com', $html);
        $this->assertStringContainsString('value="connect"', $html);
        // The dialogue prints its question as HTML: the text is escaped for it, and again for the attribute.
        $this->assertStringContainsString('anybody by pat.o&#039;hara&amp;amp;co@example.com', $html);
    }

    /**
     * Saying that others use the account too, or starting again, drops what Google answered.
     */
    public function test_a_no_and_a_new_question_drop_the_answer(): void {
        $key = $this->prove('501');
        $this->assertNull($this->post(['action' => 'cancel']));
        $this->assertNull(google_account_proof::pending());
        $this->post(['action' => 'confirm', 'proof' => $key]);
        $this->assertSame([], $this->accounts_of((int)$this->pat->id));

        $this->prove('501');
        $this->post(['action' => 'connect']);
        $this->assertNull(google_account_proof::pending());
    }

    /**
     * A token that another use of Google left in this session is no answer to the question, and is still there afterwards.
     */
    public function test_a_token_of_the_session_does_not_answer(): void {
        global $SESSION;
        $name = 'oauth2-state-' . $this->issuerid;
        $token = (object)['token' => 'teacher', 'scope' => 'openid profile email', 'expires' => time() + HOURSECS];
        $SESSION->{$name} = clone $token;

        // Google does not take the code: the account of the token is not taken for the person's.
        $this->post(['action' => 'connect']);
        $this->google_answers(['sub' => '900', 'email' => 'department@example.com'], []);
        $this->back();
        $this->assertNull(google_account_proof::pending());
        $this->assertSame(1, $this->answers_left(), 'Google was asked about the account of the token.');
        $this->assertEquals($token, $SESSION->{$name});

        // Control: it takes the next one, and the token of the session stays as it was.
        $this->prove('501');
        $this->assertSame('501', google_account_proof::pending()->sub);
        $this->assertEquals($token, $SESSION->{$name});
    }

    /**
     * An answer nobody here asked for is dropped, and Google is not asked about it.
     */
    public function test_an_answer_to_no_question(): void {
        $this->google_answers(['sub' => '501', 'email' => 'pat@example.com']);
        $this->assertNull($this->back());
        $this->assertNull(google_account_proof::pending());
        $this->assertSame(2, $this->answers_left());

        // Asked by somebody else in this session.
        $this->post(['action' => 'connect']);
        $asked = $GLOBALS['SESSION']->mod_googlemeet_account;
        $this->setUser($this->sam);
        $GLOBALS['SESSION']->mod_googlemeet_account = $asked;
        $this->google_answers(['sub' => '501', 'email' => 'pat@example.com']);
        $this->back();
        $this->assertNull(google_account_proof::pending());
        $this->assertSame(2, $this->answers_left());

        // The attendance was turned off meanwhile.
        $this->setUser($this->pat);
        $this->post(['action' => 'connect']);
        set_config('attendanceenabled', 0, 'googlemeet');
        $this->google_answers(['sub' => '501', 'email' => 'pat@example.com']);
        $this->back();
        $this->assertSame(2, $this->answers_left());
        set_config('attendanceenabled', 1, 'googlemeet');

        // A question serves once, also when Google did not take the code.
        $this->post(['action' => 'connect']);
        $this->google_answers([], []);
        $this->back();
        $this->answers_left();
        $this->google_answers(['sub' => '501', 'email' => 'pat@example.com']);
        $this->back();
        $this->assertSame(2, $this->answers_left());

        // Control.
        $this->prove('501');
        // An answer serves once: the same address opened again asks nothing.
        $this->google_answers(['sub' => '502', 'email' => 'pat@example.com']);
        $this->back();
        $this->assertSame(2, $this->answers_left());
    }

    /**
     * What Google, or whoever writes the address, says about an error is not shown nor kept anywhere.
     */
    public function test_an_error_text_is_not_shown(): void {
        global $SESSION;
        $text = '<img src=x onerror=alert(1)>';
        $this->prove('501');
        $this->assertNull($this->back(['error' => $text, 'error_description' => $text]));
        $this->assertNull(google_account_proof::pending(), 'An answer from before is not confirmed after an error.');

        $this->post(['action' => 'connect']);
        $this->google_answers([], ['error' => $text, 'error_description' => $text]);
        $this->assertNull($this->back());
        $this->assertNull(google_account_proof::pending());
        $debugging = $this->getDebuggingMessages();
        $this->resetDebugging();
        $this->assertCount(1, $debugging);
        $this->assertStringNotContainsString('<img', $debugging[0]->message);
        $this->assertStringNotContainsString('<img', json_encode($SESSION));
        $this->assertStringNotContainsString('<img', $this->open('accounts.php'));
    }

    /**
     * Nothing is seen or done in the session of somebody else, at any step.
     */
    public function test_logged_in_as_somebody_else(): void {
        $id = $this->give_account((int)$this->pat->id, '500');
        $steps = fn(): array => [
            'see' => fn() => $this->open('accounts.php'),
            'ask' => fn() => $this->post(['action' => 'connect']),
            'come back' => fn() => $this->back(),
            'confirm' => fn() => $this->post(['action' => 'confirm', 'proof' => google_account_proof::pending()->key]),
            'cancel' => fn() => $this->post(['action' => 'cancel']),
            'remove' => fn() => $this->post(['action' => 'remove', 'account' => $id]),
        ];
        $this->setAdminUser();
        \core\session\manager::loginas((int)$this->pat->id, \context_system::instance());
        foreach ($steps() as $step => $request) {
            // Each step finds what the one before would have left.
            google_account_proof::start(0);
            $this->google_answers(['sub' => '501', 'email' => 'pat@example.com']);
            if ($step === 'confirm') {
                $this->assertTrue(google_account_proof::receive('code', 0));
            }
            $this->assertSame('googleaccount_loggedinas', $this->refusal($request), $step);
            $this->answers_left();
        }
        $this->assertSame(['500'], array_column($this->accounts_of((int)$this->pat->id), 0));

        // Control: the same steps in the person's own session.
        $this->setUser($this->pat);
        $this->google_answers(['sub' => '501', 'email' => 'pat@example.com']);
        foreach ($steps() as $step => $request) {
            $this->assertSame('', $this->refusal($request), $step);
        }
        $this->assertSame(['501'], array_column($this->accounts_of((int)$this->pat->id), 0));
    }

    /**
     * A guest has no accounts, and whoever is not logged in is sent to log in.
     */
    public function test_guests(): void {
        $this->setGuestUser();
        $this->assertSame('noguest', $this->refusal(fn() => $this->open('accounts.php')));
        $this->assertSame('noguest', $this->refusal(fn() => $this->post(['action' => 'connect'])));
        $this->setUser(null);
        $this->assertNull($this->open('accounts.php'));
        $this->setUser($this->pat);
        $this->assertNotNull($this->open('accounts.php'));
    }

    /**
     * Every step that changes something needs the key of the session, and the ones of the page need a post.
     */
    public function test_the_key_of_the_session(): void {
        $id = $this->give_account((int)$this->pat->id, '500');
        $key = $this->prove('501');
        $fields = ['connect' => [], 'confirm' => ['proof' => $key], 'cancel' => [], 'remove' => ['account' => $id]];
        $kept = clone $GLOBALS['SESSION']->mod_googlemeet_account;
        foreach ($fields as $action => $values) {
            $post = ['action' => $action] + $values;
            $this->assertSame('missingparam', $this->refusal(fn() => $this->open('accounts.php', $post)), $action);
            $wrong = $post + ['sesskey' => 'wrong'];
            $this->assertSame('invalidsesskey', $this->refusal(fn() => $this->open('accounts.php', $wrong)), $action);
            $this->assertNotNull($this->open('accounts.php', [], $post + ['sesskey' => sesskey()]), "$action from an address");
            $this->assertEquals($kept, $GLOBALS['SESSION']->mod_googlemeet_account, $action);
        }
        $this->assertSame(['500'], array_column($this->accounts_of((int)$this->pat->id), 0));

        google_account_proof::start(0);
        foreach (['oauth2code', 'error'] as $name) {
            $this->assertSame('missingparam', $this->refusal(fn() => $this->open('accounts.php', [], [$name => 'x'])));
        }
        $this->assertObjectHasProperty('mod_googlemeet_account', $GLOBALS['SESSION']);

        // Control.
        $key = $this->prove('501');
        $this->post(['action' => 'confirm', 'proof' => $key]);
        $this->post(['action' => 'remove', 'account' => $id]);
        $this->assertSame(['501'], array_column($this->accounts_of((int)$this->pat->id), 0));
    }

    /**
     * A confirmation of nothing, of another account, of another person, of another service or too late stores nothing.
     */
    public function test_what_a_confirmation_needs(): void {
        global $SESSION;
        $rows = fn(): array => array_column($this->accounts_of((int)$this->pat->id), 0);
        $this->post(['action' => 'confirm']);
        $this->post(['action' => 'confirm', 'proof' => 'anything']);
        $this->assertSame([], $rows(), 'Nothing was proved.');
        // Google was asked and did not answer yet.
        $this->post(['action' => 'connect']);
        $this->assertStringNotContainsString('value="confirm"', $this->open('accounts.php'));
        $this->post(['action' => 'confirm']);
        $this->assertSame([], $rows());

        // Another tab asked about another account since.
        $old = $this->prove('501');
        $new = $this->prove('502');
        $this->post(['action' => 'confirm', 'proof' => $old]);
        $this->assertSame([], $rows());
        $this->post(['action' => 'confirm', 'proof' => $new]);
        $this->assertSame([], $rows(), 'An answer serves once, also when it was refused.');

        // Somebody else took over this browser.
        $key = $this->prove('501');
        $proof = $SESSION->mod_googlemeet_account;
        $this->setUser($this->sam);
        $SESSION->mod_googlemeet_account = $proof;
        $this->assertStringNotContainsString('pat.home@example.com', $this->open('accounts.php'));
        $this->post(['action' => 'confirm', 'proof' => $key]);
        $this->assertSame([], $this->accounts_of((int)$this->sam->id));
        $this->setUser($this->pat);

        // The site uses another service now.
        $key = $this->prove('501');
        $other = $this->add_issuer();
        set_config('issuerid', $other, 'googlemeet');
        $this->post(['action' => 'confirm', 'proof' => $key]);
        $this->assertSame([], $rows());
        set_config('issuerid', $this->issuerid, 'googlemeet');

        // One second too late.
        $key = $this->prove('501');
        $this->clock->bump(google_account_proof::LIFETIME + 1);
        $this->post(['action' => 'confirm', 'proof' => $key]);
        $this->assertSame([], $rows());

        // The attendance was turned off meanwhile.
        $key = $this->prove('501');
        set_config('attendanceenabled', 0, 'googlemeet');
        $this->post(['action' => 'confirm', 'proof' => $key]);
        $this->assertSame([], $rows());
        set_config('attendanceenabled', 1, 'googlemeet');

        // Control: at the last second, once.
        $key = $this->prove('501');
        $this->clock->bump(google_account_proof::LIFETIME);
        $this->post(['action' => 'confirm', 'proof' => $key]);
        $this->assertSame(['501'], $rows());
        google_account_links::erase([(int)$this->pat->id]);
        $this->post(['action' => 'confirm', 'proof' => $key]);
        $this->assertSame([], $rows());
    }

    /**
     * An account somebody else here has is refused without saying whose it is, wherever they have it; one of a deleted
     * person, or that nobody proves any more, is free.
     */
    public function test_an_account_of_somebody_else(): void {
        global $DB;
        $this->give_account((int)$this->sam->id, '501');
        $try = function (string $sub): array {
            $sink = $this->redirectEvents();
            $key = $this->prove($sub);
            $this->assertNull($this->post(['action' => 'confirm', 'proof' => $key]));
            $events = array_filter($sink->get_events(), static fn($event) => $event instanceof google_account_refused);
            $sink->close();
            return array_values($events);
        };
        $rows = fn(): array => array_column($this->accounts_of((int)$this->pat->id), 0);

        $events = $try('501');
        $this->assertSame([], $rows());
        $this->assertCount(1, $events);
        $this->assertSame((int)$this->sam->id, (int)$events[0]->relateduserid);
        // The export of the data of who tried has what they did: nothing there may tell who has the account.
        $this->assertSame(0, (int)$events[0]->userid);
        $this->assertSame(\context_user::instance($this->sam->id)->id, (int)$events[0]->contextid);
        $this->assertStringNotContainsString('501', $events[0]->get_description() . json_encode($events[0]->other));
        $this->assertStringNotContainsString("'" . $this->pat->id . "'", $events[0]->get_description());
        // The person is not told who has it.
        $this->assertStringNotContainsString('$a', get_string_manager()->load_component_strings(
            'mod_googlemeet',
            'en'
        )['googleaccount_taken']);

        // Somebody has it in the login of the site.
        $holder = (int)$this->sam->id;
        google_accounts::set_loginsteps(static fn(array $subs): array => array_intersect_key(
            ['502' => $holder],
            array_flip($subs)
        ));
        $this->assertCount(1, $try('502'));
        $this->assertSame([], $rows());

        // Two people have it there, through two services: the plugin then says that it knows nobody.
        $second = $this->add_issuer();
        $two = [$this->issuerid => $holder, $second => (int)get_admin()->id];
        google_accounts::set_loginsteps(static function (array $subs, int $issuerid) use (&$two): array {
            return isset($two[$issuerid]) && in_array('505', $subs, true) ? ['505' => $two[$issuerid]] : [];
        });
        $this->assertCount(2, $try('505'));
        $this->assertSame([], $rows());
        $two = [];
        $this->assertSame([], $try('505'));
        $this->assertSame(['505'], $rows());
        $DB->delete_records(google_accounts::TABLE, ['googleid' => '505']);
        google_accounts::set_loginsteps(null);

        // A sign-in whose login is gone holds nothing.
        $this->give_account((int)$this->sam->id, '503', ['source' => google_accounts::SOURCE_LOGIN, 'linkedloginid' => 77]);
        $this->assertSame([], $try('503'));
        $this->assertSame(['503'], $rows());

        // The person who had it is not here any more.
        $DB->set_field('user', 'deleted', 1, ['id' => $this->sam->id]);
        $this->assertSame([], $try('501'));
        $this->assertSame(['503', '501'], $rows());
    }

    /**
     * People remove their own accounts and nobody else's; who edits accounts removes anybody's and connects none.
     */
    public function test_who_removes(): void {
        global $DB;
        $pat = (int)$this->pat->id;
        $sam = (int)$this->sam->id;
        $mine = $this->give_account($pat, '501');
        $theirs = $this->give_account($sam, '502');
        $rows = fn(int $userid): array => array_column($this->accounts_of($userid), 0);

        // Another person's row, asked through one's own page and through theirs.
        $this->assertNull($this->post(['action' => 'remove', 'account' => $theirs]));
        $denied = fn(array $fields): string => $this->refusal(fn() => $this->post($fields));
        $this->assertSame('nopermissions', $denied(['action' => 'remove', 'account' => $theirs, 'userid' => $sam]));
        $this->assertSame('nopermissions', $this->refusal(fn() => $this->open('accounts.php', [], ['userid' => $sam])));
        $nobody = $sam + 1000;
        $this->assertSame('nopermissions', $this->refusal(fn() => $this->open('accounts.php', [], ['userid' => $nobody])));
        $this->assertSame(['502'], $rows($sam));
        $sink = $this->redirectEvents();
        $this->assertNull($this->post(['action' => 'remove', 'account' => $mine]));
        $this->assertSame([], $rows($pat));
        $events = $sink->get_events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(google_account_removed::class, $events[0]);
        $this->assertSame($pat, (int)$events[0]->relateduserid);
        $sink->close();

        // Who may edit accounts.
        $support = $this->getDataGenerator()->create_user();
        $roleid = create_role('Support', 'support', '');
        assign_capability('moodle/user:update', CAP_ALLOW, $roleid, \context_system::instance()->id);
        role_assign($roleid, $support->id, \context_system::instance()->id);
        $this->setUser($support);
        $html = $this->open('accounts.php', [], ['userid' => $sam]);
        $this->assertStringContainsString('account502@example.com', $html);
        $this->assertStringNotContainsString('value="connect"', $html);
        $other = ['userid' => $sam];
        foreach (['connect', 'confirm', 'cancel'] as $action) {
            $this->assertSame('googleaccount_notyours', $denied(['action' => $action] + $other), $action);
        }
        // An answer of Google never lands on the page of somebody else.
        google_account_proof::start(0);
        $this->google_answers(['sub' => '503', 'email' => 'support@example.com']);
        $this->assertNotNull($this->back(['oauth2code' => 'code'] + $other));
        $this->assertSame(2, $this->answers_left());
        $this->assertSame(['502'], $rows($sam));
        $sink = $this->redirectEvents();
        $this->assertNull($this->post(['action' => 'remove', 'account' => $theirs] + $other));
        $this->assertSame([], $rows($sam));
        $this->assertSame([(int)$support->id, $sam], [(int)$sink->get_events()[0]->userid,
            (int)$sink->get_events()[0]->relateduserid]);

        // The account of an administrator is only an administrator's to touch.
        $admin = (int)get_admin()->id;
        $id = $this->give_account($admin, '504');
        $asadmin = ['action' => 'remove', 'account' => $id, 'userid' => $admin];
        $this->assertSame('nopermissions', $denied($asadmin));
        $this->setUser(get_admin());
        $this->assertSame('invaliduser', $this->refusal(fn() => $this->open('accounts.php', [], ['userid' => $nobody])));
        $this->assertNull($this->post($asadmin));
        $this->assertSame([], $rows($admin));
    }

    /**
     * Two people cannot be given an account at once: whoever finds it being written waits, and is told.
     */
    public function test_an_account_being_written(): void {
        global $CFG;
        $CFG->lock_factory = impatient_file_lock_factory::class;
        $pat = (int)$this->pat->id;
        $mine = $this->give_account($pat, '501');
        $busy = function (string $sub, callable $write): void {
            $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_account')->get_lock('id_' . sha1($sub), 0);
            $this->assertNotFalse($lock);
            try {
                $this->assertSame('googleaccount_busy', $this->refusal($write));
            } finally {
                $lock->release();
            }
        };
        $rows = fn(): array => array_column($this->accounts_of($pat), 0);

        $connect = fn(): int => google_account_links::connect($pat, $this->issuerid, '502', 'second@example.com');
        $busy('502', $connect);
        $this->assertSame(['501'], $rows());
        $connect();
        $this->assertSame(['501', '502'], $rows());

        $remove = static fn(): bool => google_account_links::remove($pat, $mine);
        $busy('501', $remove);
        $this->assertSame(['501', '502'], $rows());
        $remove();
        $this->assertSame(['502'], $rows());
    }

    /**
     * An account the login of the site knows too goes only from here, and the person reads so before and after.
     */
    public function test_removing_what_the_login_knows(): void {
        $pat = (int)$this->pat->id;
        $both = $this->give_account($pat, '501');
        $here = $this->give_account($pat, '502');
        google_accounts::set_loginsteps(static fn(array $subs): array => array_intersect_key(
            ['501' => $pat],
            array_flip($subs)
        ), static fn(int $userid): array => $userid === $pat ? ['501'] : []);
        $html = $this->open('accounts.php');
        $question = static fn(string $string, string $sub): string => 'data-modal-content="' . s(s(get_string(
            'googleaccount_' . $string,
            'googlemeet',
            "account$sub@example.com"
        ))) . '"';
        $this->assertStringContainsString($question('remove_question_here', '501'), $html);
        $this->assertStringContainsString($question('remove_question', '502'), $html);
        $this->assertTrue(google_account_links::remove($pat, $both));
        $this->assertFalse(google_account_links::remove($pat, $here));
        $this->assertSame(['users/501' => $pat], google_accounts::owners(['users/501', 'users/502']));
    }

    /**
     * Whoever may edit accounts reads who else has one, and that the login of the site is undone in the login. The person does
     * not read who the other is.
     */
    public function test_what_who_edits_accounts_reads(): void {
        $pat = (int)$this->pat->id;
        $sam = fullname($this->sam);
        $this->give_account($pat, '501');
        $say = static fn(string $string, $a = null): string => s(get_string('googleaccount_' . $string, 'googlemeet', $a));
        $this->give_account((int)$this->sam->id, '501');
        $html = $this->open('accounts.php');
        $this->assertStringContainsString($say('contested'), $html);
        $this->assertStringNotContainsString($sam, $html);

        $this->setAdminUser();
        $html = $this->open('accounts.php', [], ['userid' => $pat]);
        $this->assertStringContainsString($say('contested_other'), $html);
        $this->assertStringContainsString('accounts.php?userid=' . $this->sam->id . '">' . $sam, $html);
        $this->assertStringContainsString($say('intro_other_none', fullname($this->pat)), $html);
        $this->assertStringNotContainsString($say('contested'), $html);

        google_accounts::set_loginsteps(static fn(array $subs): array => array_intersect_key(
            ['502' => $pat],
            array_flip($subs)
        ), static fn(int $userid): array => $userid === $pat ? ['502'] : []);
        $html = $this->open('accounts.php', [], ['userid' => $pat]);
        $this->assertStringContainsString($say('how_site_other'), $html);
        $this->assertStringContainsString($say('intro_other', fullname($this->pat)), $html);
        // With nothing at all, the page says it once.
        $nobody = $this->getDataGenerator()->create_user();
        $html = $this->open('accounts.php', [], ['userid' => $nobody->id]);
        $this->assertStringContainsString($say('intro_other_none', fullname($nobody)), $html);
        $this->assertStringNotContainsString($say('none'), $html);
    }

    /**
     * Removing an account the person logs in with leaves a mark that tells nothing, and connecting it again lifts it.
     */
    public function test_a_mark_stays_of_an_account_of_the_login(): void {
        $pat = (int)$this->pat->id;
        $link = $this->link_login($pat, $this->issuerid, 'Pat@example.com');
        $learnt = $this->give_account($pat, '501', ['source' => google_accounts::SOURCE_LOGIN, 'linkedloginid' => $link,
            'email' => 'pat@example.com']);
        $this->post(['action' => 'remove', 'account' => $learnt]);
        $mark = [google_account_links::mark('501'), null, google_accounts::SOURCE_LOGIN, $link, true];
        $this->assertSame([$mark], $this->accounts_of($pat));
        $this->assertStringNotContainsString('501', substr($mark[0], 0, 9));
        $this->assertSame([], google_accounts::owners(['users/501']));
        $this->assertSame([], google_accounts::of_user($pat));
        // A mark is not removed again.
        $this->post(['action' => 'remove', 'account' => $learnt]);
        $this->assertSame([$mark], $this->accounts_of($pat));

        $this->post(['action' => 'confirm', 'proof' => $this->prove('501', 'pat@example.com')]);
        $this->assertSame([['501', 'pat@example.com', google_accounts::SOURCE_CONNECT, 0, false]], $this->accounts_of($pat));
        // Connected here, and still a way to log in: without the mark the next login would bring it back.
        $this->post(['action' => 'remove', 'account' => $learnt]);
        $this->assertSame([$mark], $this->accounts_of($pat));

        // Control: one that is no login leaves nothing.
        $this->post(['action' => 'confirm', 'proof' => $this->prove('502', 'pat.home@example.com')]);
        $this->assertCount(2, $this->accounts_of($pat));
        $this->post(['action' => 'remove', 'account' => google_accounts::of_user($pat)[0]->id]);
        $this->assertSame([$mark], $this->accounts_of($pat));
    }

    /**
     * Connecting an account the person has already refreshes it, with the address it has at Google now.
     */
    public function test_connecting_the_same_account_again(): void {
        $this->post(['action' => 'confirm', 'proof' => $this->prove('501', 'maiden@example.com')]);
        $messages = $this->redirectMessages();
        $this->post(['action' => 'confirm', 'proof' => $this->prove('501', 'married@example.com')]);
        $this->assertSame(0, $messages->count(), 'It was theirs already.');
        $this->assertSame(
            [['501', 'married@example.com', google_accounts::SOURCE_CONNECT, 0, false]],
            $this->accounts_of((int)$this->pat->id)
        );
    }

    /**
     * The page says how each account was learnt and what is wrong with it, and offers to remove only what it stored.
     */
    public function test_what_the_page_says_of_each_account(): void {
        $pat = (int)$this->pat->id;
        $link = $this->link_login($pat, $this->issuerid, 'login@example.com');
        $this->give_account($pat, '501');
        $this->give_account($pat, '502', ['source' => google_accounts::SOURCE_LOGIN, 'linkedloginid' => $link]);
        $this->give_account($pat, '503', ['source' => google_accounts::SOURCE_LOGIN, 'linkedloginid' => $link + 1]);
        $this->give_account($pat, '504');
        $this->give_account((int)$this->sam->id, '504');
        google_accounts::set_loginsteps(static fn(array $subs): array => array_intersect_key(
            ['505' => $pat],
            array_flip($subs)
        ), static fn(int $userid): array => $userid === $pat ? ['505'] : []);

        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $this->open('accounts.php'));
        $items = [];
        foreach ((new \DOMXPath($dom))->query('//ul[contains(@class, "list-group")]/li') as $item) {
            $text = trim(preg_replace('/\s+/', ' ', $item->textContent));
            $items[] = [$text, $item->getElementsByTagName('button')->length];
        }
        $day = userdate(1700000000, get_string('strftimedate', 'langconfig'));
        $say = static fn(string $string, $a = null): string => get_string('googleaccount_' . $string, 'googlemeet', $a);
        $remove = static fn(string $sub): string => " Remove account$sub@example.com";
        $this->assertSame([
            ['account501@example.com ' . $say('how_connect', $day) . $remove('501'), 1],
            ['account502@example.com ' . $say('how_login', $day) . $remove('502'), 1],
            ['account503@example.com ' . $say('how_login', $day) . ' ' . $say('unlinked') . $remove('503'), 1],
            ['account504@example.com ' . $say('how_connect', $day) . ' ' . $say('contested') . $remove('504'), 1],
            ['login@example.com ' . $say('how_site'), 0],
        ], $items);
    }

    /**
     * The page leads back to the activity only for who may see it, and prints its name and the names of people as text.
     */
    public function test_the_way_back_and_the_names(): void {
        global $DB;
        $at = ['cmid' => $this->cm->id];
        $link = '/mod/googlemeet/view.php?id=' . $this->cm->id;
        $html = $this->open('accounts.php', [], $at);
        $this->assertStringContainsString($link, $html);
        $this->assertStringContainsString('Q&amp;A &lt; 3 live', $html);
        $this->assertStringNotContainsString($link, $this->open('accounts.php'));

        // Not in the course: neither the name nor the way, and no enrolment tried.
        $this->setUser($this->sam);
        $this->assertStringNotContainsString('Q&amp;A', $this->open('accounts.php', [], $at));
        $this->assertFalse(is_enrolled(\context_course::instance($this->course->id), $this->sam));
        // In it, while the activity is hidden.
        $this->getDataGenerator()->enrol_user($this->sam->id, $this->course->id, 'student');
        $this->assertStringContainsString($link, $this->open('accounts.php', [], $at));
        $DB->set_field('course', 'visible', 0, ['id' => $this->course->id]);
        $this->assertStringNotContainsString('Q&amp;A', $this->open('accounts.php', [], $at));
        $DB->set_field('course', 'visible', 1, ['id' => $this->course->id]);
        $this->assertStringContainsString($link, $this->open('accounts.php', [], $at));
        set_coursemodule_visible($this->cm->id, 0);
        $this->assertStringNotContainsString('Q&amp;A', $this->open('accounts.php', [], $at));

        $this->setAdminUser();
        $named = $this->getDataGenerator()->create_user(['lastname' => 'Lee']);
        // The form of core cleans names; an old account or another plugin may hold anything.
        $DB->set_field('user', 'firstname', 'Ann & <i>Bo</i>', ['id' => $named->id]);
        $html = $this->open('accounts.php', [], ['userid' => $named->id]);
        $this->assertStringContainsString('Ann &amp; &lt;i&gt;Bo&lt;/i&gt; Lee', $html);
        $this->assertStringNotContainsString('<i>Bo</i>', $html);
    }

    /**
     * Services that cannot tell a Google account offer no connection, and what is stored is still there to remove.
     *
     * @param array $config Settings of the plugin.
     */
    #[DataProvider('unavailable_provider')]
    public function test_when_nobody_can_connect(array $config): void {
        $id = $this->give_account((int)$this->pat->id, '501');
        $this->assertStringContainsString('value="connect"', $this->open('accounts.php'));
        foreach ($config as $name => $value) {
            set_config($name, $value, 'googlemeet');
        }
        $html = $this->open('accounts.php');
        $this->assertStringNotContainsString('value="connect"', $html);
        $this->assertStringContainsString(get_string('googleaccount_unavailable', 'googlemeet'), $html);
        $this->assertNull($this->post(['action' => 'connect']));
        $this->assertObjectNotHasProperty('mod_googlemeet_account', $GLOBALS['SESSION']);
        $this->post(['action' => 'remove', 'account' => $id]);
        $this->assertSame([], $this->accounts_of((int)$this->pat->id));
    }

    /**
     * Sites where nobody connects.
     *
     * @return array
     */
    public static function unavailable_provider(): array {
        return ['no attendance' => [['attendanceenabled' => 0]], 'no service' => [['issuerid' => 0]]];
    }
}
