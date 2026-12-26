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
 * The activity of the group Morning as a series with a history, in a course where the groups Evening and Saturday have none.
 *
 * Used beside {@see group_activity}. The series is on Monday and Wednesday, from 8:00 to 9:30 in São Paulo, from 4 March to
 * 24 April 2030, without the week of 11 March; every setting has another value than its default.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait group_series {
    /**
     * Make them. The administrator is the current user afterwards.
     *
     * @return void
     */
    protected function build_group_series(): void {
        global $DB;
        $this->build_group_activity(['name' => 'Class · Morning', 'section' => 2, 'intro' => 'Read this first.']);
        $saturday = ['courseid' => $this->course->id, 'name' => 'Saturday'];
        $this->groups['saturday'] = $this->getDataGenerator()->create_group($saturday);
        $this->store([
            'intro' => '<p>The board: <img src="@@PLUGINFILE@@/board.txt" alt=""></p>', 'introformat' => FORMAT_HTML, 'notify' => 1,
            'minutesbefore' => 15, 'notifyhoursbefore' => 48, 'maxupcomingevents' => 5, 'maxrecordings' => 7,
            'recordingsorder' => 'ASC', 'autosynchours' => 3, 'completionrecordings' => 2, 'completionwatchpercent' => 60,
            'completionpractice' => 4, 'attendanceenabled' => 1, 'sessionwindowbefore' => 20, 'sessionwindowafter' => 25,
            'timezone' => 'America/Sao_Paulo', 'guestallgroups' => 1, 'addmultiply' => 1, 'period' => 1,
            'days' => json_encode(['Mon' => '1', 'Wed' => '1']), 'eventdate' => $this->day('2030-03-04'),
            'eventenddate' => $this->day('2030-04-24'), 'starthour' => 8, 'startminute' => 0, 'endhour' => 9, 'endminute' => 30,
            'eventid' => 'ZXZlbnQ', 'creatoruserid' => $this->people['teacher']->id, 'creatoremail' => 'teacher@example.com',
            'recordingfilter' => 'Morning', 'lastsync' => 1700000000, 'stalealerttime' => 1700000000,
            'organisersince' => 1700000000,
        ]);
        $id = $this->googlemeet->id;
        $DB->insert_record('googlemeet_holidays', (object)['googlemeetid' => $id, 'name' => 'Break', 'timemodified' => 1,
            'startdate' => $this->day('2030-03-11'), 'enddate' => $this->day('2030-03-15')]);
        $DB->insert_record('googlemeet_cancelled', (object)['googlemeetid' => $id, 'cancelleddate' => $this->day('2030-03-20'),
            'reason' => 'Ill', 'timemodified' => 1]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $id]);
        $sessionid = $this->add_class((int)$id, time() - DAYSECS);
        $this->add_recording();
        $DB->insert_record('googlemeet_attendance', (object)['googlemeetid' => $id, 'eventid' => $sessionid,
            'userid' => $this->people['student']->id, 'timemodified' => 1]);
        // The description shows the first file; the second is only there.
        foreach (['board.txt' => 'intro', 'spare.txt' => 'intro', 'reading.txt' => 'attachment'] as $name => $area) {
            get_file_storage()->create_file_from_string(['contextid' => $this->context->id, 'component' => 'mod_googlemeet',
                'filearea' => $area, 'itemid' => 0, 'filepath' => '/', 'filename' => $name], $name);
        }
    }

    /**
     * Save the schedule of an activity as its form does, which makes its classes again.
     *
     * @param \stdClass $record Activity record.
     * @param \stdClass[] $holidays All its exclusion periods (name, startdate, enddate).
     * @param \stdClass[] $cancelled All its cancelled classes (cancelleddate, reason).
     * @param string|null $until Last day, null for the one it has.
     * @return void
     */
    protected function save_schedule(\stdClass $record, array $holidays, array $cancelled, ?string $until = null): void {
        $cm = get_coursemodule_from_instance('googlemeet', $record->id, $record->course, false, MUST_EXIST);
        $posted = ['coursemodule' => $cm->id, 'eventenddate' => $until ? $this->day($until) : $record->eventenddate,
            'holiday_repeats' => count($holidays), 'cancelled_repeats' => count($cancelled)];
        foreach (['name', 'startdate', 'enddate'] as $field) {
            $posted["holiday$field"] = array_column($holidays, $field);
        }
        foreach (['cancelleddate' => 'cancelleddate', 'cancelledreason' => 'reason'] as $field => $column) {
            $posted[$field] = array_column($cancelled, $column);
        }
        local\schedule::save_edited((object)($posted + (array)$record));
        rebuild_course_cache($record->course, true);
    }

    /**
     * Midnight of a day where the series is taught.
     *
     * @param string $day Y-m-d.
     * @return int
     */
    protected function day(string $day): int {
        return local\schedule_zone::at($day, 0, 0, 'America/Sao_Paulo');
    }

    /**
     * Rows of the table, as it sends them when only some fields were written.
     *
     * @param string[] $groups Keys of groups.
     * @param array $fields Fields that are not the suggested ones.
     * @return array[] Group id => fields.
     */
    protected function rows(array $groups, array $fields = []): array {
        $chosen = [];
        foreach ($groups as $group) {
            $chosen[$this->groups[$group]->id] = $this->groups[$group];
        }
        return array_map(
            static fn(array $row): array => $fields + $row,
            local\group_activities::suggest($this->stored(), $chosen)
        );
    }

    /**
     * The activity of a group in the set.
     *
     * @param string $group Key of a group.
     * @param int $strictness MUST_EXIST, or IGNORE_MISSING for null when there is none.
     * @return \stdClass|null
     */
    protected function of_group(string $group, int $strictness = MUST_EXIST): ?\stdClass {
        global $DB;
        $where = ['groupid' => $this->groups[$group]->id, 'groupset' => $this->stored()->groupset];
        return $DB->get_record('googlemeet', $where, '*', $strictness) ?: null;
    }
}
