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

/**
 * Whose a Google account is, by its id, from what somebody proved to this site by signing in with it.
 *
 * Meet names whoever joined with an account by the id of the account (users/<id>, the OpenID Connect sub) and by a name they
 * chose. It never tells an e-mail, so an address alone, on a profile or on a linked login, identifies nobody here.
 *
 * The one source is the login plugin auth_loginsteps, where it is installed: it records the id of every Google account that
 * somebody signed in with or linked, and one person may have several. A site without it knows of none.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class google_accounts {
    /** @var string How Meet writes the id of an account. */
    private const PREFIX = 'users/';

    /** @var callable|null Test seam: fn(string[] $subs): array, the answer of auth_loginsteps. */
    private static $loginsteps = null;

    /**
     * Override what auth_loginsteps answers (PHPUnit only).
     *
     * @param callable|null $loginsteps fn(string[] $subs): array sub => user id, null restores the default.
     * @return void
     */
    public static function set_loginsteps(?callable $loginsteps): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('google_accounts::set_loginsteps() is for unit tests only.');
        }
        self::$loginsteps = $loginsteps;
    }

    /**
     * The Moodle user each of these Google accounts belongs to.
     *
     * The answer says nothing of where the user may go: the caller holds it against the people it is about. An account
     * two users claim belongs to neither, and one nobody proved is not in the answer.
     *
     * @param string[] $googleids Ids as Meet writes them; anything else is ignored.
     * @return int[] Id as given => user id.
     */
    public static function owners(array $googleids): array {
        $subs = [];
        foreach ($googleids as $googleid) {
            if (str_starts_with((string)$googleid, self::PREFIX)) {
                $subs[] = substr((string)$googleid, strlen(self::PREFIX));
            }
        }
        if (!$subs) {
            return [];
        }
        $owners = [];
        foreach (self::ask_loginsteps($subs) as $sub => $userid) {
            $owners[self::PREFIX . $sub] = (int)$userid;
        }
        return $owners;
    }

    /**
     * What auth_loginsteps knows of these accounts.
     *
     * Any Google service of the site counts, since Google gives an account one id whichever service asks. The plugin is
     * another one's: when it cannot answer (its upgrade is waiting) nobody is known, and attendance goes on without it.
     *
     * @param string[] $subs Ids without the prefix.
     * @return array Id without the prefix => user id.
     */
    private static function ask_loginsteps(array $subs): array {
        $ask = self::$loginsteps;
        if (!$ask) {
            if (!class_exists(\auth_loginsteps\local\google_identity::class)) {
                return [];
            }
            $ask = static fn(array $subs): array => \auth_loginsteps\local\google_identity::userids_for_subs(0, $subs);
        }
        try {
            return $ask($subs);
        } catch (\Throwable $e) {
            debugging('mod_googlemeet: auth_loginsteps did not answer: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
    }
}
