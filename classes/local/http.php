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
 * Factory of the plugin's own outbound requests (Gemini, the Drive download page, the subtitle track).
 *
 * Core's \curl gives the site's proxy and blocked hosts, but by default it neither verifies the server's certificate
 * nor bounds the time or the size of an answer. Every client made here does, on every redirect as well, and
 * reaches https addresses only. Calendar, Drive and Meet API calls go through core's OAuth 2 client instead.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class http {
    /** @var int Seconds to connect. */
    public const CONNECT_TIMEOUT = 30;

    /** @var int Largest JSON answer read into memory (an 8192-token answer is some tens of kilobytes). */
    public const MAX_ANSWER_BYTES = 10485760;

    /** @var int[] cURL errors that say nothing about the request itself: another attempt may work. */
    private const TRANSIENT_ERRNOS = [
        CURLE_COULDNT_RESOLVE_PROXY,
        CURLE_COULDNT_RESOLVE_HOST,
        CURLE_COULDNT_CONNECT,
        CURLE_PARTIAL_FILE,
        CURLE_OPERATION_TIMEOUTED,
        CURLE_SSL_CONNECT_ERROR,
        CURLE_GOT_NOTHING,
        CURLE_SEND_ERROR,
        CURLE_RECV_ERROR,
    ];

    /** @var int[] HTTP statuses of a server that is busy or down. */
    private const TRANSIENT_STATUSES = [408, 429, 500, 502, 503, 504];

    /**
     * A client for one request.
     *
     * @param int $timeout Seconds the whole request may take.
     * @param int $maxbytes Largest answer accepted; a longer one is cut and reported as a cURL error.
     * @return \curl
     */
    public static function create(int $timeout, int $maxbytes = self::MAX_ANSWER_BYTES): \curl {
        global $CFG;
        // The \curl class is not autoloaded, and a task or CLI entry point may not have loaded it.
        require_once($CFG->libdir . '/filelib.php');

        $curl = new \curl(['securityhelper' => new https_only_helper()]);
        $curl->setopt(self::options($timeout, $maxbytes));
        return $curl;
    }

    /**
     * The options every request carries. A call adds its own, never one of these.
     *
     * @param int $timeout Seconds the whole request may take.
     * @param int $maxbytes Largest answer accepted.
     * @return array
     */
    public static function options(int $timeout, int $maxbytes = self::MAX_ANSWER_BYTES): array {
        return [
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_CONNECTTIMEOUT' => self::CONNECT_TIMEOUT,
            'CURLOPT_TIMEOUT' => $timeout,
            // Refuses a body whose announced length is above the limit; the callback stops one of unknown length.
            'CURLOPT_MAXFILESIZE_LARGE' => $maxbytes,
            'CURLOPT_NOPROGRESS' => false,
            'CURLOPT_PROGRESSFUNCTION' => static function ($handle, $total, $downloaded) use ($maxbytes): int {
                return $downloaded > $maxbytes ? 1 : 0;
            },
            // The limits count bytes on the wire, so ask for the body as it is, not compressed.
            'CURLOPT_ENCODING' => 'identity',
        ];
    }

    /**
     * Whether a failed request may work if it is simply made again later.
     *
     * @param int $errno cURL error number (0 = the transfer took place).
     * @param int $httpcode HTTP status (0 = none).
     * @return bool
     */
    public static function is_transient(int $errno, int $httpcode): bool {
        return $errno ? in_array($errno, self::TRANSIENT_ERRNOS, true) : in_array($httpcode, self::TRANSIENT_STATUSES, true);
    }

    /**
     * Whether the address (or a redirect of it) was refused before the transfer by the site's cURL security
     * settings or because it is not https. Core then sets no error number and no HTTP status, and keeps the
     * error text only when it refused the first address.
     *
     * @param \curl $curl Client after its request.
     * @return bool
     */
    public static function was_blocked(\curl $curl): bool {
        return !$curl->get_errno() && empty($curl->get_info()['http_code']);
    }
}
