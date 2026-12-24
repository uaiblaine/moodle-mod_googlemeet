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
 * A core curl that answers one planned status and body, so rest::call() runs whole.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rest_fake_curl extends \curl {
    /** @var int Planned HTTP status. */
    private int $status;

    /** @var string Planned body. */
    private string $body;

    /** @var string[] Addresses asked for. */
    public array $urls = [];

    /**
     * Constructor.
     *
     * @param int $status HTTP status.
     * @param string $body Body.
     */
    public function __construct(int $status, string $body) {
        parent::__construct();
        $this->status = $status;
        $this->body = $body;
    }

    /**
     * Answer without a connection.
     *
     * @param string $url Address, kept in $urls.
     * @param array|null $params Unused.
     * @param array $options Unused.
     * @return string The planned body.
     */
    public function get($url, $params = [], $options = []) {
        $this->urls[] = (string)$url;
        $this->errno = 0;
        $this->info = ['http_code' => $this->status];
        return $this->body;
    }

    /** @var string[] Headers of the last write. */
    public array $sent = [];

    /**
     * Answer a write without a connection, and forget the headers as core does.
     *
     * @param string $url Address, kept in $urls.
     * @param array|string $params Unused.
     * @param array $options Unused.
     * @return string The planned body.
     */
    public function patch($url, $params = '', $options = []) {
        $this->sent = $this->header ?: [];
        $body = $this->get($url);
        $this->resetHeader();
        return $body;
    }

    /**
     * What the OAuth client adds to core's curl.
     *
     * @param array $params Parameters of the address.
     * @return string
     */
    public function build_post_data(array $params): string {
        return http_build_query($params);
    }
}
