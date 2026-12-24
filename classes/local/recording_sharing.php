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
use mod_googlemeet\task\update_recording_sharing;
use stdClass;

/**
 * The "anyone with the link" permission of recording files on Google Drive.
 *
 * Students play a recording in Drive's embedded player, and they do not own the file, so with
 * googlemeet/makerecordingspublic the file is shared with whoever has the link. The permission follows the
 * rows: a file is shared while a recording students can see uses it, in any activity, and one this plugin
 * shared is taken back when none does. {@see self::settle()} is the only place that writes it. It decides
 * under a lock on the file, from rows read there, so a recording hidden while a sync is sharing it is taken
 * back by the task the hiding queued.
 *
 * googlemeet_recordings.timeshared is when this plugin shared the file, on every row of the file. Taken back,
 * it turns negative: the file passed {@see client::vouches_for_name()} once, so showing it again shares it
 * again even if the activity has another name by then.
 *
 * The write needs the organiser's Google account: a sync that already runs as the organiser writes directly
 * ({@see client::share_recordings()}); every other change queues {@see update_recording_sharing}.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class recording_sharing {
    /** @var string Id Drive gives the "anyone with the link" permission. */
    public const PERMISSION = 'anyoneWithLink';

    /** @var int Files handled by one task. */
    private const FILES_PER_TASK = 50;

    /** @var int Times one run settles a file whose recordings change while Drive is being called. */
    private const SETTLE_TRIES = 3;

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
            throw new \coding_exception('recording_sharing::set_client_factory() is for unit tests only.');
        }
        self::$clientfactory = $factory;
    }

    /**
     * Whether files are shared at all. Switching the setting off takes nothing back by itself.
     *
     * @return bool
     */
    public static function enabled(): bool {
        return !empty(get_config('googlemeet', 'makerecordingspublic'));
    }

    /**
     * What the rows say about each file: this is the whole decision of who needs it shared.
     *
     * @param string[] $driveids Drive ids.
     * @return array Drive id => ['wanted' => bool, students see a recording of it, 'given' => int, when this
     *     plugin shared it, 0 when it is not shared by the plugin now, 'before' => bool, it was at some time].
     */
    private static function state(array $driveids): array {
        global $DB;

        $state = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $driveids))), 500) as $chunk) {
            foreach ($chunk as $driveid) {
                $state[$driveid] = ['wanted' => false, 'given' => 0, 'before' => false];
            }
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            $rows = $DB->get_records_select(
                'googlemeet_recordings',
                "recordingid $insql",
                $params,
                '',
                'id, recordingid, visible, deleted, trashreason, timelinked, timeshared'
            );
            foreach ($rows as $row) {
                if (!isset($state[$row->recordingid])) {
                    continue;
                }
                $file = &$state[$row->recordingid];
                $file['wanted'] = $file['wanted'] || (!empty($row->visible) && empty($row->deleted));
                $file['given'] = max($file['given'], (int)$row->timeshared);
                // An undone link was the organiser's word for the file, taken back.
                $file['before'] = $file['before'] || ((int)$row->timeshared !== 0 && !recording_cleanup::is_unlinked($row));
                unset($file);
            }
        }
        return $state;
    }

    /**
     * The files among $driveids whose permission may have to change.
     *
     * @param string[] $driveids Drive ids.
     * @param array $known Drive id => file read in this request; one already shared needs nothing.
     * @return array Drive id => 0, the shape {@see self::queue()} takes.
     */
    public static function due(array $driveids, array $known = []): array {
        $enabled = self::enabled();
        $due = [];
        foreach (self::state($driveids) as $driveid => $state) {
            if ($state['wanted']) {
                $public = in_array(self::PERMISSION, (array)($known[$driveid]->permissionIds ?? []), true);
                $needed = $enabled && !$state['given'] && !$public;
            } else {
                $needed = $state['given'] > 0;
            }
            if ($needed) {
                $due[$driveid] = 0;
            }
        }
        return $due;
    }

    /**
     * The files of an activity this plugin shared.
     *
     * @param int $googlemeetid Activity id.
     * @return array Drive id => when.
     */
    public static function files_given(int $googlemeetid): array {
        global $DB;
        return array_map('intval', $DB->get_records_select_menu(
            'googlemeet_recordings',
            'googlemeetid = ? AND timeshared > 0',
            [$googlemeetid],
            '',
            'recordingid, timeshared'
        ));
    }

    /**
     * Queue the change some recordings need after they entered, left or changed who sees them.
     *
     * @param int[] $rowids googlemeet_recordings ids.
     * @return void
     */
    public static function queue_for_rows(array $rowids): void {
        global $DB;

        $byactivity = [];
        foreach (array_chunk($rowids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            $rows = $DB->get_records_select('googlemeet_recordings', "id $insql", $params, 'id', 'id, googlemeetid, recordingid');
            foreach ($rows as $row) {
                $byactivity[(int)$row->googlemeetid][] = $row->recordingid;
            }
        }
        foreach ($byactivity as $googlemeetid => $driveids) {
            $files = self::due($driveids);
            $googlemeet = $files ? $DB->get_record('googlemeet', ['id' => $googlemeetid]) : false;
            if ($googlemeet) {
                self::queue($googlemeet, $files);
            }
        }
    }

    /**
     * Queue the change every recording of an activity needs.
     *
     * @param int $googlemeetid Activity id.
     * @return void
     */
    public static function queue_for_activity(int $googlemeetid): void {
        global $DB;
        $googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid], '*', MUST_EXIST);
        $files = self::due($DB->get_fieldset_select('googlemeet_recordings', 'recordingid', 'googlemeetid = ?', [$googlemeetid]));
        self::queue($googlemeet, $files);
    }

    /**
     * Queue what a deleted activity leaves behind: its rows are gone, and with them who shared the files.
     *
     * @param stdClass $googlemeet The deleted activity record.
     * @param array $given {@see self::files_given()} read before the rows were deleted.
     * @return void
     */
    public static function queue_for_deleted_activity(stdClass $googlemeet, array $given): void {
        $left = [];
        foreach (self::state(array_keys($given)) as $driveid => $state) {
            if ($state['wanted'] || $state['given']) {
                // Another activity still uses the file: it answers for the permission from now on.
                self::stamp($driveid, max($given[$driveid], $state['given']));
            }
            if (!$state['wanted']) {
                $left[$driveid] = $given[$driveid];
            }
        }
        self::queue($googlemeet, $left);
    }

    /**
     * Queue a change of permissions with the organiser's account.
     *
     * Never deduplicated: core matches a task that is already running, which may have read the rows before
     * this change.
     *
     * @param stdClass $googlemeet Activity record.
     * @param array $files Drive id => when this plugin shared it, 0 when the rows say.
     * @return void
     */
    public static function queue(stdClass $googlemeet, array $files): void {
        foreach (array_chunk($files, self::FILES_PER_TASK, true) as $chunk) {
            $task = new update_recording_sharing();
            $task->set_component('mod_googlemeet');
            // The organiser travels with the task: the activity may be gone when it runs.
            $task->set_custom_data([
                'googlemeetid' => (int)$googlemeet->id,
                'creatoruserid' => (int)$googlemeet->creatoruserid,
                'creatoremail' => (string)$googlemeet->creatoremail,
                'files' => $chunk,
            ]);
            \core\task\manager::queue_adhoc_task($task);
        }
    }

    /**
     * Run a queued change (body of {@see update_recording_sharing}).
     *
     * A file can have rows in several activities with different organisers, and only its owner may change it:
     * the activity that queued the change is tried first, then the others that use the file.
     *
     * @param stdClass $data Custom data written by {@see self::queue()}.
     * @return void
     * @throws \moodle_exception When Google or the account may answer later and the change is still needed.
     */
    public static function run(stdClass $data): void {
        global $DB;

        $files = array_map('intval', (array)$data->files);
        $activities = [(int)$data->googlemeetid => $DB->get_record('googlemeet', ['id' => (int)$data->googlemeetid]) ?: (object)[
            'id' => (int)$data->googlemeetid,
            'creatoruserid' => (int)$data->creatoruserid,
            'creatoremail' => (string)$data->creatoremail,
        ]];
        [$insql, $params] = $DB->get_in_or_equal(array_map('strval', array_keys($files)));
        $activities += $DB->get_records_select(
            'googlemeet',
            "id IN (SELECT googlemeetid FROM {googlemeet_recordings} WHERE recordingid $insql)",
            $params,
            'id'
        );
        $retry = false;
        foreach ($activities as $googlemeet) {
            if (!$files) {
                break;
            }
            $result = self::run_as_organiser($googlemeet, $files);
            $files = $result['left'];
            $retry = $retry || $result['retry'];
        }
        if ($files) {
            mtrace('mod_googlemeet sharing: activity #' . (int)$data->googlemeetid . ', '
                . count($files) . ' file(s) not settled.');
        }
        if ($files && $retry) {
            throw new \moodle_exception('sync_status_failed', 'googlemeet');
        }
    }

    /**
     * Settle files with the account of one activity's organiser.
     *
     * @param stdClass $googlemeet Activity record, or its organiser when it is deleted.
     * @param array $files Drive id => when shared.
     * @return array 'left' and 'retry' ({@see client::share_recordings()}).
     */
    private static function run_as_organiser(stdClass $googlemeet, array $files): array {
        $organiser = creator::resolve($googlemeet);
        if (!$organiser) {
            return ['left' => $files, 'retry' => false];
        }
        $impersonation = impersonation::begin($organiser);
        try {
            $client = self::$clientfactory !== null ? (self::$clientfactory)() : new client();
            if (!$client->enabled || !$client->check_login()) {
                // Giving waits for the next sync, which looks again. A file nobody may see any more does not.
                $state = self::state(array_keys($files));
                return ['left' => $files, 'retry' => in_array(false, array_column($state, 'wanted'), true)];
            }
            return $client->share_recordings($googlemeet, $files);
        } catch (\Throwable $e) {
            mtrace('mod_googlemeet sharing: ' . log_text::one_line($e->getMessage()));
            return ['left' => $files, 'retry' => helper::is_infrastructure_error($e)];
        } finally {
            impersonation::end($impersonation);
        }
    }

    /**
     * Settle files with the Google service of the current user, whose account the caller has checked.
     *
     * Called through {@see client::share_recordings()}, which holds that check.
     *
     * @param object $service Drive REST service.
     * @param stdClass $googlemeet Activity the user is the organiser of.
     * @param array $files Drive id => when this plugin shared it, 0 when the rows say.
     * @param array $known Drive id => file read in this request (id, name, permissionIds).
     * @param bool $maygive False when the user may only take permissions back.
     * @return array 'left': files this account does not settle, 'retry': whether trying again may.
     */
    public static function apply(
        $service,
        stdClass $googlemeet,
        array $files,
        array $known,
        bool $maygive
    ): array {
        $left = [];
        $retry = false;
        $factory = \core\lock\lock_config::get_lock_factory('mod_googlemeet_sharing');
        foreach ($files as $driveid => $given) {
            $driveid = (string)$driveid;
            $lock = $factory->get_lock(sha1($driveid), 5);
            if (!$lock) {
                $left[$driveid] = $given;
                $retry = true;
                continue;
            }
            try {
                $file = $known[$driveid] ?? null;
                $since = (int)$given;
                $settled = false;
                $state = self::state([$driveid])[$driveid];
                for ($try = 1; $try <= self::SETTLE_TRIES && !$settled; $try++) {
                    $before = $state;
                    $mine = self::settle($service, $googlemeet, $driveid, $since, $file, $maygive, $before);
                    // Who hid or showed a recording during the call read timeshared before the call was recorded,
                    // and may have queued nothing: what the rows say now is compared with what was just done.
                    $state = self::state([$driveid])[$driveid];
                    $settled = $state['wanted'] === $before['wanted'];
                    // Both described the file before this call.
                    $file = null;
                    $since = 0;
                }
                if (!$mine || !$settled) {
                    $left[$driveid] = $given;
                    $retry = $retry || !$settled;
                }
            } catch (\Throwable $e) {
                // One refused file (a domain that forbids public links) must not stop the others.
                debugging("mod_googlemeet: the permission of {$driveid} was not changed: " . $e->getMessage(), DEBUG_DEVELOPER);
                if (helper::is_infrastructure_error($e)) {
                    $left[$driveid] = $given;
                    $retry = true;
                }
            } finally {
                $lock->release();
            }
        }
        return ['left' => $left, 'retry' => $retry];
    }

    /**
     * Give or take back the permission of one file, under its lock.
     *
     * @param object $service Drive REST service.
     * @param stdClass $googlemeet Activity the user is the organiser of.
     * @param string $driveid Drive id.
     * @param int $given When this plugin shared it according to rows that are gone, 0 for none.
     * @param stdClass|null $file The file as Drive showed it in this request, null to ask.
     * @param bool $maygive False when the user may only take permissions back.
     * @param array $state What the rows say about the file ({@see self::state()}), read under the lock.
     * @return bool False when this account is not the one to settle it.
     */
    private static function settle(
        $service,
        stdClass $googlemeet,
        string $driveid,
        int $given,
        ?stdClass $file,
        bool $maygive,
        array $state
    ): bool {
        global $DB;

        $given = max($given, $state['given']);
        if (!$state['wanted']) {
            if (!$given) {
                return true;
            }
            // Asked now, never $file: what the permission was before this request does not say what to take back.
            $file = self::read_own_file($service, $driveid);
            if ($file === null) {
                return false;
            }
            if (self::is_public($file)) {
                helper::request($service, 'delete_permission', ['fileid' => $driveid, 'permissionid' => self::PERMISSION]);
            }
            self::stamp($driveid, -$given);
            return true;
        }

        if ($given && !$state['given']) {
            self::stamp($driveid, $given);
        }
        if (!self::enabled()) {
            return true;
        }
        // Each organiser answers for the recordings of their own activity.
        $rows = $DB->get_records(
            'googlemeet_recordings',
            ['googlemeetid' => $googlemeet->id, 'recordingid' => $driveid, 'visible' => 1, 'deleted' => 0],
            'id',
            'id, source'
        );
        if (!$maygive || !$rows) {
            return false;
        }
        $file = $file ?? self::read_own_file($service, $driveid);
        if ($file === null) {
            return false;
        }
        if (self::is_public($file)) {
            return true;
        }
        $vouched = $state['before'] || client::vouches_for_name($googlemeet, (string)($file->name ?? ''))
            || array_filter($rows, static fn(stdClass $row): bool => recording_locator::vouches((string)$row->source));
        if (!$vouched) {
            // Found by a name the organiser never saved: showing it to students does not publish it.
            return false;
        }
        // Recorded first: an answer that never comes may still have shared the file.
        self::stamp($driveid, $given ?: time());
        try {
            helper::request(
                $service,
                'create_permission',
                ['fileid' => $driveid, 'fields' => 'id'],
                json_encode(['role' => 'reader', 'type' => 'anyone'])
            );
        } catch (\Throwable $e) {
            if (!$given && !helper::is_infrastructure_error($e)) {
                self::stamp($driveid, 0);
            }
            throw $e;
        }
        return true;
    }

    /**
     * Record on every row of a file when this plugin shared it.
     *
     * @param string $driveid Drive id.
     * @param int $time Timestamp, negative once the permission is taken back, 0 when Drive refused to give it.
     * @return void
     */
    private static function stamp(string $driveid, int $time): void {
        global $DB;
        $DB->set_field('googlemeet_recordings', 'timeshared', $time, ['recordingid' => $driveid]);
    }

    /**
     * Whether anybody with the link may open the file.
     *
     * @param stdClass $file Drive file with permissionIds.
     * @return bool
     */
    private static function is_public(stdClass $file): bool {
        return in_array(self::PERMISSION, (array)($file->permissionIds ?? []), true);
    }

    /**
     * A file of the linked account, null when it is somebody else's or does not exist there.
     *
     * @param object $service Drive REST service.
     * @param string $driveid Drive id.
     * @return stdClass|null
     */
    private static function read_own_file($service, string $driveid): ?stdClass {
        try {
            $file = helper::request(
                $service,
                'filemetadata',
                ['fileid' => $driveid, 'fields' => 'id,name,permissionIds,owners(me)']
            );
        } catch (\Throwable $e) {
            if (preg_match('/^\s*40[34]\b/', $e->getMessage()) && !helper::is_infrastructure_error($e)) {
                return null;
            }
            throw $e;
        }
        foreach ((array)($file->owners ?? []) as $owner) {
            if (!empty($owner->me)) {
                return $file;
            }
        }
        return null;
    }
}
