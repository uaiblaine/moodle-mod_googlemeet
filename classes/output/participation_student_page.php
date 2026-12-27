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

namespace mod_googlemeet\output;

use mod_googlemeet\local\attendance\presence;
use mod_googlemeet\local\participation\cell;
use mod_googlemeet\local\participation\class_text;
use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\facts;
use mod_googlemeet\local\participation\page_url;
use mod_googlemeet\local\recording_format;
use moodle_url;
use renderer_base;

/**
 * One student, class by class: template context for mod_googlemeet/participation_student_page.
 *
 * The page script has already refused a student the viewer may not see.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class participation_student_page implements \renderable, \templatable {
    /** @var facts Who did what. */
    protected facts $facts;

    /** @var criteria The list the reader came from. */
    protected criteria $criteria;

    /** @var \stdClass Student, one of facts::students(). */
    protected \stdClass $student;

    /**
     * Constructor.
     *
     * @param facts $facts Who did what.
     * @param criteria $criteria The list the reader came from.
     * @param \stdClass $student Student, one of facts::students().
     */
    public function __construct(facts $facts, criteria $criteria, \stdClass $student) {
        $this->facts = $facts;
        $this->criteria = $criteria;
        $this->student = $student;
    }

    /**
     * Export for template.
     *
     * @param renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $userid = (int)$this->student->id;
        $period = in_array($this->criteria->filter('period'), facts::PERIODS, true) ? $this->criteria->filter('period') : '';
        $live = $this->facts->has_live();
        $rows = [];
        foreach ($this->facts->counted($period) as $class) {
            $rows[] = ['cells' => $this->export_class($userid, $class, $live)];
        }
        $identity = [];
        foreach ($this->facts->identity_fields() as $field) {
            if ((string)($this->student->$field ?? '') !== '') {
                $identity[] = ['name' => \core_user\fields::get_display_name($field), 'value' => (string)$this->student->$field];
            }
        }
        $last = $this->facts->last_activity($userid);
        return [
            'backurl' => page_url::of($this->facts->cm, $this->criteria->params())->out(false),
            'name' => fullname($this->student),
            'profileurl' => (new moodle_url(
                '/user/view.php',
                ['id' => $userid, 'course' => $this->facts->cm->course]
            ))->out(false),
            'groups' => implode(', ', $this->facts->groups_of($userid)),
            'identity' => $identity,
            'last' => $last ? userdate($last, get_string('strftimedatetimeshort', 'langconfig')) : get_string('never'),
            'period' => match ($period) {
                'last10' => get_string('participation_period_last10', 'googlemeet'),
                'weeks4' => get_string('participation_period_weeks4', 'googlemeet'),
                'month' => get_string('participation_period_month', 'googlemeet'),
                default => '',
            },
            'tiles' => $this->export_figures($userid, $period, $live),
            'haslive' => $live,
            'headings' => array_map(static fn(string $title): array => ['title' => $title], $this->headings($live)),
            'hasrows' => (bool)$rows,
            'rows' => $rows,
        ];
    }

    /**
     * The figures of the student.
     *
     * @param int $userid User id.
     * @param string $period One of facts::PERIODS.
     * @param bool $live Whether attendance was read.
     * @return array[]
     */
    private function export_figures(int $userid, string $period, bool $live): array {
        $figures = $this->facts->figures($userid, $period);
        $all = [
            'participation_col_followed' => $live ? [$figures->followed, $figures->followedtotal] : null,
            'participation_col_live' => $live ? [$figures->live, $figures->livetotal] : null,
            'participation_col_recordings' => $figures->recordingstotal
                ? [$figures->recordings, $figures->recordingstotal] : null,
        ];
        $tiles = [];
        foreach (array_filter($all) as $string => [$n, $total]) {
            $tiles[] = [
                'label' => get_string($string, 'googlemeet'),
                'value' => cell::of($n, $total),
                'sub' => '',
                'warning' => false,
                'url' => '',
                'hasmeter' => true,
                'percent' => cell::percent($n, $total),
            ];
        }
        return $tiles;
    }

    /**
     * Headings of the table.
     *
     * @param bool $live Whether attendance was read.
     * @return string[]
     */
    private function headings(bool $live): array {
        return array_merge(
            [get_string('participation_col_class', 'googlemeet')],
            $live ? [
                get_string('participation_col_live', 'googlemeet'),
                get_string('attendance_col_joined', 'googlemeet'),
                get_string('attendance_col_left', 'googlemeet'),
            ] : [],
            [get_string('participation_col_recording', 'googlemeet')]
        );
    }

    /**
     * One class of the student.
     *
     * @param int $userid User id.
     * @param \stdClass $class A class of facts::counted().
     * @param bool $live Whether attendance was read.
     * @return array[]
     */
    private function export_class(int $userid, \stdClass $class, bool $live): array {
        $id = $this->facts->cm->id;
        $date = recording_format::short_date($class->time, 'strftimedmyhm');
        $url = $class->recordings
            ? new moodle_url('/mod/googlemeet/view.php', ['id' => $id, 'recording' => array_key_first($class->recordings)])
            : new moodle_url('/mod/googlemeet/attendance.php', ['id' => $id, 'session' => $class->sessionid]);
        $cells = [cell::text($date, $this->facts->title($class), $url->out(false))];
        if ($live) {
            $cells = array_merge($cells, $this->export_live($userid, $class));
        }
        $cells[] = $this->export_recording($userid, $class);
        $exported = [];
        foreach ($this->headings($live) as $i => $title) {
            $exported[] = participation_page::export_cell($cells[$i]) + ['title' => $title, 'fixed' => $i === 0, 'class' => ''];
        }
        return $exported;
    }

    /**
     * What the student did live: the state, when they joined and when they left.
     *
     * @param int $userid User id.
     * @param \stdClass $class A class of facts::counted().
     * @return array[]
     */
    private function export_live(int $userid, \stdClass $class): array {
        if (!$class->sessionid) {
            $none = cell::none(get_string('participation_not_a_session', 'googlemeet'));
            return [$none, $none, $none];
        }
        $state = $this->facts->live($userid, $class);
        if ($state !== presence::PRESENT && $state !== presence::PART) {
            $none = cell::none(class_text::live($this->facts, $userid, $class));
            return [
                cell::label(class_text::live($this->facts, $userid, $class), $state === presence::UNREAD ? 'unknown' : ''),
                $none,
                $none,
            ];
        }
        $stay = $this->facts->presence()->stay($userid, $class->sessionid);
        $format = get_string('strftimehm', 'googlemeet');
        return [
            cell::label(
                get_string($state === presence::PRESENT ? 'attendance_kind_present' : 'participation_state_part', 'googlemeet'),
                $state === presence::PRESENT ? 'success' : 'warning',
                class_text::live($this->facts, $userid, $class)
            ),
            cell::text(userdate($stay['joined'], $format)),
            cell::text(userdate($stay['left'], $format)),
        ];
    }

    /**
     * What the student did with the recording.
     *
     * @param int $userid User id.
     * @param \stdClass $class A class of facts::counted().
     * @return array
     */
    private function export_recording(int $userid, \stdClass $class): array {
        if (!$class->recordings) {
            return $class->hidden ? cell::label(get_string('hiddenfromstudents'), 'danger')
                : cell::text(get_string('participation_no_recording', 'googlemeet'));
        }
        $recording = $this->facts->watched($userid, $class);
        $sub = $recording['state'] === facts::STARTED
            ? \mod_googlemeet\local\recording_progress::left_label($recording['left']) : '';
        $cell = match ($recording['state']) {
            facts::WATCHED => cell::label(get_string('recording_progress_completed', 'googlemeet'), 'success'),
            facts::STARTED => cell::label(get_string('recording_progress_partial', 'googlemeet'), 'warning', $sub),
            default => cell::label(get_string('recording_progress_unseen', 'googlemeet')),
        };
        if ($recording['marked'] && $recording['state'] !== facts::WATCHED) {
            $cell['sub'] = implode(' · ', array_filter([$sub, get_string('report_cell_marked', 'googlemeet')]));
        }
        if ($recording['time']) {
            $cell['sub'] = implode(' · ', array_filter([
                $cell['sub'],
                userdate($recording['time'], get_string('strftimedatetimeshort', 'langconfig')),
            ]));
        }
        return $cell;
    }
}
