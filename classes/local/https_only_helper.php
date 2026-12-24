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

/**
 * The site's cURL security rules plus one of the plugin: https only.
 *
 * Core asks the helper about the first address and about every redirect, so a redirect to plain http is refused too.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class https_only_helper extends \core\files\curl_security_helper {
    /**
     * Whether a request to the address must not be made.
     *
     * @param string $urlstring Address.
     * @param int|null $notused Kept for core's signature.
     * @return bool
     */
    public function url_is_blocked($urlstring, $notused = null) {
        return stripos((string)$urlstring, 'https://') !== 0 || parent::url_is_blocked($urlstring, $notused);
    }
}
