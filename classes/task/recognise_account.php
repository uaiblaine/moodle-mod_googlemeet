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

namespace mod_googlemeet\task;

use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\google_accounts;

/**
 * Look for a person in the classes already read, once the site knows a Google account of theirs.
 *
 * Custom data: userid and accountid (row of googlemeet_account). Run again it finds nothing left to do.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recognise_account extends \core\task\adhoc_task {
    /**
     * Queue the task, once for each account.
     *
     * @param int $userid The person.
     * @param int $accountid Row of googlemeet_account.
     * @return void
     */
    public static function queue(int $userid, int $accountid): void {
        $task = new self();
        $task->set_component('mod_googlemeet');
        $task->set_custom_data(['userid' => $userid, 'accountid' => $accountid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_recognise_account', 'mod_googlemeet');
    }

    /**
     * Execute.
     *
     * An account removed since is nobody's, and matches nothing. An activity whose attendance somebody is writing is left for
     * the next try; the others are done.
     *
     * @return void
     * @throws \moodle_exception attendance_busy when an activity is left.
     */
    public function execute() {
        global $DB;

        $data = $this->get_custom_data();
        $account = $DB->get_record(google_accounts::TABLE, ['id' => (int)$data->accountid, 'userid' => (int)$data->userid]);
        if (!$account) {
            return;
        }
        $googleid = google_accounts::as_meet_writes((string)$account->googleid);
        $busy = null;
        foreach (service::activities_without($googleid) as $googlemeet) {
            try {
                service::recognise($googlemeet, $googleid);
            } catch (\moodle_exception $e) {
                if ($e->errorcode !== 'attendance_busy') {
                    throw $e;
                }
                $busy = $e;
            }
        }
        if ($busy) {
            throw $busy;
        }
    }
}
