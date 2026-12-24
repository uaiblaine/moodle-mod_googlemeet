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

use mod_googlemeet\client;
use mod_googlemeet\helper;
use mod_googlemeet\local\attendance\meet_api_source;
use mod_googlemeet\local\attendance\scope;
use mod_googlemeet\local\attendance\scope_exception;
use mod_googlemeet\task\apply_meeting_rules;
use stdClass;

/**
 * What a Google Meet room does by itself: recording, transcription and notes with Gemini.
 *
 * The rules record people in the organiser's name and in the organiser's room, so only the organiser or a site
 * administrator changes them ({@see self::denied()}), only in an activity that holds a Calendar event (a copy keeps
 * the address of the room and not the event), and only in one activity per room ({@see self::ruled_elsewhere()}): two
 * must not dispute it.
 *
 * googlemeet_rules has a row per rule somebody chose. An adhoc task writes it to the room as the organiser and
 * reads the room again: the status is what Google shows, not what was sent. Before its first write a rule keeps
 * the value found there, and "Do not change", a new room, a new organiser or the end of the activity puts it back,
 * unless somebody changed it in Google meanwhile.
 *
 * Two locks: one per room, held by a task while it talks to Google, so that what is taken back and what is written
 * never cross; and short ones around the rows ({@see self::locked()}), the only ones a save takes.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_rules {
    /** @var string[] Rule => its setting in the room (path in SpaceConfig of the Meet REST API). */
    public const RULES = [
        'recording' => 'artifactConfig.recordingConfig.autoRecordingGeneration',
        'transcription' => 'artifactConfig.transcriptionConfig.autoTranscriptionGeneration',
        'notes' => 'artifactConfig.smartNotesConfig.autoSmartNotesGeneration',
    ];

    /** @var string DB table. */
    public const TABLE = 'googlemeet_rules';

    /** @var string Prefix of the form fields, followed by the rule. */
    public const FIELD = 'meetingrule_';

    /** @var string Choice: the plugin leaves the room as it is. */
    public const KEEP = '';

    /** @var string Choice: on. */
    public const ON = 'on';

    /** @var string Choice: off. */
    public const OFF = 'off';

    /** @var string Stored for {@see self::KEEP} while the value found before still has to be put back. */
    private const UNDO = 'undo';

    /** @var string Status: the task has not run. */
    public const WAITING = 'waiting';

    /** @var string Status: the room shows it. */
    public const APPLIED = 'applied';

    /** @var string Status: Google did not accept it. */
    public const REFUSED = 'refused';

    /** @var string Status: the organiser has not granted the permission to change rooms. */
    public const NOPERMISSION = 'nopermission';

    /** @var string Status: the organiser's account cannot be used ({@see creator::problem()}). */
    public const FAILED = 'failed';

    /** @var callable|null Test seam: fn(): client, called as the impersonated organiser. */
    private static $clientfactory = null;

    /**
     * Override how the organiser's Google client is built (PHPUnit only).
     *
     * @param callable|null $factory fn(): client, null restores the default.
     * @return void
     */
    public static function set_client_factory(?callable $factory): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('meeting_rules::set_client_factory() is for unit tests only.');
        }
        self::$clientfactory = $factory;
    }

    /**
     * Whether the site lets activities change their rooms. Switching it off leaves the rooms as they are.
     *
     * @return bool
     */
    public static function site_enabled(): bool {
        return !empty(get_config('googlemeet', 'meetingrules'));
    }

    /**
     * Whether an activity can have rules: the site allows them, and it has a room and the event that made it.
     *
     * @param stdClass $googlemeet Activity record (eventid, url).
     * @return bool
     */
    public static function offered(stdClass $googlemeet): bool {
        return self::site_enabled() && !empty($googlemeet->eventid) && self::code($googlemeet) !== '';
    }

    /**
     * Whether another activity of the same organiser already has rules for this activity's room.
     *
     * Only the same organiser counts: Google takes a rule from nobody else, so an address pasted into somebody
     * else's activity must not close the room to its owner. An activity that has rules keeps them, whoever else does.
     *
     * @param stdClass $googlemeet Activity record (id, url, creatoremail).
     * @return bool
     */
    public static function ruled_elsewhere(stdClass $googlemeet): bool {
        $ids = self::activities_with_rules($googlemeet);
        return $ids && !in_array((int)$googlemeet->id, $ids, true);
    }

    /**
     * The activities that have rules for a room.
     *
     * @param stdClass $room Activity record, or the room and organiser in a task's data (url, creatoremail).
     * @return int[] Activity ids.
     */
    private static function activities_with_rules(stdClass $room): array {
        global $DB;
        $code = self::code($room);
        if ($code === '') {
            return [];
        }
        $candidates = $DB->get_records_sql(
            'SELECT g.id, g.url, g.creatoremail
               FROM {googlemeet} g
              WHERE ' . $DB->sql_like('g.url', ':code', false) . '
                    AND EXISTS (SELECT 1 FROM {' . self::TABLE . '} r WHERE r.googlemeetid = g.id)',
            ['code' => '%' . $DB->sql_like_escape($code) . '%']
        );
        $same = array_filter($candidates, static fn(stdClass $other): bool => self::same_room($other, $room));
        return array_map('intval', array_keys($same));
    }

    /**
     * The meeting code of an activity's room.
     *
     * @param stdClass $googlemeet Activity record (url).
     * @return string '' for none.
     */
    private static function code(stdClass $googlemeet): string {
        return (string)client::extract_meeting_code((string)($googlemeet->url ?? ''));
    }

    /**
     * The options of a rule.
     *
     * @return string[] Choice => label.
     */
    public static function options(): array {
        return [
            self::KEEP => get_string('meetingrule_keep', 'googlemeet'),
            self::ON => get_string('meetingrule_on', 'googlemeet'),
            self::OFF => get_string('meetingrule_off', 'googlemeet'),
        ];
    }

    /**
     * The name of a rule.
     *
     * @param string $rule Key of {@see self::RULES}.
     * @return string
     */
    public static function label(string $rule): string {
        return match ($rule) {
            'recording' => get_string('meetingrule_recording', 'googlemeet'),
            'transcription' => get_string('meetingrule_transcription', 'googlemeet'),
            'notes' => get_string('meetingrule_notes', 'googlemeet'),
        };
    }

    /**
     * The rows of an activity.
     *
     * @param int $googlemeetid Activity id.
     * @return stdClass[] Rule => row.
     */
    public static function rows(int $googlemeetid): array {
        global $DB;
        $rows = array_column($DB->get_records(self::TABLE, ['googlemeetid' => $googlemeetid], 'id'), null, 'rule');
        return array_intersect_key($rows, self::RULES);
    }

    /**
     * What was chosen for each rule.
     *
     * @param int $googlemeetid Activity id.
     * @return string[] Rule => choice, every rule present.
     */
    public static function choices(int $googlemeetid): array {
        $choices = array_fill_keys(array_keys(self::RULES), self::KEEP);
        foreach (self::rows($googlemeetid) as $rule => $row) {
            $choices[$rule] = self::choice($row);
        }
        return $choices;
    }

    /**
     * What is known of a chosen rule, for who may change it.
     *
     * @param stdClass $row Row.
     * @return string Plain text.
     */
    public static function state(stdClass $row): string {
        $when = userdate((int)$row->timechecked, get_string('strftimedatetimeshort', 'langconfig'));
        return match ((string)$row->status) {
            self::APPLIED => get_string('meetingrule_state_applied', 'googlemeet', $when),
            self::REFUSED => get_string('meetingrule_state_refused', 'googlemeet'),
            self::NOPERMISSION => get_string('meetingrule_state_nopermission', 'googlemeet'),
            self::FAILED => get_string('meetingrule_state_failed', 'googlemeet'),
            default => get_string('meetingrule_state_waiting', 'googlemeet'),
        };
    }

    /**
     * What the activity page tells the people who may change the rules about the ones that are not in force.
     *
     * The organiser gets the link that grants the permission: nobody else can. One who has no link at all is asked to log
     * in by the page itself, as for {@see scope::relink_notice()}.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @return string HTML, '' when there is nothing to say.
     */
    public static function notice(stdClass $googlemeet, \context_module $context): string {
        global $OUTPUT, $USER;

        if (
            !self::offered($googlemeet) || !has_capability('moodle/course:manageactivities', $context)
                || !creator::may_change_source($googlemeet)
        ) {
            return '';
        }
        $bystatus = [];
        foreach (self::rows((int)$googlemeet->id) as $rule => $row) {
            $bystatus[$row->status][] = self::label($rule);
        }
        $html = '';
        $mine = creator::is_creator($googlemeet, $USER);
        if (isset($bystatus[self::NOPERMISSION]) && (!$mine || scope::has_link((int)$USER->id))) {
            $url = new \moodle_url('/mod/googlemeet/attendance.php', ['id' => $context->instanceid, 'action' => 'relink',
                'sesskey' => sesskey()]);
            $html .= $OUTPUT->notification(
                $mine ? get_string('meetingrules_relink', 'googlemeet', $url->out())
                    : get_string('meetingrules_relink_organiser', 'googlemeet', s((string)$googlemeet->creatoremail)),
                \core\output\notification::NOTIFY_WARNING
            );
        }
        if (isset($bystatus[self::REFUSED])) {
            $html .= $OUTPUT->notification(
                get_string('meetingrules_refused', 'googlemeet', implode(', ', $bystatus[self::REFUSED])),
                \core\output\notification::NOTIFY_WARNING
            );
        }
        if (isset($bystatus[self::FAILED])) {
            $html .= $OUTPUT->notification(
                get_string('meetingrules_failed', 'googlemeet', s((string)$googlemeet->creatoremail)),
                \core\output\notification::NOTIFY_WARNING
            );
        }
        return $html;
    }

    /**
     * The choice a row stands for.
     *
     * @param stdClass $row Row.
     * @return string KEEP, ON or OFF.
     */
    private static function choice(stdClass $row): string {
        return $row->choice === self::UNDO ? self::KEEP : (string)$row->choice;
    }

    /**
     * The rules among $posted that the current user may not change as asked.
     *
     * The form shows them read-only to other teachers; this is asked by its validation and again by the save, for a
     * caller that skips it. A save that names the editor as the new organiser is about their own room, which the
     * activity does not have yet: nothing is stored for it ({@see self::save()}).
     *
     * @param stdClass|null $stored Activity record before the save, null for a new one, whose organiser is who saves it.
     * @param array $posted Fields being saved; a rule that is absent is unchanged.
     * @return string[] Field names, empty when the save may go on.
     */
    public static function denied(?stdClass $stored, array $posted): array {
        $choices = $stored ? self::choices((int)$stored->id) : [];
        $maychange = !$stored || creator::may_change_source($stored);
        $denied = [];
        foreach (array_keys(self::RULES) as $rule) {
            $field = self::FIELD . $rule;
            if (!array_key_exists($field, $posted)) {
                continue;
            }
            $value = $posted[$field];
            $known = is_string($value) && in_array($value, [self::KEEP, self::ON, self::OFF], true);
            if (!$known || (!$maychange && $value !== $choices[$rule])) {
                $denied[] = $field;
            }
        }
        return $denied;
    }

    /**
     * Store the rules of an activity that was just saved, and queue what Google has to be told.
     *
     * A save with a rule that is not in force sends it again, changed or not: that is how somebody retries one Google
     * refused before a licence was bought.
     *
     * @param int $googlemeetid Activity id.
     * @param array $posted Fields that were saved, already checked with {@see self::denied()}.
     * @return void
     */
    public static function save(int $googlemeetid, array $posted): void {
        global $DB;

        $googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid], '*', MUST_EXIST);
        $chosen = [];
        foreach (array_keys(self::RULES) as $rule) {
            if (isset($posted[self::FIELD . $rule])) {
                $chosen[$rule] = $posted[self::FIELD . $rule];
            }
        }
        if (!$chosen || !self::offered($googlemeet)) {
            return;
        }
        // Two activities saved at once do not both get the room.
        $tell = self::locked('room_' . self::code($googlemeet), static function () use ($googlemeet, $chosen): bool {
            $id = (int)$googlemeet->id;
            return !self::ruled_elsewhere($googlemeet)
                && self::locked('activity_' . $id, static fn(): bool => self::store($id, $chosen));
        });
        if ($tell) {
            self::queue(['googlemeetid' => $googlemeetid]);
        }
    }

    /**
     * Let go of the room of an activity about to be saved with another one, or with another organiser.
     *
     * Asked before the new address is stored: rows of the old room beside a new address would put the old room's values
     * in the new one, and nothing would put the old one back.
     *
     * @param stdClass $before Activity record before the save.
     * @param array $posted Fields being saved, already checked with {@see self::denied()}.
     * @return array The same fields, with the choices of the rules they leave out, for {@see self::save()}.
     */
    public static function change_room(stdClass $before, array $posted): array {
        $after = (object)(array_intersect_key($posted, ['url' => true, 'creatoremail' => true]) + (array)$before);
        if (self::same_room($before, $after)) {
            return $posted;
        }
        foreach (self::choices((int)$before->id) as $rule => $choice) {
            $posted += [self::FIELD . $rule => $choice];
        }
        self::release($before);
        return $posted;
    }

    /**
     * Write the rows of the rules chosen in a save.
     *
     * @param int $googlemeetid Activity id.
     * @param string[] $chosen Rule => KEEP, ON or OFF.
     * @return bool Whether Google has to be told something.
     */
    private static function store(int $googlemeetid, array $chosen): bool {
        global $DB;
        $rows = self::rows($googlemeetid);
        $tell = false;
        foreach ($chosen as $rule => $choice) {
            $row = $rows[$rule] ?? null;
            $same = $choice === ($row ? self::choice($row) : self::KEEP);
            if ($same && (!$row || $row->status === self::APPLIED)) {
                continue;
            }
            if (!$row) {
                $DB->insert_record(self::TABLE, (object)['googlemeetid' => $googlemeetid, 'rule' => $rule, 'choice' => $choice,
                    'status' => self::WAITING, 'timemodified' => time()]);
            } else if ($choice === self::KEEP && $row->written === null) {
                // Nothing was ever written: there is nothing to put back, and nothing to tell.
                $DB->delete_records(self::TABLE, ['id' => $row->id]);
                continue;
            } else {
                $values = ['id' => $row->id, 'status' => self::WAITING];
                if (!$same) {
                    $values += ['choice' => $choice === self::KEEP ? self::UNDO : $choice, 'timemodified' => time()];
                }
                $DB->update_record(self::TABLE, (object)$values);
            }
            $tell = true;
        }
        return $tell;
    }

    /**
     * Do something with rows that nobody else may change meanwhile.
     *
     * Never held while Google is asked, so whoever waits for it waits for a few queries. The lock of a room is taken
     * before the lock of an activity, never after.
     *
     * @param string $what activity_<id> for the rows of an activity, room_<code> for which activity has the room.
     * @param callable $callback fn(): mixed.
     * @return mixed What the callback returns.
     */
    private static function locked(string $what, callable $callback) {
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('rulesrows_' . $what, 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether two records of an activity are about the same room of the same account.
     *
     * @param stdClass $a Record.
     * @param stdClass $b Record.
     * @return bool
     */
    private static function same_room(stdClass $a, stdClass $b): bool {
        return self::code($a) === self::code($b)
            && creator::same_email((string)($a->creatoremail ?? ''), (string)($b->creatoremail ?? ''));
    }

    /**
     * Forget the rules of an activity and queue what puts its room back as it was found.
     *
     * The room and its organiser travel with the task: the activity may have others, or be gone, when it runs.
     *
     * @param stdClass $googlemeet Activity record whose room the rules were written to.
     * @return void
     */
    public static function release(stdClass $googlemeet): void {
        $undo = self::locked('activity_' . (int)$googlemeet->id, static function () use ($googlemeet): array {
            global $DB;
            $undo = [];
            foreach (self::rows((int)$googlemeet->id) as $rule => $row) {
                if ($row->written !== null) {
                    $undo[$rule] = ['found' => (string)$row->found, 'written' => $row->written];
                }
            }
            $DB->delete_records(self::TABLE, ['googlemeetid' => $googlemeet->id]);
            return $undo;
        });
        if ($undo) {
            self::queue([
                'googlemeetid' => (int)$googlemeet->id,
                'url' => (string)$googlemeet->url,
                'creatoruserid' => (int)$googlemeet->creatoruserid,
                'creatoremail' => (string)$googlemeet->creatoremail,
                'undo' => $undo,
            ]);
        }
    }

    /**
     * Queue the task. Never deduplicated: core matches a task already running, which may have read the rows before.
     *
     * @param array $data Custom data of {@see apply_meeting_rules}.
     * @return void
     */
    private static function queue(array $data): void {
        $task = new apply_meeting_rules();
        $task->set_component('mod_googlemeet');
        $task->set_custom_data($data);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Send again the rules that are not settled, now that their organiser has linked their Google account.
     *
     * @param int $userid Who linked their Google account.
     * @return void
     */
    public static function retry_for(int $userid): void {
        global $DB;
        $ids = $DB->get_fieldset_sql(
            'SELECT DISTINCT g.id
               FROM {googlemeet} g
               JOIN {' . self::TABLE . '} r ON r.googlemeetid = g.id
              WHERE r.status IN (:waiting, :nopermission, :failed) AND (g.creatoruserid = :userid OR g.creatoruserid = 0)',
            ['waiting' => self::WAITING, 'nopermission' => self::NOPERMISSION, 'failed' => self::FAILED, 'userid' => $userid]
        );
        foreach ($ids as $id) {
            $googlemeet = $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
            if (creator::is_creator($googlemeet, (object)['id' => $userid])) {
                $DB->set_field_select(
                    self::TABLE,
                    'status',
                    self::WAITING,
                    'googlemeetid = :id AND status IN (:nopermission, :failed)',
                    ['id' => $id, 'nopermission' => self::NOPERMISSION, 'failed' => self::FAILED]
                );
                self::queue(['googlemeetid' => (int)$id]);
            }
        }
    }

    /**
     * Run a queued change (body of {@see apply_meeting_rules}).
     *
     * @param stdClass $data Custom data written by {@see self::queue()}.
     * @return void
     * @throws \Throwable When Google may answer later: cron runs the task again.
     */
    public static function run(stdClass $data): void {
        global $DB;

        $id = ['id' => (int)$data->googlemeetid];
        $room = isset($data->undo) ? $data : $DB->get_record('googlemeet', $id);
        $code = $room ? self::code($room) : '';
        if ($code === '') {
            return;
        }
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('rules_' . $code, 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            if (isset($data->undo)) {
                self::undo($data);
                return;
            }
            // Read again: another room meanwhile is another lock, and the save that named it queued its own task.
            $googlemeet = $DB->get_record('googlemeet', $id);
            if ($googlemeet && self::offered($googlemeet) && self::code($googlemeet) === $code) {
                // A rule in force is left alone: nobody asked for it again, and Google may have a newer choice.
                $pending = static fn(stdClass $row): bool => $row->status !== self::APPLIED;
                self::apply($googlemeet, array_filter(self::rows($id['id']), $pending));
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Write to the room of an activity the rules that are not in force yet.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass[] $rows Rule => row.
     * @return void
     */
    private static function apply(stdClass $googlemeet, array $rows): void {
        if (creator::problem($googlemeet, creator::resolve($googlemeet)) !== '') {
            // Somebody who left the course no longer decides what its room does: they only take back.
            foreach ($rows as $rule => $row) {
                if ($row->choice !== self::UNDO) {
                    self::settle($row, self::FAILED);
                    unset($rows[$rule]);
                }
            }
        }
        if (!$rows) {
            return;
        }
        $status = self::as_organiser($googlemeet, function (meet_api_source $meet) use ($googlemeet, &$rows): void {
            $room = $meet->get_space(self::code($googlemeet));
            foreach ($rows as $rule => $row) {
                if ($row->choice === self::UNDO) {
                    $done = self::put_back($meet, $room, $rule, (string)$row->found, (string)$row->written);
                    $done ? self::settle($row, null) : self::refuse($googlemeet, $row, $rule);
                } else {
                    $room = self::put($meet, $room, $googlemeet, $row, $rule);
                }
                unset($rows[$rule]);
            }
        });
        foreach ($status !== '' ? $rows : [] as $rule => $row) {
            $status === self::REFUSED ? self::refuse($googlemeet, $row, $rule) : self::settle($row, $status);
        }
    }

    /**
     * Give a setting the value somebody chose.
     *
     * What is sent is recorded before it is sent: an answer that never comes may still have changed the room. Until
     * the room is seen with the new value, it may have that one or the one the plugin wrote before. When Google says
     * no, for the permission or anything else, the room has what it had and the record goes back.
     *
     * @param meet_api_source $meet Meet REST API as the organiser.
     * @param stdClass $room Room as Google showed it.
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $row Row, whose choice is ON or OFF.
     * @param string $rule Rule.
     * @return stdClass The room as Google shows it now.
     */
    private static function put(
        meet_api_source $meet,
        stdClass $room,
        stdClass $googlemeet,
        stdClass $row,
        string $rule
    ): stdClass {
        $wanted = strtoupper($row->choice);
        $found = $row->written === null ? self::value($room, $rule) : $row->found;
        $sent = self::values((string)$row->written);
        if (self::value($room, $rule) !== $wanted) {
            $sent = array_unique([...$sent, $wanted]);
            if (!self::record($row, implode(',', $sent), $found)) {
                // Chosen again, or gone, since it was read: nothing is sent, and that save queued its own task.
                return $room;
            }
            $accepted = false;
            try {
                $accepted = self::write($meet, $room, $rule, $wanted);
            } catch (scope_exception $e) {
                self::note($row, $row->written, $row->found);
                throw $e;
            }
            if (!$accepted) {
                self::note($row, $row->written, $row->found);
                self::refuse($googlemeet, $row, $rule);
                return $room;
            }
            $room = $meet->get_space(self::code($googlemeet));
        }
        if (self::value($room, $rule) !== $wanted) {
            self::refuse($googlemeet, $row, $rule);
            return $room;
        }
        // A value the plugin did not send came from a person: nothing of the plugin's is left to put back.
        $ours = in_array($wanted, $sent, true);
        self::note($row, $ours ? $wanted : null, $ours ? $found : null);
        self::settle($row, self::APPLIED);
        return $room;
    }

    /**
     * Record what is about to be sent, unless somebody chose something else since the row was read.
     *
     * @param stdClass $row Row as it was read.
     * @param string $written Values the plugin wrote and the room may have, separated by a comma.
     * @param string $found Value found before the first of them.
     * @return bool False when the row is not the one that was read any more, and nothing may be sent.
     */
    private static function record(stdClass $row, string $written, string $found): bool {
        return self::locked('activity_' . $row->googlemeetid, static function () use ($row, $written, $found): bool {
            global $DB;
            $asread = ['id' => $row->id, 'choice' => $row->choice, 'timemodified' => $row->timemodified];
            if (!$DB->record_exists(self::TABLE, $asread)) {
                return false;
            }
            $DB->update_record(self::TABLE, (object)['id' => $row->id, 'written' => $written, 'found' => $found]);
            // A deletion whose transaction is still open is only seen after the update has waited for it.
            return $DB->record_exists(self::TABLE, $asread);
        });
    }

    /**
     * Record what the room is known to have, whatever was chosen meanwhile: only the task that holds the room says it.
     *
     * @param stdClass $row Row as it was read.
     * @param string|null $written Values the plugin wrote and the room may have, null for none.
     * @param string|null $found Value found before the first of them.
     * @return void
     */
    private static function note(stdClass $row, ?string $written, ?string $found): void {
        self::locked('activity_' . $row->googlemeetid, static function () use ($row, $written, $found): void {
            global $DB;
            $DB->update_record(self::TABLE, (object)['id' => $row->id, 'written' => $written, 'found' => $found]);
        });
    }

    /**
     * Put a room that was left back as it was found.
     *
     * @param stdClass $data Custom data written by {@see self::release()}.
     * @return void
     */
    private static function undo(stdClass $data): void {
        $undo = self::hand_over($data, array_intersect_key((array)$data->undo, self::RULES));
        if (!$undo) {
            return;
        }
        $status = self::as_organiser($data, function (meet_api_source $meet) use ($data, $undo): void {
            try {
                $room = $meet->get_space(self::code($data));
            } catch (\core\oauth2\rest_exception $e) {
                if (preg_match('/\b(404|410)\s*:/', $e->getMessage())) {
                    // The room is gone, and what was written to it with it.
                    return;
                }
                throw $e;
            }
            foreach ($undo as $rule => $values) {
                if (!self::put_back($meet, $room, $rule, $values->found, $values->written)) {
                    self::log_not_undone($data, $rule);
                }
            }
        });
        if ($status !== '') {
            self::log_not_undone($data, '');
        }
    }

    /**
     * Leave what has to be undone to the activity that has the room now.
     *
     * An activity back from the recycle bin, or given its first room again, may be served before the room it left is.
     * What it finds there is then what the plugin wrote: it takes over the value found before that, and puts it back
     * when its own rule ends. When it found something else, a person had changed the room: there is nothing left to undo.
     *
     * @param stdClass $data Custom data written by {@see self::release()}.
     * @param stdClass[] $undo Rule => found and written.
     * @return stdClass[] The part no activity answers for.
     */
    private static function hand_over(stdClass $data, array $undo): array {
        foreach (self::activities_with_rules($data) as $googlemeetid) {
            $undo = self::locked('activity_' . $googlemeetid, static function () use ($googlemeetid, $undo): array {
                global $DB;
                foreach (array_intersect_key(self::rows($googlemeetid), $undo) as $rule => $row) {
                    $left = self::values($undo[$rule]->written);
                    $applied = $row->status === self::APPLIED;
                    $own = self::values((string)$row->written);
                    // The value the room had when this activity first looked at it, null when it has not.
                    $seen = $own ? (string)$row->found : ($applied ? strtoupper($row->choice) : null);
                    if ($seen === null || in_array($seen, $left, true)) {
                        $written = $applied ? ($own ?: [$seen]) : array_unique([...$own, ...$left]);
                        $DB->update_record(self::TABLE, (object)['id' => $row->id, 'found' => $undo[$rule]->found,
                            'written' => implode(',', $written)]);
                    }
                    unset($undo[$rule]);
                }
                return $undo;
            });
        }
        return $undo;
    }

    /**
     * The values of the field "written".
     *
     * @param string $written Values separated by a comma.
     * @return string[]
     */
    private static function values(string $written): array {
        return $written === '' ? [] : explode(',', $written);
    }

    /**
     * Give a setting the value it had, unless it no longer has one the plugin wrote.
     *
     * @param meet_api_source $meet Meet REST API as the organiser.
     * @param stdClass $room Room as Google showed it.
     * @param string $rule Rule.
     * @param string $found Value found before the first write, '' when the room showed none.
     * @param string $written Values the plugin wrote and the room may have.
     * @return bool False when Google did not accept it.
     */
    private static function put_back(meet_api_source $meet, stdClass $room, string $rule, string $found, string $written): bool {
        $now = self::value($room, $rule);
        return !in_array($now, self::values($written), true) || $now === $found || self::write($meet, $room, $rule, $found);
    }

    /**
     * Write one setting of a room.
     *
     * @param meet_api_source $meet Meet REST API as the organiser.
     * @param stdClass $room Room as Google showed it.
     * @param string $rule Rule.
     * @param string $value ON, OFF, or '' for the organisation's default.
     * @return bool False when Google did not accept it.
     * @throws \Throwable When Google is out of reach, or the permission is missing.
     */
    private static function write(meet_api_source $meet, stdClass $room, string $rule, string $value): bool {
        try {
            $meet->patch_space((string)($room->name ?? ''), self::RULES[$rule], $value);
            return true;
        } catch (scope_exception $e) {
            throw $e;
        } catch (\Exception $e) {
            if (helper::is_infrastructure_error($e)) {
                throw $e;
            }
            mtrace('mod_googlemeet rules: ' . $rule . ' refused: ' . log_text::one_line($e->getMessage()));
            return false;
        }
    }

    /**
     * What a room shows for a rule.
     *
     * @param stdClass $room Room as Google answered it.
     * @param string $rule Rule.
     * @return string ON, OFF, or '' when it shows neither.
     */
    private static function value(stdClass $room, string $rule): string {
        $value = $room->config ?? null;
        foreach (explode('.', self::RULES[$rule]) as $key) {
            $value = is_object($value) ? ($value->$key ?? null) : null;
        }
        return in_array($value, ['ON', 'OFF'], true) ? $value : '';
    }

    /**
     * Record the state of a rule, unless somebody chose something else while Google was being asked.
     *
     * @param stdClass $row Row as it was read.
     * @param string|null $status New status, null to forget the rule.
     * @return void
     */
    private static function settle(stdClass $row, ?string $status): void {
        global $DB;
        $same = 'id = :id AND choice = :choice AND timemodified = :timemodified';
        $params = ['id' => $row->id, 'choice' => $row->choice, 'timemodified' => $row->timemodified];
        if ($status === null) {
            $DB->delete_records_select(self::TABLE, $same, $params);
            return;
        }
        $DB->execute(
            'UPDATE {' . self::TABLE . "} SET status = :status, timechecked = :now WHERE {$same}",
            $params + ['status' => $status, 'now' => time()]
        );
    }

    /**
     * Record that Google did not accept a rule.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $row Row as it was read.
     * @param string $rule Rule.
     * @return void
     */
    private static function refuse(stdClass $googlemeet, stdClass $row, string $rule): void {
        self::settle($row, self::REFUSED);
        self::log((int)$googlemeet->id, $rule, get_string('meetingrule_state_refused', 'googlemeet'));
    }

    /**
     * Record that a room that was left could not be put back, with its address: the activity may be gone.
     *
     * @param stdClass $data Custom data written by {@see self::release()}.
     * @param string $rule Rule, '' for all.
     * @return void
     */
    private static function log_not_undone(stdClass $data, string $rule): void {
        self::log((int)$data->googlemeetid, $rule, get_string('meetingrules_log_notundone', 'googlemeet', self::code($data)));
    }

    /**
     * Write a failure to the sync log, which the status page of the site reads.
     *
     * @param int $googlemeetid Activity id.
     * @param string $rule Rule, '' for all.
     * @param string $message What happened.
     * @return void
     */
    private static function log(int $googlemeetid, string $rule, string $message): void {
        $id = sync_log::start($googlemeetid, sync_log::KIND_RULES, sync_log::STATUS_RUNNING);
        sync_log::finish($id, sync_log::STATUS_ERROR, null, ($rule !== '' ? self::label($rule) . ': ' : '') . $message);
    }

    /**
     * Do something with the Meet REST API as the organiser of an activity.
     *
     * @param stdClass $googlemeet Activity record, or its organiser (creatoruserid, creatoremail) in a task's data.
     * @param callable $callback fn(meet_api_source $meet): void.
     * @return string '' when it was done, else the status that says why not.
     * @throws \Throwable When Google may answer later.
     */
    private static function as_organiser(stdClass $googlemeet, callable $callback): string {
        global $USER;

        $organiser = creator::resolve($googlemeet);
        if (!$organiser) {
            return self::FAILED;
        }
        // Until the room is asked for, what fails is the account.
        $status = self::FAILED;
        $impersonation = impersonation::begin($organiser);
        try {
            $client = self::$clientfactory !== null ? (self::$clientfactory)() : new client();
            if (!$client->enabled || !$client->check_login()) {
                return self::NOPERMISSION;
            }
            $email = (string)$client->get_email();
            if ($email === '') {
                throw new \core\oauth2\rest_exception('503: Google did not say which account is linked');
            }
            if (!creator::same_email($email, (string)$googlemeet->creatoremail)) {
                return self::FAILED;
            }
            if (!scope::settings_granted((int)$USER->id)) {
                return self::NOPERMISSION;
            }
            $meet = $client->get_attendance_source();
            $status = self::REFUSED;
            $callback($meet);
            return '';
        } catch (scope_exception $e) {
            scope::mark_settings_missing((int)$USER->id);
            return self::NOPERMISSION;
        } catch (\Exception $e) {
            if (helper::is_infrastructure_error($e)) {
                throw $e;
            }
            mtrace('mod_googlemeet rules: room ' . self::code($googlemeet) . ': ' . log_text::one_line($e->getMessage()));
            return $status;
        } finally {
            impersonation::end($impersonation);
        }
    }
}
