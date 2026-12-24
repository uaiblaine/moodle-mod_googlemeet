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
 * Calendar REST service double with one event that keeps what is written to it, as Google does: the list of guests is
 * replaced whole, and a write made from an old read is refused.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class meeting_calendar_fake extends rest {
    /** @var \stdClass|null The event, null when it was deleted. */
    public ?\stdClass $event;

    /** @var int Version of the event. */
    public int $version = 1;

    /** @var string[] What was asked, in order. Shared with the room double of the test through {@see self::$journal}. */
    public array $log = [];

    /** @var callable|null fn(string $entry): void, told of every call before it is answered. */
    public $journal = null;

    /** @var string[] Messages of Google errors the next writes throw, '' for a write that is taken. */
    public array $errors = [];

    /** @var string Message of the Google error of every read, '' for none. */
    public string $readerror = '';

    /** @var int How many of the next writes are taken and have their answer lost. */
    public int $lost = 0;

    /** @var string[] Addresses Google does not take. */
    public array $unusable = [];

    /** @var int The most new guests in one write, 0 for any number. */
    public int $most = 0;

    /**
     * Constructor; no REST client behind it.
     *
     * @param string $code Meeting code of the room of the event.
     */
    public function __construct(string $code) {
        $this->event = (object)['id' => 'event', 'status' => 'confirmed', 'summary' => 'Room',
            'hangoutLink' => 'https://meet.google.com/' . $code];
    }

    /**
     * Note a call.
     *
     * @param string $entry What was asked.
     * @return void
     */
    private function note(string $entry): void {
        $this->log[] = $entry;
        if ($this->journal !== null) {
            ($this->journal)($entry);
        }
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
        if ($functionname !== 'getevent') {
            throw new \coding_exception('Not expected: ' . $functionname);
        }
        $this->note('read event');
        if ($this->readerror !== '') {
            throw new \core\oauth2\rest_exception($this->readerror);
        }
        if ($this->event === null) {
            throw new \core\oauth2\rest_exception('404: Not Found (notFound)');
        }
        return json_decode(json_encode(['etag' => '"' . $this->version . '"'] + (array)$this->event));
    }

    /**
     * Change the event.
     *
     * @param string $functionname API function.
     * @param array $functionargs Arguments.
     * @param string $etag Version it was read with.
     * @param string $rawpost Body.
     * @return \stdClass
     */
    public function patch_if_unchanged(string $functionname, array $functionargs, string $etag, string $rawpost) {
        $body = json_decode($rawpost);
        if ($functionname !== 'updateevent' || ($functionargs['sendUpdates'] ?? '') !== 'none') {
            throw new \coding_exception('A change that Google would tell the guests about.');
        }
        $before = self::addresses($this->event);
        $after = self::addresses($body);
        $new = array_diff($after, $before);
        $this->note('write +' . count($new) . ' -' . count(array_diff($before, $after)));
        $error = array_shift($this->errors) ?? '';
        if ($this->event === null) {
            $error = '404: Not Found (notFound)';
        } else if ($error === '' && $etag !== '"' . $this->version . '"') {
            $error = '412: Precondition Failed (conditionNotMet)';
        } else if ($error === '' && (array_intersect($new, $this->unusable) || ($this->most && count($new) > $this->most))) {
            $error = '400: Invalid attendee email. (invalid)';
        }
        if ($error !== '') {
            throw new \core\oauth2\rest_exception($error);
        }
        foreach ((array)$body as $field => $value) {
            $this->event->$field = $value;
        }
        $this->version++;
        if ($this->lost > 0) {
            $this->lost--;
            throw new \core\oauth2\rest_exception('503: Backend Error (backendError)');
        }
        return $this->event;
    }

    /**
     * What a person does to the guests in Google Calendar.
     *
     * @param array $add Guests to add, as Google keeps them.
     * @param string[] $remove Addresses to take out.
     * @return void
     */
    public function by_hand(array $add, array $remove = []): void {
        $kept = array_filter($this->event->attendees ?? [], static fn($guest): bool => !in_array($guest->email, $remove, true));
        $this->event->attendees = [...array_values($kept), ...array_map(static fn(array $guest) => (object)$guest, $add)];
        $this->version++;
    }

    /**
     * The addresses on the event, sorted.
     *
     * @return string[]
     */
    public function guests(): array {
        $addresses = self::addresses($this->event);
        sort($addresses);
        return $addresses;
    }

    /**
     * The writes that were asked for.
     *
     * @return string[]
     */
    public function writes(): array {
        return array_values(array_filter($this->log, static fn(string $entry): bool => str_starts_with($entry, 'write')));
    }

    /**
     * The addresses of an event or a body.
     *
     * @param \stdClass|null $event Event.
     * @return string[]
     */
    private static function addresses(?\stdClass $event): array {
        return array_map(static fn($guest): string => $guest->email, array_values((array)($event->attendees ?? [])));
    }
}
