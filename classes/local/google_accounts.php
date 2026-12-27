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

use core\oauth2\issuer;
use mod_googlemeet\local\attendance\scope;

/**
 * Whose a Google account is, by its id, from what somebody proved to this site by signing in with it.
 *
 * Meet names whoever joined with an account by the id of the account (users/<id>, the OpenID Connect sub) and by a name they
 * chose. It never tells an e-mail, so an address alone, on a profile or on a linked login, identifies nobody here.
 *
 * Two places know it. The table googlemeet_account ({@see google_account_links} writes it): the accounts people connected on
 * accounts.php, and those they signed in to Moodle with. And the login plugin auth_loginsteps, where it is installed, which
 * records the id of every Google account that somebody signed in with or linked. One person may have several accounts.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class google_accounts {
    /** @var string The table. */
    public const TABLE = 'googlemeet_account';

    /** @var string Source of a row: the person connected the account here. */
    public const SOURCE_CONNECT = 'connect';

    /** @var string Source of a row: the person signed in to Moodle with the account, through core's login with OAuth 2. */
    public const SOURCE_LOGIN = 'login';

    /** @var string Source of an account of {@see self::of_user()} that auth_loginsteps knows; never stored. */
    public const SOURCE_SITE = 'site';

    /** @var string The attendance recognises the person by the account. */
    public const STATE_USED = 'used';

    /** @var string Somebody else has the account too, so it is nobody's. */
    public const STATE_CONTESTED = 'contested';

    /** @var string The account is no longer linked to the login it was learnt from. */
    public const STATE_UNLINKED = 'unlinked';

    /** @var string How Meet writes the id of an account. */
    private const PREFIX = 'users/';

    /** @var int Most ids in one IN list. */
    private const CHUNK = 1000;

    /** @var callable|null Test seam: fn(string[] $subs, int $issuerid): array, the answer of auth_loginsteps. */
    private static $loginsteps = null;

    /** @var callable|null Test seam: fn(int $userid): string[], the ids auth_loginsteps knows of somebody. */
    private static $loginstepsuser = null;

    /**
     * Override what auth_loginsteps answers (PHPUnit only).
     *
     * @param callable|null $loginsteps fn(string[] $subs, int $issuerid): array sub => user id, null restores the default.
     * @param callable|null $ofuser fn(int $userid): string[] ids of the accounts of somebody, null restores the default.
     * @return void
     */
    public static function set_loginsteps(?callable $loginsteps, ?callable $ofuser = null): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('google_accounts::set_loginsteps() is for unit tests only.');
        }
        self::$loginsteps = $loginsteps;
        self::$loginstepsuser = $ofuser;
    }

    /**
     * The Moodle user each of these Google accounts belongs to.
     *
     * The answer says nothing of where the user may go: the caller holds it against the people it is about. An account
     * two users claim belongs to neither, wherever each of them claims it, and one nobody proved is not in the answer.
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
        $owners = [];
        foreach (self::holders($subs) as $sub => $userids) {
            if (count($userids) === 1) {
                $owners[self::PREFIX . $sub] = reset($userids);
            }
        }
        return $owners;
    }

    /**
     * How Meet writes the id of an account.
     *
     * @param string $sub Id without the prefix.
     * @return string
     */
    public static function as_meet_writes(string $sub): string {
        return self::PREFIX . $sub;
    }

    /**
     * Everybody who proved that each of these accounts is theirs.
     *
     * auth_loginsteps leaves out an account that two people hold through two services of the site, which looks like one it
     * does not know. It is asked again, one service at a time, about the accounts the table has somebody for, and about all of
     * them before one is stored.
     *
     * @param string[] $subs Ids without the prefix.
     * @param bool $thorough Tell apart an account nobody has from one that several people have there.
     * @return array[] Id without the prefix => user ids, each once.
     */
    public static function holders(array $subs, bool $thorough = false): array {
        if (!$subs) {
            return [];
        }
        $holders = [];
        foreach (self::ask_loginsteps($subs) as $sub => $userid) {
            $holders[$sub][(int)$userid] = (int)$userid;
        }
        $stored = self::stored($subs);
        $silent = array_map('strval', array_keys(array_diff_key($thorough ? array_flip($subs) : $stored, $holders)));
        if ($silent && self::has_loginsteps()) {
            foreach (issuer::get_records([], 'id') as $issuer) {
                foreach (self::ask_loginsteps($silent, (int)$issuer->get('id')) as $sub => $userid) {
                    $holders[$sub][(int)$userid] = (int)$userid;
                }
            }
        }
        foreach ($stored as $sub => $userids) {
            $holders[$sub] = ($holders[$sub] ?? []) + $userids;
        }
        return array_map('array_values', $holders);
    }

    /**
     * Whether auth_loginsteps is there to be asked.
     *
     * @return bool
     */
    private static function has_loginsteps(): bool {
        return self::$loginsteps !== null || class_exists(\auth_loginsteps\local\google_identity::class);
    }

    /**
     * What auth_loginsteps knows of these accounts.
     *
     * Any Google service of the site counts, since Google gives an account one id whichever service asks. The plugin is
     * another one's: when it cannot answer (its upgrade is waiting) nobody is known, and attendance goes on without it.
     *
     * @param string[] $subs Ids without the prefix.
     * @param int $issuerid Only what was proved through this service, 0 for any.
     * @return array Id without the prefix => user id.
     */
    private static function ask_loginsteps(array $subs, int $issuerid = 0): array {
        if (!self::has_loginsteps()) {
            return [];
        }
        $ask = self::$loginsteps ?? static fn(array $subs, int $issuerid): array =>
            \auth_loginsteps\local\google_identity::userids_for_subs($issuerid, $subs);
        try {
            return $ask($subs, $issuerid);
        } catch (\Throwable $e) {
            debugging('mod_googlemeet: auth_loginsteps did not answer: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
    }

    /**
     * The ids of the accounts auth_loginsteps knows of somebody.
     *
     * @param int $userid User id.
     * @return string[] Ids without the prefix.
     */
    public static function known_by_login(int $userid): array {
        if (!self::has_loginsteps()) {
            return [];
        }
        $ask = self::$loginstepsuser ?? (self::$loginsteps ? static fn(int $userid): array => []
            : \auth_loginsteps\local\google_identity::subs_for_user(...));
        try {
            return array_map('strval', $ask($userid));
        } catch (\Throwable $e) {
            debugging('mod_googlemeet: auth_loginsteps did not answer: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
    }

    /**
     * Who holds each of these accounts by the table.
     *
     * @param string[] $subs Ids without the prefix.
     * @return array[] Id without the prefix => [user id => user id].
     */
    private static function stored(array $subs): array {
        global $DB;

        [$join, $live, $params] = self::live_sql();
        $holders = [];
        foreach (array_chunk(array_unique($subs), self::CHUNK) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'sub');
            $rows = $DB->get_records_sql(
                "SELECT a.id, a.googleid, a.userid
                   FROM {" . self::TABLE . "} a
                   $join
                  WHERE a.googleid $insql AND $live
               ORDER BY a.id",
                $inparams + $params
            );
            foreach ($rows as $row) {
                $holders[$row->googleid][(int)$row->userid] = (int)$row->userid;
            }
        }
        return $holders;
    }

    /**
     * When a row of the table says whose an account is.
     *
     * While the person did not remove it and is not deleted. One learnt at a sign-in counts only while the login it was learnt
     * from is linked, confirmed, to the same person through the same service.
     *
     * @return array A join and a condition over the row "a", and their parameters.
     */
    private static function live_sql(): array {
        $join = 'JOIN {user} u ON u.id = a.userid AND u.deleted = 0';
        $live = 'a.timeremoved = 0 AND ';
        $params = ['sourceconnect' => self::SOURCE_CONNECT];
        if (!self::has_linked_logins()) {
            return [$join, $live . 'a.source = :sourceconnect', $params];
        }
        $join .= '
              LEFT JOIN {auth_oauth2_linked_login} l ON l.id = a.linkedloginid AND l.userid = a.userid
                        AND l.issuerid = a.issuerid AND l.confirmtoken = :confirmed';
        return [$join, $live . '(a.source = :sourceconnect OR l.id IS NOT NULL)', $params + ['confirmed' => '']];
    }

    /**
     * Whether core's login with OAuth 2 is there: its table goes away with it, and the plugin does not depend on it.
     *
     * @return bool
     */
    private static function has_linked_logins(): bool {
        global $DB;
        return $DB->get_manager()->table_exists('auth_oauth2_linked_login');
    }

    /**
     * The confirmed logins somebody has with a Google account, through any Google service of the site.
     *
     * @param int $userid User id.
     * @return \stdClass[] Each: id, issuerid, email (normalised).
     */
    public static function linked_logins(int $userid): array {
        global $DB;

        if (!self::has_linked_logins()) {
            return [];
        }
        $links = $DB->get_records(
            'auth_oauth2_linked_login',
            ['userid' => $userid, 'confirmtoken' => ''],
            'id',
            'id, issuerid, email'
        );
        $google = [];
        foreach (array_unique(array_map('intval', array_column($links, 'issuerid'))) as $issuerid) {
            $issuer = issuer::get_record(['id' => $issuerid]);
            $google[$issuerid] = $issuer && self::is_google($issuer);
        }
        $links = array_filter($links, static fn(\stdClass $link): bool => $google[(int)$link->issuerid]);
        foreach ($links as $link) {
            $link->email = meeting_people::normalise((string)$link->email);
        }
        return array_values($links);
    }

    /**
     * The Google accounts of somebody, for the person and for who may manage their account.
     *
     * An account that auth_loginsteps knows is told apart from the same one connected here: removing the second leaves the
     * first. That plugin tells ids only, so the address is the one of a login they linked, and '' when it cannot be told
     * which of several it is.
     *
     * @param int $userid User id.
     * @return \stdClass[] Each: id (row, 0 for one of auth_loginsteps), address, source (SOURCE_*), time (0 when not known),
     *     state (STATE_*), others (ids of the other people who have it) and inlogin (whether auth_loginsteps knows it).
     */
    public static function of_user(int $userid): array {
        global $DB;

        [$join, $live, $params] = self::live_sql();
        $rows = $DB->get_records_sql(
            "SELECT a.id, a.googleid, a.email, a.source, a.timemodified, CASE WHEN $live THEN 1 ELSE 0 END AS live
               FROM {" . self::TABLE . "} a
               $join
              WHERE a.userid = :userid AND a.timeremoved = 0
           ORDER BY a.timecreated, a.id",
            $params + ['userid' => $userid]
        );
        $known = self::known_by_login($userid);
        if (!$rows && !$known) {
            return [];
        }
        $holders = self::holders(array_merge(array_column($rows, 'googleid'), $known));
        $others = static fn(string $sub): array => array_values(array_diff($holders[$sub] ?? [], [$userid]));
        $state = static fn(string $sub): string => $others($sub) ? self::STATE_CONTESTED : self::STATE_USED;

        $accounts = [];
        $addresses = [];
        foreach ($rows as $row) {
            $addresses[$row->googleid] = (string)$row->email;
            $accounts[] = (object)[
                'id' => (int)$row->id,
                'address' => (string)$row->email,
                'source' => $row->source,
                'time' => (int)$row->timemodified,
                'state' => $row->live ? $state((string)$row->googleid) : self::STATE_UNLINKED,
                'others' => $others((string)$row->googleid),
                'inlogin' => in_array((string)$row->googleid, $known, true),
            ];
        }
        $nameless = array_values(array_filter($known, static fn(string $sub): bool => !isset($addresses[$sub])));
        if ($nameless) {
            $linked = array_diff(array_column(self::linked_logins($userid), 'email'), $addresses, ['']);
            if (count($nameless) === 1 && count(array_unique($linked)) === 1) {
                $addresses[$nameless[0]] = reset($linked);
            }
        }
        foreach ($known as $sub) {
            $accounts[] = (object)['id' => 0, 'address' => $addresses[$sub] ?? '', 'source' => self::SOURCE_SITE, 'time' => 0,
                'state' => $state($sub), 'others' => $others($sub), 'inlogin' => true];
        }
        return $accounts;
    }

    /**
     * Whether people can connect an account: the site reads attendance, and the plugin's service is Google's and is on.
     *
     * @return bool
     */
    public static function available(): bool {
        return scope::site_enabled() && self::issuer() !== null;
    }

    /**
     * The service people connect their account through: the plugin's own, while it is on and is Google's.
     *
     * @return issuer|null
     */
    public static function issuer(): ?issuer {
        $issuerid = (int)get_config('googlemeet', 'issuerid');
        $issuer = $issuerid > 0 ? issuer::get_record(['id' => $issuerid]) : null;
        return $issuer && $issuer->get('enabled') && self::is_google($issuer) ? $issuer : null;
    }

    /**
     * Whether a service of the site is Google's own: an id that any other server tells is no Google account.
     *
     * @param issuer $issuer Service.
     * @return bool
     */
    public static function is_google(issuer $issuer): bool {
        $host = static function (string $endpoint) use ($issuer): string {
            $url = parse_url((string)$issuer->get_endpoint_url($endpoint));
            return ($url['scheme'] ?? '') === 'https' ? \core_text::strtolower($url['host'] ?? '') : '';
        };
        return $host('authorization') === 'accounts.google.com'
            && str_ends_with($host('token'), '.googleapis.com')
            && str_ends_with($host('userinfo'), '.googleapis.com');
    }

    /**
     * The id and the address of an account, from what Google answered about it.
     *
     * @param array $claims Answer of Google's userinfo.
     * @return \stdClass|null sub and email (normalised); null when either is missing or is not one.
     */
    public static function from_claims(array $claims): ?\stdClass {
        $sub = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;
        // Google writes its ids in digits; nothing else may enter the column that also keeps the marks of removed ones.
        if (!is_string($sub) || !preg_match('/^\d{1,100}$/D', $sub) || !is_string($email) || strlen($email) > 255) {
            return null;
        }
        $email = meeting_people::normalise($email);
        // A quoted address may hold anything, an entity that core's s() leaves as it is included. Google gives nobody one.
        return validate_email($email) && !str_contains($email, '"') ? (object)['sub' => $sub, 'email' => $email] : null;
    }
}
