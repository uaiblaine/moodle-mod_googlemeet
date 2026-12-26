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

use core\oauth2\issuer;

/**
 * Asks Google which account a person uses, once, and keeps nothing of the answer.
 *
 * Core keeps the token of a login in the session under a name made of the service alone, and takes one it finds there for the
 * answer to a new question. The teacher's token for Drive and Calendar and the one of a login with Google have that name: here
 * they would say that the account of whoever used this browser before is the person's, and be lost afterwards. So the token of
 * this client lives in this object only. It is not revoked at Google, which would revoke the teacher's permissions too.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class google_account_client extends \core\oauth2\client {
    /** @var int Seconds each of the two requests may take: the person waits for them. */
    private const TIMEOUT = 20;

    /** @var int Largest answer accepted. */
    private const MAX_BYTES = 262144;

    /**
     * Constructor.
     *
     * @param issuer $issuer Service, Google's ({@see google_accounts::issuer()}).
     * @param \moodle_url $returnurl Page Google's answer comes back to.
     */
    public function __construct(issuer $issuer, \moodle_url $returnurl) {
        // No scope but those of the service's login, and no refresh token.
        parent::__construct($issuer, $returnurl, '');
        // The answer says who somebody is, and core's client does not check that it comes from Google.
        $this->setopt(['CURLOPT_FOLLOWLOCATION' => 0] + http::options(self::TIMEOUT, self::MAX_BYTES));
    }

    /**
     * What the service asks of every login, and that Google lets the person choose the account.
     *
     * Without it Google answers at once with the account the browser is signed in with.
     *
     * @return array
     */
    public function get_additional_login_parameters() {
        $params = parent::get_additional_login_parameters();
        $prompts = array_diff(explode(' ', (string)($params['prompt'] ?? '')), ['', 'none', 'select_account']);
        $params['prompt'] = implode(' ', ['select_account', ...$prompts]);
        return $params;
    }

    /**
     * The account Google's answer is about.
     *
     * @param string $code What Google sent back.
     * @return \stdClass|null sub and email ({@see google_accounts::from_claims()}), null when Google did not tell one.
     * @throws \moodle_exception When Google refuses the code; its text is not safe to show.
     */
    public function account(string $code): ?\stdClass {
        try {
            if (!$this->upgrade_token($code)) {
                return null;
            }
            $answer = $this->get_raw_userinfo();
            return is_object($answer) ? google_accounts::from_claims((array)$answer) : null;
        } finally {
            $this->log_out();
        }
    }

    /**
     * Keep the token in this object, never in the session.
     *
     * @param \stdClass|null $token Token, null to drop it.
     * @return void
     */
    protected function store_token($token) {
        $this->accesstoken = $token;
    }

    /**
     * No token from before answers.
     *
     * @return null
     */
    protected function get_stored_token() {
        return null;
    }
}
