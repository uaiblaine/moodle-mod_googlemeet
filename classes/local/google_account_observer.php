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

use core\event\user_deleted;
use core\event\user_loggedin;

/**
 * What the site tells about the Google accounts of people: a sign-in with one, and the end of a person.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class google_account_observer {
    /** @var string Page of core's login with OAuth 2. */
    private const LOGIN_PAGE = '/auth/oauth2/login.php';

    /**
     * Learn the account somebody signs in to Moodle with. Whatever happens here, they sign in.
     *
     * @param user_loggedin $event Event.
     * @return void
     */
    public static function user_loggedin(user_loggedin $event): void {
        try {
            self::learn($event);
        } catch (\Throwable $e) {
            debugging('mod_googlemeet: the Google account of a sign-in was not learnt (' . get_class($e) . ').', DEBUG_DEVELOPER);
        }
    }

    /**
     * Delete the accounts of a deleted user.
     *
     * @param user_deleted $event Event.
     * @return void
     */
    public static function user_deleted(user_deleted $event): void {
        google_account_links::erase([(int)$event->objectid]);
    }

    /**
     * Learn the account of a sign-in, when it is Google's and its login tells whose it is.
     *
     * The event carries what the server answered and not which server it was: the address of core's page says it. Another
     * way in, or another server, may say any id.
     *
     * @param user_loggedin $event Event.
     * @return void
     */
    private static function learn(user_loggedin $event): void {
        global $DB;

        $account = google_accounts::from_claims((array)($event->other['extrauserinfo'] ?? []));
        $issuerid = $account ? self::issuer_of_page() : 0;
        if (!$issuerid || !google_accounts::available()) {
            return;
        }
        // The login plugin auth_loginsteps keeps the record of whom it knows, and compares it at its own door: another account
        // of one of them, met at core's door, may be an address that a school gave to somebody else.
        if (google_accounts::known_by_login((int)$event->objectid)) {
            return;
        }
        $links = array_filter(
            google_accounts::linked_logins((int)$event->objectid),
            static fn(\stdClass $link): bool => (int)$link->issuerid === $issuerid && $link->email === $account->email
        );
        if (count($links) === 1) {
            google_account_links::learn((int)$event->objectid, reset($links), $account->sub, $account->email);
        }
    }

    /**
     * The service of the login page being served.
     *
     * @return int 0 on any other page.
     */
    private static function issuer_of_page(): int {
        global $PAGE;
        if (!$PAGE->has_set_url() || !$PAGE->url->compare(new \moodle_url(self::LOGIN_PAGE), URL_MATCH_BASE)) {
            return 0;
        }
        return (int)$PAGE->url->get_param('id');
    }
}
