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

namespace mod_googlemeet\form;

use mod_googlemeet\local\group_activities as activities;
use mod_googlemeet\local\group_choice;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\schedule_check;
use mod_googlemeet\local\schedule_zone;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The activities to add for the groups that have none: a section for each, filled in with what is suggested.
 *
 * Custom data: googlemeet (record of the first activity), cmid, availability (its access restrictions) and groups (the
 * ones without an activity, by id).
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class group_activities extends \moodleform {
    /**
     * Form elements.
     *
     * @return void
     */
    protected function definition(): void {
        global $CFG;

        $mform = $this->_form;
        $first = $this->_customdata['googlemeet'];
        $groups = $this->_customdata['groups'];
        $timezone = schedule_zone::written_schedule($first)->timezone;

        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $this->add_notes($timezone);
        if (count($groups) > 1) {
            $this->add_checkbox_controller(1);
        }

        $hours = array_map(static fn(int $hour): string => sprintf('%02d', $hour), range(0, 23));
        $minutes = array_map(static fn(int $minute): string => sprintf('%02d', $minute), range(0, 59));
        $datesin = ['timezone' => $timezone];
        $html = static fn(string $text) => $mform->createElement('html', '<div class="items-center">' . $text . '</div>');
        foreach (activities::suggest($first, $groups) as $groupid => $row) {
            $mform->addElement('header', "group_$groupid", format_string($groups[$groupid]->name));
            // Always open: "select all" would tick what nobody sees. The fields show once the group is ticked.
            $mform->setExpanded("group_$groupid");
            $mform->addElement(
                'advcheckbox',
                "add_$groupid",
                '',
                get_string('groupset_add_one', 'googlemeet'),
                // The style sheet does it: "select all" tells core's hideIf() nothing.
                ['group' => 1, 'class' => 'googlemeet-group-tick']
            );

            $mform->addElement('text', "name_$groupid", get_string('roomname', 'googlemeet'), ['size' => '50']);
            $mform->setType("name_$groupid", empty($CFG->formatstringstriptags) ? PARAM_CLEANHTML : PARAM_TEXT);

            $mform->addGroup([
                $mform->createElement('date_selector', "eventdate_$groupid", '', $datesin),
                $mform->createElement('html', '<div class="w-100"></div>'),
                $html(get_string('from', 'googlemeet')),
                $mform->createElement('select', "starthour_$groupid", get_string('hour', 'form'), $hours, false, true),
                $mform->createElement('select', "startminute_$groupid", get_string('minute', 'form'), $minutes, false, true),
                $html(get_string('to', 'googlemeet')),
                $mform->createElement('select', "endhour_$groupid", get_string('hour', 'form'), $hours, false, true),
                $mform->createElement('select', "endminute_$groupid", get_string('minute', 'form'), $minutes, false, true),
            ], schedule_check::TIME . "_$groupid", get_string('eventdate', 'googlemeet'), [''], false);

            if (!empty($first->addmultiply)) {
                $days = [];
                foreach (self::weekdays() as $day => $label) {
                    $days[] = $mform->createElement('checkbox', "days_{$groupid}[$day]", '', $label);
                }
                $mform->addGroup(
                    $days,
                    schedule_check::DAYS . "_$groupid",
                    get_string('repeaton', 'googlemeet'),
                    ['&nbsp;&nbsp;&nbsp;'],
                    false
                );
                $mform->addGroup(
                    [$mform->createElement('date_selector', "eventenddate_$groupid", '', $datesin)],
                    schedule_check::UNTIL . "_$groupid",
                    get_string('repeatuntil', 'googlemeet'),
                    [''],
                    false
                );
            }
            foreach ($row as $field => $value) {
                $mform->setDefault("{$field}_$groupid", $value);
            }
        }
        $this->add_action_buttons(true, get_string('groupset_add_send', 'googlemeet'));
    }

    /**
     * What is copied, what is not, and what to look at before.
     *
     * @param string $timezone Timezone of the dates.
     * @return void
     */
    private function add_notes(string $timezone): void {
        global $OUTPUT;

        $mform = $this->_form;
        $first = $this->_customdata['googlemeet'];
        $name = format_string($first->name);
        $mform->addElement('static', 'note_copied', '', get_string('groupset_copied', 'googlemeet', $name));
        if ($timezone !== schedule_zone::of_user()) {
            $mform->addElement('static', 'note_timezone', '', get_string('scheduletimezone', 'googlemeet', (object)[
                'schedule' => \core_date::get_localised_timezone($timezone),
                'yours' => \core_date::get_localised_timezone(schedule_zone::of_user()),
            ]));
        }
        $own = group_fence::group_of($first);
        $warnings = [];
        if ($own === group_fence::EVERYBODY) {
            $warning = get_string('groupset_foreverybody', 'googlemeet', $name);
            if (!group_choice::has_history($first)) {
                $settings = new \moodle_url('/course/modedit.php', ['update' => $this->_customdata['cmid'], 'return' => 1]);
                $warning .= ' ' . get_string('groupset_foreverybody_choose', 'googlemeet', $settings->out());
            }
            $warnings['note_everybody'] = $warning;
        }
        if (activities::names_others((string)$this->_customdata['availability'], $own)) {
            $warnings['note_restricted'] = get_string('groupset_restricted', 'googlemeet');
        }
        $followers = activities::followers($first);
        if ($followers) {
            $warnings['note_followers'] = get_string('groupset_followers', 'googlemeet', implode(', ', $followers));
        }
        foreach ($warnings as $field => $warning) {
            $html = $OUTPUT->notification($warning, \core\output\notification::NOTIFY_WARNING, false);
            $mform->addElement('static', $field, '', $html);
        }
    }

    /**
     * The days of the week, from the one the calendar of the site starts on.
     *
     * @return string[] Day as the schedule names it => its name.
     */
    private static function weekdays(): array {
        $days = [
            'Mon' => get_string('monday', 'calendar'),
            'Tue' => get_string('tuesday', 'calendar'),
            'Wed' => get_string('wednesday', 'calendar'),
            'Thu' => get_string('thursday', 'calendar'),
            'Fri' => get_string('friday', 'calendar'),
            'Sat' => get_string('saturday', 'calendar'),
        ];
        $sunday = ['Sun' => get_string('sunday', 'calendar')];
        return \mod_googlemeet\local\schedule::week_starts_on_sunday() ? $sunday + $days : $days + $sunday;
    }

    /**
     * The rows somebody ticked.
     *
     * @param array $data What the form posts.
     * @return array[] Group id => fields, for {@see activities::add()}.
     */
    public function rows(array $data): array {
        $rows = [];
        foreach (array_keys($this->_customdata['groups']) as $groupid) {
            if (empty($data["add_$groupid"])) {
                continue;
            }
            $row = ['name' => (string)($data["name_$groupid"] ?? '')];
            foreach (['eventdate', 'starthour', 'startminute', 'endhour', 'endminute'] as $field) {
                $row[$field] = (int)($data["{$field}_$groupid"] ?? 0);
            }
            if (!empty($this->_customdata['googlemeet']->addmultiply)) {
                $row['days'] = array_filter((array)($data["days_$groupid"] ?? []));
                $row['eventenddate'] = (int)($data["eventenddate_$groupid"] ?? 0);
            }
            $rows[$groupid] = $row;
        }
        return $rows;
    }

    /**
     * Every ticked row is checked before anything is added.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return string[] Field => error.
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $rows = $this->rows($data);
        if (!$rows) {
            $errors['add_' . array_key_first($this->_customdata['groups'])] = get_string('groupset_none', 'googlemeet');
        }
        foreach (activities::errors($this->_customdata['googlemeet'], $rows) as $groupid => $wrong) {
            foreach ($wrong as $field => $why) {
                $errors["{$field}_$groupid"] = $why;
            }
        }
        return $errors;
    }
}
