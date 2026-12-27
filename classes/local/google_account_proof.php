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
 * One round of connecting a Google account, from the question to Google until the person confirms, kept in the session.
 *
 * The session holds one thing at a time: that this person asked Google, then the account Google answered with. Each serves
 * once, for the same person and service, and for a short time: a shared computer keeps nothing that a later person confirms.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class google_account_proof {
    /** @var int Seconds the person has to confirm the account. */
    public const LIFETIME = 10 * MINSECS;

    /** @var int Seconds the person has to choose the account and log in at Google. */
    public const ASK_LIFETIME = HOURSECS;

    /** @var string Where it is kept in the session. */
    private const SLOT = 'mod_googlemeet_account';

    /**
     * Start a round, whatever was left of another.
     *
     * @param int $cmid Activity to go back to, 0 for none.
     * @return \moodle_url Where Google asks which account.
     */
    public static function start(int $cmid): \moodle_url {
        $client = self::client($cmid);
        self::keep('asked', []);
        return $client->get_login_url();
    }

    /**
     * Take what Google sent back and keep the account it names for the person to confirm.
     *
     * @param string $code What Google sent back.
     * @param int $cmid Activity the round started from, 0 for none.
     * @return bool False when nobody asked, or Google names no account.
     */
    public static function receive(string $code, int $cmid): bool {
        $asked = self::kept('asked', self::ASK_LIFETIME);
        self::forget();
        if (!$asked) {
            return false;
        }
        try {
            $account = self::client($cmid)->account($code);
        } catch (\moodle_exception $e) {
            // Its message carries the text of the answer, which debugging() would print as it is.
            debugging('mod_googlemeet: Google did not confirm an account.', DEBUG_DEVELOPER);
            return false;
        }
        if (!$account) {
            return false;
        }
        self::keep('proof', ['sub' => $account->sub, 'email' => $account->email, 'key' => random_string(20)]);
        return true;
    }

    /**
     * The account waiting for the person to confirm it.
     *
     * @return \stdClass|null issuerid, sub, email and key (which names it in the confirmation).
     */
    public static function pending(): ?\stdClass {
        return self::kept('proof', self::LIFETIME);
    }

    /**
     * Take the account the person confirms. It does not serve again, whatever comes of it.
     *
     * @param string $key The key the confirmation was shown with: another tab may have asked about another account since.
     * @return \stdClass|null As {@see self::pending()}.
     */
    public static function take(string $key): ?\stdClass {
        $proof = self::pending();
        self::forget();
        return $proof && hash_equals($proof->key, $key) ? $proof : null;
    }

    /**
     * Drop the round.
     *
     * @return void
     */
    public static function forget(): void {
        global $SESSION;
        unset($SESSION->{self::SLOT});
    }

    /**
     * Keep a step of the round.
     *
     * @param string $step 'asked' or 'proof'.
     * @param array $values What it holds.
     * @return void
     */
    private static function keep(string $step, array $values): void {
        global $SESSION, $USER;
        $SESSION->{self::SLOT} = (object)($values + [
            'step' => $step,
            'userid' => (int)$USER->id,
            'issuerid' => (int)google_accounts::issuer()->get('id'),
            'time' => \core\di::get(\core\clock::class)->time(),
        ]);
    }

    /**
     * The step kept, while it is this person's, of the service in use and recent.
     *
     * @param string $step 'asked' or 'proof'.
     * @param int $lifetime Seconds it serves.
     * @return \stdClass|null
     */
    private static function kept(string $step, int $lifetime): ?\stdClass {
        global $SESSION, $USER;
        $kept = $SESSION->{self::SLOT} ?? null;
        if (!$kept || $kept->step !== $step || !google_accounts::available()) {
            return null;
        }
        $age = \core\di::get(\core\clock::class)->time() - $kept->time;
        return $kept->userid === (int)$USER->id && $kept->issuerid === (int)google_accounts::issuer()->get('id')
            && $age <= $lifetime ? $kept : null;
    }

    /**
     * The client of a round.
     *
     * Google sends the person back through core's callback, which checks the key of the session in the address.
     *
     * @param int $cmid Activity to go back to, 0 for none.
     * @return google_account_client
     */
    private static function client(int $cmid): google_account_client {
        $returnurl = google_account_access::page_url($cmid);
        $returnurl->param('sesskey', sesskey());
        return new google_account_client(google_accounts::issuer(), $returnurl);
    }
}
