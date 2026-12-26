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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');

/**
 * Data builder for the teacher viewing report: students x recordings.
 *
 * The columns and totals are the class recordings students can see ({@see class_recordings}); the ones
 * a teacher hid are built apart, so they lower nobody's figures.
 *
 * The states mirror the student UI, {@see recording_progress::recording_progress_state()}; keep in step. One
 * thing differs: what the student marked as viewed is "Viewed" to them, and here a mark that counts for nothing.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_builder {
    /** @var int Days without activity for the "inactive" filter. */
    public const INACTIVE_DAYS = 14;

    /** @var stdClass Activity record. */
    protected $googlemeet;

    /** @var stdClass Course-module record. */
    protected $cm;

    /** @var \context_module Module context. */
    protected $context;

    /**
     * Constructor.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     */
    public function __construct(stdClass $googlemeet, stdClass $cm, \context_module $context) {
        $this->googlemeet = $googlemeet;
        $this->cm = $cm;
        $this->context = $context;
    }

    /**
     * Class recordings of the activity, the hidden ones included, oldest first.
     *
     * @return stdClass[] keyed by id
     */
    public function get_recordings(): array {
        global $DB;

        return $DB->get_records(
            'googlemeet_recordings',
            class_recordings::conditions((int)$this->googlemeet->id, true),
            'createdtime ASC, id ASC',
            'id, name, duration, visible, createdtime, deleted, placement'
        );
    }

    /**
     * Identity fields (e.g. email) the current user may see, limited to standard user columns.
     *
     * @return string[]
     */
    public function get_identity_fields(): array {
        if (!has_capability('moodle/site:viewuseridentity', $this->context)) {
            return [];
        }
        return \core_user\fields::get_identity_fields($this->context, false);
    }

    /**
     * Whether the course is in separate groups mode and the user lacks moodle/site:accessallgroups.
     *
     * The activity does not support group mode or groupings (FEATURE_GROUPS and FEATURE_GROUPINGS are
     * false, so the course module never carries its own mode), hence the COURSE group mode is the one
     * that applies, forced or not.
     *
     * @param stdClass $course Course record.
     * @param int $userid User id.
     * @return bool
     */
    protected function is_fenced(stdClass $course, int $userid): bool {
        return (int)$course->groupmode === SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $this->context, $userid);
    }

    /**
     * Group ids the current user is fenced to, or null when the user is not fenced.
     *
     * A fenced user ({@see self::is_fenced()}) may only list students of their own course groups, and an
     * empty array (a user in no group) means nobody.
     *
     * @return int[]|null
     */
    protected function get_fenced_groupids(): ?array {
        global $USER;

        $course = get_course($this->cm->course);
        if (!$this->is_fenced($course, (int)$USER->id)) {
            return null;
        }
        return array_map('intval', array_keys(groups_get_all_groups($course->id, (int)$USER->id, 0, 'g.id')));
    }

    /**
     * Students: active enrolments that can view the activity, minus report viewers (teachers).
     *
     * Whoever is not in the group of the activity ({@see group_fence::only_members()}), or is kept out by its restrictions
     * ({@see access_list::narrow()}), is not one of them: what they did here before is still stored, and is back with
     * their access.
     *
     * A fenced user ({@see self::is_fenced()}) only gets students of their own course groups, whatever
     * group id is requested.
     *
     * @param int $groupid Group id, 0 for all (for a fenced user: all of their groups).
     * @return stdClass[] keyed by user id
     */
    public function get_students(int $groupid = 0): array {
        $fenced = $this->get_fenced_groupids();
        $groupids = $groupid;
        if ($fenced !== null) {
            if ($groupid && !in_array($groupid, $fenced, true)) {
                return [];
            }
            if (!$fenced) {
                return [];
            }
            $groupids = $groupid ?: $fenced;
        }
        $names = array_unique(array_merge(['id'], \core_user\fields::get_name_fields(), $this->get_identity_fields()));
        $fields = implode(', ', array_map(static function ($f) {
            return 'u.' . $f;
        }, $names));
        $users = get_enrolled_users(
            $this->context,
            'mod/googlemeet:view',
            $groupids,
            $fields,
            'u.lastname ASC, u.firstname ASC, u.id ASC',
            0,
            0,
            true
        );
        $staff = get_users_by_capability($this->context, 'mod/googlemeet:viewreports', 'u.id');
        return access_list::narrow(
            get_fast_modinfo($this->cm->course)->get_cm($this->cm->id),
            group_fence::only_members($this->googlemeet, array_diff_key($users, $staff))
        );
    }

    /**
     * Ids of the students the counts shown outside the report are made of.
     *
     * @return int[]|null Null when everybody counts: the activity is for no group and the user is not fenced
     *     ({@see self::is_fenced()}). An empty array means nobody.
     */
    public function get_fenced_student_ids(): ?array {
        if (group_fence::group_of($this->googlemeet) === group_fence::EVERYBODY && $this->get_fenced_groupids() === null) {
            return null;
        }
        return array_map('intval', array_keys($this->get_students()));
    }

    /**
     * Build the matrix.
     *
     * 'recordings' are the class recordings students can see: every total and the export read those.
     * 'hiddenrecordings' and each row's 'hiddencells' are the ones hidden from students, for display only.
     * 'studentids' are the students of the chosen groups, whatever the inactivity filter.
     *
     * @param int $groupid Group id, 0 for all (for a user fenced to their own groups: all of their groups).
     * @param bool $inactiveonly Only students without activity in INACTIVE_DAYS.
     * @param int|null $now Reference time.
     * @return array ['recordings' => stdClass[], 'hiddenrecordings' => stdClass[], 'rows' => array[],
     *     'recordingstats' => array, 'totalstudents' => int, 'studentids' => int[]]
     */
    public function build(int $groupid = 0, bool $inactiveonly = false, ?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $columns = $this->get_recordings();
        $students = $this->get_students($groupid);

        $progress = [];
        $lastaccess = [];
        if ($students) {
            [$uinsql, $uparams] = $DB->get_in_or_equal(array_keys($students), SQL_PARAMS_NAMED, 'usr');
            // Every recording out of the trash: watching an extra is no class, but it is activity.
            $rs = $DB->get_recordset_sql(
                "SELECT p.id, p.recordingid, p.userid, p.watchedseconds, p.completed, p.markedviewed,
                        p.timemodified
                   FROM {googlemeet_recording_progress} p
                   JOIN {googlemeet_recordings} r ON r.id = p.recordingid
                  WHERE r.googlemeetid = :googlemeetid AND r.deleted = 0 AND p.userid {$uinsql}",
                ['googlemeetid' => $this->googlemeet->id] + $uparams
            );
            foreach ($rs as $row) {
                $progress[(int)$row->userid][(int)$row->recordingid] = $row;
                $lastaccess[(int)$row->userid] = max($lastaccess[(int)$row->userid] ?? 0, (int)$row->timemodified);
            }
            $rs->close();

            $sql = "SELECT userid, MAX(timecreated) AS lasttime
                      FROM {googlemeet_practice_attempts}
                     WHERE googlemeetid = :googlemeetid AND userid {$uinsql}
                  GROUP BY userid";
            foreach ($DB->get_records_sql($sql, ['googlemeetid' => $this->googlemeet->id] + $uparams) as $row) {
                $lastaccess[(int)$row->userid] = max($lastaccess[(int)$row->userid] ?? 0, (int)$row->lasttime);
            }
        }

        $thresholds = [];
        foreach ($columns as $recording) {
            $thresholds[(int)$recording->id] = recording_progress::recording_completion_threshold($recording->duration ?? '');
        }

        $cutoff = $now - self::INACTIVE_DAYS * DAYSECS;
        $rows = [];
        $recordingstats = [];
        foreach ($columns as $recording) {
            $recordingstats[(int)$recording->id] = ['opened' => 0, 'completed' => 0];
        }

        foreach ($students as $userid => $user) {
            $last = $lastaccess[$userid] ?? 0;
            $inactive = $last < $cutoff;
            if ($inactiveonly && !$inactive) {
                continue;
            }
            $cells = [];
            $hiddencells = [];
            $completedcount = 0;
            $openedcount = 0;
            foreach ($columns as $recordingid => $recording) {
                $p = $progress[$userid][$recordingid] ?? null;
                $watched = $p ? max(0, (int)$p->watchedseconds) : 0;
                $completed = $p && !empty($p->completed);
                $opened = $completed || $watched > 0;
                $cell = [
                    'opened' => $opened,
                    'completed' => $completed,
                    'marked' => !empty($p->markedviewed),
                    'leftseconds' => $completed ? 0 : max(0, $thresholds[$recordingid] - $watched),
                    'timemodified' => $p ? (int)$p->timemodified : 0,
                ];
                $recordingstats[$recordingid]['opened'] += $opened ? 1 : 0;
                $recordingstats[$recordingid]['completed'] += $completed ? 1 : 0;
                if (!class_recordings::is_class($recording)) {
                    $hiddencells[$recordingid] = $cell;
                    continue;
                }
                $cells[$recordingid] = $cell;
                $openedcount += $opened ? 1 : 0;
                $completedcount += $completed ? 1 : 0;
            }
            $rows[$userid] = [
                'user' => $user,
                'cells' => $cells,
                'hiddencells' => $hiddencells,
                'completed' => $completedcount,
                'opened' => $openedcount,
                'lastaccess' => $last,
                'inactive' => $inactive,
            ];
        }

        $shown = array_filter($columns, static fn(stdClass $recording) => class_recordings::is_class($recording));
        return [
            'recordings' => $shown,
            'hiddenrecordings' => array_diff_key($columns, $shown),
            'rows' => $rows,
            'recordingstats' => $recordingstats,
            'totalstudents' => count($rows),
            'studentids' => array_map('intval', array_keys($students)),
        ];
    }

    /**
     * Groups the current user may filter by.
     *
     * The activity does not support group mode, so course groups are used; users without
     * moodle/site:accessallgroups in a SEPARATEGROUPS course only see their own groups, see {@see self::is_fenced()}
     * for why the course mode is the one read. An activity for a group has no other to choose.
     *
     * @param stdClass $course Course record.
     * @param int $userid Current user id.
     * @return array groupid => plain-text name, escaped by the template ([] when the course has no groups)
     */
    public function get_allowed_groups(stdClass $course, int $userid): array {
        if (group_fence::group_of($this->googlemeet) !== group_fence::EVERYBODY) {
            return [];
        }
        $groups = groups_get_all_groups($course->id, $this->is_fenced($course, $userid) ? $userid : 0);
        $out = [];
        foreach ($groups as $group) {
            $out[(int)$group->id] = format_string($group->name, true, ['context' => $this->context, 'escape' => false]);
        }
        return $out;
    }

    /**
     * What a cell of the matrix says, on the page and in the file.
     *
     * @param array $cell A cell of build().
     * @return string Plain text: the state, what is left of a started one, and the student's own mark.
     */
    public static function cell_label(array $cell): string {
        if ($cell['completed']) {
            return get_string('recording_progress_completed', 'googlemeet');
        }
        $parts = $cell['opened']
            ? [get_string('recording_progress_partial', 'googlemeet'), recording_progress::left_label($cell['leftseconds'])]
            : [get_string('recording_progress_unseen', 'googlemeet')];
        if ($cell['marked']) {
            $parts[] = get_string('report_cell_marked', 'googlemeet');
        }
        return implode(' · ', $parts);
    }

    /**
     * Plain text rows for {@see table_export::download()}, which escapes them where the format needs it.
     *
     * @param array $data Result of build().
     * @param string[] $identityfields Extra identity fields (e.g. email) to export.
     * @return array ['columns' => array, 'rows' => array[]]
     */
    public static function export_table(array $data, array $identityfields = []): array {
        $columns = ['fullname' => get_string('fullnameuser')];
        foreach ($identityfields as $field) {
            $columns[$field] = \core_user\fields::get_display_name($field);
        }
        $columns['completed'] = get_string('report_col_completed', 'googlemeet');
        $columns['lastaccess'] = get_string('report_col_lastaccess', 'googlemeet');
        foreach ($data['recordings'] as $recording) {
            $columns['rec' . $recording->id] = recordings::display_name((string)$recording->name)
                . ' (' . userdate($recording->createdtime, get_string('strftimedatefullshort', 'langconfig')) . ')';
        }

        $total = count($data['recordings']);
        $rows = [];
        foreach ($data['rows'] as $row) {
            $out = ['fullname' => fullname($row['user'])];
            foreach ($identityfields as $field) {
                $out[$field] = (string)($row['user']->$field ?? '');
            }
            $out['completed'] = $row['completed'] . '/' . $total;
            $out['lastaccess'] = $row['lastaccess'] ? userdate($row['lastaccess'], get_string(
                'strftimedatetimeshort',
                'langconfig'
            )) : get_string('never');
            foreach ($row['cells'] as $recordingid => $cell) {
                $out['rec' . $recordingid] = self::cell_label($cell);
            }
            $rows[] = $out;
        }
        return ['columns' => $columns, 'rows' => $rows];
    }
}
