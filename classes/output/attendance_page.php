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

use core\output\notification;
use mod_googlemeet\local\attendance\clicks;
use mod_googlemeet\local\attendance\report;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\recording_format;
use moodle_url;
use renderer_base;
use single_button;

/**
 * Body of attendance.php below the page heading: template context for mod_googlemeet/attendance_page.
 *
 * The page script decides who may do what; this class only formats. Every text value is returned
 * plain (Mustache escapes it once); the *html values are core renderer output.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attendance_page implements \renderable, \templatable {
    /** @var \stdClass Course-module. */
    protected $cm;

    /** @var \stdClass[] Past sessions, from report::sessions(). */
    protected $sessions;

    /** @var \stdClass|null Selected session (googlemeet_events row), null for the list alone. */
    protected $session;

    /** @var \stdClass|null The selected session's googlemeet_attendance_sync row, null when never queued. */
    protected $sync;

    /** @var array[] Rows of the selected session, from report::session_rows(). */
    protected $rows;

    /** @var bool Whether the viewer holds mod/googlemeet:manageattendance (refetch, link, unlink). */
    protected $canmanage;

    /** @var \stdClass[] Users a participant can be linked to, from report::link_candidates(). */
    protected $candidates;

    /** @var string[] Notifications printed above the sessions, already rendered by core. */
    protected $notices;

    /** @var string The organiser's Google login button from client::print_login_popup(), '' for none. */
    protected $loginpopup;

    /** @var string core_renderer::download_dataformat_selector() output, '' when there is nothing to export. */
    protected $downloadselector;

    /** @var array[] Staff section of the selected session, from report::staff_rows(). */
    protected $staffrows;

    /** @var array[] Per-staff summary, from report::staff_summary(); empty when not shown. */
    protected $staffsummary;

    /** @var bool Show the pairing view of the selected session instead of its participant table. */
    protected $pairview;

    /** @var int Attendance id of the matched participant the pairing view moves to another student, 0 for none. */
    protected $moveid;

    /** @var bool Whether the viewer is shown the e-mail of the students, from report::shows_email(). */
    protected $showemail;

    /** @var \stdClass[] Students the restrictions of the activity keep out, from report::link_visitors(). */
    protected $visitors;

    /**
     * Constructor.
     *
     * @param \stdClass $cm Course-module.
     * @param \stdClass[] $sessions Past sessions, from report::sessions().
     * @param \stdClass|null $session Selected session, or null.
     * @param \stdClass|null $sync Sync row of the selected session, or null.
     * @param array[] $rows Rows of the selected session, from report::session_rows().
     * @param bool $canmanage Whether the viewer may refetch, link and unlink.
     * @param \stdClass[] $candidates Users a participant can be linked to (empty unless $canmanage).
     * @param string[] $notices Rendered notifications to show above the sessions, in order.
     * @param string $loginpopup Rendered Google login button, '' when the viewer needs none.
     * @param string $downloadselector Rendered dataformat selector, '' for none.
     * @param array[] $staffrows Staff rows of the selected session, from report::staff_rows().
     * @param array[] $staffsummary Per-staff summary to show under the sessions, from report::staff_summary().
     * @param bool $pairview Show the pairing view (the caller grants it to managers of attendance only).
     * @param int $moveid Participant the pairing view moves to another student; one the viewer is not shown is ignored.
     * @param bool $showemail Whether the viewer is shown the e-mail of the students.
     * @param \stdClass[] $visitors Students the pairing view offers apart, from report::link_visitors().
     */
    public function __construct(
        \stdClass $cm,
        array $sessions,
        ?\stdClass $session,
        ?\stdClass $sync,
        array $rows,
        bool $canmanage,
        array $candidates,
        array $notices,
        string $loginpopup,
        string $downloadselector,
        array $staffrows = [],
        array $staffsummary = [],
        bool $pairview = false,
        int $moveid = 0,
        bool $showemail = false,
        array $visitors = []
    ) {
        $this->cm = $cm;
        $this->sessions = $sessions;
        $this->session = $session;
        $this->sync = $sync;
        $this->rows = $rows;
        $this->canmanage = $canmanage;
        $this->candidates = $candidates;
        $this->notices = $notices;
        $this->loginpopup = $loginpopup;
        $this->downloadselector = $downloadselector;
        $this->staffrows = $staffrows;
        $this->staffsummary = $staffsummary;
        $this->pairview = $pairview && $canmanage;
        $this->moveid = $moveid;
        $this->showemail = $showemail;
        $this->visitors = $visitors;
    }

    /**
     * Export for template.
     *
     * @param renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $baseurl = new moodle_url('/mod/googlemeet/attendance.php', ['id' => $this->cm->id]);
        $notices = [];
        foreach ($this->notices as $html) {
            $notices[] = ['html' => $html];
        }
        return [
            'notices' => $notices,
            'hasloginpopup' => $this->loginpopup !== '',
            'loginpopup' => $this->loginpopup,
            'hassessions' => !empty($this->sessions),
            'nosessionshtml' => $this->sessions ? '' : $output->render(new notification(
                get_string('attendance_no_sessions', 'googlemeet'),
                notification::NOTIFY_INFO
            )),
            'sessions' => $this->export_sessions($baseurl),
            'hasstaffsummary' => !empty($this->staffsummary),
            'staffsummary' => $this->export_staff_summary(),
            'hassession' => $this->session !== null,
            'session' => $this->session ? $this->export_session($output, $baseurl) : null,
        ];
    }

    /**
     * Rows of the sessions table.
     *
     * @param moodle_url $baseurl The page URL with the course-module id.
     * @return array[]
     */
    protected function export_sessions(moodle_url $baseurl): array {
        $selectedid = $this->session ? (int)$this->session->id : 0;
        $sessions = [];
        foreach (array_values($this->sessions) as $s) {
            $sessions[] = [
                'label' => userdate($s->eventdate, get_string('strftimedatetimeshort', 'langconfig')),
                'selected' => (int)$s->id === $selectedid,
                'url' => (new moodle_url($baseurl, ['session' => $s->id]))->out(false),
                'statuslabel' => report::status_label($s->status),
                'counts' => $s->status === service::STATUS_DONE ? get_string(
                    'attendance_counts',
                    'googlemeet',
                    (object)['matched' => (int)$s->matched, 'total' => (int)$s->participants]
                ) : '',
                'last' => false,
            ];
        }
        if ($sessions) {
            $sessions[count($sessions) - 1]['last'] = true;
        }
        return $sessions;
    }

    /**
     * The selected session: heading, fetch status, refetch control, export and participant rows.
     *
     * @param renderer_base $output Renderer.
     * @param moodle_url $baseurl The page URL with the course-module id.
     * @return array
     */
    protected function export_session(renderer_base $output, moodle_url $baseurl): array {
        $sessionid = (int)$this->session->id;
        $sync = $this->sync;
        $message = match (true) {
            !$sync || $sync->message === null => '',
            $sync->status === service::STATUS_ERROR => shorten_text($sync->message, 200),
            // The only thing a session already read has to say: see {@see service::MESSAGE_KEPT}.
            $sync->status === service::STATUS_DONE => get_string('attendance_kept', 'googlemeet'),
            default => '',
        };

        $refetchhtml = '';
        if ($this->canmanage) {
            // A POST form: single_button adds the sesskey.
            $refetchhtml = $output->render(new single_button(
                new moodle_url($baseurl, ['session' => $sessionid, 'action' => 'refetch']),
                get_string('attendance_refetch', 'googlemeet'),
                'post'
            ));
        }

        $rows = [];
        foreach (array_values($this->rows) as $row) {
            $rows[] = $this->export_row($row, $sessionid);
        }
        if ($rows) {
            $rows[count($rows) - 1]['last'] = true;
        }
        $staff = [];
        foreach (array_values($this->staffrows) as $row) {
            $staff[] = $this->export_staff_row($row);
        }
        if ($staff) {
            $staff[count($staff) - 1]['last'] = true;
        }
        $hasclicks = clicks::any(array_merge($this->staffrows, $this->rows));
        $sessionurl = new moodle_url($baseurl, ['session' => $sessionid]);
        // Pairing needs a participant: one to pair, or a matched one to move or unpair.
        $participants = array_filter(array_column(array_merge($this->staffrows, $this->rows), 'attendanceid'));
        $canpair = $this->canmanage && $participants;

        return [
            'heading' => get_string(
                'attendance_session_heading',
                'googlemeet',
                recording_format::short_date((int)$this->session->eventdate, 'strftimedmyhm')
            ),
            'statuslabel' => report::status_label($sync->status ?? null),
            'statusclass' => match ($sync->status ?? null) {
                service::STATUS_DONE => 'googlemeet-status--success',
                service::STATUS_ERROR => 'googlemeet-status--danger',
                service::STATUS_SCOPE => 'googlemeet-status--warning',
                default => '',
            },
            'haserror' => $message !== '',
            'errormessage' => $message,
            'hasrefetch' => $refetchhtml !== '',
            'refetchhtml' => $refetchhtml,
            'hasrows' => !empty($rows),
            'hasclicks' => $hasclicks,
            'clickhelphtml' => $hasclicks ? $output->help_icon('attendance_col_clicked', 'googlemeet') : '',
            'downloadselector' => $this->downloadselector,
            'formaction' => $baseurl->out(false),
            'cmid' => (int)$this->cm->id,
            'sessionid' => $sessionid,
            'sesskey' => sesskey(),
            'options' => $rows && !$this->pairview ? $this->export_options() : [],
            'rows' => $this->pairview ? [] : $rows,
            'hasstaff' => !empty($staff),
            'staff' => $staff,
            'canpair' => $canpair && !$this->pairview,
            'pairurl' => (new moodle_url($sessionurl, ['pair' => 1]))->out(false),
            'pairview' => $this->pairview,
            'pairing' => $this->pairview ? $this->export_pairing($sessionurl) : null,
        ];
    }

    /**
     * One row of the staff section, with an unlink control on a present row for a manager of attendance.
     *
     * @param array $row One row of report::staff_rows().
     * @return array
     */
    protected function export_staff_row(array $row): array {
        $present = $row['kind'] === report::ROW_PRESENT;
        $canunlink = $this->canmanage && $present && $row['attendanceid'] && !$this->pairview;
        $matchedby = report::matchedby_label((string)$row['matchedby']);
        $timeformat = get_string('strftimehm', 'googlemeet');
        return [
            'name' => (string)$row['name'],
            'organiser' => (bool)$row['organiser'],
            'roles' => (string)$row['roles'],
            'canunlink' => (bool)$canunlink,
            'attendanceid' => (int)$row['attendanceid'],
            'userid' => (int)$row['userid'],
            'unlinktitle' => $canunlink ? get_string('attendance_unlink_title', 'googlemeet', (string)$row['meetname']) : '',
            'kindlabel' => report::kind_label((string)$row['kind']),
            'hasmatchedby' => $matchedby !== '',
            'matchedby' => $matchedby,
            'clicked' => !empty($row['clicked']) ? userdate($row['clicked'], $timeformat) : '',
            'joined' => $row['timejoined'] ? userdate($row['timejoined'], $timeformat) : '',
            'left' => $row['timeleft'] ? userdate($row['timeleft'], $timeformat) : '',
            'minutes' => $present ? (string)(int)round($row['durationseconds'] / 60) : '',
            'minuteslate' => $row['minuteslate'] === null ? '' : (string)(int)$row['minuteslate'],
            'last' => false,
        ];
    }

    /**
     * Rows of the per-staff summary.
     *
     * @return array[]
     */
    protected function export_staff_summary(): array {
        $summary = [];
        foreach (array_values($this->staffsummary) as $row) {
            $summary[] = [
                'name' => (string)$row['name'],
                'organiser' => (bool)$row['organiser'],
                'roles' => (string)$row['roles'],
                'attended' => get_string(
                    'attendance_staff_attended',
                    'googlemeet',
                    (object)['attended' => (int)$row['attended'], 'held' => (int)$row['held']]
                ),
                'minutes' => (string)(int)$row['minutes'],
                'avglate' => $row['avglate'] === null ? '' : format_float((float)$row['avglate'], 1),
                'last' => false,
            ];
        }
        if ($summary) {
            $summary[count($summary) - 1]['last'] = true;
        }
        return $summary;
    }

    /**
     * The pairing view: absent students, unmatched participants and the matched ones, or the absent
     * students a matched participant can be moved to.
     *
     * Students whom the restrictions of the activity keep out come apart, for a participant who was visiting.
     *
     * The rows are the viewer's own ({@see report::session_rows()}, {@see report::staff_rows()}): a teacher
     * fenced to their groups pairs only students of those groups. Matches made by the name are listed
     * with the ones made by hand, since those are the ones that can be wrong.
     *
     * @param moodle_url $sessionurl The page URL of the selected session.
     * @return array
     */
    protected function export_pairing(moodle_url $sessionurl): array {
        $timeformat = get_string('strftimehm', 'googlemeet');
        $pairurl = new moodle_url($sessionurl, ['pair' => 1]);
        $absent = [];
        $unmatched = [];
        $matched = [];
        $moving = null;
        // Absent staff are not offered: this view pairs students.
        $staff = array_filter($this->staffrows, static fn(array $row): bool => $row['kind'] === report::ROW_PRESENT);
        foreach (array_merge($this->rows, $staff) as $row) {
            $userid = (int)$row['userid'];
            $attendanceid = (int)$row['attendanceid'];
            $email = $this->showemail ? (string)$row['email'] : '';
            if ($row['kind'] === report::ROW_ABSENT) {
                $absent[] = [
                    'userid' => $userid,
                    'radioid' => 'googlemeet-pair-user-' . $userid,
                    'name' => (string)$row['name'],
                    'email' => $email,
                ];
            } else if ($row['kind'] === report::ROW_UNMATCHED) {
                $unmatched[] = [
                    'attendanceid' => $attendanceid,
                    'radioid' => 'googlemeet-pair-participant-' . $attendanceid,
                    'meetname' => (string)$row['meetname'],
                    'typelabel' => report::participanttype_label((string)$row['participanttype']),
                    'joined' => $row['timejoined'] ? userdate($row['timejoined'], $timeformat) : '',
                    'left' => $row['timeleft'] ? userdate($row['timeleft'], $timeformat) : '',
                    'minutes' => (string)(int)round($row['durationseconds'] / 60),
                ];
            } else if ($attendanceid) {
                $meetname = (string)$row['meetname'];
                $matched[] = [
                    'attendanceid' => $attendanceid,
                    'userid' => $userid,
                    'name' => (string)$row['name'],
                    'email' => $email,
                    'meetname' => $meetname,
                    'typelabel' => report::participanttype_label((string)$row['participanttype']),
                    'matchedby' => report::matchedby_label((string)$row['matchedby']),
                    'moveurl' => (new moodle_url($pairurl, ['move' => $attendanceid]))->out(false),
                    'movetitle' => get_string('attendance_move_title', 'googlemeet', $meetname),
                    'unpairtitle' => get_string('attendance_unlink_title', 'googlemeet', $meetname),
                ];
                if ($attendanceid === $this->moveid) {
                    $moving = [
                        'attendanceid' => $attendanceid,
                        'from' => $userid,
                        'intro' => get_string(
                            'attendance_move_intro',
                            'googlemeet',
                            // Two students can share the name: the e-mail tells which one has the participant.
                            (object)['participant' => $meetname, 'student' => $row['name'] . ($email === '' ? '' : " ($email)")]
                        ),
                        'cancelurl' => $pairurl->out(false),
                    ];
                }
            }
        }
        $others = [];
        foreach (array_diff_key($this->visitors, array_column($this->rows, null, 'userid')) as $user) {
            $others[] = [
                'userid' => (int)$user->id,
                'radioid' => 'googlemeet-pair-user-' . (int)$user->id,
                'name' => fullname($user),
                'email' => $this->showemail ? (string)$user->email : '',
            ];
        }
        \core_collator::asort_array_of_arrays_by_key($others, 'name');
        return [
            'hasabsent' => !empty($absent),
            'absent' => $absent,
            'hasothers' => !empty($others),
            'others' => array_values($others),
            'hasunmatched' => !empty($unmatched),
            'unmatched' => $unmatched,
            'cansubmit' => ($absent || $others) && ($moving || $unmatched),
            'hasmatched' => !empty($matched),
            'matched' => $matched,
            'moving' => $moving,
            'backurl' => $sessionurl->out(false),
        ];
    }

    /**
     * One participant row, with its link or unlink control when the viewer may manage attendance.
     *
     * @param array $row One row of report::session_rows().
     * @param int $sessionid Selected session id.
     * @return array
     */
    protected function export_row(array $row, int $sessionid): array {
        $kind = (string)$row['kind'];
        $attendanceid = (int)$row['attendanceid'];
        $meetname = (string)$row['meetname'];
        // The link and unlink controls are writes: only for mod/googlemeet:manageattendance.
        $canlink = $this->canmanage && $kind === report::ROW_UNMATCHED;
        // Undo a wrong (automatic or manual) match: the participant goes back to "not matched" and stays
        // so on later fetches.
        $canunlink = $this->canmanage && $kind === report::ROW_PRESENT && $attendanceid;
        $matchedby = report::matchedby_label((string)$row['matchedby']);
        $timeformat = get_string('strftimehm', 'googlemeet');
        return [
            'name' => (string)$row['name'],
            'unmatched' => $kind === report::ROW_UNMATCHED,
            'canlink' => $canlink,
            'canunlink' => (bool)$canunlink,
            'attendanceid' => $attendanceid,
            'userid' => (int)$row['userid'],
            'selectid' => 'googlemeet-attendance-link-' . $attendanceid,
            'linklabel' => $canlink ? get_string('attendance_link_label', 'googlemeet', $meetname) : '',
            'unlinktitle' => $canunlink ? get_string('attendance_unlink_title', 'googlemeet', $meetname) : '',
            'kindlabel' => report::kind_label($kind),
            'hasmatchedby' => $matchedby !== '',
            'matchedby' => $matchedby,
            'meetname' => $meetname,
            'clicked' => !empty($row['clicked']) ? userdate($row['clicked'], $timeformat) : '',
            'joined' => $row['timejoined'] ? userdate($row['timejoined'], $timeformat) : '',
            'left' => $row['timeleft'] ? userdate($row['timeleft'], $timeformat) : '',
            'minutes' => $kind === report::ROW_ABSENT ? '' : (string)(int)round($row['durationseconds'] / 60),
            'last' => false,
        ];
    }

    /**
     * Options of the link select: the placeholder (value 0, selected) sorted in with the candidates.
     *
     * @return array[] value, label, selected.
     */
    protected function export_options(): array {
        $labels = [0 => get_string('attendance_link_choose', 'googlemeet')];
        foreach ($this->candidates as $user) {
            $labels[(int)$user->id] = fullname($user);
        }
        \core_collator::asort($labels);
        $options = [];
        foreach ($labels as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label, 'selected' => $value === 0];
        }
        return $options;
    }
}
