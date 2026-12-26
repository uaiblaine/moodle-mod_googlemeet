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

use mod_googlemeet\client;
use mod_googlemeet\helper;
use mod_googlemeet\task\sync_guest_list;
use stdClass;

/**
 * The guests of a meeting: the people of an activity, kept on the Google Calendar event of its room.
 *
 * A Google Meet room that is closed lets in without asking only the guests of its event. googlemeet_guestlists has one
 * list per event and googlemeet_guests the people the plugin put there; whoever a person invited in Google is not in it,
 * and is never touched. Both outlive the activity: a row goes only after a read of the event shows the address gone.
 * The addresses are not stored, only a keyed hash that recognises them.
 *
 * What the class decides, the rest of the plugin reads from the list: whether the room may be closed over it
 * ({@see self::may_close()}, asked by {@see meeting_rules}), and why not. A list is synced by one task at a time, and a
 * change never waits for Google: it only marks the list ({@see self::changed_in_course()}).
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_guests {
    /** @var string DB table of the lists. */
    public const LISTS = 'googlemeet_guestlists';

    /** @var string DB table of the people on them. */
    public const GUESTS = 'googlemeet_guests';

    /** @var string List status: something is still to be sent, or read back. */
    public const WAITING = 'waiting';

    /** @var string List status: the event shows the list. */
    public const DONE = 'done';

    /** @var string Why a room is not closed: the rule is not chosen, or the site does not offer it any more. */
    public const REASON_OFF = 'off';

    /** @var string Why a room is not closed: the organiser cannot run the class any more ({@see creator::problem()}). */
    public const REASON_ORGANISER = 'organiser';

    /** @var string Why a room is not closed: the event is gone, or is of another room. */
    public const REASON_EVENT = 'event';

    /** @var string Why a room is not closed: the last session is over. */
    public const REASON_ENDED = 'ended';

    /** @var string Why a room is not closed: Google does not take the guests. */
    public const REASON_REFUSED = 'refused';

    /** @var string Guest status: being sent; recorded before, since an answer that never comes may have been a yes. */
    private const SENDING = 'sending';

    /** @var string Guest status: a read of the event showed the address. */
    private const IN = 'in';

    /** @var string Guest status: Google does not take the address. */
    private const UNUSABLE = 'unusable';

    /** @var string Guest status: erased here, and still on the event. */
    private const ERASING = 'erasing';

    /** @var string Guest status: erased here and gone from the event; never invited again. */
    private const ERASED = 'erased';

    /** @var int Guests an event takes, the ones a person invited included, when the site sets no other limit. */
    public const LIMIT = 200;

    /** @var int Seconds after the last session during which the room stays closed. */
    private const AFTER_LAST_SESSION = WEEKSECS;

    /** @var int Seconds after which the guests of an activity that is gone are given up. */
    private const GIVE_UP = 180 * DAYSECS;

    /** @var int Reads and writes of an event in one sync. */
    private const ROUNDS = 40;

    /** @var int Times in a row somebody else may change the event under a write before the sync leaves it for later. */
    private const CONFLICTS = 5;

    /** @var int Addresses refused one by one, with none taken, that show the fault is not in the addresses. */
    private const BLAMELESS = 3;

    /**
     * Whether the site lets activities invite their people and close their rooms.
     *
     * @return bool
     */
    public static function site_enabled(): bool {
        return !empty(get_config('googlemeet', 'meetingaccess'));
    }

    /**
     * The list of an activity.
     *
     * @param stdClass $googlemeet Activity record (id, eventid).
     * @return stdClass|null
     */
    public static function of_activity(stdClass $googlemeet): ?stdClass {
        global $DB;
        if (empty($googlemeet->eventid)) {
            return null;
        }
        return $DB->get_record(self::LISTS, ['googlemeetid' => $googlemeet->id, 'eventid' => $googlemeet->eventid]) ?: null;
    }

    /**
     * Whether the room of an activity may be closed: its people are on the event, and nothing says otherwise.
     *
     * @param stdClass $googlemeet Activity record.
     * @return bool
     */
    public static function may_close(stdClass $googlemeet): bool {
        $list = self::of_activity($googlemeet);
        return $list && self::site_enabled() && (int)$list->timesynced > 0 && $list->reason === null;
    }

    /**
     * What is known of the choice that closes the room, for who may change it.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $row Row of {@see meeting_rules::ACCESS}.
     * @return string Plain text.
     */
    public static function state(stdClass $googlemeet, stdClass $row): string {
        $list = self::of_activity($googlemeet);
        $account = [organiser_client::NOPERMISSION, organiser_client::FAILED];
        if (in_array($row->status, $account, true)) {
            $text = meeting_rules::state($row);
        } else if ($row->choice !== meeting_rules::ON) {
            // Taken back, and the room still closed.
            return $row->status === meeting_rules::REFUSED ? get_string('meetingaccess_state_notopened', 'googlemeet')
                : get_string('meetingaccess_state_opening', 'googlemeet');
        } else if ($row->status === meeting_rules::APPLIED) {
            $when = userdate((int)$row->timechecked, get_string('strftimedatetimeshort', 'langconfig'));
            $text = get_string('meetingaccess_state_applied', 'googlemeet', $when);
        } else if ($row->status === meeting_rules::REFUSED) {
            $text = get_string('meetingaccess_state_refused', 'googlemeet');
        } else if ($list && in_array($list->status, $account, true)) {
            $text = meeting_rules::state((object)['status' => $list->status, 'timechecked' => 0]);
        } else {
            $text = self::held_because($list, $row->written !== null)
                ?: get_string('meetingaccess_state_waiting', 'googlemeet');
        }
        if (!$list || !$list->timesynced) {
            return $text;
        }
        $count = (object)['invited' => (int)$list->invited, 'leftout' => (int)$list->leftout];
        return $text . ' ' . get_string('meetingguests_count', 'googlemeet', $count);
    }

    /**
     * Why the room of a list is not closed.
     *
     * @param stdClass|null $list List.
     * @param bool $closed Whether the plugin closed the room and it could not be opened yet.
     * @return string Plain text, '' while there is no reason but time.
     */
    public static function held_because(?stdClass $list, bool $closed): string {
        if (!$list || $list->reason === null || ($list->reason === self::REASON_OFF && self::site_enabled())) {
            // While the site offers it, "off" is only left from before the choice.
            return '';
        }
        $why = match ((string)$list->reason) {
            self::REASON_ORGANISER => get_string('meetingaccess_held_organiser', 'googlemeet'),
            self::REASON_EVENT => get_string('meetingaccess_held_event', 'googlemeet'),
            self::REASON_ENDED => get_string('meetingaccess_held_ended', 'googlemeet'),
            self::REASON_REFUSED => get_string('meetingaccess_held_refused', 'googlemeet'),
            meeting_people::REASON_SITE => get_string('meetingaccess_held_site', 'googlemeet'),
            meeting_people::REASON_RESTRICTION => get_string('meetingaccess_held_restriction', 'googlemeet'),
            meeting_people::REASON_HIDDEN => get_string('meetingaccess_held_hidden', 'googlemeet'),
            meeting_people::REASON_EMPTY => get_string('meetingaccess_held_empty', 'googlemeet'),
            default => get_string('meetingaccess_held_off', 'googlemeet'),
        };
        return $closed ? get_string('meetingaccess_stillclosed', 'googlemeet', $why)
            : get_string('meetingaccess_held', 'googlemeet', $why);
    }

    /**
     * What the current user is told under the join button: the account that was invited, or that they may have to ask.
     *
     * The address is shown only to the person it belongs to, and only once Google has it.
     *
     * @param stdClass $googlemeet Activity record.
     * @return array 'text' (plain, '' for nothing to say) and 'linkurl' (where to link another Google account, '' for nowhere).
     */
    public static function line(stdClass $googlemeet): array {
        global $DB, $USER;
        $nothing = ['text' => '', 'linkurl' => '', 'address' => ''];
        if (!isloggedin() || isguestuser() || \core\session\manager::is_loggedinas() || creator::is_creator($googlemeet, $USER)) {
            return $nothing;
        }
        $closed = meeting_rules::closed_room((int)$googlemeet->id) || meeting_rules::closed_elsewhere($googlemeet);
        $list = self::of_activity($googlemeet);
        if ($list) {
            $rows = $DB->get_records(self::GUESTS, ['listid' => $list->id, 'userid' => $USER->id, 'status' => self::IN]);
            $hashes = array_column($rows, 'addresshash');
            foreach (meeting_people::addresses((int)$USER->id, (string)$USER->email) as $address) {
                if (in_array(self::hash($address), $hashes, true)) {
                    return ['text' => get_string('meetingaccess_you_invited', 'googlemeet', $address),
                        'linkurl' => self::link_url($address), 'address' => $address];
                }
            }
        }
        if (!$closed) {
            return $nothing;
        }
        return ['text' => get_string('meetingaccess_you_notinvited', 'googlemeet')] + $nothing;
    }

    /**
     * Where somebody invited with their Moodle e-mail links the Google account they use.
     *
     * @param string $address Address that was invited.
     * @return string '' when it is a linked account already, or when they cannot link one.
     */
    private static function link_url(string $address): string {
        global $DB, $USER;
        $issuerid = (int)get_config('googlemeet', 'issuerid');
        if (
            !$issuerid || meeting_people::normalise((string)$USER->email) !== $address || !\auth_oauth2\api::is_enabled()
                || !has_capability('auth/oauth2:managelinkedlogins', \context_user::instance($USER->id))
                || $DB->record_exists('auth_oauth2_linked_login', ['userid' => $USER->id, 'issuerid' => $issuerid])
        ) {
            return '';
        }
        $issuer = \core\oauth2\issuer::get_record(['id' => $issuerid]);
        return $issuer && $issuer->is_available_for_login()
            ? (new \moodle_url('/auth/oauth2/linkedlogins.php'))->out(false) : '';
    }

    /**
     * Keep a list for the event of an activity, and sync it now.
     *
     * An event whose activity was deleted, or had another room, still has its list and the people on it: the activity
     * that holds the event now takes both, and closes no room before they were compared for it. A list that serves
     * another activity is left to it.
     *
     * @param stdClass $googlemeet Activity record that has an event.
     * @return void
     */
    public static function attach(stdClass $googlemeet): void {
        $listid = self::locked((string)$googlemeet->eventid, static function () use ($googlemeet): int {
            global $DB;
            $now = time();
            $list = $DB->get_record(self::LISTS, ['eventid' => $googlemeet->eventid]);
            $same = $list && (int)$list->googlemeetid === (int)$googlemeet->id;
            if ($list && $list->googlemeetid && !$same && $DB->record_exists('googlemeet', ['id' => $list->googlemeetid])) {
                return 0;
            }
            $values = [
                'googlemeetid' => (int)$googlemeet->id,
                'url' => (string)$googlemeet->url,
                'creatoruserid' => (int)$googlemeet->creatoruserid,
                'creatoremail' => (string)$googlemeet->creatoremail,
                'attempts' => 0,
                'nextrun' => 0,
                'timechanged' => $now,
            ];
            if ($list) {
                if (!$same || self::code($list) !== client::extract_meeting_code((string)$googlemeet->url)) {
                    $values += ['timesynced' => 0, 'reason' => self::REASON_OFF];
                }
                $DB->update_record(self::LISTS, (object)($values + ['id' => $list->id]));
                return (int)$list->id;
            }
            return (int)$DB->insert_record(self::LISTS, (object)($values + [
                'eventid' => (string)$googlemeet->eventid,
                'reason' => self::REASON_OFF,
                'timecreated' => $now,
            ]));
        });
        if ($listid) {
            self::queue($listid);
        }
    }

    /**
     * Give a list to the activities whose choice has none: the site did not offer it when they were saved, or has just
     * offered it again.
     *
     * @return void
     */
    private static function adopt(): void {
        global $DB;
        if (!self::site_enabled()) {
            return;
        }
        $activities = $DB->get_records_sql(
            'SELECT g.id, g.eventid, g.url, g.creatoruserid, g.creatoremail
               FROM {googlemeet} g
               JOIN {' . meeting_rules::TABLE . '} r ON r.googlemeetid = g.id
          LEFT JOIN {' . self::LISTS . "} l ON l.googlemeetid = g.id
              WHERE r.rule = :rule AND r.choice = :choice AND l.id IS NULL AND g.eventid <> ''",
            ['rule' => meeting_rules::ACCESS, 'choice' => meeting_rules::ON]
        );
        foreach ($activities as $googlemeet) {
            self::attach($googlemeet);
        }
    }

    /**
     * Take the guests out of the event of an activity that is going, or that leaves its room or its organiser.
     *
     * From here on no data request finds these people by the activity, so their rows no longer name them: the hash is
     * enough to take the address out, and an activity that takes the event over names its people again.
     *
     * @param int $googlemeetid Activity id.
     * @return void
     */
    public static function detach(int $googlemeetid): void {
        global $DB;
        foreach ($DB->get_records(self::LISTS, ['googlemeetid' => $googlemeetid], '', 'id') as $list) {
            $DB->update_record(self::LISTS, (object)['id' => $list->id, 'googlemeetid' => 0, 'attempts' => 0, 'nextrun' => 0,
                'timechanged' => time()]);
            $DB->set_field(self::GUESTS, 'userid', 0, ['listid' => $list->id]);
            self::queue((int)$list->id);
        }
    }

    /**
     * Mark the list of an activity as changed, and sync it now.
     *
     * @param int $googlemeetid Activity id.
     * @return void
     */
    public static function changed(int $googlemeetid): void {
        global $DB;
        foreach ($DB->get_records(self::LISTS, ['googlemeetid' => $googlemeetid], '', 'id') as $list) {
            $DB->update_record(self::LISTS, (object)['id' => $list->id, 'nextrun' => 0, 'timechanged' => time()]);
            self::queue((int)$list->id);
        }
    }

    /**
     * Mark the lists of a course as changed, for the scheduled task.
     *
     * One update however many people an enrolment brings, and none for a second change in the same second.
     *
     * @param int $courseid Course id.
     * @return void
     */
    public static function changed_in_course(int $courseid): void {
        global $DB;
        $now = time();
        $DB->execute(
            'UPDATE {' . self::LISTS . '} SET timechanged = :now
              WHERE timechanged < :before AND googlemeetid IN (SELECT id FROM {googlemeet} WHERE course = :courseid)',
            ['now' => $now, 'before' => $now, 'courseid' => $courseid]
        );
    }

    /**
     * Mark the lists of every course where somebody is enrolled as changed.
     *
     * @param int $userid User whose account changed.
     * @return void
     */
    public static function changed_for_user(int $userid): void {
        global $DB;
        $now = time();
        $DB->execute(
            'UPDATE {' . self::LISTS . '} SET timechanged = :now
              WHERE timechanged < :before AND googlemeetid IN (
                    SELECT g.id
                      FROM {googlemeet} g
                      JOIN {enrol} e ON e.courseid = g.course
                      JOIN {user_enrolments} ue ON ue.enrolid = e.id
                     WHERE ue.userid = :userid)',
            ['now' => $now, 'before' => $now, 'userid' => $userid]
        );
    }

    /**
     * Mark every list as changed: the site switch or the limit is another.
     *
     * @return void
     */
    public static function changed_everywhere(): void {
        global $DB;
        if (during_initial_install()) {
            return;
        }
        // A list without an activity keeps the time it lost it, from which it is given up one day.
        $DB->execute('UPDATE {' . self::LISTS . '} SET nextrun = 0', []);
        $DB->execute('UPDATE {' . self::LISTS . '} SET timechanged = :now WHERE googlemeetid > 0', ['now' => time()]);
    }

    /**
     * Sync again the lists that wait for the account of somebody who has just linked it.
     *
     * @param int $userid Who linked their Google account.
     * @return void
     */
    public static function retry_for(int $userid): void {
        global $DB;
        $DB->execute(
            'UPDATE {' . self::LISTS . '} SET nextrun = 0
              WHERE status <> :done AND (creatoruserid = :userid OR creatoruserid = 0)',
            ['done' => self::DONE, 'userid' => $userid]
        );
    }

    /**
     * Erase people from the lists of activities.
     *
     * Their addresses are still in the organiser's calendar: the row loses the person and keeps what recognises the
     * address, until a read of the event shows it gone, and after that so that it is not invited again. A second mark
     * recognises the person, who may have another address next week. An address two people share goes with either of them.
     *
     * @param int[] $googlemeetids Activity ids.
     * @param int[]|null $userids Users, null for everybody.
     * @return void
     */
    public static function erase(array $googlemeetids, ?array $userids = null): void {
        global $DB;
        if (!$googlemeetids || $userids === []) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($googlemeetids, SQL_PARAMS_NAMED);
        foreach ($DB->get_records_select(self::LISTS, "googlemeetid {$insql}", $params, '', 'id, googlemeetid') as $list) {
            $select = 'listid = :listid AND status IN (:sending, :in, :unusable)';
            $who = ['listid' => $list->id, 'sending' => self::SENDING, 'in' => self::IN, 'unusable' => self::UNUSABLE];
            if ($userids !== null) {
                [$usersql, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'user');
                $select .= " AND userid {$usersql}";
                $who += $userparams;
            }
            $rows = $DB->get_records_select(self::GUESTS, $select, $who, '', 'id, userid');
            foreach (array_keys($rows) as $id) {
                $DB->update_record(self::GUESTS, (object)['id' => $id, 'userid' => 0, 'status' => self::ERASING,
                    'timecreated' => 0]);
            }
            foreach (array_unique(array_filter([...($userids ?? []), ...array_column($rows, 'userid')])) as $userid) {
                $mark = ['listid' => $list->id, 'addresshash' => self::mark((int)$userid)];
                if (!$DB->record_exists(self::GUESTS, $mark)) {
                    $DB->insert_record(self::GUESTS, (object)($mark + ['userid' => 0, 'status' => self::ERASED]));
                }
            }
            self::changed((int)$list->googlemeetid);
        }
    }

    /**
     * Queue the sync of a list. The mark on the list is what counts: a task found running already is enough, since the
     * scheduled task comes back to a list changed after its sync began.
     *
     * @param int $listid List id.
     * @return void
     */
    private static function queue(int $listid): void {
        $task = new sync_guest_list();
        $task->set_component('mod_googlemeet');
        $task->set_custom_data(['listid' => $listid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Sync the lists that changed, that were not compared for a day, or whose next session is near.
     *
     * @param int $seconds Start no other list after this time.
     * @return int How many were synced.
     */
    public static function sync_due(int $seconds = 4 * MINSECS): int {
        global $DB;
        $now = time();
        self::adopt();
        $ids = $DB->get_fieldset_sql(
            'SELECT l.id
               FROM {' . self::LISTS . '} l
              WHERE l.nextrun <= :now
                    AND (l.timechanged >= l.timesynced OR l.timesynced < :yesterday
                         OR (l.timesynced < :hourago AND EXISTS (
                             SELECT 1 FROM {googlemeet_events} e
                              WHERE e.googlemeetid = l.googlemeetid AND e.eventdate > :start AND e.eventdate <= :soon)))
           ORDER BY l.timesynced, l.id',
            ['now' => $now, 'yesterday' => $now - DAYSECS, 'hourago' => $now - HOURSECS, 'start' => $now,
                'soon' => $now + HOURSECS]
        );
        $done = 0;
        foreach ($ids as $id) {
            if (time() - $now >= $seconds) {
                mtrace('mod_googlemeet guests: ' . (count($ids) - $done) . ' lists left for the next run');
                break;
            }
            try {
                self::sync((int)$id);
            } catch (\Throwable $e) {
                // One list that breaks must not keep the others waiting: they are taken in the same order each time.
                self::postpone($DB->get_record(self::LISTS, ['id' => $id]) ?: (object)['id' => $id, 'attempts' => 0], $e);
            }
            $done++;
        }
        return $done;
    }

    /**
     * Bring the event of a list in line with the activity.
     *
     * Never throws for Google: the list says when to try again, and the scheduled task does.
     *
     * @param int $listid List id.
     * @return void
     */
    public static function sync(int $listid): void {
        global $DB;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('guestlist_' . $listid, 5);
        if (!$lock) {
            // Another task has it; what changed since it began is marked on the list.
            return;
        }
        try {
            $list = $DB->get_record(self::LISTS, ['id' => $listid]);
            if (!$list) {
                return;
            }
            $activity = ['id' => $list->googlemeetid, 'eventid' => $list->eventid];
            $googlemeet = $list->googlemeetid ? ($DB->get_record('googlemeet', $activity) ?: null) : null;
            $started = time();
            // Whoever asks for this list from here on writes 0: the end of this sync does not put off what they asked.
            $DB->set_field(self::LISTS, 'nextrun', $started, ['id' => $list->id]);
            $plan = self::plan($googlemeet);
            try {
                $status = '';
                if (self::needs_google($list, $plan)) {
                    $status = organiser_client::run($list, static function (client $client) use ($list, $plan): void {
                        self::write($client->get_rest_service(), $list, $plan);
                    });
                }
                self::close($list, $plan, $status, $started);
            } catch (\Exception $e) {
                if (!helper::is_infrastructure_error($e) && !helper::is_quota_error($e)) {
                    throw $e;
                }
                self::postpone($list, $e);
            }
        } finally {
            if (!$DB->get_field(self::LISTS, 'googlemeetid', ['id' => $listid])) {
                // Let go of during this sync, whose plan had names ({@see self::detach()}).
                $DB->set_field(self::GUESTS, 'userid', 0, ['listid' => $listid]);
            }
            $lock->release();
        }
        if ($googlemeet) {
            meeting_rules::reconsider($googlemeet);
        }
    }

    /**
     * What the event should have, as Moodle tells it.
     *
     * @param stdClass|null $googlemeet Activity record, null when the list serves none any more.
     * @return stdClass 'gone' (bool: there is no activity), 'wanted' (hash => address, userids, staff; in the order places are
     *     given), 'add' (bool: people may be added), 'keep' (bool: the room is still closed, so only the erased go out),
     *     'reason' (string|null, see {@see self::may_close()}), 'unusable' (int), 'code' (meeting code the event must have) and
     *     'closed' (bool: the plugin closed the room).
     */
    private static function plan(?stdClass $googlemeet): stdClass {
        $plan = (object)['gone' => !$googlemeet, 'wanted' => [], 'add' => false, 'keep' => false, 'closed' => false,
            'reason' => self::REASON_OFF, 'unusable' => 0, 'code' => ''];
        if (!$googlemeet) {
            return $plan;
        }
        $plan->closed = meeting_rules::closed_room((int)$googlemeet->id);
        $plan->code = (string)client::extract_meeting_code((string)$googlemeet->url);
        $chosen = meeting_rules::access_chosen((int)$googlemeet->id);
        if (!self::site_enabled() || (!$chosen && !$plan->closed)) {
            $plan->keep = $plan->closed;
            return $plan;
        }
        // Taken back and still closed: until it opens, whoever comes to the course has to get in.
        $people = meeting_people::of($googlemeet);
        foreach ($people->people as $person) {
            $hash = self::hash($person->address);
            $plan->wanted[$hash] ??= (object)['address' => $person->address, 'userids' => [], 'staff' => false];
            $plan->wanted[$hash]->userids[] = (int)$person->userid;
            $plan->wanted[$hash]->staff = $plan->wanted[$hash]->staff || $person->staff;
        }
        $plan->unusable = (int)$people->unusable;
        $plan->reason = $people->reason !== '' ? $people->reason : null;
        $plan->keep = $plan->closed && !in_array($plan->reason, [null, meeting_people::REASON_EMPTY], true);
        if (group_fence::is_closed($googlemeet)) {
            // The people left with their group, the organiser among them. Nobody has to get in: the room stays closed.
            $plan->reason = $chosen ? null : self::REASON_OFF;
        } else if (creator::problem($googlemeet, creator::resolve($googlemeet)) !== '') {
            // Somebody who left the course sees nobody new; who leaves it still goes out of their calendar.
            $plan->reason = self::REASON_ORGANISER;
        } else if (self::ended((int)$googlemeet->id)) {
            $plan->reason = self::REASON_ENDED;
        } else {
            $plan->add = !$plan->keep;
        }
        $plan->reason ??= $chosen ? null : self::REASON_OFF;
        return $plan;
    }

    /**
     * Whether the last session of an activity is over, and nothing is planned.
     *
     * @param int $googlemeetid Activity id.
     * @return bool
     */
    private static function ended(int $googlemeetid): bool {
        global $DB;
        $last = (int)$DB->get_field_sql(
            'SELECT MAX(eventdate + duration) FROM {googlemeet_events} WHERE googlemeetid = :id',
            ['id' => $googlemeetid]
        );
        return $last > 0 && $last + self::AFTER_LAST_SESSION < time();
    }

    /**
     * Whether the event has to be read: somebody may have to go in, or out.
     *
     * @param stdClass $list List.
     * @param stdClass $plan {@see self::plan()}.
     * @return bool
     */
    private static function needs_google(stdClass $list, stdClass $plan): bool {
        global $DB;
        if ($plan->add) {
            return true;
        }
        foreach ($DB->get_records(self::GUESTS, ['listid' => $list->id]) as $row) {
            if ($row->status === self::ERASING) {
                return true;
            }
            $on = in_array($row->status, [self::SENDING, self::IN], true);
            if ($on && !$plan->keep && !in_array((int)$row->userid, $plan->wanted[$row->addresshash]->userids ?? [], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Read the event, change its guests, and read it again until it shows what the plan says.
     *
     * Google replaces the whole list of guests in a write, so each one is made from the read before it, sent with the
     * version of that read, and refused by Google when somebody changed the event meanwhile. Nothing is retried blindly:
     * after any ending the event is read again.
     *
     * @param object $service Calendar REST service as the organiser ({@see \mod_googlemeet\rest}).
     * @param stdClass $list List.
     * @param stdClass $plan {@see self::plan()}; its reason changes when the event is not the one expected.
     * @return void
     * @throws \Exception The answer of Google when it refuses the guests, or may take them later.
     */
    private static function write(object $service, stdClass $list, stdClass $plan): void {
        $params = ['calendarid' => calendar_sync::CALENDAR_ID, 'eventid' => calendar_sync::decode_event_id($list->eventid)];
        $size = self::limit();
        $taken = false;
        $blamed = [];
        $conflicts = 0;
        try {
            for ($round = 0; $round < self::ROUNDS && $conflicts < self::CONFLICTS; $round++) {
                $event = self::read($service, $params);
                if ($event === null && !$plan->gone) {
                    // Deleted in Google, where it can come back with its guests: the rows still tell which are the plugin's.
                    $plan->reason = self::REASON_EVENT;
                    $list->invited = $list->leftout = 0;
                    return;
                }
                if ($plan->add && self::room($event) !== $plan->code) {
                    // The event of another room: its guests would not open this one.
                    $plan->reason = self::REASON_EVENT;
                    $plan->add = false;
                    $plan->keep = $plan->closed;
                    $plan->wanted = [];
                }
                $change = self::compare($list, $plan, $event);
                $adding = array_slice($change->add, 0, $size, true);
                // Whether addresses refused alone are to blame, or any write of this event is refused, is asked once: with
                // enough of them, or when nobody else is left to add.
                $asking = $blamed && (!$adding || count($blamed) >= self::BLAMELESS);
                if (!$asking && !$change->remove && !$adding && !$change->hide) {
                    self::count($list, $plan, $change);
                    return;
                }
                $adding = $asking ? [] : $adding;
                $rowids = self::record($list, $adding);
                try {
                    $service->patch_if_unchanged(
                        'updateevent',
                        $params + calendar_sync::SILENT,
                        (string)($event->etag ?? ''),
                        json_encode(self::body($event, $change, $adding))
                    );
                    $taken = $taken || $adding || $asking;
                    $blamed = $taken ? [] : $blamed;
                    $size = min(self::limit(), $size * 2);
                } catch (\Exception $e) {
                    $code = self::refusal($e);
                    if ($code) {
                        // Google said no: nothing was written. Without an answer it may have been.
                        self::forget($rowids);
                    }
                    if (in_array($code, [404, 410, 412], true)) {
                        // Changed or gone since it was read: read it again, and blame nobody for what it was before.
                        $conflicts++;
                        self::forget($blamed);
                        $blamed = [];
                    } else if ($code !== 400 || !$adding) {
                        throw $e;
                    } else if (count($adding) > 1) {
                        // One address Google does not take refuses them all: find it by halves, and go on without it.
                        $size = intdiv(count($adding), 2);
                    } else {
                        $alone = self::record($list, $adding, self::UNUSABLE);
                        $blamed = $taken ? [] : [...$blamed, ...$alone];
                    }
                }
            }
            throw new \core\oauth2\rest_exception('503: the guest list needs more than one run');
        } catch (\Exception $e) {
            // Nothing showed that it was their addresses.
            self::forget($blamed);
            throw $e;
        }
    }

    /**
     * The status with which Google refused a request.
     *
     * @param \Exception $e What the request threw.
     * @return int 0 when Google did not answer, or failed: the request may have been carried out all the same.
     */
    private static function refusal(\Exception $e): int {
        // The text of a connection error may hold a port that reads like a status; such an error has a number of its own.
        $code = (int)$e->getCode() === 0 ? (int)helper::http_status($e) : 0;
        return $code >= 400 && $code < 500 && $code !== 408 ? $code : 0;
    }

    /**
     * Read the event.
     *
     * @param object $service Calendar REST service as the organiser.
     * @param array $params Calendar and event.
     * @return stdClass|null Null when it is gone.
     */
    private static function read(object $service, array $params): ?stdClass {
        try {
            $event = helper::request($service, 'getevent', $params);
        } catch (\Exception $e) {
            if (in_array(helper::http_status($e), [404, 410], true)) {
                return null;
            }
            throw $e;
        }
        if (!empty($event->attendeesOmitted)) {
            throw new \core\oauth2\rest_exception('503: Google left guests out of its answer');
        }
        return ($event->status ?? '') === 'cancelled' ? null : $event;
    }

    /**
     * The meeting code of the room of an event.
     *
     * @param stdClass $event Event.
     * @return string|null Null when the event has no room.
     */
    private static function room(stdClass $event): ?string {
        return client::extract_meeting_code((string)($event->hangoutLink ?? ''));
    }

    /**
     * Compare the event with the plan, and settle what the read tells of the rows.
     *
     * An address is the plugin's only when a row says so, and a row is made only for an address the read before the
     * write did not have. What a person took out of the event in Google goes back in: the list follows the course.
     *
     * @param stdClass $list List.
     * @param stdClass $plan {@see self::plan()}.
     * @param stdClass|null $event Event, null when it is gone.
     * @return stdClass 'remove' (hash => true), 'add' (hash => address and userids), 'hide' (bool: the guests can see each
     *     other), 'present' (hashes on the event) and 'chosen' (hashes of the plan that have a place).
     */
    private static function compare(stdClass $list, stdClass $plan, ?stdClass $event): stdClass {
        global $DB;
        $present = [];
        foreach ($event->attendees ?? [] as $attendee) {
            $present[self::hash((string)($attendee->email ?? ''))] = true;
        }
        $ours = [];
        $never = [];
        foreach ($DB->get_records(self::GUESTS, ['listid' => $list->id], 'id') as $row) {
            $hash = $row->addresshash;
            $here = isset($present[$hash]);
            if (in_array($row->status, [self::ERASING, self::ERASED, self::UNUSABLE], true)) {
                $never[$hash] = true;
                if ($row->status === self::ERASING && !$here) {
                    $DB->set_field(self::GUESTS, 'status', self::ERASED, ['id' => $row->id]);
                } else if ($row->status === self::ERASING) {
                    $ours[$hash][] = $row;
                }
            } else if (!$here) {
                // As it was read: an erasure meanwhile has another status, and stays.
                $DB->delete_records(self::GUESTS, ['id' => $row->id, 'status' => $row->status]);
            } else {
                if ($row->status === self::SENDING) {
                    $DB->set_field(self::GUESTS, 'status', self::IN, ['id' => $row->id, 'status' => self::SENDING]);
                }
                $ours[$hash][] = $row;
            }
        }

        $wanted = [];
        foreach (array_diff_key($plan->wanted, $never) as $hash => $person) {
            // Here and not in the plan, which was made before: somebody may have been erased since.
            $person = clone $person;
            $person->userids = array_filter($person->userids, static fn(int $id): bool => !isset($never[self::mark($id)]));
            if ($person->userids) {
                $wanted[$hash] = $person;
            }
        }
        $places = self::limit() - count(array_diff_key($present, $ours));
        $chosen = self::choose($wanted, $ours, $present, $plan->add, max(0, $places));
        $remove = [];
        foreach ($ours as $hash => $rows) {
            $erasing = isset($never[$hash]);
            if ($erasing || (!$plan->keep && !isset($chosen[$hash]))) {
                $remove[$hash] = true;
            } else if (isset($chosen[$hash])) {
                self::share($list, $hash, $rows, $chosen[$hash]->userids);
            }
        }
        $left = array_diff_key($ours, $remove);
        $add = array_diff_key($chosen, $present);
        $visible = ($event->guestsCanSeeOtherGuests ?? true) || ($event->guestsCanInviteOthers ?? true);
        return (object)['remove' => $remove, 'add' => $add, 'hide' => ($left || $add) && $visible, 'present' => $present,
            'chosen' => $chosen];
    }

    /**
     * Who of the plan gets a place: staff, then who is already in, then the others in their order.
     *
     * @param stdClass[] $wanted Hash => address, userids and staff.
     * @param array $ours Hash => rows, of the addresses the plugin put on the event.
     * @param array $present Hash => true, of every address on the event.
     * @param bool $add Whether anybody may be added.
     * @param int $places Places for the plugin's guests.
     * @return stdClass[] The part of $wanted that has one, in its order; who a person invited needs none.
     */
    private static function choose(array $wanted, array $ours, array $present, bool $add, int $places): array {
        $theirs = array_intersect_key(array_diff_key($wanted, $ours), $present);
        $others = array_diff_key($wanted, $theirs);
        if (!$add) {
            $others = array_intersect_key($others, $ours);
        }
        $staff = array_filter($others, static fn(stdClass $person): bool => $person->staff);
        $in = array_intersect_key($others, $ours);
        $chosen = array_slice($staff + $in + $others, 0, $places, true);
        return array_intersect_key($wanted, $theirs + $chosen);
    }

    /**
     * Keep a row for each person an address of the plugin's stands for.
     *
     * @param stdClass $list List.
     * @param string $hash Address.
     * @param stdClass[] $rows Its rows.
     * @param int[] $userids Who has the address now.
     * @return void
     */
    private static function share(stdClass $list, string $hash, array $rows, array $userids): void {
        global $DB;
        $known = [];
        foreach ($rows as $row) {
            if (in_array((int)$row->userid, $userids, true)) {
                $known[] = (int)$row->userid;
            } else {
                $DB->delete_records(self::GUESTS, ['id' => $row->id, 'status' => self::IN]);
            }
        }
        foreach (array_diff($userids, $known) as $userid) {
            $DB->insert_record(self::GUESTS, (object)['listid' => $list->id, 'userid' => $userid, 'addresshash' => $hash,
                'status' => self::IN, 'timecreated' => time()]);
        }
    }

    /**
     * Record the addresses about to be sent, or found unusable.
     *
     * @param stdClass $list List.
     * @param stdClass[] $people Hash => address and userids.
     * @param string $status Status of the rows.
     * @return int[] Ids of the rows.
     */
    private static function record(stdClass $list, array $people, string $status = self::SENDING): array {
        global $DB;
        $ids = [];
        foreach ($people as $hash => $person) {
            foreach ($person->userids as $userid) {
                $ids[] = (int)$DB->insert_record(self::GUESTS, (object)['listid' => $list->id, 'userid' => $userid,
                    'addresshash' => $hash, 'status' => $status, 'timecreated' => time()]);
            }
        }
        return $ids;
    }

    /**
     * Delete rows of addresses Google did not take.
     *
     * @param int[] $ids Row ids.
     * @return void
     */
    private static function forget(array $ids): void {
        global $DB;
        foreach ($ids as $id) {
            $DB->delete_records_select(self::GUESTS, 'id = :id AND status <> :erasing', ['id' => $id, 'erasing' => self::ERASING]);
        }
    }

    /**
     * What is sent: the guests as they were read, without the ones that go and with the ones that come.
     *
     * The two switches travel with every list: they are what keeps the students' addresses from each other. They are
     * never switched back on, since the guests a person invited may still be there.
     *
     * @param stdClass $event Event as it was read.
     * @param stdClass $change {@see self::compare()}.
     * @param stdClass[] $adding Hash => address and userids.
     * @return array
     */
    private static function body(stdClass $event, stdClass $change, array $adding): array {
        $guests = array_filter(
            $event->attendees ?? [],
            static fn($attendee): bool => !isset($change->remove[self::hash((string)($attendee->email ?? ''))])
        );
        foreach ($adding as $person) {
            $guests[] = ['email' => $person->address];
        }
        return ['attendees' => array_values($guests), 'guestsCanSeeOtherGuests' => false, 'guestsCanInviteOthers' => false];
    }

    /**
     * Note on the list how many people of the activity are on the event, and that no student is when none is.
     *
     * Moodle knew of students to invite, and Google took none of their addresses, or the guests of a person left no place.
     *
     * @param stdClass $list List.
     * @param stdClass $plan {@see self::plan()}.
     * @param stdClass $change {@see self::compare()}, of the last read.
     * @return void
     */
    private static function count(stdClass $list, stdClass $plan, stdClass $change): void {
        $in = array_intersect_key($plan->wanted, $change->present);
        $list->invited = count($in);
        $list->leftout = count($plan->wanted) - $list->invited + $plan->unusable;
        if (!array_filter($in, static fn(stdClass $person): bool => !$person->staff)) {
            $plan->reason ??= meeting_people::REASON_EMPTY;
        }
    }

    /**
     * End a sync: the state of the list, and its end when nobody needs it.
     *
     * @param stdClass $list List as it was read, with the counts of {@see self::count()}.
     * @param stdClass $plan {@see self::plan()}.
     * @param string $status '' when it was done, else why not ({@see organiser_client::run()}).
     * @param int $started When the sync began.
     * @return void
     */
    private static function close(stdClass $list, stdClass $plan, string $status, int $started): void {
        global $DB;
        foreach ($DB->get_records(self::GUESTS, ['listid' => $list->id, 'status' => self::UNUSABLE]) as $row) {
            if (!isset($plan->wanted[$row->addresshash])) {
                $DB->delete_records(self::GUESTS, ['id' => $row->id]);
            }
        }
        // The marks of an erasure wait for the activity to come back from a recycle bin, and not for ever.
        $needed = $DB->record_exists(self::GUESTS, ['listid' => $list->id] + ($plan->gone ? ['status' => self::ERASED] : []));
        // And while the room is closed the list is what comes back to it.
        $useless = $status === '' && !$plan->closed && $plan->reason === self::REASON_OFF && !$needed;
        if ($useless || ($plan->gone && (int)$list->timechanged < $started - self::GIVE_UP)) {
            self::drop($list, $status);
            return;
        }
        $refused = $status === organiser_client::REFUSED;
        $values = ['id' => $list->id, 'status' => $status === '' ? self::DONE : $status, 'attempts' => 0,
            'nextrun' => $status === '' ? 0 : self::unless_asked($list, $started + DAYSECS),
            'timesynced' => $status === '' ? $started : $list->timesynced];
        if ($status === '' || $refused) {
            $values += ['reason' => $refused ? self::REASON_REFUSED : $plan->reason];
        }
        if ($status === '') {
            $values += ['invited' => $list->invited, 'leftout' => $list->leftout];
        }
        $stands = self::locked($list->eventid, static function () use ($list, $values): bool {
            global $DB;
            // Another activity, or another room of this one, since it was read: what was found is not about it, and
            // whoever changed it asked for a sync of its own.
            $asread = ['id' => $list->id, 'googlemeetid' => $list->googlemeetid, 'url' => $list->url];
            return $DB->record_exists(self::LISTS, $asread) && $DB->update_record(self::LISTS, (object)$values);
        });
        if (!$stands) {
            return;
        }
        if ($status !== '' && $status !== $list->status) {
            self::log($list, get_string('meetingguests_log_' . $status, 'googlemeet', self::code($list)));
        }
    }

    /**
     * Forget a list, unless an activity took its event since the sync began.
     *
     * @param stdClass $list List as it was read.
     * @param string $status Why its guests are given up, '' when they are out.
     * @return void
     */
    private static function drop(stdClass $list, string $status): void {
        self::locked($list->eventid, static function () use ($list): void {
            global $DB;
            $asread = ['id' => $list->id, 'googlemeetid' => $list->googlemeetid, 'timechanged' => $list->timechanged];
            if ($DB->record_exists(self::LISTS, $asread)) {
                $DB->delete_records(self::GUESTS, ['listid' => $list->id]);
                $DB->delete_records(self::LISTS, ['id' => $list->id]);
            }
        });
        if ($status !== '') {
            self::log($list, get_string('meetingguests_log_givenup', 'googlemeet', self::code($list)));
        }
    }

    /**
     * Try a list again later, each time later.
     *
     * @param stdClass $list List.
     * @param \Throwable $e What Google answered.
     * @return void
     */
    private static function postpone(stdClass $list, \Throwable $e): void {
        global $DB;
        if (isset($list->eventid) && !$list->googlemeetid && (int)$list->timechanged < time() - self::GIVE_UP) {
            self::drop($list, organiser_client::FAILED);
            return;
        }
        $attempts = min(20, (int)$list->attempts + 1);
        $delay = min(6 * HOURSECS, 5 * MINSECS * 2 ** ($attempts - 1));
        $DB->update_record(self::LISTS, (object)['id' => $list->id, 'status' => self::WAITING, 'attempts' => $attempts,
            'nextrun' => self::unless_asked($list, time() + $delay)]);
        mtrace('mod_googlemeet guests: list #' . $list->id . ' waits ' . $delay . 's: '
            . sync_log::mask_emails(log_text::one_line($e->getMessage())));
    }

    /**
     * When a list is synced next, unless somebody asked for it since this sync began.
     *
     * @param stdClass $list List.
     * @param int $time Time.
     * @return int
     */
    private static function unless_asked(stdClass $list, int $time): int {
        global $DB;
        return (int)$DB->get_field(self::LISTS, 'nextrun', ['id' => $list->id]) === 0 ? 0 : $time;
    }

    /**
     * Do something with the list of an event that no other request may change meanwhile.
     *
     * @param string $eventid Event, as in googlemeet.eventid.
     * @param callable $callback fn(): mixed.
     * @return mixed What the callback returns.
     */
    private static function locked(string $eventid, callable $callback) {
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('guestevent_' . sha1($eventid), 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * How many guests an event takes.
     *
     * @return int
     */
    public static function limit(): int {
        $limit = (int)get_config('googlemeet', 'meetingguestlimit');
        return $limit > 0 ? $limit : self::LIMIT;
    }

    /**
     * What recognises an address without telling it.
     *
     * @param string $address E-mail address.
     * @return string
     */
    private static function hash(string $address): string {
        return hash_hmac('sha256', meeting_people::normalise($address), get_site_identifier());
    }

    /**
     * What recognises a person who was erased, whatever address they have.
     *
     * @param int $userid User id.
     * @return string
     */
    private static function mark(int $userid): string {
        return self::hash('user:' . $userid);
    }

    /**
     * The meeting code of the room of a list.
     *
     * @param stdClass $list List.
     * @return string
     */
    private static function code(stdClass $list): string {
        return (string)client::extract_meeting_code((string)$list->url);
    }

    /**
     * Write a failure to the sync log, which the status page of the site reads.
     *
     * @param stdClass $list List.
     * @param string $message What happened, without addresses.
     * @return void
     */
    private static function log(stdClass $list, string $message): void {
        $id = sync_log::start((int)$list->googlemeetid, sync_log::KIND_GUESTS, sync_log::STATUS_RUNNING);
        sync_log::finish($id, sync_log::STATUS_ERROR, null, $message);
    }
}
