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

use mod_googlemeet\local\recording_locator;
use mod_googlemeet\local\schedule;

/**
 * Which part of which Meet conference counts for a session.
 *
 * A conference is the class whose window holds its start, by the rule the recordings follow
 * ({@see recording_locator::assign_session()}), among the sessions planned in the room: those of the
 * same activity and those of other activities with the same meeting code. One conference that stays
 * open over the next class is cut at that class's start, so each minute counts for one of them only.
 *
 * Activities whose sessions overlap in time are one class held for all of them (two courses in one
 * meeting): they do not compete, and each reads the whole conference and matches its own students.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class conference_shares {
    /** @var int Longest Meet conference: how long before a class one still running in it can have started. */
    public const CONFERENCE_MAX = DAYSECS;

    /**
     * The sessions that compete for the conferences of a room with a session of $googlemeet, that one included.
     *
     * Left out: sessions cancelled for their day, activities being deleted, and the sessions of other
     * activities whose scheduled time overlaps the wanted one's, which are the same class.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param string $code Meeting code of the room.
     * @param int $eventid Wanted session, a session of $googlemeet.
     * @param int $start Its start.
     * @param int $end Its scheduled end.
     * @return array[] Oldest first, each: 'id', 'start', 'end', 'before' and 'after' (window margins in seconds).
     */
    public static function room_sessions(\stdClass $googlemeet, string $code, int $eventid, int $start, int $end): array {
        global $DB;

        // Three days each side hold every session whose window can reach a conference this session could count.
        $rows = $DB->get_records_sql(
            "SELECT ge.id, ge.googlemeetid, ge.eventdate, ge.duration, gm.url, gm.sessionwindowbefore,
                    gm.sessionwindowafter
               FROM {googlemeet_events} ge
               JOIN {googlemeet} gm ON gm.id = ge.googlemeetid
               JOIN {course_modules} cm ON cm.instance = gm.id AND cm.deletioninprogress = 0
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE ge.eventdate BETWEEN :earliest AND :latest
                    AND " . $DB->sql_like('gm.url', ':code', false) . "
           ORDER BY ge.eventdate, ge.id",
            ['modname' => 'googlemeet', 'earliest' => $start - 3 * DAYSECS, 'latest' => $start + 3 * DAYSECS,
                'code' => '%' . $DB->sql_like_escape($code) . '%']
        );
        $sessions = [];
        $cancelled = [];
        foreach ($rows as $row) {
            $gid = (int)$row->googlemeetid;
            if ((int)$row->id !== $eventid) {
                if (\mod_googlemeet\client::extract_meeting_code((string)$row->url) !== $code) {
                    continue;
                }
                $cancelled[$gid] ??= schedule::get_cancelled($gid);
                if (schedule::is_cancelled((int)$row->eventdate, $cancelled[$gid]) !== false) {
                    continue;
                }
                if ($gid !== (int)$googlemeet->id && self::same_time($row, $start, $end)) {
                    continue;
                }
            }
            [$before, $after] = recording_locator::windows($row);
            $sessions[] = [
                'id' => (int)$row->id,
                'start' => (int)$row->eventdate,
                'end' => (int)$row->eventdate + (int)$row->duration,
                'before' => $before,
                'after' => $after,
            ];
        }
        return $sessions;
    }

    /**
     * Whether the scheduled time of a session overlaps a span; two that only touch do not.
     *
     * @param \stdClass $session Session (eventdate, duration).
     * @param int $start Start of the span.
     * @param int $end End of the span.
     * @return bool
     */
    private static function same_time(\stdClass $session, int $start, int $end): bool {
        $other = (int)$session->eventdate;
        // A session without a duration still has its start instant to overlap.
        return $other < max($end, $start + 1) && max($other + (int)$session->duration, $other + 1) > $start;
    }

    /**
     * The parts of the conferences that count for one session.
     *
     * @param array[] $conferences Conferences as {@see source::list_conferences()} returns them.
     * @param array[] $sessions Sessions of the room as {@see self::room_sessions()} returns them.
     * @param int $eventid Wanted session.
     * @param int $now Current time, the end of a conference still running.
     * @return array[] Each: 'name' (conference), 'from' and 'to' (the session's part), 'end' (end of the
     *     conference) and 'open' (true when the part goes on because the conference has not ended).
     */
    public static function of(array $conferences, array $sessions, int $eventid, int $now): array {
        $shares = [];
        foreach ($conferences as $conference) {
            $start = (int)($conference['start'] ?? 0);
            $running = (int)($conference['end'] ?? 0) <= 0;
            $end = $running ? max($start, $now) : (int)$conference['end'];
            $chain = self::chain($sessions, $start, $end);
            foreach ($chain as $i => $session) {
                if ($session['id'] !== $eventid) {
                    continue;
                }
                $to = isset($chain[$i + 1]) ? $chain[$i + 1]['start'] : PHP_INT_MAX;
                $shares[] = [
                    'name' => (string)$conference['name'],
                    'from' => $i ? $session['start'] : $session['start'] - $session['before'],
                    'to' => $to,
                    'end' => $end,
                    'open' => $running && $to > $now,
                ];
            }
        }
        return $shares;
    }

    /**
     * The sessions a conference counts for, in order: the one its start belongs to, then each later
     * session it stays open for during at least half of its scheduled time.
     *
     * A class that runs a few minutes into the next one is not a conference of the next one; two
     * competing sessions planned for overlapping times never share a conference.
     *
     * @param array[] $sessions Sessions of the room, oldest first.
     * @param int $start Start of the conference.
     * @param int $end Its end.
     * @return array[] Sessions.
     */
    private static function chain(array $sessions, int $start, int $end): array {
        $owner = self::owner($sessions, $start);
        $chain = array_values(array_filter($sessions, static fn(array $s): bool => $s['id'] === $owner));
        foreach ($sessions as $session) {
            if ($session['start'] <= $start || ($chain && $session['start'] < end($chain)['end'])) {
                continue;
            }
            $covered = min($end, $session['end']) - $session['start'];
            if ($covered > 0 && 2 * $covered >= $session['end'] - $session['start']) {
                $chain[] = $session;
            }
        }
        return $chain;
    }

    /**
     * The session a conference that started at $time belongs to.
     *
     * Each activity has its own window margins, so they are applied here and the choice among the
     * sessions left is the recordings' rule, asked with margins no session of the room can exceed.
     *
     * @param array[] $sessions Sessions of the room.
     * @param int $time Start of the conference.
     * @return int Session id, 0 when none.
     */
    private static function owner(array $sessions, int $time): int {
        $open = array_filter($sessions, static function (array $session) use ($time): bool {
            return $time >= $session['start'] - $session['before'] && $time <= $session['end'] + $session['after'];
        });
        return recording_locator::assign_session(array_values($open), $time, WEEKSECS, WEEKSECS);
    }

    /**
     * The participants of a conference with only the time that falls in the session's part of it.
     *
     * A join without an end lasted until the conference ended. Somebody who was in the room only
     * outside the part is left out.
     *
     * @param array[] $participants Participants as {@see source::list_participants()} returns them.
     * @param array $share One entry of {@see self::of()}.
     * @return array[] Participants, same shape.
     */
    public static function clip(array $participants, array $share): array {
        $result = [];
        foreach ($participants as $participant) {
            $sessions = [];
            foreach ((array)($participant['sessions'] ?? []) as $span) {
                $start = (int)($span[0] ?? 0);
                if ($start <= 0) {
                    continue;
                }
                $end = (int)($span[1] ?? 0);
                if ($end < $start) {
                    $end = max($start, $share['end']);
                }
                if ($start >= $share['to'] || ($start < $share['from'] && $end <= $share['from'])) {
                    continue;
                }
                $sessions[] = [max($start, $share['from']), min($end, $share['to'])];
            }
            if ($sessions) {
                $result[] = ['sessions' => $sessions] + $participant;
            }
        }
        return $result;
    }
}
