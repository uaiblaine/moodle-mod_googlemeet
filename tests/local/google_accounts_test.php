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

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Whose a Google account is, by what the login plugin of the site recorded.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(google_accounts::class)]
final class google_accounts_test extends \advanced_testcase {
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
}
