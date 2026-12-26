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

namespace mod_googlemeet\output;

use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\google_account_access;
use mod_googlemeet\local\google_accounts;

/**
 * What the current user reads under the join button about the Google account the attendance knows them by.
 *
 * It informs and never stands between a person and the class.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class google_account_line {
    /**
     * The line of an activity.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param int $cmid Its course module.
     * @param string $invited Address the person was invited to the room with, '' when none.
     * @return array|null text, linktext and url, all plain; null when there is nothing to say: no attendance, a guest, the
     *     session of somebody else, or the organiser, who is told by the account that reads the meeting.
     */
    public static function context(\stdClass $googlemeet, int $cmid, string $invited = ''): ?array {
        global $USER;
        if (
            !scope::activity_enabled($googlemeet) || !google_account_access::in_own_session()
                || creator::is_creator($googlemeet, $USER) || !google_accounts::available()
        ) {
            return null;
        }
        $accounts = google_accounts::of_user((int)$USER->id);
        $used = array_filter(
            $accounts,
            static fn(\stdClass $account): bool => $account->state === google_accounts::STATE_USED
        );
        $addresses = array_unique(array_filter(array_column($used, 'address')));
        // The room asks for one account and the attendance knows another: the person needs both.
        $another = $invited !== '' && $addresses && !in_array($invited, $addresses, true);
        $text = match (true) {
            !$accounts => get_string('googleaccount_line_unknown', 'googlemeet'),
            !$used => get_string('googleaccount_line_unused', 'googlemeet'),
            $another => get_string('googleaccount_line_another', 'googlemeet', (object)[
                'known' => implode(', ', $addresses),
                'invited' => $invited,
            ]),
            !$addresses => get_string('googleaccount_line_login', 'googlemeet'),
            default => get_string('googleaccount_line_known', 'googlemeet', implode(', ', $addresses)),
        };
        return [
            'text' => $text,
            'linktext' => get_string($accounts && !$another ? 'googleaccount_manage' : 'googleaccount_connect', 'googlemeet'),
            'url' => google_account_access::page_url($cmid)->out(false),
        ];
    }
}
