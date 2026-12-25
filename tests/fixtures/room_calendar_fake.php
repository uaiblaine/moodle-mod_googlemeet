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
 * The Google Calendar of one account: an event keeps its id for good, even deleted, and gets its room when asked.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class room_calendar_fake extends rest {
    /** @var \stdClass[] id => event, the deleted ones cancelled. */
    public array $events = [];

    /** @var string[] What was asked, in order. */
    public array $asked = [];

    /** @var \Exception[] API function => what its calls throw. */
    public array $throws = [];

    /** @var bool Whether the calls that throw are carried out first: only their answer is lost. */
    public bool $answerlost = false;

    /** @var int How many reads an event waits for its room. */
    public int $pendingreads = 0;

    /** @var callable|null fn(string $function): void, called while Google is thinking. */
    public $meanwhile = null;

    /**
     * Constructor; no REST client behind it.
     *
     * @param string $email Account whose calendar it is.
     */
    public function __construct(
        /** @var string Account whose calendar it is. */
        public string $email
    ) {
    }

    /**
     * Answer a call.
     *
     * @param string $functionname API function.
     * @param array $functionargs Arguments.
     * @param string|false $rawpost Body.
     * @param string|false $contenttype Unused.
     * @return \stdClass|null
     */
    public function call($functionname, $functionargs, $rawpost = false, $contenttype = false) {
        $this->asked[] = $functionname;
        if ($this->meanwhile !== null) {
            ($this->meanwhile)($functionname);
        }
        $error = $this->throws[$functionname] ?? null;
        if ($error && !$this->answerlost) {
            throw $error;
        }
        $answer = $this->carry_out($functionname, $functionargs, $rawpost ? json_decode($rawpost) : null);
        if ($error) {
            throw $error;
        }
        return $answer === null ? null : json_decode(json_encode($answer));
    }

    /**
     * Do what a call asks.
     *
     * @param string $function API function.
     * @param array $args Arguments.
     * @param \stdClass|null $body Body.
     * @return \stdClass|null
     */
    private function carry_out(string $function, array $args, ?\stdClass $body): ?\stdClass {
        if ($function === 'insertevent') {
            if (isset($this->events[$body->id])) {
                throw new \core\oauth2\rest_exception('409: The requested identifier already exists. (duplicate)');
            }
            $eid = rtrim(base64_encode("{$body->id} {$this->email}"), '=');
            return $this->events[$body->id] = (object)((array)$body + [
                'status' => 'confirmed',
                'htmlLink' => 'https://www.google.com/calendar/event?eid=' . $eid,
                'creator' => (object)['email' => $this->email],
            ]);
        }
        $event = $this->events[$args['eventid']] ?? null;
        if (!$event || ($event->status === 'cancelled' && $function !== 'getevent')) {
            throw new \core\oauth2\rest_exception('404: Not Found (notFound)');
        }
        if ($function === 'createconference') {
            $status = $this->pendingreads ? 'pending' : 'success';
            $event->conferenceData = (object)['createRequest' => (object)['status' => (object)['statusCode' => $status]]];
        } else if ($function === 'updateevent') {
            foreach ((array)$body as $field => $value) {
                $event->$field = $value;
            }
        } else if ($function === 'deleteevent') {
            $event->status = 'cancelled';
            return null;
        } else if (isset($event->conferenceData) && $this->pendingreads > 0) {
            $this->pendingreads--;
        }
        if (isset($event->conferenceData) && !$this->pendingreads) {
            $event->conferenceData->createRequest->status->statusCode = 'success';
            $code = substr(strtr(md5($event->id), '0123456789', 'ghijklmnop'), 0, 10);
            $event->hangoutLink = 'https://meet.google.com/' . preg_replace('/^(.{3})(.{4})/', '$1-$2-', $code);
        }
        return $event;
    }

    /**
     * The events that were not deleted.
     *
     * @return \stdClass[]
     */
    public function alive(): array {
        return array_values(array_filter($this->events, static fn(\stdClass $event): bool => $event->status !== 'cancelled'));
    }
}
