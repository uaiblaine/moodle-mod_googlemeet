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
 * What the button asks Google, and that nothing of the session answers in its place.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(google_account_client::class)]
final class google_account_client_test extends \advanced_testcase {
    use google_people;

    /**
     * Leave no answer to the next test.
     */
    protected function tearDown(): void {
        $this->answers_left();
        parent::tearDown();
    }

    /**
     * The client on the site's service.
     *
     * @param string $loginparams What the service asks of every login.
     * @return google_account_client
     */
    private function client(string $loginparams = ''): google_account_client {
        $issuer = new \core\oauth2\issuer((int)get_config('googlemeet', 'issuerid'));
        $issuer->set('loginparams', $loginparams);
        return new google_account_client($issuer, new \moodle_url('/mod/googlemeet/accounts.php', ['sesskey' => 'k']));
    }

    /**
     * Google always lets the person choose, asks for nothing but who they are, and answers to core's callback.
     *
     * @param string $loginparams What the service asks of every login.
     * @param array $expected What is asked.
     */
    #[DataProvider('prompt_provider')]
    public function test_what_google_is_asked(string $loginparams, array $expected): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->configure_attendance_site();
        $url = $this->client($loginparams)->get_login_url();
        $this->assertSame('accounts.google.com', $url->get_host());
        $asked = array_intersect_key($url->params(), ['prompt' => 1, 'hd' => 1, 'access_type' => 1]);
        ksort($asked);
        $this->assertSame($expected, $asked);
        $this->assertSame('openid profile email', $url->get_param('scope'));
        $this->assertStringEndsWith('/admin/oauth2callback.php', $url->get_param('redirect_uri'));
        $this->assertSame('/mod/googlemeet/accounts.php?sesskey=k', $url->get_param('state'));
    }

    /**
     * Services and what they add.
     *
     * @return array
     */
    public static function prompt_provider(): array {
        return [
            'nothing' => ['', ['prompt' => 'select_account']],
            'a domain' => ['hd=example.com', ['hd' => 'example.com', 'prompt' => 'select_account']],
            'consent' => ['prompt=consent', ['prompt' => 'select_account consent']],
            'no question at all' => ['prompt=none', ['prompt' => 'select_account']],
        ];
    }

    /**
     * The client neither reads nor writes a token of the session, and forgets its own.
     */
    public function test_the_token_stays_in_the_client(): void {
        global $DB, $SESSION;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $issuerid = $this->configure_attendance_site();
        $SESSION->{'oauth2-state-' . $issuerid} = (object)['token' => 'teacher', 'scope' => 'openid profile email'];
        $refresh = (int)$DB->insert_record('oauth2_refresh_token', (object)['userid' => $user->id, 'issuerid' => $issuerid,
            'token' => 'r', 'scopehash' => sha1('openid profile email'), 'timecreated' => 1, 'timemodified' => 1]);
        $before = json_encode($SESSION);

        $client = $this->client();
        $this->assertNull($client->get_accesstoken());
        $this->google_answers(['sub' => '501', 'email' => 'pat@example.com'], ['access_token' => 'new', 'expires_in' => 3600,
            'refresh_token' => 'its own']);
        $this->assertEquals((object)['sub' => '501', 'email' => 'pat@example.com'], $client->account('code'));
        $this->assertNull($client->get_accesstoken());
        $this->assertSame($before, json_encode($SESSION));
        $this->assertSame(['r'], $DB->get_fieldset('oauth2_refresh_token', 'token', ['userid' => $user->id]));
        $this->assertTrue($DB->record_exists('oauth2_refresh_token', ['id' => $refresh]));
    }

    /**
     * An answer without an account is none, and a refused code is an error.
     */
    public function test_answers_without_an_account(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->configure_attendance_site();
        $this->google_answers(['email' => 'pat@example.com']);
        $this->assertNull($this->client()->account('code'));
        \curl::mock_response('"text"');
        \curl::mock_response('{"access_token": "new"}');
        $this->assertNull($this->client()->account('code'));
        $this->google_answers([], []);
        $this->assertNull($this->client()->account('code'));
        $this->answers_left();
        $this->google_answers([], ['error' => 'invalid_grant', 'error_description' => 'Bad Request']);
        $this->expectException(\moodle_exception::class);
        $this->client()->account('code');
    }

    /**
     * The answer has to come from Google itself: its certificate is checked, and no other address is followed.
     */
    public function test_the_server_is_checked(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->configure_attendance_site();
        $options = (new \ReflectionProperty(\curl::class, 'options'))->getValue($this->client());
        $this->assertTrue($options['CURLOPT_SSL_VERIFYPEER']);
        $this->assertSame(2, $options['CURLOPT_SSL_VERIFYHOST']);
        $this->assertSame(0, $options['CURLOPT_FOLLOWLOCATION']);
        $this->assertLessThanOrEqual(30, $options['CURLOPT_TIMEOUT']);
    }
}
