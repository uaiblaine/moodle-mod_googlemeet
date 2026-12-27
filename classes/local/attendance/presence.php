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
 * The one answer to "was this person present in this class?", for every class of an activity in one read.
 *
 * Only a class whose attendance was read says that somebody missed it, and never of somebody who enrolled after it.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class presence {
    /** @var string Was in the class for half of it or more. */
    public const PRESENT = 'present';
    /** @var string Was in the class for less than half of it. */
    public const PART = 'part';
    /** @var string Was not in it. */
    public const ABSENT = 'absent';
    /** @var string The attendance of the class was not read: nobody knows. */
    public const UNREAD = 'unread';
    /** @var string Was not in it, and enrolled only after it. */
    public const BEFORE = 'before';

    /** @var int[] Classes whose attendance was read, session id => start. */
    private array $read = [];

    /** @var array[] User id => session id => ['joined', 'left', 'seconds']. */
    private array $stays = [];

    /** @var int[] Session id => the longest time somebody was in it, in seconds. */
    private array $longest = [];

    /** @var int[] Session id => participants nobody was matched to. */
    private array $unmatched = [];

    /**
     * Read the attendance of an activity.
     *
     * Two accounts of one person in a class are one stay: from the first join to the last leave, with the time of both.
     *
     * @param int $googlemeetid Activity id.
     * @param int $now Classes starting after this are left out.
     * @return self
     */
    public static function of_activity(int $googlemeetid, int $now): self {
        global $DB;

        $presence = new self();
        $presence->read = self::read_sessions($googlemeetid, $now);
        if (!$presence->read) {
            return $presence;
        }
        $rows = $DB->get_recordset_select(
            'googlemeet_attendance',
            'googlemeetid = :googlemeetid AND matchedby <> :erased',
            ['googlemeetid' => $googlemeetid, 'erased' => service::MATCH_ERASED],
            '',
            'id, eventid, userid, timejoined, timeleft, durationseconds'
        );
        foreach ($rows as $row) {
            $sessionid = (int)$row->eventid;
            $userid = (int)$row->userid;
            $seconds = (int)$row->durationseconds;
            if (!isset($presence->read[$sessionid])) {
                continue;
            }
            if (!$userid) {
                $presence->unmatched[$sessionid] = ($presence->unmatched[$sessionid] ?? 0) + 1;
            } else {
                $stay = $presence->stays[$userid][$sessionid] ?? ['joined' => PHP_INT_MAX, 'left' => 0, 'seconds' => 0];
                $seconds += $stay['seconds'];
                $presence->stays[$userid][$sessionid] = [
                    'joined' => min($stay['joined'], (int)$row->timejoined),
                    'left' => max($stay['left'], (int)$row->timeleft),
                    'seconds' => $seconds,
                ];
            }
            $presence->longest[$sessionid] = max($presence->longest[$sessionid] ?? 0, $seconds);
        }
        $rows->close();
        return $presence;
    }

    /**
     * The classes whose attendance was read from Google and is still stored.
     *
     * One emptied by a course reset or an erasure is not; one whose last new read failed still is.
     *
     * @param int $googlemeetid Activity id.
     * @param int $now Classes starting after this are left out.
     * @return int[] Session id => start.
     */
    public static function read_sessions(int $googlemeetid, int $now): array {
        global $DB;

        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT ge.id, ge.eventdate
               FROM {googlemeet_events} ge
               JOIN {googlemeet_attendance_sync} s ON s.eventid = ge.id
              WHERE ge.googlemeetid = :googlemeetid AND ge.eventdate <= :now
                    AND EXISTS (SELECT 1 FROM {googlemeet_attendance} a WHERE a.eventid = ge.id AND a.matchedby <> :erased)",
            ['googlemeetid' => $googlemeetid, 'erased' => service::MATCH_ERASED, 'now' => $now]
        ));
    }

    /**
     * Whether the attendance of any class was read.
     *
     * @return bool
     */
    public function any(): bool {
        return (bool)$this->read;
    }

    /**
     * Whether the attendance of a class was read.
     *
     * @param int $sessionid Session id, 0 for a recording of no session.
     * @return bool
     */
    public function is_read(int $sessionid): bool {
        return isset($this->read[$sessionid]);
    }

    /**
     * How many participants of a class nobody was matched to.
     *
     * @param int $sessionid Session id.
     * @return int
     */
    public function unmatched(int $sessionid): int {
        return $this->unmatched[$sessionid] ?? 0;
    }

    /**
     * How long a class was, in seconds: what was scheduled, or the longest anybody stayed in one that ended before.
     *
     * @param int $sessionid Session id.
     * @param int $scheduled Scheduled length, in seconds.
     * @return int
     */
    public function length(int $sessionid, int $scheduled): int {
        $longest = $this->longest[$sessionid] ?? 0;
        return $scheduled > 0 && $longest > 0 ? min($scheduled, $longest) : max($scheduled, $longest);
    }

    /**
     * The time somebody was in a class.
     *
     * @param int $userid User id.
     * @param int $sessionid Session id.
     * @return int[]|null ['joined', 'left', 'seconds'], or null when they were not in it as far as is known.
     */
    public function stay(int $userid, int $sessionid): ?array {
        return $this->stays[$userid][$sessionid] ?? null;
    }

    /**
     * The first class somebody was in.
     *
     * @param int $userid User id.
     * @return int Its start, 0 when they were in none.
     */
    public function first(int $userid): int {
        $starts = array_intersect_key($this->read, $this->stays[$userid] ?? []);
        return $starts ? min($starts) : 0;
    }

    /**
     * Whether somebody was present in a class.
     *
     * @param int $userid User id.
     * @param int $sessionid Session id.
     * @param int $start Start of the class.
     * @param int $scheduled Scheduled length, in seconds.
     * @param int $since When the person enrolled, 0 when that is not known.
     * @return string PRESENT, PART, ABSENT, UNREAD or BEFORE.
     */
    public function state(int $userid, int $sessionid, int $start, int $scheduled, int $since): string {
        if (!$this->is_read($sessionid)) {
            return self::UNREAD;
        }
        $stay = $this->stay($userid, $sessionid);
        return match (true) {
            $stay && 2 * $stay['seconds'] >= $this->length($sessionid, $scheduled) => self::PRESENT,
            $stay !== null => self::PART,
            $start + $scheduled <= $since => self::BEFORE,
            default => self::ABSENT,
        };
    }
}
