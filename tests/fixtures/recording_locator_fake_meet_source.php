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

/**
 * Meet REST API source double for the recording locator: artifacts per conference, optional scope error.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_locator_fake_meet_source extends meet_api_source {
    /** @var array Conferences returned by list_conferences(). */
    private array $conferences;

    /** @var array Conference name => kind => artifacts. */
    private array $artifacts;

    /** @var string Message of a scope_exception list_conferences() throws instead ('' = none). */
    private string $scopeerror;

    /** @var array Arguments of list_conferences() calls. */
    public array $conferencecalls = [];

    /** @var array Conference names whose artifacts were listed, one entry per call. */
    public array $artifactcalls = [];

    /**
     * Constructor; no REST client behind it.
     *
     * @param array $conferences Conferences as list_conferences() returns them.
     * @param array $artifacts Conference name => kind => artifacts as list_artifacts() returns them.
     * @param string $scopeerror Message of a scope_exception thrown by list_conferences(), '' for none.
     */
    public function __construct(array $conferences, array $artifacts, string $scopeerror = '') {
        $this->conferences = $conferences;
        $this->artifacts = $artifacts;
        $this->scopeerror = $scopeerror;
    }

    /**
     * Planned conferences, or the planned scope error.
     *
     * @param string $meetingcode Meeting code.
     * @param int $from Earliest start.
     * @param int $to Latest start.
     * @return array
     * @throws scope_exception When a scope error is planned.
     */
    public function list_conferences(string $meetingcode, int $from, int $to): array {
        $this->conferencecalls[] = [$meetingcode, $from, $to];
        if ($this->scopeerror !== '') {
            throw new scope_exception($this->scopeerror);
        }
        return $this->conferences;
    }

    /**
     * Planned artifacts of one conference.
     *
     * @param string $conference Conference name.
     * @param string $kind Artifact kind.
     * @return array
     */
    public function list_artifacts(string $conference, string $kind): array {
        $this->artifactcalls[] = $conference;
        return $this->artifacts[$conference][$kind] ?? [];
    }
}
