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

namespace mod_googlemeet;

/**
 * Logged-in client whose sync is a callback of the test (writes rows, returns stats).
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_autosync_fake_client extends client {
    /** @var callable fn(\stdClass $googlemeet): array stats, run by syncrecordings(). */
    public $sync;

    /** @var string The Google account the double is linked to ('' = Google did not say). */
    public string $email = 'organiser@example.com';

    /** @var bool Whether the double is logged in to Google. */
    public bool $loggedin = true;

    /**
     * A client without the OAuth constructor.
     *
     * @param callable $sync The sync the test plans.
     * @return self
     */
    public static function make(callable $sync): self {
        $client = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $client->enabled = true;
        $client->sync = $sync;
        return $client;
    }

    /**
     * The planned login state.
     *
     * @return bool
     */
    public function check_login() {
        return $this->loggedin;
    }

    /**
     * The planned Google account.
     *
     * @return string
     */
    public function get_email() {
        return $this->email;
    }

    /**
     * Run the planned sync, after the check of the account the real one starts with.
     *
     * @param object $googlemeet Activity record.
     * @param bool $noredirect Unused (always true from the task).
     * @param bool $deferenrichment Unused.
     * @return array Stats.
     */
    public function syncrecordings($googlemeet, $noredirect = false, bool $deferenrichment = false) {
        $this->require_organiser($googlemeet);
        return ($this->sync)($googlemeet);
    }
}
