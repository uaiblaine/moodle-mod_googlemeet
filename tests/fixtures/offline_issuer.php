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

/**
 * A Google OAuth issuer that needs no network, so the recordings list renders (client enabled).
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait offline_issuer {
    /**
     * Configure the issuer.
     *
     * @return void
     */
    protected function configure_offline_issuer(): void {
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
        $endpoints = [
            'authorization_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_endpoint' => 'https://oauth2.googleapis.com/token',
            'userinfo_endpoint' => 'https://openidconnect.googleapis.com/v1/userinfo',
        ];
        foreach ($endpoints as $name => $url) {
            (new \core\oauth2\endpoint(0, (object)['issuerid' => $issuer->get('id'), 'name' => $name, 'url' => $url]))->create();
        }
        set_config('issuerid', $issuer->get('id'), 'googlemeet');
    }
}
