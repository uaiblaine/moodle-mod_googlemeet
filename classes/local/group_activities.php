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

/**
 * Adding, for groups of a course, activities like the one another group already has.
 *
 * Each one is made as if somebody filled in the settings form, from a list of what is copied: a copy of the record would
 * bring the room, the organiser and the recordings of other people. They start without a room, which whoever creates
 * it organises ({@see room_creation}).
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_activities {
    /** @var string[] Columns of the activity copied as they are. The holidays of a series are copied too. */
    public const COPIED = ['intro', 'introformat', 'notify', 'minutesbefore', 'notifyhoursbefore', 'maxupcomingevents',
        'maxrecordings', 'recordingsorder', 'autosynchours', 'completionrecordings', 'completionwatchpercent',
        'completionpractice', 'attendanceenabled', 'sessionwindowbefore', 'sessionwindowafter', 'timezone', 'guestallgroups',
        'addmultiply', 'period'];

    /** @var string[] Columns each new activity has of its own. */
    public const OWN = ['course', 'name', 'groupid', 'groupset', 'eventdate', 'starthour', 'startminute', 'endhour', 'endminute',
        'days', 'eventenddate'];

    /** @var string[] Columns that are never copied: the room, its organiser, and what happened in the activity. */
    public const LEFT = ['id', 'originalname', 'url', 'creatoremail', 'creatoruserid', 'lastsync', 'timemodified', 'eventid',
        'recordingfilter', 'stalealerttime', 'searchname', 'organisersince'];

    /** @var string[] Columns of the course module copied as they are. */
    private const COPIED_MODULE = ['module', 'visible', 'visibleoncoursepage', 'groupingid', 'showdescription', 'downloadcontent',
        'lang', 'completion', 'completiongradeitemnumber', 'completionview', 'completionexpected', 'completionpassgrade',
        'enableaitools'];

    /** @var int Characters the name of an activity has at most. */
    public const NAME_LENGTH = 255;

    /** @var int Seconds to wait for somebody who is adding activities to the same course. */
    private const LOCK_WAIT = 10;

    /**
     * What the table offers for each group: the name and the class times of the first activity, made its own.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass[] $groups Group id => group (id, name).
     * @return array[] Group id => name, eventdate, starthour, startminute, endhour, endminute and, for a series, days and
     *     eventenddate; the dates in the timezone of the activity.
     */
    public static function suggest(stdClass $googlemeet, array $groups): array {
        global $DB;
        $written = schedule_zone::written_schedule($googlemeet);
        $settings = (object)($written->settings + (array)$googlemeet);
        $settings->timezone = $written->timezone;
        $times = ['eventdate' => self::next_date($settings, $written->holidays)];
        foreach (['starthour', 'startminute', 'endhour', 'endminute'] as $field) {
            $times[$field] = (int)$settings->$field;
        }
        if (!empty($settings->addmultiply)) {
            $times['days'] = calendar_sync::normalise_days($settings->days);
            $times['eventenddate'] = (int)$settings->eventenddate;
        }
        $groupname = (string)$DB->get_field('groups', 'name', ['id' => group_fence::group_of($googlemeet),
            'courseid' => $googlemeet->course]);
        return array_map(
            static fn(stdClass $group): array => ['name' => self::name_for($googlemeet->name, $groupname, $group->name)] + $times,
            $groups
        );
    }

    /**
     * The name of the activity of another group.
     *
     * The name of the group is exchanged where it stands once, as whole words, in the name of the first activity; else it
     * is written after it.
     *
     * @param string $name Name of the first activity.
     * @param string $from Name of its group, '' for none.
     * @param string $to Name of the other group.
     * @return string
     */
    public static function name_for(string $name, string $from, string $to): string {
        if (trim($from) !== '') {
            $pattern = '/(?<![\p{L}\p{M}\p{N}])' . preg_quote(trim($from), '/') . '(?![\p{L}\p{M}\p{N}])/iu';
            if (preg_match_all($pattern, $name) === 1) {
                $exchanged = preg_replace_callback($pattern, static fn(): string => $to, $name);
                return trim(\core_text::substr($exchanged, 0, self::NAME_LENGTH));
            }
        }
        $end = ' · ' . $to;
        return trim(\core_text::substr($name, 0, max(0, self::NAME_LENGTH - \core_text::strlen($end))) . $end);
    }

    /**
     * The day a new schedule starts on: the one of the next class of the first activity or, when its series is over, the next
     * day of the week it was taught on whose hour is still to come.
     *
     * @param stdClass $settings Schedule of the first activity, with its timezone.
     * @param stdClass[] $holidays Its periods without class.
     * @return int Midnight of the day.
     */
    private static function next_date(stdClass $settings, array $holidays): int {
        $now = \core\di::get(\core\clock::class)->time();
        $today = schedule_zone::day($now, $settings->timezone);
        foreach (schedule::session_days($settings, $settings->timezone) as $day) {
            $start = schedule::start_on($day, $settings);
            if ($start > $now && !schedule::is_holiday($start, $holidays)) {
                return schedule_zone::at($day, 0, 0, $settings->timezone);
            }
        }
        $weekdays = empty($settings->addmultiply) ? [] : calendar_sync::normalise_days($settings->days);
        $day = schedule::start_on($today, $settings) > $now ? $today : schedule_zone::add_days($today, 1);
        while ($weekdays && !isset($weekdays[gmdate('D', strtotime($day . ' 12:00 UTC'))])) {
            $day = schedule_zone::add_days($day, 1);
        }
        return schedule_zone::at($day, 0, 0, $settings->timezone);
    }

    /**
     * What is wrong with the rows somebody wrote.
     *
     * @param stdClass $googlemeet Activity record.
     * @param array[] $rows Group id => fields, as {@see self::suggest()} gives them.
     * @return array[] Group id => name or a constant of {@see schedule_check} => why. Empty when all of them can be added.
     */
    public static function errors(stdClass $googlemeet, array $rows): array {
        global $DB;
        $plain = static fn(string $name): string => \core_text::strtolower(trim($name));
        $stored = $DB->get_fieldset_sql(
            "SELECT g.name
               FROM {googlemeet} g
               JOIN {course_modules} cm ON cm.instance = g.id AND cm.course = g.course
               JOIN {modules} m ON m.id = cm.module AND m.name = 'googlemeet'
              WHERE g.course = :courseid AND cm.deletioninprogress = 0",
            ['courseid' => $googlemeet->course]
        );
        $taken = array_count_values(array_map($plain, [...$stored, ...array_column($rows, 'name')]));
        $written = schedule_zone::written_schedule($googlemeet);
        $holidays = empty($googlemeet->addmultiply) ? [] : $written->holidays;
        $coursestart = (int)get_course($googlemeet->course)->startdate;
        $errors = [];
        foreach ($rows as $groupid => $row) {
            $name = trim($row['name']);
            $wrong = match (true) {
                $name === '' => get_string('required'),
                \core_text::strlen($name) > self::NAME_LENGTH => get_string('maximumchars', '', self::NAME_LENGTH),
                // A recording found by its name would be of neither.
                $taken[$plain($name)] > 1 => get_string('groupset_samename', 'googlemeet'),
                default => '',
            };
            $settings = (object)(array_intersect_key((array)$googlemeet, ['addmultiply' => 1, 'period' => 1]) + $row);
            $settings->timezone = $written->timezone;
            $found = ($wrong === '' ? [] : ['name' => $wrong]) + schedule_check::errors($settings, $holidays, $coursestart);
            if ($found) {
                $errors[$groupid] = $found;
            }
        }
        return $errors;
    }

    /**
     * Add an activity for each group of the rows, in their order, as the current user.
     *
     * Each one is saved by itself, so what was added stays when a later one fails, and sending the rows again adds only
     * what is missing: a group that has an activity by then is left out.
     *
     * @param stdClass $googlemeet Activity record of the first one.
     * @param array[] $rows Group id => fields, as {@see self::suggest()} gives them.
     * @return stdClass added and skipped (names of groups), and failed (name of the group it stopped at, '' for none).
     * @throws \moodle_exception When the user may not, somebody else is adding activities, or a row is wrong: nothing is added.
     */
    public static function add(stdClass $googlemeet, array $rows): stdClass {
        global $DB;

        $courseid = (int)$googlemeet->course;
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, $courseid, false, MUST_EXIST);
        if (!group_set::may_add($googlemeet, \context_module::instance($cm->id))) {
            throw new \required_capability_exception(
                \context_course::instance($courseid),
                'moodle/course:manageactivities',
                'nopermissions',
                ''
            );
        }
        if (!self::is_copyable((string)$cm->availability)) {
            throw new \moodle_exception('groupset_notcopyable', 'googlemeet');
        }
        if ($DB->is_transaction_started()) {
            throw new \coding_exception('Each activity is saved by itself, which a transaction of the caller would undo.');
        }
        schedule_zone::ensure((int)$googlemeet->id);
        $lock = self::lock($courseid);
        if (!$lock) {
            throw new \moodle_exception('groupset_busy', 'googlemeet');
        }
        try {
            return self::add_locked((int)$googlemeet->id, $rows);
        } finally {
            $lock->release();
        }
    }

    /**
     * The lock of whoever adds or changes the activities of the groups of a course.
     *
     * @param int $courseid Course.
     * @return \core\lock\lock|null Null when somebody else holds it for too long.
     */
    public static function lock(int $courseid): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('groupset_' . $courseid, self::LOCK_WAIT)
            ?: null;
    }

    /**
     * The groups ticked in a table that no longer offers them: somebody added their activity since it was opened.
     *
     * @param stdClass $googlemeet Activity record of the first one.
     * @param array $posted What was sent.
     * @param stdClass[] $groups The groups the table offers now, by id.
     * @return string[] Names of groups of the course.
     */
    public static function gone(stdClass $googlemeet, array $posted, array $groups): array {
        global $DB;
        $names = $DB->get_records_menu('groups', ['courseid' => $googlemeet->course], 'name, id', 'id, name');
        return array_values(array_filter(
            $names,
            static fn(int $id): bool => !isset($groups[$id]) && !empty($posted["add_$id"]),
            ARRAY_FILTER_USE_KEY
        ));
    }

    /**
     * Tell the current user what was added and what was not.
     *
     * @param stdClass $result As {@see self::add()} gives it.
     * @return void
     */
    public static function tell(stdClass $result): void {
        $names = static fn(array $groups): string => implode(', ', array_map('format_string', $groups));
        if ($result->added) {
            \core\notification::success(get_string('groupset_added', 'googlemeet', $names($result->added)));
        }
        if ($result->skipped) {
            \core\notification::info(get_string('groupset_skipped', 'googlemeet', $names($result->skipped)));
        }
        if ($result->failed !== '') {
            \core\notification::error(get_string('groupset_failed', 'googlemeet', $names([$result->failed])));
        }
    }

    /**
     * {@see self::add()} under its lock: what others did meanwhile is read here.
     *
     * @param int $googlemeetid The first activity.
     * @param array[] $rows Group id => fields.
     * @return stdClass
     */
    private static function add_locked(int $googlemeetid, array $rows): stdClass {
        global $DB;

        $first = $DB->get_record('googlemeet', ['id' => $googlemeetid], '*', MUST_EXIST);
        $members = group_set::members($first);
        $missing = group_set::missing($first, $members);
        $names = $DB->get_records_menu('groups', ['courseid' => $first->course], '', 'id, name');
        $result = (object)['added' => [], 'skipped' => [], 'failed' => ''];
        foreach (array_diff_key($rows, $missing) as $groupid => $row) {
            if (isset($names[$groupid])) {
                $result->skipped[] = $names[$groupid];
            }
        }
        $rows = array_intersect_key($rows, $missing);
        if (!$rows) {
            return $result;
        }
        if (self::errors($first, $rows)) {
            throw new \moodle_exception('groupset_changed', 'googlemeet');
        }

        // Nobody's closed page leaves half of the groups without an activity.
        \core_php_time_limit::raise();
        ignore_user_abort(true);
        if (!group_set::is_key($first->groupset)) {
            $first->groupset = group_set::new_key();
            $DB->set_field('googlemeet', 'groupset', $first->groupset, ['id' => $first->id]);
        }
        $cmid = get_coursemodule_from_instance('googlemeet', $first->id, $first->course, false, MUST_EXIST)->id;
        $cm = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        $before = self::next_module($cm, array_keys($members));
        $course = get_course($first->course);
        // For the new ones, the activity before would be the one of another group.
        $cm->availability = self::name_previous((string)$cm->availability, $course, (int)$cm->id);
        foreach ($rows as $groupid => $row) {
            $transaction = $DB->start_delegated_transaction();
            try {
                self::add_one($course, $first, $cm, (int)$groupid, $row, $before);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                // Core leaves a transaction of its own open when it fails: none of them may be left behind.
                $DB->force_transaction_rollback();
                rebuild_course_cache($course->id, true);
                debugging("mod_googlemeet: activity for group #$groupid not added: " . $e->getMessage(), DEBUG_DEVELOPER);
                $result->failed = $names[$groupid];
                break;
            }
            $result->added[] = $names[$groupid];
        }
        return $result;
    }

    /**
     * Add the activity of one group.
     *
     * @param stdClass $course Course.
     * @param stdClass $first Record of the first activity, with the key of the set.
     * @param stdClass $cm Its row of course_modules.
     * @param int $groupid Group.
     * @param array $row Fields of the group.
     * @param int $before Course module it goes before, 0 for the end of the section.
     * @return void
     */
    private static function add_one(stdClass $course, stdClass $first, stdClass $cm, int $groupid, array $row, int $before): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');

        $new = (object)(
            ['modulename' => 'googlemeet', 'groupid' => $groupid, 'groupset' => $first->groupset, 'roomlater' => 1]
            + array_intersect_key($row, array_flip(self::OWN))
            + array_intersect_key((array)$first, array_flip(self::COPIED))
            + array_intersect_key((array)$cm, array_flip(self::COPIED_MODULE))
        );
        $new->name = trim($new->name);
        $new->section = (int)$DB->get_field('course_sections', 'section', ['id' => $cm->section], MUST_EXIST);
        $new->beforemod = $before ?: null;
        $new->groupmode = NOGROUPS;
        $new->availabilityconditionsjson = self::conditions_for((string)$cm->availability, group_fence::group_of($first), $groupid);
        $new->tags = \core_tag_tag::get_item_tags_array(
            'core',
            'course_modules',
            $cm->id,
            \core_tag_tag::BOTH_STANDARD_AND_NOT,
            0,
            false
        );
        self::copy_files($new, \context_module::instance($cm->id));
        if (!empty($first->addmultiply)) {
            self::copy_holidays($new, $first);
        }

        $new = add_moduleinfo($new, $course);
        // One the site does not offer now is not told to whoever creates the room.
        $rules = array_intersect_key(meeting_rules::choices((int)$first->id), array_flip(meeting_rules::enabled()));
        meeting_rules::wait((int)$new->instance, $rules);
        // Core makes these from what its form posts: no choice of AI actions would be all of them off, and an activity hidden
        // with its section would stay hidden when that is shown.
        $DB->update_record('course_modules', (object)['id' => $new->coursemodule, 'visibleold' => $cm->visibleold,
            'enabledaiactions' => $cm->enabledaiactions]);
        rebuild_course_cache($course->id, true);
    }

    /**
     * Give a new activity the description and the attachments of the first one, with files of its own.
     *
     * @param stdClass $new The new activity, as its form would post it.
     * @param \context_module $context Context of the first activity.
     * @return void
     */
    private static function copy_files(stdClass $new, \context_module $context): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $draft = 0;
        $text = file_prepare_draft_area(
            $draft,
            $context->id,
            'mod_googlemeet',
            'intro',
            0,
            ['subdirs' => true],
            (string)$new->intro
        );
        $new->introeditor = ['text' => $text, 'format' => $new->introformat, 'itemid' => $draft];
        $attachments = 0;
        file_prepare_draft_area($attachments, $context->id, 'mod_googlemeet', 'attachment', 0, ['subdirs' => 0]);
        $new->attachments = $attachments;
    }

    /**
     * Give a new activity the holidays of the first one. Its cancelled classes are of its own group.
     *
     * @param stdClass $new The new activity, as its form would post it.
     * @param stdClass $first Record of the first activity.
     * @return void
     */
    private static function copy_holidays(stdClass $new, stdClass $first): void {
        $holidays = array_values(schedule::get_holidays($first->id));
        $new->holiday_repeats = count($holidays);
        foreach (['name', 'startdate', 'enddate'] as $field) {
            $new->{"holiday$field"} = array_column($holidays, $field);
        }
    }

    /**
     * The access restrictions of the first activity, for another group: the one that names its group names the other one.
     *
     * @param string $availability Restrictions as they are stored, '' for none.
     * @param int $from Group of the first activity.
     * @param int $to The other group.
     * @return string As the form of an activity posts them.
     */
    public static function conditions_for(string $availability, int $from, int $to): string {
        $tree = $availability === '' ? null : json_decode($availability);
        if (!$tree || $from <= 0) {
            return $availability;
        }
        self::walk($tree, static function (stdClass $condition) use ($from, $to): void {
            if (self::group_named($condition) === $from) {
                $condition->id = $to;
            }
        });
        return json_encode($tree);
    }

    /**
     * Whether the access restrictions of an activity can be given to another one: core saves none of a type the site has
     * switched off, and leaving it out would let more people in.
     *
     * @param string $availability Restrictions as they are stored, '' for none.
     * @return bool
     */
    public static function is_copyable(string $availability): bool {
        global $CFG;
        if ($availability === '' || empty($CFG->enableavailability)) {
            return true;
        }
        try {
            new \core_availability\tree(json_decode($availability));
        } catch (\coding_exception $e) {
            return false;
        }
        return true;
    }

    /**
     * The access restrictions of an activity, with the activity they call "the previous one" named.
     *
     * @param string $availability Restrictions as they are stored, '' for none.
     * @param stdClass $course Course.
     * @param int $cmid Course module of the activity.
     * @return string
     */
    private static function name_previous(string $availability, stdClass $course, int $cmid): string {
        $tree = $availability === '' ? null : json_decode($availability);
        if (!$tree) {
            return $availability;
        }
        self::walk($tree, static function (stdClass $condition) use ($course, $cmid): void {
            $condition->cm = self::previous($condition, $course, $cmid, null) ?: ($condition->cm ?? null);
            if ($condition->cm === null) {
                unset($condition->cm);
            }
        });
        return json_encode($tree);
    }

    /**
     * The activity a restriction calls "the previous one".
     *
     * @param stdClass $condition Restriction.
     * @param stdClass $course Course.
     * @param int|null $cmid Course module it restricts, null for a section.
     * @param int|null $sectionid Section it restricts, null for a course module.
     * @return int Course module id, 0 when it says nothing of the kind or nothing comes before.
     */
    private static function previous(stdClass $condition, stdClass $course, ?int $cmid, ?int $sectionid): int {
        if (
            ($condition->type ?? '') !== 'completion'
                || (int)($condition->cm ?? 0) !== \availability_completion\condition::OPTION_PREVIOUS
        ) {
            return 0;
        }
        return (int)(new \availability_completion\condition($condition))->get_cmid($course, $cmid, $sectionid);
    }

    /**
     * What waits for an activity of the set as "the previous one": with the new activities in between, it would wait for the
     * one of another group, which most people can never complete.
     *
     * @param stdClass $googlemeet Activity record of the first one.
     * @return string[] Names of activities and sections, as HTML.
     */
    public static function followers(stdClass $googlemeet): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        if (empty($CFG->enableavailability)) {
            return [];
        }
        $modinfo = get_fast_modinfo($googlemeet->course);
        $members = group_set::members($googlemeet);
        $course = $modinfo->get_course();
        $waits = static function (?string $availability, ?int $cmid, ?int $sectionid) use ($members, $course): bool {
            $tree = json_decode((string)$availability);
            $found = false;
            if ($tree) {
                self::walk($tree, static function (stdClass $condition) use ($members, $course, $cmid, $sectionid, &$found): void {
                    $found = $found || isset($members[self::previous($condition, $course, $cmid, $sectionid)]);
                });
            }
            return $found;
        };
        $names = [];
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->uservisible && !isset($members[$cm->id]) && $waits($cm->availability, (int)$cm->id, null)) {
                $names[] = $cm->get_formatted_name();
            }
        }
        foreach ($modinfo->get_section_info_all() as $section) {
            if ($waits($section->availability, null, (int)$section->id)) {
                $names[] = get_section_name($course, $section);
            }
        }
        return $names;
    }

    /**
     * Whether access restrictions name a grouping, or a group other than the one of their activity: copied as they are,
     * they may keep another group out.
     *
     * @param string $availability Restrictions as they are stored, '' for none.
     * @param int $own Group of the activity.
     * @return bool
     */
    public static function names_others(string $availability, int $own): bool {
        $tree = $availability === '' ? null : json_decode($availability);
        $found = false;
        if ($tree) {
            self::walk($tree, static function (stdClass $condition) use ($own, &$found): void {
                $group = self::group_named($condition);
                $found = $found || ($condition->type ?? '') === 'grouping' || ($group > 0 && $group !== $own);
            });
        }
        return $found;
    }

    /**
     * The group a restriction asks for.
     *
     * @param stdClass $condition Restriction.
     * @return int 0 when it is of another type, or takes any group.
     */
    private static function group_named(stdClass $condition): int {
        return ($condition->type ?? '') === 'group' ? (int)($condition->id ?? 0) : 0;
    }

    /**
     * Do something with every restriction of a tree.
     *
     * @param stdClass $node Tree, or a part of it.
     * @param callable $callback fn(stdClass $condition): void.
     * @return void
     */
    private static function walk(stdClass $node, callable $callback): void {
        if (!isset($node->c)) {
            $callback($node);
            return;
        }
        foreach ($node->c as $child) {
            self::walk($child, $callback);
        }
    }

    /**
     * What comes after the last activity of a set in the section of the first one.
     *
     * @param stdClass $cm Row of course_modules of the first activity.
     * @param int[] $members Course modules of the set.
     * @return int Course module id, 0 when nothing does.
     */
    private static function next_module(stdClass $cm, array $members): int {
        global $DB;
        $sequence = explode(',', (string)$DB->get_field('course_sections', 'sequence', ['id' => $cm->section]));
        $places = array_keys(array_intersect($sequence, $members));
        return $places ? (int)($sequence[end($places) + 1] ?? 0) : 0;
    }
}
