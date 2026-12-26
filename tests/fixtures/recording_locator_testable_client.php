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

use mod_googlemeet\local\attendance\meet_api_source;

/**
 * Client whose Google login, Drive service and Meet source are test doubles; the sync itself is real.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_locator_testable_client extends client {
    /** @var object Drive double answering call(). */
    public $fakeservice;

    /** @var meet_api_source Meet source double. */
    public $fakemeet;

    /** @var string The Google account the double is linked to ('' = Google did not say). */
    public string $email = 'organiser@example.com';

    /** @var bool Whether the double is logged in to Google. */
    public bool $loggedin = true;

    /** @var string|null What the last sync that redirects told the user; PHPUnit stops at the redirect. */
    public ?string $told = null;

    /**
     * A client without the OAuth constructor.
     *
     * @param object $service Drive double.
     * @param meet_api_source $meet Meet source double.
     * @return static
     */
    public static function make($service, meet_api_source $meet): static {
        $client = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
        $client->fakeservice = $service;
        $client->fakemeet = $meet;
        $client->enabled = true;
        return $client;
    }

    /**
     * The real message, kept.
     *
     * @param array $stats Counts and pending session ids.
     * @param int $totalfound Recordings found.
     * @return string
     */
    public function build_sync_message(array $stats, int $totalfound): string {
        return $this->told = parent::build_sync_message($stats, $totalfound);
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
     * The Drive double.
     *
     * @return object
     */
    protected function get_sync_service() {
        return $this->fakeservice;
    }

    /**
     * The Meet double; get_recording_locator() still decides whether to use it.
     *
     * @param string $account Google id of the account that reads.
     * @return meet_api_source
     */
    public function get_attendance_source(string $account = ''): meet_api_source {
        return $this->fakemeet;
    }
}
