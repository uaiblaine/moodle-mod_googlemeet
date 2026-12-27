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
use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\class_recordings;
use mod_googlemeet\local\recording_format;
use mod_googlemeet\local\recording_progress;
use mod_googlemeet\local\recordings;
use mod_googlemeet\local\report_builder;
use stdClass;

/**
 * What each student did in an activity, live and in the recordings, for the current user.
 *
 * Every table, figure, count and file of the participation page is made of these facts, so the people the viewer may not
 * see are left out once: {@see self::students()}. Each fact is read once for the whole activity, when it is first asked.
 *
 * A class is a past session with its recordings, or a recording of no session.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class facts {
    /** @var int Days without activity after which a student is told apart. */
    public const INACTIVE_DAYS = 14;

    /** @var int How many of the last classes read a student has to miss to be told apart. */
    public const MISSED_CLASSES = 3;

    /** @var string[] Which classes are counted: all, the last ten, the last four weeks, this month. */
    public const PERIODS = ['', 'last10', 'weeks4', 'month'];

    /** @var string Watched as much of the recordings of a class as counts. */
    public const WATCHED = 'watched';
    /** @var string Started them. */
    public const STARTED = 'started';
    /** @var string Did not open them. */
    public const UNSEEN = 'unseen';
    /** @var string The class has no recording students can see. */
    public const NOTHING = 'nothing';

    /** @var string In the class live. */
    public const STATE_LIVE = 'live';
    /** @var string Watched the recording. */
    public const STATE_RECORDING = 'recording';
    /** @var string In the class for less than half of it, or started the recording. */
    public const STATE_PART = 'part';
    /** @var string Neither. */
    public const STATE_NONE = 'none';
    /** @var string The attendance was not read and the recording was not watched. */
    public const STATE_UNREAD = 'unread';
    /** @var string The class was before the enrolment. */
    public const STATE_BEFORE = 'before';

    /** @var stdClass Activity record. */
    public readonly stdClass $googlemeet;

    /** @var stdClass Course-module record. */
    public readonly stdClass $cm;

    /** @var \context_module Context of the activity. */
    public readonly \context_module $context;

    /** @var int Reference time. */
    public readonly int $now;

    /** @var report_builder Who is a student for this viewer. */
    private readonly report_builder $people;

    /** @var array What was read so far, by name. */
    private array $read = [];

    /**
     * Constructor.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Context of the activity.
     * @param int|null $now Reference time, null for the current one.
     */
    public function __construct(stdClass $googlemeet, stdClass $cm, \context_module $context, ?int $now = null) {
        $this->googlemeet = $googlemeet;
        $this->cm = $cm;
        $this->context = $context;
        $this->now = $now ?? \core\di::get(\core\clock::class)->time();
        $this->people = new report_builder($googlemeet, $cm, $context);
    }

    /**
     * The students the viewer may see: {@see report_builder::get_students()} without whoever runs the class.
     *
     * @return stdClass[] User id => user, with the name and the identity fields the viewer may see.
     */
    public function students(): array {
        return $this->read['students'] ??= array_diff_key($this->people->get_students(), report::staff($this->googlemeet));
    }

    /**
     * The students of one of the groups the viewer may choose, or all of them.
     *
     * @param int $groupid Group id, 0 for all.
     * @return stdClass[] As {@see self::students()}; nobody for a group that cannot be chosen.
     */
    public function students_of(int $groupid): array {
        if (!$groupid) {
            return $this->students();
        }
        return array_filter($this->students(), fn(stdClass $user): bool => isset($this->groups_of((int)$user->id)[$groupid]));
    }

    /**
     * Identity fields of the students the viewer may see.
     *
     * @return string[]
     */
    public function identity_fields(): array {
        return $this->read['identity'] ??= $this->people->get_identity_fields();
    }

    /**
     * The groups the viewer may choose: the ones of {@see report_builder::get_allowed_groups()} with a student in them.
     *
     * @return string[] Group id => name, plain text.
     */
    public function groups(): array {
        return array_intersect_key($this->allowed_groups(), array_replace([], ...array_values($this->memberships())));
    }

    /**
     * The groups of a student, among the ones the viewer may see the members of.
     *
     * @param int $userid User id.
     * @return string[] Group id => name, plain text.
     */
    public function groups_of(int $userid): array {
        return $this->memberships()[$userid] ?? [];
    }

    /**
     * Whether attendance was read in this activity, and the site shows it.
     *
     * Without it nothing on the page speaks of the live classes: a column of blanks would say that nobody came.
     *
     * @return bool
     */
    public function has_live(): bool {
        return $this->presence()->any();
    }

    /**
     * The attendance of every class.
     *
     * @return presence
     */
    public function presence(): presence {
        // Nothing is read for a site that turned the attendance off: a time before the first class has none.
        return $this->read['presence'] ??= presence::of_activity(
            (int)$this->googlemeet->id,
            scope::site_enabled() ? $this->now : 0
        );
    }

    /**
     * Every class so far, newest first.
     *
     * @return stdClass[] Key => class: key, sessionid (0 for a recording of no session), time, duration (scheduled seconds),
     *     status (of the reading of its attendance, null when never asked), recordings and hidden (class recordings students
     *     can see, and the ones hidden from them, by id).
     */
    public function classes(): array {
        if (isset($this->read['classes'])) {
            return $this->read['classes'];
        }
        $classes = [];
        foreach (service::get_sessions((int)$this->googlemeet->id, $this->now) as $session) {
            $classes['s' . $session->id] = (object)[
                'key' => 's' . $session->id,
                'sessionid' => (int)$session->id,
                'time' => (int)$session->eventdate,
                'duration' => (int)$session->duration,
                'status' => $session->status,
                'recordings' => [],
                'hidden' => [],
            ];
        }
        foreach ($this->recordings() as $recording) {
            $key = 's' . $recording->sessionid;
            if (!isset($classes[$key])) {
                $key = 'r' . $recording->id;
                $classes[$key] = (object)[
                    'key' => $key,
                    'sessionid' => 0,
                    'time' => (int)$recording->createdtime,
                    'duration' => recording_format::recording_duration_to_seconds($recording->duration),
                    'status' => null,
                    'recordings' => [],
                    'hidden' => [],
                ];
            }
            $classes[$key]->{class_recordings::is_class($recording) ? 'recordings' : 'hidden'}[(int)$recording->id] = $recording;
        }
        uasort($classes, static fn(stdClass $a, stdClass $b): int => [$b->time, $b->key] <=> [$a->time, $a->key]);
        return $this->read['classes'] = $classes;
    }

    /**
     * The classes that count for the figures of a student, newest first.
     *
     * One with nothing to say about anybody is not among them: a session without a recording where the attendance is not
     * read, or a recording hidden from the students.
     *
     * @param string $period One of PERIODS.
     * @return stdClass[] As {@see self::classes()}.
     */
    public function counted(string $period = ''): array {
        if (!isset($this->read['counted'][$period])) {
            $classes = array_filter(
                $this->classes(),
                fn(stdClass $class): bool => $class->recordings || ($class->sessionid && $this->has_live())
            );
            $since = match ($period) {
                'weeks4' => $this->now - 4 * WEEKSECS,
                'month' => make_timestamp((int)userdate($this->now, '%Y'), (int)userdate($this->now, '%m')),
                default => 0,
            };
            $classes = array_filter($classes, static fn(stdClass $class): bool => $class->time >= $since);
            $this->read['counted'][$period] = $period === 'last10' ? array_slice($classes, 0, 10, true) : $classes;
        }
        return $this->read['counted'][$period];
    }

    /**
     * The title of a class: the name of its first recording.
     *
     * @param stdClass $class A class of {@see self::classes()}.
     * @return string Plain text, '' without a recording.
     */
    public function title(stdClass $class): string {
        $recordings = $class->recordings ?: $class->hidden;
        return $recordings ? $this->recording_name(reset($recordings)) : '';
    }

    /**
     * The name of a recording.
     *
     * @param stdClass $recording Recording (name).
     * @return string Plain text.
     */
    public function recording_name(stdClass $recording): string {
        return format_string(
            recordings::display_name((string)$recording->name),
            true,
            ['context' => $this->context, 'escape' => false]
        );
    }

    /**
     * The class recordings of the activity, the ones hidden from students included, oldest first.
     *
     * @return stdClass[] Recording id => recording.
     */
    public function recordings(): array {
        return $this->read['recordings'] ??= $this->people->get_recordings();
    }

    /**
     * What a student did with a recording.
     *
     * A mark of the student ("Mark as viewed") is told and counts for nothing.
     *
     * @param int $userid User id.
     * @param stdClass $recording One of {@see self::recordings()}.
     * @return array ['state' => WATCHED, STARTED or UNSEEN, 'left' => seconds left to count, 'marked' => bool,
     *     'time' => last time, 0 for never].
     */
    public function recording_state(int $userid, stdClass $recording): array {
        $progress = $this->progress()[$userid][(int)$recording->id] ?? null;
        $watched = $progress ? max(0, (int)$progress->watchedseconds) : 0;
        $completed = $progress && !empty($progress->completed);
        return [
            'state' => $completed ? self::WATCHED : ($watched ? self::STARTED : self::UNSEEN),
            'left' => $completed ? 0
                : max(0, recording_progress::recording_completion_threshold($recording->duration ?? '') - $watched),
            'marked' => $progress && !empty($progress->markedviewed),
            'time' => $progress ? (int)$progress->timemodified : 0,
        ];
    }

    /**
     * What a student did with the recordings of a class: watched is all of them.
     *
     * @param int $userid User id.
     * @param stdClass $class A class of {@see self::classes()}.
     * @return array As {@see self::recording_state()}, NOTHING for a class with none students can see, and 'watched', how
     *     many of them the student watched.
     */
    public function watched(int $userid, stdClass $class): array {
        $states = array_map(fn(stdClass $recording): array => $this->recording_state($userid, $recording), $class->recordings);
        $names = array_column($states, 'state');
        $watched = count(array_keys($names, self::WATCHED, true));
        return [
            'state' => match (true) {
                !$states => self::NOTHING,
                $watched === count($states) => self::WATCHED,
                $watched || in_array(self::STARTED, $names, true) => self::STARTED,
                default => self::UNSEEN,
            },
            'left' => array_sum(array_column($states, 'left')),
            'marked' => in_array(true, array_column($states, 'marked'), true),
            'time' => $states ? max(array_column($states, 'time')) : 0,
            'watched' => $watched,
        ];
    }

    /**
     * Whether a student was in a class live ({@see presence::state()}).
     *
     * @param int $userid User id.
     * @param stdClass $class A class of {@see self::classes()}.
     * @return string
     */
    public function live(int $userid, stdClass $class): string {
        return $this->presence()->state($userid, $class->sessionid, $class->time, $class->duration, $this->expected_since($userid));
    }

    /**
     * What a class is for a student, in one word: the strip, the map and the page of the student draw it.
     *
     * @param int $userid User id.
     * @param stdClass $class A class of {@see self::counted()}.
     * @return array ['state' => one of STATE_*, 'live' => {@see self::live()}, 'recording' => {@see self::watched()}].
     */
    public function state(int $userid, stdClass $class): array {
        $live = $this->live($userid, $class);
        $recording = $this->watched($userid, $class);
        // A recording can be watched whenever it was made: only a live class is missed by whoever was not here yet.
        $lived = $class->sessionid && $this->has_live();
        $before = $lived && $class->time + $class->duration <= $this->expected_since($userid);
        return [
            'state' => match (true) {
                $live === presence::PRESENT => self::STATE_LIVE,
                $recording['state'] === self::WATCHED => self::STATE_RECORDING,
                $live === presence::PART || $recording['state'] === self::STARTED => self::STATE_PART,
                $before => self::STATE_BEFORE,
                $lived && $live === presence::UNREAD => self::STATE_UNREAD,
                default => self::STATE_NONE,
            },
            'live' => $live,
            'recording' => $recording,
        ];
    }

    /**
     * The figures of a student over the classes of a period.
     *
     * A class whose attendance was not read is in no figure of the live classes, and one before the enrolment lowers
     * none: it counts only for whoever was in it or watched it.
     *
     * @param int $userid User id.
     * @param string $period One of PERIODS.
     * @return stdClass live and livetotal (classes read), followed and followedtotal (live or by the recording), recordings
     *     and recordingstotal, seconds (live), late (average minutes, null when never live), missed (the last MISSED_CLASSES
     *     read, neither live nor by the recording).
     */
    public function figures(int $userid, string $period = ''): stdClass {
        if (isset($this->read['figures'][$period][$userid])) {
            return $this->read['figures'][$period][$userid];
        }
        $figures = (object)['live' => 0, 'livetotal' => 0, 'followed' => 0, 'followedtotal' => 0, 'recordings' => 0,
            'recordingstotal' => 0, 'seconds' => 0, 'late' => null, 'missed' => false];
        $late = 0;
        $last = [];
        foreach ($this->counted($period) as $class) {
            $watched = $this->watched($userid, $class);
            $figures->recordings += $watched['watched'];
            $figures->recordingstotal += count($class->recordings);
            $live = $this->live($userid, $class);
            if ($live === presence::UNREAD) {
                continue;
            }
            $came = $live === presence::PRESENT || $live === presence::PART;
            $saw = $watched['state'] === self::WATCHED;
            if ($came) {
                $stay = $this->presence()->stay($userid, $class->sessionid);
                $figures->live++;
                $figures->seconds += $stay['seconds'];
                $late += report::minutes_late($stay['joined'], $class->time);
            }
            if ($live !== presence::BEFORE) {
                $figures->livetotal++;
            }
            if ($live !== presence::BEFORE || $saw) {
                $figures->followedtotal++;
                $figures->followed += $came || $saw ? 1 : 0;
                if (count($last) < self::MISSED_CLASSES) {
                    $last[] = $came || $saw;
                }
            }
        }
        $figures->late = $figures->live ? $late / $figures->live : null;
        $figures->missed = count($last) === self::MISSED_CLASSES && !in_array(true, $last, true);
        return $this->read['figures'][$period][$userid] = $figures;
    }

    /**
     * When a student last did something here: watched any video, practised, or was in a class.
     *
     * @param int $userid User id.
     * @return int 0 for never.
     */
    public function last_activity(int $userid): int {
        if (!isset($this->read['last'][$userid])) {
            $last = max([0, ...array_map(
                static fn(stdClass $progress): int => (int)$progress->timemodified,
                array_values($this->progress()[$userid] ?? [])
            )]);
            $last = max($last, (int)($this->practice()[$userid]->lasttime ?? 0));
            foreach ($this->classes() as $class) {
                $stay = $class->sessionid ? $this->presence()->stay($userid, $class->sessionid) : null;
                if ($stay) {
                    // The newest one: the classes come newest first.
                    $last = max($last, $stay['left']);
                    break;
                }
            }
            $this->read['last'][$userid] = $last;
        }
        return $this->read['last'][$userid];
    }

    /**
     * Whether a student did nothing here in the last INACTIVE_DAYS.
     *
     * @param int $userid User id.
     * @return bool
     */
    public function is_inactive(int $userid): bool {
        return $this->last_activity($userid) < $this->now - self::INACTIVE_DAYS * DAYSECS;
    }

    /**
     * The answers of the students the viewer may see to the practice questions.
     *
     * @return stdClass[] User id => answers, correct, lasttime.
     */
    public function practice(): array {
        global $DB;

        if (!isset($this->read['practice'])) {
            $answers = $DB->get_records_sql(
                "SELECT userid, COUNT(1) AS answers, SUM(CASE WHEN correct = 0 THEN 0 ELSE 1 END) AS correct,
                        MAX(timecreated) AS lasttime
                   FROM {googlemeet_practice_attempts}
                  WHERE googlemeetid = :googlemeetid
               GROUP BY userid",
                ['googlemeetid' => $this->googlemeet->id]
            );
            // That somebody else practised is not for this viewer either: with nobody, there is no column.
            $this->read['practice'] = array_intersect_key($answers, $this->students());
        }
        return $this->read['practice'];
    }

    /**
     * The viewing progress of everybody in the videos of the activity that are not in the trash.
     *
     * Watching one that is no class is activity too, so those are here.
     *
     * @return stdClass[][] User id => recording id => progress row.
     */
    private function progress(): array {
        global $DB;

        if (!isset($this->read['progress'])) {
            $progress = [];
            $rows = $DB->get_recordset_sql(
                "SELECT p.id, p.recordingid, p.userid, p.watchedseconds, p.completed, p.markedviewed, p.timemodified
                   FROM {googlemeet_recording_progress} p
                   JOIN {googlemeet_recordings} r ON r.id = p.recordingid
                  WHERE r.googlemeetid = :googlemeetid AND r.deleted = 0",
                ['googlemeetid' => $this->googlemeet->id]
            );
            foreach ($rows as $row) {
                $progress[(int)$row->userid][(int)$row->recordingid] = $row;
            }
            $rows->close();
            $this->read['progress'] = $progress;
        }
        return $this->read['progress'];
    }

    /**
     * Since when a student is expected in the classes: the first of their active enrolments, or the first class they were
     * in when that came before. An enrolment made anew or by hand is later than the person.
     *
     * @param int $userid User id.
     * @return int 0 when that is not known.
     */
    private function expected_since(int $userid): int {
        if (!isset($this->read['since'][$userid])) {
            $first = $this->presence()->first($userid);
            $enrolled = $this->enrolments()[$userid] ?? 0;
            $this->read['since'][$userid] = $first ? min($first, $enrolled) : $enrolled;
        }
        return $this->read['since'][$userid];
    }

    /**
     * When everybody enrolled in the course, by the first of their active enrolments.
     *
     * @return int[] User id => time.
     */
    private function enrolments(): array {
        global $DB;

        return $this->read['enrolments'] ??= array_map('intval', $DB->get_records_sql_menu(
            "SELECT ue.userid, MIN(CASE WHEN ue.timestart > 0 THEN ue.timestart ELSE ue.timecreated END) AS since
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE e.courseid = :courseid AND e.status = :enabled AND ue.status = :active
                    AND ue.timestart <= :started AND (ue.timeend = 0 OR ue.timeend > :ends)
           GROUP BY ue.userid",
            [
                'courseid' => $this->cm->course,
                'enabled' => ENROL_INSTANCE_ENABLED,
                'active' => ENROL_USER_ACTIVE,
                'started' => $this->now,
                'ends' => $this->now,
            ]
        ));
    }

    /**
     * The groups the viewer may choose, with or without a student in them.
     *
     * @return string[] Group id => name, plain text.
     */
    private function allowed_groups(): array {
        global $USER;
        return $this->read['groups'] ??= $this->people->get_allowed_groups(get_course($this->cm->course), (int)$USER->id);
    }

    /**
     * The groups of each student, as far as the viewer may know who is in a group.
     *
     * @return string[][] User id => group id => name.
     */
    private function memberships(): array {
        global $DB;

        if (isset($this->read['memberships'])) {
            return $this->read['memberships'];
        }
        $memberships = [];
        $groups = $this->allowed_groups();
        if ($groups) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($groups), SQL_PARAMS_NAMED, 'grp');
            $where = "gm.groupid {$insql}";
            if (!\core_group\visibility::can_view_all_groups((int)$this->cm->course)) {
                // As groups_get_members() does: a group may be shown to somebody who may not see who is in it.
                [$visible, $visibleparams] = \core_group\visibility::sql_member_visibility_where();
                $where .= " AND {$visible}";
                $params += $visibleparams;
            }
            $rows = $DB->get_records_sql(
                "SELECT gm.id, gm.groupid, gm.userid
                   FROM {groups_members} gm
                   JOIN {groups} g ON g.id = gm.groupid
                   JOIN {user} u ON u.id = gm.userid
                  WHERE {$where}",
                $params
            );
            $students = $this->students();
            foreach ($rows as $row) {
                if (isset($students[$row->userid])) {
                    $memberships[(int)$row->userid][(int)$row->groupid] = $groups[$row->groupid];
                }
            }
        }
        return $this->read['memberships'] = $memberships;
    }
}
