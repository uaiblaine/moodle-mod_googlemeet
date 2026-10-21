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

use stdClass;

/**
 * The recorded span of a recording beside its session's schedule (mod_googlemeet/local/recording_span).
 *
 * Shared by the recordings list (both views and the extras list) and the recording hub, so the
 * two pages show the same line and bar.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_span {
    /** @var int A recording ending later than this many seconds after the scheduled end is flagged. */
    public const RUNS_PAST_END_GRACE = MINSECS;

    /**
     * Sessions of the given recordings keyed by id, read in one query.
     *
     * @param stdClass[] $recordings Recordings with a sessionid field.
     * @return array Session id => ['start' => int, 'end' => int].
     */
    public static function sessions_for(array $recordings): array {
        global $DB;
        $ids = [];
        foreach ($recordings as $recording) {
            $sessionid = (int)($recording->sessionid ?? 0);
            if ($sessionid > 0 && (int)($recording->recordingstart ?? 0) > 0) {
                $ids[$sessionid] = $sessionid;
            }
        }
        if (!$ids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values($ids), SQL_PARAMS_NAMED, 'spansession');
        $sessions = [];
        foreach ($DB->get_records_select('googlemeet_events', "id {$insql}", $params, '', 'id, eventdate, duration') as $record) {
            $sessions[(int)$record->id] = [
                'start' => (int)$record->eventdate,
                'end' => (int)$record->eventdate + (int)$record->duration,
            ];
        }
        return $sessions;
    }

    /**
     * Template fields of the recorded span of one recording.
     *
     * The line ("Recorded 10:57–11:08 (11 min)") needs a measured span; the bar also needs the
     * session, and draws both spans on one axis from the earlier start to the later end.
     *
     * @param stdClass $recording Fields recordingstart, recordingend, sessionid.
     * @param array $sessions Sessions keyed by id ({@see self::sessions_for()}).
     * @return array hasrecordedspan, recordedspanlabel, runspastendlabel ('' when on time or no
     *     session), hasspanbar, spanscheduledstyle, spanrecordedstyle (left and width percentages).
     */
    public static function context(stdClass $recording, array $sessions): array {
        $start = (int)($recording->recordingstart ?? 0);
        $end = (int)($recording->recordingend ?? 0);
        $context = [
            'hasrecordedspan' => false,
            'recordedspanlabel' => '',
            'runspastendlabel' => '',
            'hasspanbar' => false,
            'spanscheduledstyle' => '',
            'spanrecordedstyle' => '',
        ];
        if ($start <= 0 || $end < $start) {
            return $context;
        }
        $timeformat = get_string('strftimehm', 'googlemeet');
        $context['hasrecordedspan'] = true;
        $context['recordedspanlabel'] = get_string('recordedspan', 'googlemeet', (object)[
            'start' => userdate($start, $timeformat),
            'end' => userdate($end, $timeformat),
            'duration' => self::duration_label($end - $start),
        ]);

        $session = $sessions[(int)($recording->sessionid ?? 0)] ?? null;
        if ($session === null) {
            return $context;
        }
        $late = $end - (int)$session['end'];
        if ($late > self::RUNS_PAST_END_GRACE) {
            $context['runspastendlabel'] = get_string('recordingrunspastend', 'googlemeet', (int)round($late / MINSECS));
        }
        $axisstart = min((int)$session['start'], $start);
        $axisend = max((int)$session['end'], $end);
        $axis = max(1, $axisend - $axisstart);
        $context['hasspanbar'] = true;
        $context['spanscheduledstyle'] = self::segment_style((int)$session['start'], (int)$session['end'], $axisstart, $axis);
        $context['spanrecordedstyle'] = self::segment_style($start, $end, $axisstart, $axis);
        return $context;
    }

    /**
     * Short duration of a recorded span: seconds under a minute, else whole minutes.
     *
     * @param int $seconds Length in seconds.
     * @return string
     */
    public static function duration_label(int $seconds): string {
        if ($seconds < MINSECS) {
            return format_time(max(0, $seconds));
        }
        return get_string('event_time_minutes', 'googlemeet', (int)round($seconds / MINSECS));
    }

    /**
     * Inline left and width of one segment of the bar, in percent of the axis.
     *
     * The decimal point is fixed ('%F'), whatever the locale, so the CSS stays valid.
     *
     * @param int $from Segment start.
     * @param int $to Segment end.
     * @param int $axisstart Axis start.
     * @param int $axis Axis length in seconds (> 0).
     * @return string
     */
    private static function segment_style(int $from, int $to, int $axisstart, int $axis): string {
        $left = max(0.0, min(100.0, ($from - $axisstart) * 100 / $axis));
        $width = max(0.0, min(100.0 - $left, ($to - $from) * 100 / $axis));
        return sprintf('left: %.2F%%; width: %.2F%%;', $left, $width);
    }
}
