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
use mod_googlemeet\rest;

/**
 * Making the Google Meet room of an activity that has none of its own.
 *
 * Whoever asks for it becomes its organiser, with their own Google account: nobody names somebody else. The event
 * is sent with an id chosen here, so that who tries again after a lost answer finds it instead of making another.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class room_creation {
    /** @var string The activity has no room. */
    public const NEED_NONE = 'none';

    /** @var string The activity has the room of another one, as a copy does, and no event of its own. */
    public const NEED_COPY = 'copy';

    /** @var string The room is ready. */
    public const CREATED = 'created';

    /** @var string Somebody else is creating it now. */
    public const BUSY = 'busy';

    /** @var string It is not for this person to create, or there is nothing to create any more. */
    public const REFUSED = 'refused';

    /** @var string There is no class to come. */
    public const NO_CLASS = 'noclass';

    /** @var string Google wants the person to log in again. */
    public const LOGIN = 'login';

    /** @var string Google did not answer, or not now. */
    public const FAILED = 'failed';

    /** @var string Google does not let the account create the room. */
    public const DENIED = 'denied';

    /** @var string The site has no working Google Calendar service. */
    public const SETUP = 'setup';

    /** @var int How many ids the event of a person and an activity may have, one after the other is deleted. */
    private const FIXED_IDS = 3;

    /** @var int How many times an event is read again while Google is making its room. */
    private const ROOM_READS = 5;

    /**
     * What room an activity is waiting for.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return string A NEED_* constant, '' when it has a room of its own, or a link somebody typed that only it has.
     */
    public static function need(\stdClass $googlemeet): string {
        if (trim((string)($googlemeet->eventid ?? '')) !== '') {
            return '';
        }
        $url = room_entry::room_url($googlemeet);
        if ($url === null) {
            return self::NEED_NONE;
        }
        return calendar_sync::is_room_shared('', $url, (int)$googlemeet->id) ? self::NEED_COPY : '';
    }

    /**
     * Whether the current user may create the room an activity is waiting for.
     *
     * It changes the room, so it is for who may change that ({@see creator::may_change_source()}), and they
     * must be able to organise it afterwards. Taking a copy away from a room that works is an edit of the activity.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @return bool
     */
    public static function may_create(\stdClass $googlemeet, \context_module $context): bool {
        global $USER;

        $need = self::need($googlemeet);
        if ($need === '' || isguestuser() || \core\session\manager::is_loggedinas()) {
            return false;
        }
        if ($need === self::NEED_COPY && !has_capability('moodle/course:manageactivities', $context)) {
            return false;
        }
        // An organiser is asked for by any name: only their place in the course and the group is read.
        $asorganiser = (object)['id' => $googlemeet->id, 'creatoremail' => 'me', 'groupid' => group_fence::group_of($googlemeet)];
        return creator::may_change_source($googlemeet) && creator::problem($asorganiser, $USER) === '';
    }

    /**
     * Answer the button that creates the room, whichever page has it.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param client|null $client Google client of the current user, made here by default.
     * @return string As {@see self::create()}.
     */
    public static function answer(\stdClass $googlemeet, \context_module $context, ?client $client = null): string {
        if (!self::may_create($googlemeet, $context)) {
            return self::REFUSED;
        }
        $client = $client ?? new client();
        // The session stays open while Google answers: a login Google refuses is forgotten in it.
        $result = self::create((int)$googlemeet->id, $client);
        if ($result === self::LOGIN && $client->check_login()) {
            $client->forget_login();
        }
        return $result;
    }

    /**
     * What the activity page says about a room that is still to be created, with the button that creates it.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \context_module $context Its context.
     * @param string $result How the last attempt of the viewer ended ({@see self::create()}), '' for none.
     * @param client|null $client Google client of the viewer, made here by default.
     * @return string HTML, '' when there is nothing to say to the viewer.
     */
    public static function notice(
        \stdClass $googlemeet,
        \context_module $context,
        string $result = '',
        ?client $client = null
    ): string {
        global $OUTPUT;

        $need = self::need($googlemeet);
        if ($need === '') {
            $message = self::created_text($googlemeet, $result);
            return $message === '' ? '' : $OUTPUT->notification($message, 'success');
        }
        $maycreate = self::may_create($googlemeet, $context);
        if (!$maycreate && ($need === self::NEED_COPY || !has_capability('mod/googlemeet:editrecording', $context))) {
            return '';
        }

        $client = $client ?? new client();
        $isoffered = $maycreate && $client->enabled && self::has_class_to_come((int)$googlemeet->id);
        $islogged = $isoffered && $client->check_login();
        $error = $isoffered ? self::result_text($result, $islogged) : '';
        $hasorganiser = trim((string)$googlemeet->creatoremail) !== '';
        $data = [
            'iscopy' => $need === self::NEED_COPY,
            'message' => get_string($need === self::NEED_COPY ? 'room_shared' : 'room_none', 'googlemeet'),
            'error' => $error,
            'reason' => match (true) {
                $isoffered => '',
                !$client->enabled => get_string('room_create_disabled', 'googlemeet'),
                $maycreate => get_string('room_create_noclass', 'googlemeet'),
                $hasorganiser => get_string('room_create_notyours', 'googlemeet'),
                default => '',
            },
            'settingsurl' => has_capability('moodle/course:manageactivities', $context)
                ? (new \moodle_url('/course/modedit.php', ['update' => $context->instanceid, 'return' => 1]))->out(false)
                : '',
            'loginpopup' => $isoffered && !$islogged ? $client->print_login_popup() : '',
            'cancreate' => $islogged,
        ];
        if ($islogged) {
            $account = $client->get_email();
            $isnew = !creator::same_email($account, (string)$googlemeet->creatoremail);
            $data += [
                'formaction' => (new \moodle_url('/mod/googlemeet/view.php'))->out(false),
                'cmid' => $context->instanceid,
                'sesskey' => sesskey(),
                'account' => $account === '' ? '' : get_string('room_create_account', 'googlemeet', $account),
                'filter' => $isnew && trim((string)$googlemeet->recordingfilter) !== '',
                'colleague' => $need === self::NEED_NONE && !$hasorganiser,
                'rules' => $need === self::NEED_NONE
                    ? implode('; ', meeting_rules::waiting([(int)$googlemeet->id])[$googlemeet->id] ?? []) : '',
                'button' => match (true) {
                    $error !== '' => get_string('room_create_again', 'googlemeet'),
                    $need === self::NEED_COPY => get_string('room_create_own', 'googlemeet'),
                    default => get_string('room_create', 'googlemeet'),
                },
            ];
        }
        return $OUTPUT->render_from_template('mod_googlemeet/room_notice', $data);
    }

    /**
     * What whoever has just created a room is told of it.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param string $result As {@see self::create()} answers; anything may come here, from the address of the page.
     * @return string Plain text, '' for anybody else.
     */
    public static function created_text(\stdClass $googlemeet, string $result): string {
        global $USER;
        if ($result !== self::CREATED || !creator::is_creator($googlemeet, $USER)) {
            return '';
        }
        $message = get_string('room_created', 'googlemeet');
        if ((int)$googlemeet->autosynchours <= 0) {
            // A restore switches it off in a copy without an organiser, and says so to nobody.
            $message .= ' ' . get_string('room_created_syncoff', 'googlemeet');
        }
        return $message;
    }

    /**
     * Why the last attempt gave no room.
     *
     * @param string $result As {@see self::create()} answers; anything may come here, from the address of the page.
     * @param bool $islogged Whether the viewer has a Google login: the one Google asked for was made since.
     * @return string Plain text, '' when there is nothing to explain.
     */
    public static function result_text(string $result, bool $islogged): string {
        return match ($result) {
            self::BUSY => get_string('room_create_busy', 'googlemeet'),
            self::LOGIN => $islogged ? '' : get_string('room_create_login', 'googlemeet'),
            self::FAILED => get_string('room_create_failed', 'googlemeet'),
            self::DENIED => get_string('room_create_denied', 'googlemeet'),
            self::SETUP => get_string('room_create_setup', 'googlemeet'),
            default => '',
        };
    }

    /**
     * Whether an activity has a class that is not over nor cancelled.
     *
     * @param int $googlemeetid Activity id.
     * @return bool
     */
    public static function has_class_to_come(int $googlemeetid): bool {
        global $DB;
        $starts = $DB->get_fieldset_select(
            'googlemeet_events',
            'eventdate',
            'googlemeetid = :googlemeetid AND eventdate + duration > :now',
            ['googlemeetid' => $googlemeetid, 'now' => time()]
        );
        $cancelled = schedule::get_cancelled($googlemeetid);
        foreach ($starts as $start) {
            if (schedule::is_cancelled((int)$start, $cancelled) === false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Create the room an activity is waiting for, as the current user.
     *
     * Everything is decided again under the lock of the activity's Google event, which is held while Google is asked.
     *
     * @param int $googlemeetid Activity id.
     * @param client $client Google client of the current user.
     * @return string CREATED, or the constant that says why not. Nothing is stored unless it is CREATED.
     */
    public static function create(int $googlemeetid, client $client): string {
        // A second click finds the first one at work: there is nothing to wait for.
        $lock = calendar_sync::lock($googlemeetid, 0);
        if (!$lock) {
            return self::BUSY;
        }
        try {
            return self::create_locked($googlemeetid, $client);
        } finally {
            $lock->release();
        }
    }

    /**
     * {@see self::create()} under its lock.
     *
     * @param int $googlemeetid Activity id.
     * @param client $client Google client of the current user.
     * @return string
     */
    private static function create_locked(int $googlemeetid, client $client): string {
        global $DB, $USER;

        schedule_zone::ensure($googlemeetid);
        $googlemeet = $DB->get_record('googlemeet', ['id' => $googlemeetid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeetid, $googlemeet->course, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        if (!$client->enabled || !self::may_create($googlemeet, $context)) {
            return self::REFUSED;
        }
        if (!self::has_class_to_come($googlemeetid)) {
            return self::NO_CLASS;
        }
        if (!$client->check_login()) {
            return self::LOGIN;
        }

        $service = $client->get_rest_service();
        $body = calendar_sync::current_body($googlemeet);
        try {
            $event = self::make_event($service, $body, self::event_ids($googlemeetid, (int)$USER->id));
        } catch (\Throwable $e) {
            debugging('mod_googlemeet: room of activity #' . $googlemeetid . ' not created: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::reason($e);
        }
        if (!self::store($googlemeet, $event)) {
            self::discard($service, (string)$event->id);
            return self::REFUSED;
        }

        $after = $DB->get_record('googlemeet', ['id' => $googlemeetid], '*', MUST_EXIST);
        meeting_rules::room_created($after);
        if (calendar_sync::needs_patch($body, calendar_sync::current_body($after))) {
            // Saved while Google was making the room.
            calendar_sync::queue_update($after, (int)$USER->id);
        }
        $log = \mod_googlemeet\event\room_created::create(['context' => $context, 'objectid' => $googlemeetid]);
        $log->add_record_snapshot('googlemeet', $after);
        $log->trigger();
        return self::CREATED;
    }

    /**
     * Make the Google Calendar event of a room in the calendar of the account of a service.
     *
     * @param rest $service Calendar service.
     * @param array $body Event resource ({@see calendar_sync::build_event_body()}).
     * @param string[] $eventids Ids to give it, the next one being used when the event of one was deleted.
     * @return \stdClass The event, whose hangoutLink is a room.
     * @throws \Throwable When there is no event with a room. The one made is deleted, as far as Google answers.
     */
    public static function make_event(rest $service, array $body, array $eventids): \stdClass {
        foreach ($eventids as $eventid) {
            $event = self::insert($service, $eventid, $body);
            if ($event === null) {
                continue;
            }
            try {
                return self::with_room($service, $event);
            } catch (\Throwable $e) {
                self::discard($service, $eventid);
                throw $e;
            }
        }
        throw new \moodle_exception('room_create_failed', 'googlemeet');
    }

    /**
     * Insert an event, or take the one that already has its id: a former answer did not arrive.
     *
     * @param rest $service Calendar service.
     * @param string $eventid Id of the event.
     * @param array $body Event resource.
     * @return \stdClass|null Null when the event of that id was deleted, and the id with it.
     */
    private static function insert(rest $service, string $eventid, array $body): ?\stdClass {
        $params = ['calendarid' => calendar_sync::CALENDAR_ID];
        $new = ['id' => $eventid] + $body;
        if (empty($new['recurrence'])) {
            unset($new['recurrence']);
        }
        try {
            return helper::request($service, 'insertevent', $params + calendar_sync::SILENT, json_encode($new));
        } catch (\Exception $e) {
            if (helper::http_status($e) !== 409) {
                if (helper::is_infrastructure_error($e)) {
                    // No answer, or none that says that nothing was made.
                    self::discard($service, $eventid);
                }
                throw $e;
            }
        }
        $params['eventid'] = $eventid;
        $event = helper::request($service, 'getevent', $params);
        if (($event->status ?? '') === 'cancelled') {
            return null;
        }
        return helper::request($service, 'updateevent', $params + calendar_sync::SILENT, json_encode($body));
    }

    /**
     * An event with its room, asked for when it has none and waited for while Google makes it.
     *
     * @param rest $service Calendar service.
     * @param \stdClass $event Event.
     * @return \stdClass The event as last read, whose hangoutLink is a room.
     * @throws \Throwable When Google makes no room.
     */
    private static function with_room(rest $service, \stdClass $event): \stdClass {
        $params = ['calendarid' => calendar_sync::CALENDAR_ID, 'eventid' => $event->id];
        $ispending = static fn(\stdClass $event): bool =>
            ($event->conferenceData->createRequest->status->statusCode ?? '') === 'pending';
        $hasroom = static fn(\stdClass $event): bool => room_entry::clear_url($event->hangoutLink ?? '') !== null;

        if (!$hasroom($event) && !$ispending($event)) {
            // A request id Google has seen is not carried out again, even when it failed.
            $request = ['conferenceData' => ['createRequest' => ['requestId' => \core\uuid::generate()]]];
            $event = helper::request($service, 'createconference', $params + ['conferenceDataVersion' => 1], json_encode($request));
        }
        for ($read = 0; $read < self::ROOM_READS && !$hasroom($event) && $ispending($event); $read++) {
            sleep(1);
            $event = helper::request($service, 'getevent', $params);
        }
        if (!$hasroom($event)) {
            throw new \moodle_exception('room_create_failed', 'googlemeet');
        }
        return $event;
    }

    /**
     * Delete the event of a room that will not be used, whether or not Google made it.
     *
     * @param rest $service Calendar service.
     * @param string $eventid Id of the event.
     * @return void
     */
    private static function discard(rest $service, string $eventid): void {
        try {
            $params = ['calendarid' => calendar_sync::CALENDAR_ID, 'eventid' => $eventid];
            helper::request($service, 'deleteevent', $params + calendar_sync::SILENT);
        } catch (\Throwable $e) {
            // Left behind, it is what the next attempt finds under this id.
            debugging('mod_googlemeet: event of a room not deleted: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Give an activity its room, unless it was given another one meanwhile.
     *
     * Classes already over are closed when there was no room for them: nothing was recorded.
     *
     * @param \stdClass $before Activity record the room was made for.
     * @param \stdClass $event Google Calendar event.
     * @return bool
     */
    private static function store(\stdClass $before, \stdClass $event): bool {
        global $DB, $USER;

        $id = (int)$before->id;
        $lock = schedule::lock($id);
        try {
            $stored = $DB->get_record('googlemeet', ['id' => $id]);
            foreach (['url', 'eventid', 'creatoremail', 'creatoruserid'] as $field) {
                if (!$stored || (string)$stored->$field !== (string)$before->$field) {
                    return false;
                }
            }
            $room = (object)([
                'id' => $id,
                'timemodified' => time(),
                // Whoever creates the room stands for the name the activity has.
                'searchname' => $before->name,
            ] + self::fields($event));
            if (!creator::same_email($room->creatoremail, (string)$stored->creatoremail)) {
                $room->organisersince = time();
                // It says what is looked for in the Drive of the organiser, and somebody else wrote it.
                $room->recordingfilter = null;
            }
            $DB->update_record('googlemeet', $room);
            if (self::need($before) === self::NEED_NONE) {
                schedule::close_past_sessions($id);
            }
        } finally {
            $lock->release();
        }
        return true;
    }

    /**
     * The fields of an activity that say which room it has, for an event the current user just made.
     *
     * @param \stdClass $event Google Calendar event with a room.
     * @return array url, eventid (as {@see calendar_sync::decode_event_id()} reads it), originalname, creatoremail and
     *     creatoruserid.
     */
    public static function fields(\stdClass $event): array {
        global $USER;
        return [
            'url' => room_entry::clear_url($event->hangoutLink),
            'eventid' => (new \moodle_url($event->htmlLink))->get_param('eid'),
            'originalname' => $event->summary,
            'creatoremail' => $event->creator->email,
            // It was made with their Google account.
            'creatoruserid' => (int)$USER->id,
        ];
    }

    /**
     * An id for an event nobody will look for.
     *
     * @return string Hexadecimal digits, which are among the characters Google takes in an id.
     */
    public static function random_id(): string {
        return str_replace('-', '', \core\uuid::generate());
    }

    /**
     * The ids the event of an activity has when somebody makes it, the same ones whenever they try again.
     *
     * Of a copy of the site they are others: it may hold the same people, with the same Google accounts. After so
     * many deleted events the last id is a new one each time, or the person could never create the room.
     *
     * @param int $googlemeetid Activity id.
     * @param int $userid User id.
     * @return string[]
     */
    private static function event_ids(int $googlemeetid, int $userid): array {
        global $CFG;
        $seed = implode(' ', ['mod_googlemeet', get_site_identifier(), $CFG->wwwroot, $googlemeetid, $userid]);
        $fixed = array_map(static fn(int $try): string => md5("$seed $try"), range(1, self::FIXED_IDS));
        return [...$fixed, self::random_id()];
    }

    /**
     * What to tell the person about an attempt that failed.
     *
     * @param \Throwable $e What went wrong.
     * @return string LOGIN, SETUP, DENIED or FAILED.
     */
    private static function reason(\Throwable $e): string {
        if ($e instanceof \moodle_exception && $e->errorcode === 'servicenotenabled') {
            return self::SETUP;
        }
        $status = $e instanceof \Exception ? helper::http_status($e) : null;
        // The second is an access the person did not give when they logged in.
        if ($status === 401 || preg_match('/insufficient ?(authentication scopes|permission)/i', $e->getMessage())) {
            return self::LOGIN;
        }
        $refused = $status !== null && $status >= 400 && $status < 500;
        return $refused && !helper::is_infrastructure_error($e) && !helper::is_quota_error($e) ? self::DENIED : self::FAILED;
    }
}
