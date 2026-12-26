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

use mod_googlemeet\local\google_account_links;
use mod_googlemeet\local\google_account_observer;
use mod_googlemeet\local\google_accounts;
use mod_googlemeet\task\recognise_account;
use mod_googlemeet\tests\impatient_file_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/offline_issuer.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/google_people.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/impatient_file_lock_factory.php');
/**
 * What a sign-in with Google teaches the plugin about who somebody is, and every doubt that teaches nothing.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(google_account_observer::class)]
#[CoversClass(google_account_links::class)]
final class google_account_login_test extends \advanced_testcase {
    use google_people;

    /** @var array What Google says of the account. */
    private const CLAIMS = ['sub' => '501', 'email' => 'Pat@example.com', 'name' => 'Pat'];

    /** @var \stdClass Who signs in. */
    private \stdClass $pat;
    /** @var int Google's service that is a way to log in; not the plugin's own. */
    private int $issuerid;
    /** @var int Their linked login. */
    private int $link;

    /**
     * Somebody whose login is linked to a Google account.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_attendance_site();
        $this->issuerid = $this->add_issuer();
        $this->pat = $this->getDataGenerator()->create_user();
        $this->link = $this->link_login((int)$this->pat->id, $this->issuerid, 'pat@example.com');
    }

    /**
     * Ask the login plugin of the site again.
     */
    protected function tearDown(): void {
        google_accounts::set_loginsteps(null);
        parent::tearDown();
    }

    /**
     * Sign in as core's page of the service does, and forget what was learnt.
     *
     * @param array $claims What the server answered.
     * @param string|null $page Page being served, null for none.
     * @param int|null $issuerid Service in its address.
     * @return array[] What is stored of the person after it.
     */
    private function sign_in(
        array $claims = self::CLAIMS,
        ?string $page = '/auth/oauth2/login.php',
        ?int $issuerid = null
    ): array {
        global $DB, $PAGE;
        $PAGE = new \moodle_page();
        if ($page !== null) {
            $PAGE->set_url(new \moodle_url($page, ['id' => $issuerid ?? $this->issuerid]));
        }
        // The session of the command line cannot have a new id.
        @complete_user_login(\core_user::get_user($this->pat->id), $claims);
        return $this->accounts_of((int)$this->pat->id);
    }

    /**
     * Check that a sign-in teaches nothing, and that the same one does once the doubt is gone.
     *
     * @param array[] $nothing What is stored of the person after the doubtful sign-in.
     * @param callable $settle Take the doubt away.
     * @param string $message Doubt.
     * @return void
     */
    private function assert_learnt_after(array $nothing, callable $settle, string $message): void {
        global $DB;
        $this->assertSame([], array_filter($nothing, static fn(array $row): bool => $row[0] === '501'), $message);
        $settle();
        $this->assertContains('501', array_column($this->sign_in(), 0), "$message: the control");
        $DB->delete_records(google_accounts::TABLE);
    }

    /**
     * The account of a sign-in is the person's from then on, once, and they are looked for in the classes already read.
     */
    public function test_a_sign_in_teaches_the_account(): void {
        $sink = $this->redirectEvents();
        $learnt = [['501', 'pat@example.com', google_accounts::SOURCE_LOGIN, $this->link, false]];
        $sink->close();
        $this->assertSame($learnt, $this->sign_in());
        $this->assertSame(['users/501' => (int)$this->pat->id], google_accounts::owners(['users/501']));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(recognise_account::class));
        $this->assertSame($learnt, $this->sign_in());
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(recognise_account::class));
    }

    /**
     * Core's own login, from Google's answer to the session of the person, says all the plugin needs.
     */
    public function test_through_the_login_of_core(): void {
        global $CFG, $PAGE;
        $CFG->auth = 'manual,oauth2';
        $issuer = new \core\oauth2\issuer($this->issuerid);
        (new \core\oauth2\user_field_mapping(0, (object)['issuerid' => $this->issuerid, 'externalfield' => 'email',
            'internalfield' => 'email']))->create();
        $PAGE = new \moodle_page();
        $PAGE->set_url(new \moodle_url('/auth/oauth2/login.php', ['id' => $this->issuerid]));
        $client = \core\oauth2\api::get_user_oauth_client($issuer, new \moodle_url('/auth/oauth2/login.php'));
        \curl::mock_response(json_encode(['sub' => '501', 'email' => 'pat@example.com']));
        try {
            @(new \auth_oauth2\auth())->complete_login($client, '/');
            $this->fail('Core sends the person on.');
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode);
        }
        $this->assertSame('', $GLOBALS['SESSION']->loginerrormsg ?? '');
        $this->assertSame(['501'], array_column($this->accounts_of((int)$this->pat->id), 0));
    }

    /**
     * Another way in says nothing of a Google account, whatever claims come with it.
     */
    public function test_other_ways_in(): void {
        $nothing = static function (): void {
        };
        $this->assert_learnt_after($this->sign_in(self::CLAIMS, null), $nothing, 'No page');
        $this->assert_learnt_after($this->sign_in(self::CLAIMS, '/login/index.php'), $nothing, 'The form of core');
        $this->assert_learnt_after($this->sign_in(self::CLAIMS, '/auth/oauth2/confirm-linkedlogin.php'), $nothing, 'A mailbox');
        $this->assert_learnt_after($this->sign_in([]), $nothing, 'No claims');
        $this->assert_learnt_after($this->sign_in(['sub' => ['x']] + self::CLAIMS), $nothing, 'No id');
        $this->assertDebuggingNotCalled();
    }

    /**
     * Another server may answer the id of anybody.
     */
    public function test_a_service_that_is_not_googles(): void {
        $other = $this->add_issuer('id.example.com');
        $this->link_login((int)$this->pat->id, $other, 'pat@example.com');
        $this->assert_learnt_after($this->sign_in(self::CLAIMS, '/auth/oauth2/login.php', $other), static function (): void {
        }, 'Another server');
        // The address names no service of the site.
        $this->assertSame([], $this->sign_in(self::CLAIMS, '/auth/oauth2/login.php', 999999));
    }

    /**
     * Without one confirmed login of the person at that service with that address, nobody can say whose the account is.
     */
    public function test_the_login_has_to_tell_who_it_is(): void {
        global $DB;
        $change = fn(array $fields): callable => fn(): bool =>
            $DB->update_record('auth_oauth2_linked_login', (object)($fields + ['id' => $this->link]));
        $right = ['confirmtoken' => '', 'email' => 'pat@example.com', 'userid' => $this->pat->id, 'issuerid' => $this->issuerid];
        $doubts = ['Not confirmed' => ['confirmtoken' => 'waiting'], 'Another address' => ['email' => 'other@example.com'],
            'Another person' => ['userid' => 2], 'Another service' => ['issuerid' => get_config('googlemeet', 'issuerid')]];
        foreach ($doubts as $doubt => $fields) {
            $change($fields)();
            $this->assert_learnt_after($this->sign_in(), $change($right), $doubt);
        }
        $second = $this->link_login((int)$this->pat->id, $this->issuerid, 'pat@example.com', ['username' => 'pat']);
        $this->assert_learnt_after($this->sign_in(), fn() => $DB->delete_records(
            'auth_oauth2_linked_login',
            ['id' => $second]
        ), 'Two of them');
    }

    /**
     * A school may give an address to somebody else: the first account of a login, or of its address, stays.
     */
    public function test_a_recycled_address(): void {
        global $DB;
        $clean = static fn() => $DB->delete_records(google_accounts::TABLE);
        $pat = (int)$this->pat->id;
        $login = ['source' => google_accounts::SOURCE_LOGIN, 'issuerid' => $this->issuerid, 'linkedloginid' => $this->link];
        $this->give_account($pat, '400', $login + ['email' => 'before@example.com']);
        $this->assert_learnt_after($this->sign_in(), $clean, 'The login had another account');
        $this->give_account($pat, '400', ['email' => 'PAT@example.com']);
        $this->assert_learnt_after($this->sign_in(), $clean, 'The address had another account');
        $this->give_account($pat, google_account_links::mark('400'), $login + ['email' => null, 'timeremoved' => 1]);
        $this->assert_learnt_after($this->sign_in(), $clean, 'The login had another account, removed');
        // Control: another account of the person at another address says nothing about this one.
        $this->give_account($pat, '400');
        $this->assertSame(['400', '501'], array_column($this->sign_in(), 0));
    }

    /**
     * What the person removed is not learnt again.
     */
    public function test_a_removed_account(): void {
        global $DB;
        $this->sign_in();
        google_account_links::remove((int)$this->pat->id, google_accounts::of_user((int)$this->pat->id)[0]->id);
        $this->assertCount(1, $this->sign_in());
        // Core may link the login again by itself, as a new one: the person still does not want the account.
        $DB->delete_records('auth_oauth2_linked_login', ['id' => $this->link]);
        $this->link_login((int)$this->pat->id, $this->issuerid, 'pat@example.com');
        $this->assert_learnt_after($this->sign_in(), static fn() => $DB->delete_records(google_accounts::TABLE), 'Removed');
    }

    /**
     * An account somebody else has is not taken from them, and stays unknown to nobody's face.
     */
    public function test_an_account_somebody_else_has(): void {
        $second = $this->add_issuer();
        $two = [$this->issuerid => (int)get_admin()->id, $second => (int)$this->getDataGenerator()->create_user()->id];
        google_accounts::set_loginsteps(static function (array $subs, int $issuerid) use (&$two): array {
            return isset($two[$issuerid]) ? ['501' => $two[$issuerid]] : [];
        });
        $this->assert_learnt_after($this->sign_in(), static function () use (&$two): void {
            $two = [];
        }, 'Two people in the login plugin');
        google_accounts::set_loginsteps(null);

        global $DB;
        $sam = (int)$this->getDataGenerator()->create_user()->id;
        $this->give_account($sam, '501');
        $this->assert_learnt_after($this->sign_in(), static fn() => $DB->set_field('user', 'deleted', 1, ['id' => $sam]), 'Taken');
        $this->assertDebuggingNotCalled();
    }

    /**
     * What the person connected stays as they did it, and a login linked again takes the place of the one that is gone.
     */
    public function test_what_was_known_already(): void {
        global $DB;
        $pat = (int)$this->pat->id;
        $this->give_account($pat, '501', ['email' => 'pat@example.com']);
        $connected = [['501', 'pat@example.com', google_accounts::SOURCE_CONNECT, 0, false]];
        $this->assertSame($connected, $this->sign_in());

        $DB->set_field(google_accounts::TABLE, 'source', google_accounts::SOURCE_LOGIN, ['userid' => $pat]);
        $DB->set_field(google_accounts::TABLE, 'linkedloginid', $this->link + 1000, ['userid' => $pat]);
        $this->assertSame([], google_accounts::owners(['users/501']));
        $this->assertSame([['501', 'pat@example.com', google_accounts::SOURCE_LOGIN, $this->link, false]], $this->sign_in());
        $this->assertCount(1, google_accounts::owners(['users/501']));
    }

    /**
     * A site without attendance learns nothing, and neither does one whose login plugin keeps the record itself.
     */
    public function test_sites_that_learn_nothing(): void {
        set_config('attendanceenabled', 0, 'googlemeet');
        $this->assert_learnt_after(
            $this->sign_in(),
            static fn() => set_config('attendanceenabled', 1, 'googlemeet'),
            'No attendance'
        );
        // The login plugin keeps the record of whom it knows. Somebody who enters by core's door only is learnt here.
        $known = ['777'];
        google_accounts::set_loginsteps(static fn(): array => [], static function (int $userid) use (&$known): array {
            return $known;
        });
        $this->assert_learnt_after($this->sign_in(), static function () use (&$known): void {
            $known = [];
        }, 'Known by the login plugin');
    }

    /**
     * Whatever fails here, the person is in.
     */
    public function test_a_failure_does_not_stop_the_login(): void {
        global $CFG, $USER;
        $CFG->lock_factory = impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_account')->get_lock('id_' . sha1('501'), 0);
        $this->assertNotFalse($lock);
        $learnt = $this->sign_in();
        $lock->release();
        $this->assertSame((int)$this->pat->id, (int)$USER->id);
        // Core catches an exception of an observer too, and not an error of PHP.
        $this->assertDebuggingCalled(
            'mod_googlemeet: the Google account of a sign-in was not learnt (core\exception\moodle_exception).'
        );
        $this->assert_learnt_after($learnt, static function (): void {
        }, 'Busy');
    }

    /**
     * Deleting a user deletes their accounts, marks included, and nobody else's.
     */
    public function test_a_deleted_user(): void {
        $sam = $this->getDataGenerator()->create_user();
        $this->sign_in();
        $this->give_account((int)$this->pat->id, google_account_links::mark('502'), ['timeremoved' => 1]);
        $this->give_account((int)$sam->id, '503');
        delete_user($this->pat);
        $this->assertSame([], $this->accounts_of((int)$this->pat->id));
        $this->assertCount(1, $this->accounts_of((int)$sam->id));
    }
}
