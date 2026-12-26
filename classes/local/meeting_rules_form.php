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

/**
 * The "Meeting rules" of an activity as form fields: what its room does by itself, and who may come in.
 *
 * The settings form of the activity shows them, and so do the room settings of an organiser who cannot open it
 * ({@see room_settings}). They act on the organiser's room and account: other teachers read them as text.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_rules_form {
    /**
     * Add the section, while the activity holds the event of its room.
     *
     * @param \MoodleQuickForm $mform Form.
     * @param \stdClass|null $stored Activity record, null for a new one.
     * @param bool $getsroom Whether a new activity will get a room of its own.
     * @return void
     */
    public static function add(\MoodleQuickForm $mform, ?\stdClass $stored, bool $getsroom = false): void {
        $enabled = meeting_rules::enabled();
        if ($stored ? !meeting_rules::offered($stored) : !($getsroom && $enabled)) {
            return;
        }
        $mform->addElement('header', 'headermeetingrules', get_string('meetingrules', 'googlemeet'));
        if ($stored && meeting_rules::ruled_elsewhere($stored)) {
            $mform->addElement('static', 'meetingrules_elsewhere', '', get_string('meetingrules_elsewhere', 'googlemeet'));
            return;
        }
        $rows = $stored ? meeting_rules::rows((int)$stored->id) : [];
        $choices = $stored ? meeting_rules::choices((int)$stored->id) : [];
        $mform->setExpanded('headermeetingrules', (bool)$rows);
        if ($stored && !creator::may_change_source($stored)) {
            self::add_as_text($mform, $stored, $choices);
            return;
        }
        if (meeting_rules::site_enabled()) {
            $options = meeting_rules::options('recording');
            $mform->addElement('select', 'meetingrule_recording', meeting_rules::label('recording'), $options);
            $mform->addHelpButton('meetingrule_recording', 'meetingrule_recording', 'googlemeet');
            self::add_state($mform, 'recording', $rows, $stored);
            $mform->addElement('select', 'meetingrule_transcription', meeting_rules::label('transcription'), $options);
            $mform->addHelpButton('meetingrule_transcription', 'meetingrule_transcription', 'googlemeet');
            self::add_state($mform, 'transcription', $rows, $stored);
            $mform->addElement('select', 'meetingrule_notes', meeting_rules::label('notes'), $options);
            $mform->addHelpButton('meetingrule_notes', 'meetingrule_notes', 'googlemeet');
            self::add_state($mform, 'notes', $rows, $stored);
        }
        if (meeting_guests::site_enabled()) {
            $options = meeting_rules::options(meeting_rules::ACCESS);
            $mform->addElement('select', 'meetingrule_access', meeting_rules::label(meeting_rules::ACCESS), $options);
            $mform->addHelpButton('meetingrule_access', 'meetingrule_access', 'googlemeet');
            self::add_state($mform, meeting_rules::ACCESS, $rows, $stored);
            $others = $stored ? meeting_rules::others_in_room($stored) : 0;
            if ($others) {
                $warning = get_string('meetingaccess_others', 'googlemeet', $others);
                $mform->addElement('static', 'meetingaccess_others', '', $warning);
            }
            self::add_all_groups($mform, $stored);
        }
        foreach ($enabled as $rule) {
            $mform->setDefault(meeting_rules::FIELD . $rule, $choices[$rule] ?? meeting_rules::KEEP);
        }
    }

    /**
     * The choice to invite also the teachers who see all groups, where the activity is, or may be given, to one.
     *
     * @param \MoodleQuickForm $mform Form.
     * @param \stdClass|null $stored Activity record, null for a new one.
     * @return void
     */
    private static function add_all_groups(\MoodleQuickForm $mform, ?\stdClass $stored): void {
        $haschoice = $mform->elementExists('groupid');
        if (!$haschoice && (!$stored || group_fence::group_of($stored) === group_fence::EVERYBODY)) {
            return;
        }
        $mform->addElement('advcheckbox', 'guestallgroups', '', get_string('guestallgroups', 'googlemeet'));
        $mform->addHelpButton('guestallgroups', 'guestallgroups', 'googlemeet');
        $mform->setDefault('guestallgroups', (int)($stored->guestallgroups ?? 0));
        $mform->hideIf('guestallgroups', 'meetingrule_access', 'neq', meeting_rules::ON);
        if ($haschoice) {
            $mform->hideIf('guestallgroups', 'groupid', 'eq', group_fence::EVERYBODY);
        }
    }

    /**
     * The rules as text, for a teacher who may not change them.
     *
     * @param \MoodleQuickForm $mform Form.
     * @param \stdClass $stored Activity record.
     * @param string[] $choices Rule => choice.
     * @return void
     */
    private static function add_as_text(\MoodleQuickForm $mform, \stdClass $stored, array $choices): void {
        $mform->addElement('static', 'meetingrules_readonly', '', get_string('meetingrules_readonly', 'googlemeet'));
        foreach (meeting_rules::enabled() as $rule) {
            $chosen = meeting_rules::options($rule)[$choices[$rule]];
            $mform->addElement('static', "meetingrules_{$rule}", meeting_rules::label($rule), $chosen);
        }
        if (
            !empty($stored->guestallgroups) && $choices[meeting_rules::ACCESS] === meeting_rules::ON
                && group_fence::group_of($stored) !== group_fence::EVERYBODY
        ) {
            $mform->addElement('static', 'meetingrules_allgroups', '', get_string('guestallgroups', 'googlemeet'));
        }
    }

    /**
     * Say under a rule what is known of it.
     *
     * @param \MoodleQuickForm $mform Form.
     * @param string $rule Rule.
     * @param \stdClass[] $rows Rows of the activity, by rule.
     * @param \stdClass|null $stored Activity record, null for a new one.
     * @return void
     */
    private static function add_state(\MoodleQuickForm $mform, string $rule, array $rows, ?\stdClass $stored): void {
        if (!$stored || !isset($rows[$rule])) {
            return;
        }
        $text = $rule === meeting_rules::ACCESS
            ? meeting_guests::state($stored, $rows[$rule]) : meeting_rules::state($rows[$rule]);
        $mform->addElement('static', "meetingrules_state_{$rule}", '', $text);
    }
}
