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

namespace mod_googlemeet\local\participation;

use mod_googlemeet\local\attendance\presence;
use mod_googlemeet\local\recording_progress;

/**
 * What a student did in a class, in words: the title of a mark, the file and the page of the student say the same.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class class_text {
    /**
     * Both halves of a class.
     *
     * @param facts $facts Who did what.
     * @param int $userid User id.
     * @param \stdClass $class A class of {@see facts::classes()}.
     * @return string
     */
    public static function of(facts $facts, int $userid, \stdClass $class): string {
        $state = $facts->state($userid, $class);
        if ($state['state'] === facts::STATE_BEFORE) {
            return self::state_name(facts::STATE_BEFORE);
        }
        $live = $class->sessionid && $facts->has_live() ? self::live($facts, $userid, $class) : '';
        $recording = $class->recordings ? self::recording($state['recording']) : '';
        return implode(' · ', array_filter([$live, $recording], static fn(string $part): bool => $part !== ''));
    }

    /**
     * The live half: whether the student came, and for how long.
     *
     * @param facts $facts Who did what.
     * @param int $userid User id.
     * @param \stdClass $class A session of {@see facts::classes()}.
     * @return string
     */
    public static function live(facts $facts, int $userid, \stdClass $class): string {
        $presence = $facts->presence();
        return match ($facts->live($userid, $class)) {
            presence::PRESENT, presence::PART => get_string('participation_live_for', 'googlemeet', [
                'time' => cell::duration($presence->stay($userid, $class->sessionid)['seconds']),
                'length' => cell::duration($presence->length($class->sessionid, $class->duration)),
            ]),
            presence::ABSENT => get_string('attendance_kind_absent', 'googlemeet'),
            presence::BEFORE => self::state_name(facts::STATE_BEFORE),
            default => self::state_name(facts::STATE_UNREAD),
        };
    }

    /**
     * The recorded half: what the student watched, and their own mark.
     *
     * @param array $recording Result of {@see facts::watched()} or {@see facts::recording_state()}.
     * @return string
     */
    public static function recording(array $recording): string {
        $parts = match ($recording['state']) {
            facts::WATCHED => [get_string('participation_recording_watched', 'googlemeet')],
            facts::STARTED => [
                get_string('participation_recording_started', 'googlemeet'),
                recording_progress::left_label($recording['left']),
            ],
            default => [get_string('participation_recording_unseen', 'googlemeet')],
        };
        if ($recording['marked'] && $recording['state'] !== facts::WATCHED) {
            $parts[] = get_string('report_cell_marked', 'googlemeet');
        }
        return implode(' · ', $parts);
    }

    /**
     * The name of a mark.
     *
     * @param string $state One of facts::STATE_*.
     * @return string
     */
    public static function state_name(string $state): string {
        return match ($state) {
            facts::STATE_LIVE => get_string('participation_state_live', 'googlemeet'),
            facts::STATE_RECORDING => get_string('participation_state_recording', 'googlemeet'),
            facts::STATE_PART => get_string('participation_state_part', 'googlemeet'),
            facts::STATE_UNREAD => get_string('participation_state_unread', 'googlemeet'),
            facts::STATE_BEFORE => get_string('participation_state_before', 'googlemeet'),
            default => get_string('participation_state_none', 'googlemeet'),
        };
    }
}
