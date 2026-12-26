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

use mod_googlemeet\google_people;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/offline_issuer.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/google_people.php');
/**
 * Whose a Google account is, by what people connected here and what the login plugin of the site recorded.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(google_accounts::class)]
final class google_accounts_test extends \advanced_testcase {
    use google_people;

    /**
     * Ask the real plugin again.
     */
    protected function tearDown(): void {
        google_accounts::set_loginsteps(null);
        parent::tearDown();
    }

    /**
     * Ids are asked without the prefix of Meet and answered with it; what is no id of Meet is not asked at all.
     */
    public function test_ids_are_translated(): void {
        $asked = [];
        google_accounts::set_loginsteps(static function (array $subs) use (&$asked): array {
            $asked[] = $subs;
            // A short id is an integer as an array key, as PHP does with every such key.
            return ['104' => '7', '117253344556677889900' => 9];
        });
        $this->assertSame(
            ['users/104' => 7, 'users/117253344556677889900' => 9],
            google_accounts::owners(['users/104', '', null, 'devices/3', 'users/117253344556677889900', 'users/8'])
        );
        $this->assertSame([['104', '117253344556677889900', '8']], $asked);
        $this->assertSame([], google_accounts::owners(['', 'devices/3']));
        $this->assertCount(1, $asked);
    }

    /**
     * A login plugin that cannot answer leaves nobody known, and says so to a developer.
     */
    public function test_a_failure_is_nobody(): void {
        google_accounts::set_loginsteps(static function (array $subs): array {
            throw new \dml_exception('ddltablenotexist');
        });
        $this->assertSame([], google_accounts::owners(['users/104']));
        $this->assertDebuggingCalled();
    }

    /**
     * The contract with auth_loginsteps, where it is installed: a confirmed link of a living account answers, through any
     * Google service of the site, and one that is gone does not.
     */
    public function test_the_contract_of_auth_loginsteps(): void {
        global $DB;
        if (!class_exists(\auth_loginsteps\local\google_identity::class)) {
            $this->markTestSkipped('auth_loginsteps is not installed here.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $issuer = \core\oauth2\api::create_standard_issuer('google');
        $link = $DB->insert_record('auth_oauth2_linked_login', (object)['userid' => $user->id, 'issuerid' => $issuer->get('id'),
            'username' => 'pat@example.com', 'email' => 'pat@example.com', 'confirmtoken' => '', 'usermodified' => $user->id,
            'timecreated' => time(), 'timemodified' => time()]);
        $DB->insert_record('auth_loginsteps_googleid', (object)['userid' => $user->id, 'issuerid' => $issuer->get('id'),
            'linkedloginid' => $link, 'googlesub' => '117253344556677889900', 'email' => 'pat@example.com',
            'timecreated' => time(), 'timemodified' => time()]);

        // The plugin's own service is another one.
        set_config('issuerid', (int)$issuer->get('id') + 1, 'googlemeet');
        $id = 'users/117253344556677889900';
        $this->assertSame([$id => (int)$user->id], google_accounts::owners([$id, 'users/1']));
        $DB->delete_records('auth_oauth2_linked_login', ['id' => $link]);
        $this->assertSame([], google_accounts::owners([$id]));
    }

    /**
     * A row says whose an account is while the person keeps it and is here; one learnt at a sign-in, while its login stands.
     */
    public function test_which_rows_count(): void {
        global $DB;
        $this->resetAfterTest();
        google_accounts::set_loginsteps(static fn(): array => []);
        $issuerid = $this->configure_attendance_site();
        $pat = (int)$this->getDataGenerator()->create_user()->id;
        $sam = (int)$this->getDataGenerator()->create_user()->id;
        $link = $this->link_login($pat, $issuerid, 'pat@example.com');
        $login = ['source' => google_accounts::SOURCE_LOGIN, 'linkedloginid' => $link];
        $id = $this->give_account($pat, '501', $login);
        $this->give_account($pat, '502');
        $owners = static fn(): array => google_accounts::owners(['users/501', 'users/502', 'users/503']);
        $this->assertSame(['users/501' => $pat, 'users/502' => $pat], $owners());

        // Not the login of this row: another person's, another service's, one waiting to be confirmed, none.
        $change = static fn(array $fields): bool =>
            $DB->update_record('auth_oauth2_linked_login', (object)($fields + ['id' => $link]));
        $wrong = [['userid' => $sam], ['issuerid' => $issuerid + 1], ['confirmtoken' => 'waiting']];
        foreach ($wrong as $fields) {
            $change($fields);
            $this->assertSame(['users/502' => $pat], $owners(), json_encode($fields));
            $change(['userid' => $pat, 'issuerid' => $issuerid, 'confirmtoken' => '']);
            $this->assertCount(2, $owners());
        }
        $DB->delete_records('auth_oauth2_linked_login', ['id' => $link]);
        $this->assertSame(['users/502' => $pat], $owners());

        // Removed, or of a deleted person.
        $DB->set_field(google_accounts::TABLE, 'timeremoved', 1, ['googleid' => '502']);
        $this->assertSame([], $owners());
        $DB->set_field(google_accounts::TABLE, 'timeremoved', 0, ['googleid' => '502']);
        $this->assertCount(1, $owners());
        $DB->set_field('user', 'deleted', 1, ['id' => $pat]);
        $this->assertSame([], $owners());
    }

    /**
     * An account two people hold belongs to neither: both here, one here and one in the login of the site, or both there.
     */
    public function test_an_account_of_two_people(): void {
        $this->resetAfterTest();
        $first = $this->configure_attendance_site();
        $second = $this->add_issuer();
        $pat = (int)$this->getDataGenerator()->create_user()->id;
        $sam = (int)$this->getDataGenerator()->create_user()->id;
        foreach (['501', '502', '503', '504'] as $sub) {
            $this->give_account($pat, $sub);
        }
        google_accounts::set_loginsteps(static fn(array $subs): array => []);
        $ids = ['users/501', 'users/502', 'users/503', 'users/504'];
        $this->assertSame(array_fill_keys($ids, $pat), google_accounts::owners($ids));

        $this->give_account($sam, '501');
        // It answers for each service, and for all of them leaves out the account two people hold.
        google_accounts::set_loginsteps(static fn(array $subs, int $issuerid): array => array_intersect_key(match ($issuerid) {
            0 => ['502' => $sam, '503' => $pat],
            $first => ['502' => $sam, '503' => $pat, '504' => $pat],
            $second => ['504' => $sam],
        }, array_flip($subs)));
        $this->assertSame(['users/503' => $pat], google_accounts::owners($ids));
    }

    /**
     * Without core's login with OAuth 2 nothing learnt from it counts, and what was connected here does.
     */
    public function test_a_site_without_the_login_table(): void {
        global $DB;
        $this->resetAfterTest();
        google_accounts::set_loginsteps(static fn(): array => []);
        $issuerid = $this->configure_attendance_site();
        $pat = (int)$this->getDataGenerator()->create_user()->id;
        $link = $this->link_login($pat, $issuerid, 'pat@example.com');
        $this->give_account($pat, '501', ['source' => google_accounts::SOURCE_LOGIN, 'linkedloginid' => $link]);
        $this->give_account($pat, '502');
        $this->assertCount(2, google_accounts::owners(['users/501', 'users/502']));
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('auth_oauth2_linked_login');
        $dbman->rename_table($table, 'auth_oauth2_gone');
        try {
            $this->assertSame(['users/502' => $pat], google_accounts::owners(['users/501', 'users/502']));
            $this->assertSame([], google_accounts::linked_logins($pat));
            $this->assertCount(2, google_accounts::of_user($pat));
        } finally {
            $dbman->rename_table(new \xmldb_table('auth_oauth2_gone'), 'auth_oauth2_linked_login');
        }
    }

    /**
     * Google is told by where a service sends people and asks about them, over https.
     *
     * @param array $urls Endpoints that differ from Google's.
     * @param bool $expected Whether it is Google.
     */
    #[DataProvider('issuer_provider')]
    public function test_which_services_are_google(array $urls, bool $expected): void {
        global $DB;
        $this->resetAfterTest();
        $issuerid = $this->configure_attendance_site();
        foreach ($urls as $name => $url) {
            $DB->set_field('oauth2_endpoint', 'url', $url, ['issuerid' => $issuerid, 'name' => $name . '_endpoint']);
        }
        $this->assertSame($expected, google_accounts::is_google(new \core\oauth2\issuer($issuerid)));
        $this->assertSame($expected, google_accounts::available());
        // Only the logins of a Google service are Google accounts.
        $this->link_login(2, $issuerid, 'Pat@example.com');
        $this->assertSame($expected ? ['pat@example.com'] : [], array_column(google_accounts::linked_logins(2), 'email'));
    }

    /**
     * Services.
     *
     * @return array
     */
    public static function issuer_provider(): array {
        return [
            'Google' => [[], true],
            'its older address' => [['userinfo' => 'https://www.googleapis.com/oauth2/v3/userinfo'], true],
            'another login' => [['authorization' => 'https://login.example.com/auth'], false],
            'a name that begins like it' => [['authorization' => 'https://accounts.google.com.example.com/auth'], false],
            'another server for the code' => [['token' => 'https://oauth2.example.com/token'], false],
            'another server for the person' => [['userinfo' => 'https://example.com/userinfo'], false],
            'a name that ends like it' => [['userinfo' => 'https://evilgoogleapis.com/userinfo'], false],
            'no encryption' => [['userinfo' => 'http://openidconnect.googleapis.com/v1/userinfo'], false],
            'none' => [['userinfo' => ''], false],
        ];
    }

    /**
     * People connect accounts while the site reads attendance and the plugin's service is on.
     */
    public function test_when_accounts_can_be_connected(): void {
        global $DB;
        $this->resetAfterTest();
        $this->assertFalse(google_accounts::available());
        $issuerid = $this->configure_attendance_site();
        $this->assertTrue(google_accounts::available());
        set_config('attendanceenabled', 0, 'googlemeet');
        $this->assertFalse(google_accounts::available());
        set_config('attendanceenabled', 1, 'googlemeet');
        $DB->set_field('oauth2_issuer', 'enabled', 0, ['id' => $issuerid]);
        $this->assertFalse(google_accounts::available());
        $DB->set_field('oauth2_issuer', 'enabled', 1, ['id' => $issuerid]);
        $this->assertTrue(google_accounts::available());
        set_config('issuerid', $issuerid + 1, 'googlemeet');
        $this->assertFalse(google_accounts::available());
    }

    /**
     * Only an id as Google writes them and an address are taken from an answer.
     */
    public function test_what_is_taken_from_an_answer(): void {
        $read = static fn(array $claims): ?array => ($account = google_accounts::from_claims($claims)) ? (array)$account : null;
        $good = ['sub' => '117253344556677889900', 'email' => ' Pat@Example.com', 'name' => 'Pat'];
        $this->assertSame(['sub' => '117253344556677889900', 'email' => 'pat@example.com'], $read($good));
        $bad = [['sub' => null], ['sub' => ''], ['sub' => 117253], ['sub' => "501\n"], ['sub' => 'removed:501'],
            ['sub' => ['501']], ['sub' => str_repeat('1', 101)], ['email' => null], ['email' => ''], ['email' => 'pat'],
            ['email' => ['pat@example.com']],
            ['email' => '"&#60;b&#62;"@example.com'], ['email' => str_repeat('a', 250) . '@example.com']];
        foreach ($bad as $claims) {
            $this->assertNull($read($claims + $good), json_encode($claims));
        }
        $this->assertNull($read([]));
    }

    /**
     * The accounts of somebody: the ones the login plugin knows are told apart, with an address only when it is certain.
     */
    public function test_the_accounts_of_somebody(): void {
        $this->resetAfterTest();
        $issuerid = $this->configure_attendance_site();
        $pat = (int)$this->getDataGenerator()->create_user()->id;
        $this->assertSame([], google_accounts::of_user($pat));
        $id = $this->give_account($pat, '501');
        $known = ['501'];
        google_accounts::set_loginsteps(
            static function (array $subs) use (&$known, $pat): array {
                return array_intersect_key(array_fill_keys($known, $pat), array_flip($subs));
            },
            static function (int $userid) use (&$known): array {
                return $known;
            }
        );
        $list = static fn(): array => array_map(
            static fn(\stdClass $account): array => [$account->id, $account->address, $account->source, $account->state],
            google_accounts::of_user($pat)
        );
        $this->assertSame([true, true], array_column(google_accounts::of_user($pat), 'inlogin'));
        $here = [$id, 'account501@example.com', google_accounts::SOURCE_CONNECT, google_accounts::STATE_USED];
        $site = static fn(string $address): array => [0, $address, google_accounts::SOURCE_SITE, google_accounts::STATE_USED];
        $this->assertSame([$here, $site('account501@example.com')], $list());

        // One more there, and one login it can only be.
        $known = ['501', '502'];
        $this->assertSame([$here, $site('account501@example.com'), $site('')], $list());
        $this->link_login($pat, $issuerid, 'account501@example.com');
        $this->link_login($pat, $issuerid, 'second@example.com');
        $this->assertSame([$here, $site('account501@example.com'), $site('second@example.com')], $list());
        // Two logins it can be: no address is better than the wrong one.
        $this->link_login($pat, $issuerid, 'third@example.com');
        $this->assertSame([$here, $site('account501@example.com'), $site('')], $list());

        // It fails: what is stored here is still told.
        google_accounts::set_loginsteps(static fn(): array => [], static fn() => throw new \dml_exception('ddltablenotexist'));
        $this->assertSame([$here], $list());
        $this->assertDebuggingCalled();
    }
}
