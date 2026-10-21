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
 * Google REST double for the recording probe: answers by API name, and by file id for Drive metadata.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_probe_fake_service {
    /** @var array API name => response array, or for 'filemetadata' file id => response array. */
    private array $responses;

    /** @var array Captured calls. */
    public array $calls = [];

    /**
     * Constructor.
     *
     * @param array $responses API name => response; 'filemetadata' maps file ids to responses.
     */
    public function __construct(array $responses) {
        $this->responses = $responses;
    }

    /**
     * Fake core\oauth2\rest::call().
     *
     * @param string $api API name.
     * @param array $params Request params.
     * @param mixed $rawpost Raw body.
     * @return \stdClass
     * @throws \moodle_exception For a call the test did not plan, as Google would for an unknown id.
     */
    public function call($api, $params, $rawpost = false): \stdClass {
        $this->calls[] = ['api' => $api, 'params' => $params];
        $response = $api === 'filemetadata'
            ? ($this->responses['filemetadata'][$params['fileid']] ?? null)
            : ($this->responses[$api] ?? null);
        if ($response === null) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', "404: {$api} not found");
        }
        return json_decode(json_encode($response));
    }
}
