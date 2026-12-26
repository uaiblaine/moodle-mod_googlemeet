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

use mod_googlemeet\local\google_accounts;

/**
 * People with Google accounts, and Google's answers about them, on a site whose Google service needs no network.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait google_people {
    use offline_issuer;

    /**
     * A site that reads attendance through Google's service.
     *
     * @return int Id of the service.
     */
    protected function configure_attendance_site(): int {
        $this->configure_offline_issuer();
        set_config('attendanceenabled', 1, 'googlemeet');
        return (int)get_config('googlemeet', 'issuerid');
    }

    /**
     * Another service of the site.
     *
     * @param string $host Host that tells who somebody is.
     * @return int Id of the service.
     */
    protected function add_issuer(string $host = 'openidconnect.googleapis.com'): int {
        $issuer = new \core\oauth2\issuer(0, (object)['name' => 'Other', 'image' => '', 'baseurl' => 'https://' . $host,
            'clientid' => 'client', 'clientsecret' => 'secret', 'loginscopes' => 'openid email',
            'loginscopesoffline' => 'openid email', 'showonloginpage' => 1]);
        $issuer->create();
        foreach (
            ['authorization' => 'accounts.google.com', 'token' => 'oauth2.googleapis.com', 'userinfo' => $host] as $name => $at
        ) {
            (new \core\oauth2\endpoint(0, (object)['issuerid' => $issuer->get('id'), 'name' => $name . '_endpoint',
                'url' => 'https://' . $at . '/' . $name]))->create();
        }
        return (int)$issuer->get('id');
    }

    /**
     * Link the login of somebody to an account, as core does when they confirm it.
     *
     * @param int $userid User.
     * @param int $issuerid Service.
     * @param string $email Address.
     * @param array $fields Other columns.
     * @return int Id of the linked login.
     */
    protected function link_login(int $userid, int $issuerid, string $email, array $fields = []): int {
        global $DB;
        return (int)$DB->insert_record('auth_oauth2_linked_login', (object)($fields + ['userid' => $userid,
            'issuerid' => $issuerid, 'username' => $email, 'email' => $email, 'confirmtoken' => '', 'confirmtokenexpires' => 0,
            'usermodified' => $userid,
            'timecreated' => time(), 'timemodified' => time()]));
    }

    /**
     * Give somebody an account, whatever the plugin would say of it.
     *
     * @param int $userid User.
     * @param string $sub Id of the account.
     * @param array $fields Other columns.
     * @return int Id of the row.
     */
    protected function give_account(int $userid, string $sub, array $fields = []): int {
        global $DB;
        return (int)$DB->insert_record(google_accounts::TABLE, (object)($fields + ['userid' => $userid, 'googleid' => $sub,
            'email' => 'account' . $sub . '@example.com', 'source' => google_accounts::SOURCE_CONNECT,
            'issuerid' => (int)get_config('googlemeet', 'issuerid'), 'linkedloginid' => 0, 'timecreated' => 1700000000,
            'timemodified' => 1700000000, 'timeremoved' => 0]));
    }

    /**
     * What Google answers next, when it is asked to confirm an account.
     *
     * @param array $claims Answer about the account.
     * @param array $token Answer to the code.
     * @return void
     */
    protected function google_answers(array $claims, array $token = ['access_token' => 'new', 'expires_in' => 3600]): void {
        // Core gives the last one first.
        \curl::mock_response(json_encode($claims));
        \curl::mock_response(json_encode($token));
    }

    /**
     * How many of the answers of {@see self::google_answers()} nobody asked for. They are gone after this.
     *
     * @return int
     */
    protected function answers_left(): int {
        $mock = new \ReflectionProperty(\curl::class, 'mockresponses');
        $left = count($mock->getValue());
        $mock->setValue(null, []);
        return $left;
    }

    /**
     * The rows of somebody, oldest first.
     *
     * @param int $userid User.
     * @return array[] Each: googleid, email, source, linkedloginid and whether it was removed.
     */
    protected function accounts_of(int $userid): array {
        global $DB;
        return array_values(array_map(static fn(\stdClass $row): array => [$row->googleid, $row->email, $row->source,
            (int)$row->linkedloginid, (int)$row->timeremoved > 0], $DB->get_records(
                google_accounts::TABLE,
                ['userid' => $userid],
                'id'
            )));
    }
}
