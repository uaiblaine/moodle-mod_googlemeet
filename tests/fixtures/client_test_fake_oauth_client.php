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
 * Fake core\oauth2\client counting userinfo requests (userinfo cache tests).
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class client_test_fake_oauth_client {
    /** @var int Number of get_userinfo() calls (each one is an HTTP round-trip in real life). */
    public static int $userinfocalls = 0;

    /** @var string|null Google's id of the account, null when Google does not say. */
    public static ?string $sub = '104';

    /** @var bool Whether the fake user is logged in. */
    public static bool $loggedin = true;

    /**
     * Fake core\oauth2\client::is_logged_in().
     *
     * @return bool
     */
    public function is_logged_in(): bool {
        return self::$loggedin;
    }

    /**
     * Fake core\oauth2\client::get_userinfo(), counting each call.
     *
     * @return array
     */
    public function get_userinfo(): array {
        self::$userinfocalls++;
        return ['username' => 'teacher@example.com', 'firstname' => 'Ana', 'lastname' => 'Docente', 'picture' => 'JPEGDATA'];
    }

    /**
     * Fake core\oauth2\client::get_raw_userinfo(): the answer the last get_userinfo() was made from.
     *
     * @return \stdClass|false
     */
    public function get_raw_userinfo() {
        return self::$sub === null ? false : (object)['sub' => self::$sub, 'email' => 'teacher@example.com'];
    }
}
