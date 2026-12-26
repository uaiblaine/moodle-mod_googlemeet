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
 * The one writer of googlemeet_account: who connects, learns or removes a Google account.
 *
 * Every write is decided under a lock on the id of the account, from what is stored by then, so two people cannot take one
 * account at the same time. Whose an account is, is asked of {@see google_accounts}. An account the person removed may
 * leave a mark, a keyed hash of the id that only this site can compute: it keeps the next sign-in from learning it again.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class google_account_links {
    /** @var int Seconds a person waits for the lock of an account. */
    private const LOCK_TIMEOUT = 10;

    /** @var int Seconds a sign-in waits for it: the next one may learn the account. */
    private const LOGIN_TIMEOUT = 1;

    /**
     * Store an account the person proved and said to be theirs alone.
     *
     * One they removed before is theirs again; one they have is refreshed. The person is told of a new one: whoever sits at a
     * session they left open could connect an account of their own.
     *
     * @param int $userid The person.
     * @param int $issuerid Service the account was proved through.
     * @param string $sub Id of the account, without the prefix of Meet.
     * @param string $email Address Google answered.
     * @return int Id of the row.
     * @throws \moodle_exception googleaccount_taken when somebody else has it, googleaccount_busy.
     */
    public static function connect(int $userid, int $issuerid, string $sub, string $email): int {
        $write = static function () use ($userid, $issuerid, $sub, $email): array {
            $holders = google_accounts::holders([$sub], true)[$sub] ?? [];
            $others = array_diff($holders, [$userid]);
            return $others ? [0, $others, false]
                : [self::write($userid, google_accounts::SOURCE_CONNECT, $issuerid, 0, $sub, $email), [], !$holders];
        };
        [$id, $others, $isnew] = self::locked($sub, self::LOCK_TIMEOUT, $write);
        foreach ($others as $holderid) {
            \mod_googlemeet\event\google_account_refused::create([
                'context' => \context_user::instance($holderid),
                // Not the person who tried: the export of their own data would tell them who has the account.
                'userid' => 0,
                'relateduserid' => $holderid,
            ])->trigger();
        }
        if ($others) {
            throw new \moodle_exception('googleaccount_taken', 'googlemeet');
        }
        self::connected($userid, $id, google_accounts::SOURCE_CONNECT);
        if ($isnew) {
            self::tell($userid, $email);
        }
        return $id;
    }

    /**
     * Learn the account somebody signed in to Moodle with.
     *
     * Nobody asked for it, so a doubt stores nothing: the account was removed by the person, somebody else has it, or the
     * login, or its address, was known with another id (a school gave the address to somebody else).
     *
     * @param int $userid The person.
     * @param \stdClass $link Confirmed linked login they signed in with (id, issuerid).
     * @param string $sub Id of the account, without the prefix of Meet.
     * @param string $email Address Google answered, normalised.
     * @return bool Whether something new was learnt.
     * @throws \moodle_exception googleaccount_busy.
     */
    public static function learn(int $userid, \stdClass $link, string $sub, string $email): bool {
        $id = self::locked($sub, self::LOGIN_TIMEOUT, static function () use ($userid, $link, $sub, $email): int {
            global $DB;

            $mark = self::mark($sub);
            foreach ($DB->get_records(google_accounts::TABLE, ['userid' => $userid]) as $row) {
                if ($row->googleid === $mark) {
                    return 0;
                }
                $sameaddress = meeting_people::normalise((string)$row->email) === $email;
                if ($row->googleid !== $sub && ((int)$row->linkedloginid === (int)$link->id || $sameaddress)) {
                    return 0;
                }
            }
            // Somebody has it: another person, or this one already.
            if (!empty(google_accounts::holders([$sub], true)[$sub])) {
                return 0;
            }
            return self::write($userid, google_accounts::SOURCE_LOGIN, (int)$link->issuerid, (int)$link->id, $sub, $email);
        });
        if ($id) {
            self::connected($userid, $id, google_accounts::SOURCE_LOGIN);
        }
        return $id > 0;
    }

    /**
     * Take an account from somebody. The caller checked who may ({@see google_account_access::may_manage()}).
     *
     * The row goes. When the person also signs in to Moodle with the account a mark stays, or their next sign-in would
     * bring back what they removed.
     *
     * @param int $userid Whose account it is.
     * @param int $id Row.
     * @return bool Whether the attendance goes on knowing the person by it, from the login of the site.
     * @throws \moodle_exception googleaccount_gone when it is not theirs or no longer there, googleaccount_busy.
     */
    public static function remove(int $userid, int $id): bool {
        global $DB;

        $wanted = ['id' => $id, 'userid' => $userid, 'timeremoved' => 0];
        $row = $DB->get_record(google_accounts::TABLE, $wanted);
        if (!$row) {
            throw new \moodle_exception('googleaccount_gone', 'googlemeet');
        }
        self::locked((string)$row->googleid, self::LOCK_TIMEOUT, static function () use ($wanted): void {
            global $DB;

            $row = $DB->get_record(google_accounts::TABLE, $wanted);
            if (!$row) {
                throw new \moodle_exception('googleaccount_gone', 'googlemeet');
            }
            $links = array_filter(
                google_accounts::linked_logins((int)$row->userid),
                static fn(\stdClass $link): bool => $link->email === (string)$row->email
            );
            $link = reset($links);
            if ($row->source !== google_accounts::SOURCE_LOGIN && !$link) {
                $DB->delete_records(google_accounts::TABLE, ['id' => $row->id]);
                return;
            }
            $now = self::now();
            $DB->update_record(google_accounts::TABLE, (object)[
                'id' => $row->id,
                'googleid' => self::mark((string)$row->googleid),
                'email' => null,
                'source' => google_accounts::SOURCE_LOGIN,
                'issuerid' => $link ? (int)$link->issuerid : (int)$row->issuerid,
                'linkedloginid' => $link ? (int)$link->id : (int)$row->linkedloginid,
                'timemodified' => $now,
                'timeremoved' => $now,
            ]);
        });
        \mod_googlemeet\event\google_account_removed::create([
            'context' => \context_user::instance($userid),
            'objectid' => $id,
            'relateduserid' => $userid,
        ])->trigger();
        return in_array((string)$row->googleid, google_accounts::known_by_login($userid), true);
    }

    /**
     * Delete everything stored of some people, the marks of removed accounts included.
     *
     * @param int[] $userids Users.
     * @return void
     */
    public static function erase(array $userids): void {
        global $DB;
        $DB->delete_records_list(google_accounts::TABLE, 'userid', $userids);
    }

    /**
     * What a removed account keeps in place of its id: a hash only this site can compute.
     *
     * @param string $sub Id of the account, without the prefix of Meet.
     * @return string
     */
    public static function mark(string $sub): string {
        return 'removed:' . hash_hmac('sha256', $sub, get_site_identifier());
    }

    /**
     * Store the account of somebody, over the row or the mark they have of it.
     *
     * @param int $userid The person.
     * @param string $source google_accounts::SOURCE_*.
     * @param int $issuerid Service.
     * @param int $linkedloginid Login it was learnt from, 0 for none.
     * @param string $sub Id of the account.
     * @param string $email Address.
     * @return int Id of the row.
     */
    private static function write(
        int $userid,
        string $source,
        int $issuerid,
        int $linkedloginid,
        string $sub,
        string $email
    ): int {
        global $DB;

        $now = self::now();
        $row = (object)[
            'userid' => $userid,
            'googleid' => $sub,
            'email' => $email,
            'source' => $source,
            'issuerid' => $issuerid,
            'linkedloginid' => $linkedloginid,
            'timemodified' => $now,
            'timeremoved' => 0,
        ];
        [$insql, $params] = $DB->get_in_or_equal([$sub, self::mark($sub)], SQL_PARAMS_NAMED);
        $id = $DB->get_field_select(google_accounts::TABLE, 'id', "userid = :userid AND googleid $insql", $params + [
            'userid' => $userid,
        ]);
        if ($id) {
            $row->id = (int)$id;
            $DB->update_record(google_accounts::TABLE, $row);
            return $row->id;
        }
        $row->timecreated = $now;
        return (int)$DB->insert_record(google_accounts::TABLE, $row);
    }

    /**
     * Log a new account and look for its person in the classes already read.
     *
     * @param int $userid The person.
     * @param int $id Row.
     * @param string $source google_accounts::SOURCE_*.
     * @return void
     */
    private static function connected(int $userid, int $id, string $source): void {
        \mod_googlemeet\event\google_account_connected::create([
            'context' => \context_user::instance($userid),
            'objectid' => $id,
            'relateduserid' => $userid,
            'other' => ['source' => $source],
        ])->trigger();
        \mod_googlemeet\task\recognise_account::queue($userid, $id);
    }

    /**
     * Tell a person that an account was connected to them.
     *
     * @param int $userid The person, who is the current user.
     * @param string $email Address of the account.
     * @return void
     */
    private static function tell(int $userid, string $email): void {
        $url = google_account_access::page_url();
        $subject = get_string('event_google_account_connected', 'googlemeet');
        $text = get_string('googleaccount_notice', 'googlemeet', $email);
        $message = new \core\message\message();
        $message->component = 'mod_googlemeet';
        $message->name = 'googleaccount';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = \core_user::get_user($userid);
        $message->subject = $subject;
        $message->fullmessage = $text . "\n\n" . $url->out(false);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = text_to_html(s($message->fullmessage), false);
        $message->smallmessage = $subject;
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = get_string('googleaccount_title', 'googlemeet');
        message_send($message);
    }

    /**
     * Run a write of an account alone.
     *
     * @param string $sub Id of the account.
     * @param int $timeout Seconds to wait.
     * @param callable $write The write; decides from what it reads itself.
     * @return mixed What $write returns.
     * @throws \moodle_exception googleaccount_busy when the lock stays taken.
     */
    private static function locked(string $sub, int $timeout, callable $write) {
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_account')->get_lock('id_' . sha1($sub), $timeout);
        if (!$lock) {
            throw new \moodle_exception('googleaccount_busy', 'googlemeet');
        }
        try {
            return $write();
        } finally {
            $lock->release();
        }
    }

    /**
     * Current time.
     *
     * @return int
     */
    private static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }
}
