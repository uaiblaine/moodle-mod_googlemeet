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
 * Question service whose n-th draft fails, as a database error half way through a batch would.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_service_failing_double extends question_service {
    /** @var int Drafts asked so far. */
    private int $calls = 0;

    /** @var int The draft that fails. */
    private int $failat;

    /**
     * Constructor.
     *
     * @param int $failat The draft that fails (1 = the first).
     */
    public function __construct(int $failat) {
        $this->failat = $failat;
    }

    /**
     * Create the draft, or fail.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @param int $recordingid Recording id.
     * @param array $data Question data.
     * @return int Created question id.
     */
    public function create_draft_multichoice(
        \stdClass $googlemeet,
        \stdClass $cm,
        \context_module $context,
        int $recordingid,
        array $data
    ): int {
        if (++$this->calls === $this->failat) {
            throw new \coding_exception('The third draft fails');
        }
        return parent::create_draft_multichoice($googlemeet, $cm, $context, $recordingid, $data);
    }
}
