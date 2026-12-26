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

namespace mod_googlemeet\local\attendance;

use mod_googlemeet\local\meeting_rules;

/**
 * Site switch for Meet attendance and Google OAuth scope management for the Meet REST API.
 *
 * The Meet REST API scope is requested while real attendance is on or the recording sync reads the
 * Meet meeting records ({@see self::requested()}). Turning either on does not upgrade the tokens
 * teachers already granted: Moodle keeps refreshing the old refresh token, so the teacher who
 * organises the meetings has to unlink and link the Google account again. We remember that relink
 * in a user preference and show a notice until it happens.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scope {
    /** @var string Read-only scope of the Google Meet REST API (conferenceRecords + participants). */
    public const MEET_SCOPE = 'https://www.googleapis.com/auth/meetings.space.readonly';

    /** @var string User preference: time the user linked Google with the Meet scope (0/absent = not yet). */
    public const PREF_GRANTED = 'mod_googlemeet_meetscope';

    /** @var string Scope that reads and changes the settings of the rooms of whoever grants it. */
    public const SETTINGS_SCOPE = 'https://www.googleapis.com/auth/meetings.space.settings';

    /** @var string User preference: time the user linked Google with the scope that changes rooms (0/absent = not yet). */
    public const PREF_SETTINGS = 'mod_googlemeet_settingsscope';

    /**
     * Whether real attendance is enabled for the site.
     *
     * @return bool
     */
    public static function site_enabled(): bool {
        return !empty(get_config('googlemeet', 'attendanceenabled'));
    }

    /**
     * Whether the Meet REST API scope is requested from Google.
     *
     * Attendance and the recording sync's Meet source both read the Meet REST API with the
     * organiser's token. {@see self::site_enabled()} keeps meaning "attendance is on": the attendance
     * pages and tasks read it, this decides the OAuth request and the grant record.
     *
     * @return bool
     */
    public static function requested(): bool {
        return self::site_enabled()
            || \mod_googlemeet\local\recording_locator::source_enabled(\mod_googlemeet\local\recording_locator::SOURCE_MEETAPI);
    }

    /**
     * Whether attendance is enabled for the site and the activity.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return bool
     */
    public static function activity_enabled(\stdClass $googlemeet): bool {
        return self::site_enabled() && !empty($googlemeet->attendanceenabled);
    }

    /**
     * Whether the user linked Google after the Meet scope started being requested.
     *
     * @param int $userid User id.
     * @return bool
     */
    public static function granted(int $userid): bool {
        return !empty(get_user_preferences(self::PREF_GRANTED, 0, $userid));
    }

    /**
     * Whether the user has a Google account linked: a stored refresh token, or a login of this session.
     *
     * Asks Google nothing, so it does not say that Google still accepts the link.
     *
     * @param int $userid User id (the session's login counts for the current user only).
     * @return bool
     */
    public static function has_link(int $userid): bool {
        global $DB, $SESSION, $USER;

        $issuerid = (int)get_config('googlemeet', 'issuerid');
        if ($issuerid <= 0) {
            return false;
        }
        return ((int)$USER->id === $userid && !empty($SESSION->{'oauth2-state-' . $issuerid}))
            || $DB->record_exists('oauth2_refresh_token', ['userid' => $userid, 'issuerid' => $issuerid]);
    }

    /**
     * Called from the OAuth callback after the user linked Google.
     *
     * Records the grant (when the Meet scope was requested, {@see self::requested()}), brings back the
     * sessions that could not be read without it in every activity the user organises, and removes
     * refresh tokens left from earlier links with other scopes: core looks the refresh token up by user and issuer only, so
     * a stale row could be picked instead of the new one.
     *
     * @param int $userid User id.
     * @return void
     */
    public static function after_login(int $userid): void {
        global $DB;

        $issuerid = (int)get_config('googlemeet', 'issuerid');
        if ($issuerid > 0) {
            // Core updates the row with the same scopehash in place, so the token just stored is the
            // most recently modified one, not necessarily the highest id.
            $rows = $DB->get_records_select(
                'oauth2_refresh_token',
                'userid = ? AND issuerid = ?',
                [$userid, $issuerid],
                'timemodified DESC, id DESC',
                'id'
            );
            if (count($rows) > 1) {
                $ids = array_map('intval', array_keys($rows));
                array_shift($ids);
                [$insql, $params] = $DB->get_in_or_equal($ids);
                $DB->delete_records_select('oauth2_refresh_token', "id $insql", $params);
            }
        }

        if (self::requested()) {
            set_user_preference(self::PREF_GRANTED, time(), $userid);
            self::retry_sessions($userid);
        }
        if (meeting_rules::permission_requested()) {
            set_user_preference(self::PREF_SETTINGS, time(), $userid);
            meeting_rules::retry_for($userid);
        }
    }

    /**
     * Whether the user linked Google after the scope that changes rooms started being requested.
     *
     * @param int $userid User id.
     * @return bool
     */
    public static function settings_granted(int $userid): bool {
        return !empty(get_user_preferences(self::PREF_SETTINGS, 0, $userid));
    }

    /**
     * Mark that Google rejected the scope that changes rooms for this user, who may have left it out when linking.
     *
     * @param int $userid User id.
     * @return void
     */
    public static function mark_settings_missing(int $userid): void {
        unset_user_preference(self::PREF_SETTINGS, $userid);
    }

    /**
     * Read again the sessions that failed for lack of permission in the activities the user organises.
     *
     * An activity whose attendance somebody is writing right now is left as it is: its organiser keeps
     * the notice, and a teacher can ask for each session again.
     *
     * @param int $userid User id.
     * @return void
     */
    private static function retry_sessions(int $userid): void {
        global $DB;

        $activities = $DB->get_records_sql(
            "SELECT gm.id, gm.creatoruserid, gm.creatoremail
               FROM {googlemeet} gm
              WHERE (gm.creatoruserid = :userid OR gm.creatoruserid = 0)
                    AND EXISTS (SELECT 1 FROM {googlemeet_attendance_sync} s WHERE s.googlemeetid = gm.id AND s.status = :scope)",
            ['userid' => $userid, 'scope' => service::STATUS_SCOPE]
        );
        foreach ($activities as $googlemeet) {
            if (!self::is_organiser($googlemeet, (object)['id' => $userid])) {
                continue;
            }
            try {
                service::retry_without_permission((int)$googlemeet->id, time());
            } catch (\moodle_exception $e) {
                debugging('mod_googlemeet: could not queue the attendance of activity #' . $googlemeet->id . ' again: '
                    . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }

    /**
     * Forget the user's Google link so the next login asks for every current scope.
     *
     * @param int $userid User id (must be the current user for the session token to be cleared).
     * @return void
     */
    public static function reset_link(int $userid): void {
        global $DB, $SESSION, $USER;

        $issuerid = (int)get_config('googlemeet', 'issuerid');
        if ($issuerid > 0) {
            $DB->delete_records('oauth2_refresh_token', ['userid' => $userid, 'issuerid' => $issuerid]);
            if ((int)$USER->id === $userid) {
                unset($SESSION->{'oauth2-state-' . $issuerid});
            }
        }
        \mod_googlemeet\client::purge_userinfo_cache();
        unset_user_preference(self::PREF_GRANTED, $userid);
        unset_user_preference(self::PREF_SETTINGS, $userid);
    }

    /**
     * Mark that Google rejected the Meet scope for this user (token without the scope).
     *
     * @param int $userid User id.
     * @return void
     */
    public static function mark_missing(int $userid): void {
        unset_user_preference(self::PREF_GRANTED, $userid);
    }

    /**
     * Whether $user is the organiser of the activity: the Moodle user recorded in creatoruserid.
     *
     * The profile e-mail is editable, so it only decides while no id is recorded, and then only for
     * the single active user who has the organiser e-mail ({@see \mod_googlemeet\local\creator::is_creator()}).
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $user User.
     * @return bool
     */
    public static function is_organiser(\stdClass $googlemeet, \stdClass $user): bool {
        return \mod_googlemeet\local\creator::is_creator($googlemeet, $user);
    }

    /**
     * Whether the "link your Google account again" notice applies to this user and activity.
     *
     * Only the organiser can fix it (the fetch and the recording sync run with the organiser's token),
     * so only the organiser gets the notice with the action; other teachers get
     * organiser_relink_pending(). It applies while attendance is on for the activity or the recording
     * sync reads Meet meeting records: a grant recorded before either was on lacks the Meet scope.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Module context.
     * @param \stdClass $user User.
     * @return bool
     */
    public static function needs_relink(\stdClass $googlemeet, \context_module $context, \stdClass $user): bool {
        global $DB;

        $forattendance = self::activity_enabled($googlemeet);
        $forrecordings = \mod_googlemeet\local\recording_locator::source_enabled(
            \mod_googlemeet\local\recording_locator::SOURCE_MEETAPI
        ) && \mod_googlemeet\local\creator::may_sync($googlemeet, $context, (int)$user->id);
        // The relink action lives on attendance.php, which requires viewreports.
        if (
            !($forattendance || $forrecordings) || !has_capability('mod/googlemeet:viewreports', $context, $user)
                || !self::is_organiser($googlemeet, $user)
        ) {
            return false;
        }
        if (!self::granted((int)$user->id)) {
            return true;
        }
        return $forattendance
            && $DB->record_exists('googlemeet_attendance_sync', ['googlemeetid' => $googlemeet->id, 'status' => 'scope']);
    }

    /**
     * Whether a non-organiser teacher should be told that the organiser must link Google again.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Module context.
     * @param \stdClass $user User.
     * @return bool
     */
    public static function organiser_relink_pending(\stdClass $googlemeet, \context_module $context, \stdClass $user): bool {
        global $DB;
        if (
            !self::activity_enabled($googlemeet) || !has_capability('mod/googlemeet:viewreports', $context, $user)
                || self::is_organiser($googlemeet, $user)
        ) {
            return false;
        }
        return $DB->record_exists('googlemeet_attendance_sync', ['googlemeetid' => $googlemeet->id, 'status' => 'scope']);
    }

    /**
     * The relink notice HTML, or '' when it does not apply, somebody with no linked account included: a login
     * is all they need, and the panels of the page ask for it.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Module context.
     * @return string
     */
    public static function relink_notice(\stdClass $googlemeet, \context_module $context): string {
        global $OUTPUT, $USER;

        if (!self::needs_relink($googlemeet, $context, $USER)) {
            if (self::organiser_relink_pending($googlemeet, $context, $USER)) {
                // Informative only: unlinking this teacher's own account would not help.
                return $OUTPUT->notification(get_string(
                    'attendance_relink_organiser',
                    'googlemeet',
                    s((string)$googlemeet->creatoremail)
                ), \core\output\notification::NOTIFY_INFO);
            }
            return '';
        }
        if (!self::has_link((int)$USER->id)) {
            // Nothing to unlink: the sync panel and attendance.php ask this person to log in.
            return '';
        }
        $url = new \moodle_url('/mod/googlemeet/attendance.php', ['id' => $context->instanceid, 'action' => 'relink',
            'sesskey' => sesskey()]);
        if (self::activity_enabled($googlemeet) && self::granted((int)$USER->id)) {
            // Google never refused this grant: the linked account is another one, or its link is gone.
            return $OUTPUT->notification(get_string('attendance_relink_account', 'googlemeet', (object)[
                'url' => $url->out(),
                'email' => s((string)$googlemeet->creatoremail),
            ]), \core\output\notification::NOTIFY_WARNING);
        }
        // Without attendance on this activity the grant is missing for the recording sync only: say so,
        // not "to read real attendance".
        $string = self::activity_enabled($googlemeet) ? 'attendance_relink_notice' : 'meetscope_relink_notice';
        return $OUTPUT->notification(
            get_string($string, 'googlemeet', $url->out()),
            \core\output\notification::NOTIFY_WARNING
        );
    }
}
