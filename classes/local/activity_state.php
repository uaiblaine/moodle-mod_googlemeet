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
 * What an activity has of the settings that can be given to the activities of the other groups.
 *
 * Every day is written as Y-m-d in the timezone of the activity, and everything is told by what it is and never by the id
 * of its row: a save of the activity writes its rows anew.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_state {
    /** @var stdClass Activity record, its dates in its timezone. */
    public readonly stdClass $record;

    /** @var int Its course module. */
    public readonly int $cmid;

    /** @var string Timezone of its schedule. */
    public readonly string $timezone;

    /** @var bool Whether its group is not in the course. */
    public readonly bool $isclosed;

    /** @var int When its course starts. */
    public readonly int $coursestart;

    /** @var stdClass[] Its exclusion periods (name, startdate, enddate, timezone), by "first day/last day". */
    public readonly array $holidays;

    /** @var stdClass[] Its cancelled classes (cancelleddate, reason, timezone), by day. */
    public readonly array $cancelled;

    /** @var int[][] Starts of its classes that have not begun, by day. */
    public readonly array $classes;

    /** @var bool[] Days of its classes that have begun, as keys. */
    public readonly array $begun;

    /** @var string[] Content hashes of the files students download, by name. */
    public readonly array $files;

    /** @var string[] Content hashes of the files of its description, by path and name. */
    public readonly array $images;

    /**
     * Only {@see self::read()} makes one.
     */
    private function __construct() {
    }

    /**
     * Read some activities of one course, each table once.
     *
     * @param stdClass[] $records Course module id => activity record.
     * @return self[] By course module id, in the same order.
     */
    public static function read(array $records): array {
        global $DB;
        if (!$records) {
            return [];
        }
        $now = \core\di::get(\core\clock::class)->time();
        $rows = [];
        [$insql, $params] = $DB->get_in_or_equal(array_column($records, 'id'));
        foreach (['googlemeet_holidays', 'googlemeet_cancelled', 'googlemeet_events'] as $table) {
            foreach ($DB->get_records_select($table, "googlemeetid $insql", $params, 'id') as $row) {
                $rows[$table][$row->googlemeetid][] = $row;
            }
        }
        $files = self::files(array_keys($records));
        $courseid = (int)reset($records)->course;
        $groups = $DB->get_records_menu('groups', ['courseid' => $courseid], '', 'id, courseid');
        $coursestart = (int)$DB->get_field('course', 'startdate', ['id' => $courseid], MUST_EXIST);

        $states = [];
        foreach ($records as $cmid => $record) {
            $id = (int)$record->id;
            // One older than the timezones is read as its next save writes it.
            $written = schedule_zone::is_valid($record->timezone ?? null) ? (object)[
                'timezone' => $record->timezone,
                'settings' => [],
                'holidays' => $rows['googlemeet_holidays'][$id] ?? [],
                'cancelled' => $rows['googlemeet_cancelled'][$id] ?? [],
            ] : schedule_zone::written_schedule($record);
            $timezone = $written->timezone;
            $day = static fn($time): string => schedule_zone::day((int)$time, $timezone);
            $holidays = [];
            foreach ($written->holidays as $row) {
                $holidays[$day($row->startdate) . '/' . $day($row->enddate)] = (object)['name' => (string)$row->name,
                    'startdate' => (int)$row->startdate, 'enddate' => (int)$row->enddate, 'timezone' => $timezone];
            }
            $cancelled = [];
            foreach ($written->cancelled as $row) {
                $cancelled[$day($row->cancelleddate)] = (object)['reason' => (string)$row->reason,
                    'cancelleddate' => (int)$row->cancelleddate, 'timezone' => $timezone];
            }
            $classes = [];
            $begun = [];
            foreach ($rows['googlemeet_events'][$id] ?? [] as $row) {
                if ((int)$row->eventdate > $now) {
                    $classes[$day($row->eventdate)][] = (int)$row->eventdate;
                } else {
                    $begun[$day($row->eventdate)] = true;
                }
            }
            ksort($holidays);
            ksort($cancelled);
            ksort($classes);
            $state = new self();
            $state->record = (object)($written->settings + ['timezone' => $timezone] + (array)$record);
            $state->cmid = (int)$cmid;
            $state->timezone = $timezone;
            $state->isclosed = (int)$record->groupid !== group_fence::EVERYBODY && !isset($groups[$record->groupid]);
            $state->coursestart = $coursestart;
            $state->holidays = $holidays;
            $state->cancelled = $cancelled;
            $state->classes = $classes;
            $state->begun = $begun;
            $state->files = $files['attachment'][$cmid] ?? [];
            $state->images = $files['intro'][$cmid] ?? [];
            $states[$cmid] = $state;
        }
        return $states;
    }

    /**
     * What the files of some activities hold.
     *
     * @param int[] $cmids Course modules.
     * @return array[] attachment and intro => course module id => content hashes by name, or by path and name.
     */
    private static function files(array $cmids): array {
        global $DB;
        $contexts = [];
        foreach ($cmids as $cmid) {
            $contexts[\context_module::instance($cmid)->id] = $cmid;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($contexts));
        $rows = $DB->get_records_select(
            'files',
            "contextid $insql AND component = 'mod_googlemeet' AND filearea IN ('attachment', 'intro') AND itemid = 0
                AND filename <> '.'",
            $params,
            'filepath, filename',
            'id, contextid, filearea, filepath, filename, contenthash'
        );
        $files = [];
        foreach ($rows as $row) {
            $name = $row->filearea === 'attachment' ? $row->filename : $row->filepath . $row->filename;
            $files[$row->filearea][$contexts[$row->contextid]][$name] = $row->contenthash;
        }
        return $files;
    }

    /**
     * Whether the activity is a series of classes.
     *
     * @return bool
     */
    public function is_series(): bool {
        return !empty($this->record->addmultiply);
    }

    /**
     * The last day of the series.
     *
     * @return string
     */
    public function until(): string {
        return schedule_zone::day((int)$this->record->eventenddate, $this->timezone);
    }

    /**
     * Whether no class is held on any day of a period, by the exclusion periods the activity has.
     *
     * @param string $first First day.
     * @param string $last Last day.
     * @return bool
     */
    public function excludes(string $first, string $last): bool {
        for ($day = $first; $day <= $last; $day = schedule_zone::add_days($day, 1)) {
            if (!schedule::is_holiday(schedule_zone::at($day, 12, 0, $this->timezone), $this->holidays)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The description as one value, its files included.
     *
     * @return array
     */
    public function description(): array {
        return [(string)$this->record->intro, (string)$this->record->introformat, $this->images];
    }

    /**
     * What tells this state from any other one: a change made to the activity after somebody looked at it shows here.
     *
     * @return string
     */
    public function fingerprint(): string {
        $columns = array_merge(...array_values(group_changes::COLUMNS));
        $columns = [...$columns, 'eventdate', 'eventenddate', 'starthour', 'startminute', 'endhour', 'endminute', 'addmultiply',
            'period', 'groupid'];
        $values = array_map(fn(string $column): string => (string)($this->record->$column ?? ''), $columns);
        $days = array_keys(calendar_sync::normalise_days($this->record->days ?? null));
        return sha1(json_encode([$values, $days, array_keys($this->holidays), array_keys($this->cancelled), $this->description(),
            $this->files]));
    }
}
