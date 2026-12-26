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

use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\attendance\source;
use mod_googlemeet\local\creator;
use mod_googlemeet\local\organiser_exception;
use mod_googlemeet\local\sync_manager;

/**
 * Read real attendance of finished sessions from the Google Meet REST API.
 *
 * Does nothing unless the site setting googlemeet/attendanceenabled is on; only activities that
 * opted in (googlemeet.attendanceenabled) are processed. Calls run with the Google token of the
 * room organiser (creatoruserid, the owner of creatoremail), because the API only lists
 * conferences organised by the authenticated account.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fetch_attendance extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('fetch_attendance_task', 'mod_googlemeet');
    }

    /**
     * Execute.
     *
     * @return void
     */
    public function execute() {
        if (!scope::site_enabled()) {
            return;
        }
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_attendance')->get_lock('fetch_attendance', 0);
        if (!$lock) {
            mtrace('mod_googlemeet attendance: another run holds the lock; skipping.');
            return;
        }
        try {
            $this->run(time());
        } finally {
            $lock->release();
        }
    }

    /**
     * Queue and process due sessions.
     *
     * @param int $now Current time.
     * @return void
     */
    public function run(int $now): void {
        global $DB;

        $queued = service::queue_due_sessions($now);
        if ($queued) {
            mtrace("mod_googlemeet attendance: {$queued} session(s) queued.");
        }

        foreach (service::get_due($now) as $googlemeetid => $rows) {
            $googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid]);
            if (!$googlemeet) {
                continue;
            }
            $this->process_activity($googlemeet, $rows, $now);
        }
    }

    /**
     * Process the due sessions of one activity as its organiser.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass[] $rows Due sync rows.
     * @param int $now Current time.
     * @return void
     */
    protected function process_activity(\stdClass $googlemeet, array $rows, int $now): void {
        $organiser = $this->get_organiser($googlemeet);
        // As auto-sync does: nothing is asked of Google for an organiser who has no place in the course any more.
        $problem = creator::problem($googlemeet, $organiser);
        if ($problem !== '') {
            $message = (new organiser_exception($problem))->getMessage();
            foreach ($rows as $row) {
                $this->conclude($googlemeet, $row, service::STATUS_ERROR, $message, $now);
            }
            return;
        }

        $impersonation = \mod_googlemeet\local\impersonation::begin($organiser);
        try {
            $refusal = [service::STATUS_SCOPE, 'The organiser is not linked to Google.'];
            try {
                $source = $this->get_source($googlemeet);
            } catch (\Throwable $e) {
                $source = null;
                // Another account is the organiser's to replace, as a missing link is. Anything else (Google not
                // saying whose account it is) proves nothing about the account and is tried again.
                $wrongaccount = $e instanceof \moodle_exception && $e->errorcode === 'isnotcreatoremail';
                $refusal = [$wrongaccount ? service::STATUS_SCOPE : service::STATUS_ERROR, $e->getMessage()];
            }
            if (!$source) {
                foreach ($rows as $row) {
                    $this->conclude($googlemeet, $row, $refusal[0], $refusal[1], $now);
                }
                return;
            }
            foreach ($rows as $row) {
                try {
                    $status = service::process($googlemeet, $row, $source, $now);
                } catch (\moodle_exception $e) {
                    // The activity's lock stayed taken: nothing was stored, the session is still due.
                    mtrace("mod_googlemeet attendance: activity #{$googlemeet->id} session #{$row->eventid}: " .
                        \mod_googlemeet\local\log_text::one_line($e->getMessage()));
                    continue;
                }
                mtrace("mod_googlemeet attendance: activity #{$googlemeet->id} session #{$row->eventid}: {$status}.");
                if ($status === service::STATUS_SCOPE) {
                    scope::mark_missing((int)$organiser->id);
                }
            }
        } finally {
            \mod_googlemeet\local\impersonation::end($impersonation);
        }
    }

    /**
     * Record the outcome of a session that could not be asked for; a session whose activity stays locked is left due.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $row Due sync row.
     * @param string $status Status.
     * @param string $message Why.
     * @param int $now Current time.
     * @return void
     */
    private function conclude(\stdClass $googlemeet, \stdClass $row, string $status, string $message, int $now): void {
        try {
            service::conclude($googlemeet, $row, $status, $message, $now);
        } catch (\moodle_exception $e) {
            mtrace("mod_googlemeet attendance: activity #{$googlemeet->id} session #{$row->eventid}: " .
                \mod_googlemeet\local\log_text::one_line($e->getMessage()));
        }
    }

    /**
     * The Moodle user who organises the activity ({@see \mod_googlemeet\local\creator::resolve()}).
     *
     * @param \stdClass $googlemeet Activity record.
     * @return \stdClass|null
     */
    protected function get_organiser(\stdClass $googlemeet): ?\stdClass {
        return \mod_googlemeet\local\creator::resolve($googlemeet);
    }

    /**
     * Attendance source for the current (impersonated) user, null when not linked to Google.
     *
     * The linked account must be the organiser's, by the check of the manual sync: Meet lists the
     * meetings of the account asked, so another one would answer about somebody else's meetings or none.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return source|null
     * @throws \moodle_exception isnotcreatoremail for another account, sync_status_failed when Google does not name it.
     */
    protected function get_source(\stdClass $googlemeet): ?source {
        $client = $this->create_client();
        if (!$client->enabled || !$client->check_login()) {
            return null;
        }
        $email = (string)$client->get_email();
        if ($email === '') {
            throw new \moodle_exception('sync_status_failed', 'googlemeet');
        }
        sync_manager::require_creator_account($email, (string)($googlemeet->creatoremail ?? ''));
        return $client->get_attendance_source($client->get_account_id());
    }
    /**
     * Google client of the current (impersonated) user.
     *
     * @return \mod_googlemeet\client
     */
    protected function create_client(): \mod_googlemeet\client {
        return new \mod_googlemeet\client();
    }
}
