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

use mod_googlemeet\local\schedule_zone;
use mod_googlemeet\task\calendar_update_event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');

/**
 * The schedule of an activity has one timezone, whoever saves the form.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(schedule_zone::class)]
#[CoversClass(\mod_googlemeet_mod_form::class)]
final class schedule_timezone_test extends \advanced_testcase {
    /** @var \stdClass Course of the activities. */
    private \stdClass $course;

    /** @var \stdClass Teacher in Madrid who creates them. */
    private \stdClass $creator;

    /**
     * A site in London, with a course and a teacher in Madrid.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('Europe/London', 'Europe/London');
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course(['startdate' => 1700000000]);
        $this->creator = $this->getDataGenerator()->create_and_enrol(
            $this->course,
            'editingteacher',
            ['timezone' => 'Europe/Madrid', 'email' => 'organiser@example.com']
        );
    }

    /**
     * Forget the submission a test mocked.
     */
    protected function tearDown(): void {
        $_POST = [];
        parent::tearDown();
    }

    /**
     * Midnight of a day.
     *
     * @param string $day Date, or an expression like "monday +2 weeks".
     * @param string $zone Timezone.
     * @return int
     */
    private static function midnight(string $day, string $zone = 'Europe/Madrid'): int {
        return (new \DateTime($day, new \DateTimeZone($zone)))->setTime(0, 0)->getTimestamp();
    }

    /**
     * A fortnightly class on Mondays and Thursdays over the next year's spring, linked to Google, with a holiday and a
     * cancelled date.
     *
     * @param array $changes Settings that replace the defaults.
     * @return \stdClass Activity record.
     */
    private function create_series(array $changes = []): \stdClass {
        global $DB;
        $year = (int)gmdate('Y') + 1;
        $this->setUser($this->creator);
        $id = $this->getDataGenerator()->create_module('googlemeet', $changes + [
            'course' => $this->course->id, 'name' => 'Law', 'creatoremail' => 'organiser@example.com',
            'eventdate' => self::midnight("first monday of february $year"),
            'eventenddate' => self::midnight("first monday of may $year"),
            'starthour' => 0, 'startminute' => 30, 'endhour' => 2, 'endminute' => 0,
            'addmultiply' => 1, 'days' => ['Mon' => '1', 'Thu' => '1'], 'period' => 1,
            'holiday_repeats' => 1, 'holidayname' => ['Break'],
            'holidaystartdate' => [self::midnight("second monday of march $year")],
            'holidayenddate' => [self::midnight("second thursday of march $year")],
            'cancelled_repeats' => 1, 'cancelledreason' => ['Strike'],
            'cancelleddate' => [self::midnight("third monday of march $year")],
        ])->id;
        $DB->set_field('googlemeet', 'eventid', 'evt0123abc', ['id' => $id]);
        return $DB->get_record('googlemeet', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Everything the plugin stores about when the classes are.
     *
     * @param int $id Activity id.
     * @return array
     */
    private static function stored(int $id): array {
        global $DB;
        $columns = 'id, name, timezone, eventdate, eventenddate, starthour, startminute, endhour, endminute, addmultiply, days, '
            . 'period';
        return [
            $DB->get_record('googlemeet', ['id' => $id], $columns),
            $DB->get_records('googlemeet_events', ['googlemeetid' => $id], 'eventdate', 'id, eventdate, duration, autosynced'),
            array_values($DB->get_records('googlemeet_holidays', ['googlemeetid' => $id], 'startdate', 'startdate, enddate, name')),
            array_values($DB->get_records('googlemeet_cancelled', ['googlemeetid' => $id], '', 'cancelleddate, reason')),
            array_values($DB->get_records(
                'event',
                ['modulename' => 'googlemeet', 'instance' => $id],
                'timestart',
                'timestart, timeduration'
            )),
        ];
    }

    /**
     * Build the settings form of an activity as the current user sees it.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return array [form, its QuickForm]
     */
    private function open_form(\stdClass $googlemeet): array {
        global $PAGE;
        $PAGE = new \moodle_page();
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($this->course);
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeet->id, 0, false, MUST_EXIST);
        [$cm, , , $data, $cw] = get_moduleinfo_data($cm, $this->course);
        $form = new \mod_googlemeet_mod_form($data, $cw->section, $cm, $this->course);
        $form->set_data($data);
        return [$form, (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form)];
    }

    /**
     * What a browser posts back when the form is saved as it was shown.
     *
     * @param \MoodleQuickForm $mform QuickForm with its defaults.
     * @return array
     */
    private static function as_submitted(\MoodleQuickForm $mform): array {
        $post = [];
        $collect = static function ($element) use (&$collect, &$post): void {
            if ($element->getType() === 'date_selector') {
                $post[$element->getName()] = array_map(static fn($v) => is_array($v) ? reset($v) : $v, $element->getValue());
            } else if ($element instanceof \HTML_QuickForm_group) {
                array_map($collect, $element->getElements());
            } else if ($element->getType() === 'checkbox' || $element->getType() === 'advcheckbox') {
                if ($element->getChecked()) {
                    $post[$element->getName()] = 1;
                }
            } else if (in_array($element->getType(), ['text', 'select', 'hidden', 'filemanager'], true)) {
                $value = $element->getValue();
                $value = is_array($value) ? reset($value) : $value;
                if ((string)$value !== '') {
                    $post[$element->getName()] = $value;
                }
            }
        };
        array_map($collect, $mform->_elements);
        parse_str(http_build_query($post), $nested);
        // Two values the browser's scripts provide.
        $nested['availabilityconditionsjson'] = '{"op":"&","c":[],"showc":[]}';
        $nested['introeditor'] = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0];
        return $nested;
    }

    /**
     * Hand submitted data to the module callback as core does.
     *
     * @param \stdClass $googlemeet Activity record.
     * @param \stdClass $data Data of the form.
     * @return void
     */
    private function update(\stdClass $googlemeet, \stdClass $data): void {
        $data->instance = $googlemeet->id;
        ['text' => $data->intro, 'format' => $data->introformat] = $data->introeditor;
        googlemeet_update_instance($data);
    }

    /**
     * Save the form of an activity exactly as the current user sees it.
     *
     * @param \stdClass $googlemeet Activity record.
     * @return void
     */
    private function save_as_shown(\stdClass $googlemeet): void {
        [, $mform] = $this->open_form($googlemeet);
        \mod_googlemeet_mod_form::mock_submit(self::as_submitted($mform));
        [$form] = $this->open_form($googlemeet);
        $data = $form->get_data();
        $this->assertNotNull($data, 'The form is valid: ' . json_encode($form->validation(
            (array)(new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form)->exportValues(),
            []
        )));
        $this->update($googlemeet, $data);
        $_POST = [];
    }

    /**
     * Timezones of the people who save the form.
     *
     * @return array
     */
    public static function reader_provider(): array {
        return [
            'west' => ['America/Los_Angeles'],
            'east' => ['Asia/Tokyo'],
            'with other clock changes' => ['America/New_York'],
        ];
    }

    /**
     * Saving unchanged data from another timezone changes nothing in Moodle and sends nothing to Google.
     *
     * @param string $zone Timezone of the teacher who saves.
     */
    #[DataProvider('reader_provider')]
    public function test_saving_unchanged_from_another_timezone_changes_nothing(string $zone): void {
        $googlemeet = $this->create_series();
        $before = self::stored($googlemeet->id);
        $this->assertGreaterThan(15, count($before[1]));
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher', ['timezone' => $zone]));

        $this->save_as_shown($googlemeet);

        $this->assertEquals($before, self::stored($googlemeet->id));
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(calendar_update_event::class));

        // Control: the same way of saving does write what the teacher changes.
        $_POST = [];
        [, $mform] = $this->open_form($googlemeet);
        \mod_googlemeet_mod_form::mock_submit(['starthour' => 1] + self::as_submitted($mform));
        [$form] = $this->open_form($googlemeet);
        $this->update($googlemeet, $form->get_data());
        $this->assertNotEquals($before[1], self::stored($googlemeet->id)[1]);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(calendar_update_event::class));
    }

    /**
     * A new activity is scheduled in the timezone of who creates it, and stays in it.
     */
    public function test_a_new_activity_records_its_creators_timezone(): void {
        global $DB;
        $googlemeet = $this->create_series();
        $this->assertSame('Europe/Madrid', $googlemeet->timezone);

        $data = clone $googlemeet;
        $data->instance = $googlemeet->id;
        $data->coursemodule = get_coursemodule_from_instance('googlemeet', $googlemeet->id)->id;
        $data->days = json_decode($data->days, true);
        $data->timezone = 'Asia/Tokyo';
        googlemeet_update_instance($data);
        $this->assertSame('Europe/Madrid', $DB->get_field('googlemeet', 'timezone', ['id' => $googlemeet->id]));
    }

    /**
     * When the form is opened, where, and the class it offers.
     *
     * @return array
     */
    public static function first_class_provider(): array {
        return [
            'within an hour' => ['2026-03-10 13:20', 'Europe/London', '2026-03-10', 14],
            'on the hour' => ['2026-03-10 13:00', 'Europe/London', '2026-03-10', 14],
            'the last that ends the same day' => ['2026-03-10 21:59', 'Europe/London', '2026-03-10', 22],
            'one that would end at midnight' => ['2026-03-10 22:00', 'Europe/London', '2026-03-11', 8],
            'the hour is on the next day' => ['2026-03-10 23:30', 'Europe/London', '2026-03-11', 8],
            // On the server it is 16:20 of the day before.
            'already tomorrow in the east' => ['2026-03-11 01:20', 'Asia/Tokyo', '2026-03-11', 2],
            // On the server it is 05:30 of the next day.
            'still yesterday in the west' => ['2026-03-10 22:30', 'America/Los_Angeles', '2026-03-11', 8],
            'the eve of a day with 23 hours' => ['2026-03-28 23:30', 'Europe/Madrid', '2026-03-29', 8],
        ];
    }

    /**
     * A new activity is offered an hour of class from the next full hour, on the day it starts.
     *
     * @param string $now Local date and time.
     * @param string $zone Timezone of the schedule.
     * @param string $day Day offered.
     * @param int $hour Hour offered.
     */
    #[DataProvider('first_class_provider')]
    public function test_the_first_class_offered(string $now, string $zone, string $day, int $hour): void {
        $this->assertSame(
            ['eventdate' => self::midnight($day, $zone), 'starthour' => $hour, 'startminute' => 0, 'endhour' => $hour + 1,
                'endminute' => 0],
            schedule_zone::first_class((new \DateTime($now, new \DateTimeZone($zone)))->getTimestamp(), $zone)
        );
    }

    /**
     * The date and the times a form shows.
     *
     * @param \MoodleQuickForm $mform QuickForm with its defaults.
     * @return string Y-m-d H:i-H:i.
     */
    private static function times_shown(\MoodleQuickForm $mform): string {
        $post = self::as_submitted($mform);
        $date = $post['eventdate'];
        return sprintf(
            '%04d-%02d-%02d %02d:%02d-%02d:%02d',
            $date['year'],
            $date['month'],
            $date['day'],
            $post['starthour'],
            $post['startminute'],
            $post['endhour'],
            $post['endminute']
        );
    }

    /**
     * The form of a new activity offers that class in its creator's timezone; an existing one shows its own.
     */
    public function test_only_a_new_activity_is_offered_times(): void {
        global $PAGE;
        $googlemeet = $this->create_series();
        // It is 14:20 in Madrid.
        $this->mock_clock_with_frozen((new \DateTime('2026-03-10 13:20', new \DateTimeZone('Europe/London')))->getTimestamp());

        $PAGE = new \moodle_page();
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($this->course);
        [, , $cw, , $data] = prepare_new_moduleinfo_data($this->course, 'googlemeet', 0);
        $form = new \mod_googlemeet_mod_form($data, $cw->section, null, $this->course);
        $form->set_data($data);
        $this->assertSame(
            '2026-03-10 15:00-16:00',
            self::times_shown((new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form))
        );

        [, $mform] = $this->open_form($googlemeet);
        $day = schedule_zone::day((int)$googlemeet->eventdate, 'Europe/Madrid');
        $this->assertSame("{$day} 00:30-02:00", self::times_shown($mform));
    }

    /**
     * Late in the evening the class is offered for tomorrow, and a series saved as offered does not end before it.
     */
    public function test_a_new_series_repeats_until_the_offered_day(): void {
        global $PAGE;
        // It is 23:20 in Madrid, on a day after the real one, so that "today" of the date selector is before it.
        $this->mock_clock_with_frozen((new \DateTime('2030-03-10 23:20', new \DateTimeZone('Europe/Madrid')))->getTimestamp());
        $this->setUser($this->creator);

        $PAGE = new \moodle_page();
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($this->course);
        [, , $cw, , $data] = prepare_new_moduleinfo_data($this->course, 'googlemeet', 0);
        $form = new \mod_googlemeet_mod_form($data, $cw->section, null, $this->course);
        $form->set_data($data);
        $post = self::as_submitted((new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form));

        $days = [];
        foreach (['eventdate', 'eventenddate'] as $field) {
            $date = $post[$field];
            $days[$field] = sprintf('%04d-%02d-%02d', $date['year'], $date['month'], $date['day']);
        }
        $this->assertSame(['eventdate' => '2030-03-11', 'eventenddate' => '2030-03-11'], $days);
    }

    /**
     * The form names the timezone of the schedule only to somebody in another one.
     */
    public function test_the_form_says_which_timezone_it_is_in(): void {
        $googlemeet = $this->create_series();
        [, $mform] = $this->open_form($googlemeet);
        $this->assertFalse($mform->elementExists('scheduletimezone'));

        $this->setUser($this->getDataGenerator()->create_and_enrol(
            $this->course,
            'editingteacher',
            ['timezone' => 'Asia/Tokyo']
        ));
        [, $mform] = $this->open_form($googlemeet);
        $this->assertTrue($mform->elementExists('scheduletimezone'));
        $text = $mform->getElement('scheduletimezone')->toHtml();
        $this->assertStringContainsString('Europe/Madrid', $text);
        $this->assertStringContainsString('Asia/Tokyo', $text);
        $first = $mform->getElement('eventtime')->getElements()[0]->getValue();
        [$day, $month, $year] = [(int)$first['day'][0], (int)$first['month'][0], (int)$first['year'][0]];
        $this->assertSame('Mon', gmdate('D', gmmktime(0, 0, 0, $month, $day, $year)), 'The day of the class, not of the reader.');
    }

    /**
     * An activity saved from a timezone and never given one: where the organiser is, and what the record then says.
     *
     * @return array
     */
    public static function adoption_provider(): array {
        return [
            'organiser saved it' => ['Europe/Madrid', 10, 'Europe/Madrid', 'Europe/Madrid', '10:00', ['Mon', 'Thu']],
            'organiser in the east' => ['America/Sao_Paulo', 20, 'Asia/Tokyo', 'Asia/Tokyo', '08:00', ['Tue', 'Fri']],
            'organiser in the west' => ['Asia/Tokyo', 10, 'America/Sao_Paulo', 'America/Sao_Paulo', '22:00', ['Sun', 'Wed']],
            // Other clock changes would move some classes, so the schedule stays in the server's timezone.
            'other clock changes' => ['Europe/London', 10, 'Asia/Tokyo', 'Europe/London', '10:00', ['Mon', 'Thu']],
            'no organiser' => ['Europe/London', 10, '', 'Europe/London', '10:00', ['Mon', 'Thu']],
        ];
    }

    /**
     * The first need of a timezone records one without moving a session, its holiday or its cancelled date.
     *
     * @param string $savedin Timezone of who last saved the activity.
     * @param int $hour Hour of the class there.
     * @param string $organiser Timezone of the organiser, '' for an activity without one.
     * @param string $expected Timezone recorded.
     * @param string $localtime Local time of the class.
     * @param string[] $weekdays Weekdays recorded.
     */
    #[DataProvider('adoption_provider')]
    public function test_an_activity_without_a_timezone_gets_one_in_place(
        string $savedin,
        int $hour,
        string $organiser,
        string $expected,
        string $localtime,
        array $weekdays
    ): void {
        global $DB;
        $this->creator->timezone = $savedin;
        $DB->set_field('user', 'timezone', $savedin, ['id' => $this->creator->id]);
        $year = (int)gmdate('Y') + 1;
        $googlemeet = $this->create_series([
            'eventdate' => self::midnight("first monday of february $year", $savedin),
            'eventenddate' => self::midnight("first monday of may $year", $savedin),
            'starthour' => $hour, 'startminute' => 0, 'endhour' => $hour + 1, 'endminute' => 0,
            'holiday_repeats' => 0, 'cancelled_repeats' => 0,
        ]);
        // As it was stored before the column: excluded and cancelled days are days of the server, London.
        $sessions = array_values($DB->get_fieldset('googlemeet_events', 'eventdate', ['googlemeetid' => $googlemeet->id]));
        $midnight = static fn(int $i): int => (new \DateTime('@' . $sessions[$i]))
            ->setTimezone(new \DateTimeZone('Europe/London'))->setTime(0, 0)->getTimestamp();
        $DB->insert_record('googlemeet_cancelled', (object)['googlemeetid' => $googlemeet->id, 'cancelleddate' => $midnight(3),
            'timemodified' => 1]);
        $DB->update_record('googlemeet', (object)[
            'id' => $googlemeet->id, 'timezone' => null, 'creatoruserid' => 0,
            'creatoremail' => $organiser === '' ? 'nobody@example.com' : 'organiser@example.com',
        ]);
        $DB->set_field('user', 'timezone', $organiser ?: '99', ['id' => $this->creator->id]);
        $rows = $DB->get_records('googlemeet_events', ['googlemeetid' => $googlemeet->id]);
        $iscancelled = static fn(int $i): bool => (bool)local\schedule::is_cancelled(
            (int)$sessions[$i],
            local\schedule::get_cancelled($googlemeet->id)
        );
        $this->assertSame([false, true, false], [$iscancelled(2), $iscancelled(3), $iscancelled(4)]);

        schedule_zone::ensure((int)$googlemeet->id);

        $after = $DB->get_record('googlemeet', ['id' => $googlemeet->id]);
        $this->assertSame($expected, $after->timezone);
        $this->assertSame($localtime, sprintf('%02d:%02d', $after->starthour, $after->startminute));
        $this->assertEqualsCanonicalizing($weekdays, array_keys(json_decode($after->days, true)));
        $this->assertEquals($rows, $DB->get_records('googlemeet_events', ['googlemeetid' => $googlemeet->id]));
        $this->assertSame([false, true, false], [$iscancelled(2), $iscancelled(3), $iscancelled(4)]);

        // The next save writes the same sessions again.
        $this->setUser($this->creator);
        $this->save_as_shown($after);
        $this->assertEquals(
            $sessions,
            array_values($DB->get_fieldset('googlemeet_events', 'eventdate', ['googlemeetid' => $googlemeet->id]))
        );
    }

    /**
     * The form refuses a holiday period that ends before it starts, and holidays that leave no class at all.
     */
    public function test_holiday_periods_are_validated(): void {
        $googlemeet = $this->create_series();
        [, $mform] = $this->open_form($googlemeet);
        $post = self::as_submitted($mform);
        $errors = function (array $changes) use ($post, $googlemeet): array {
            \mod_googlemeet_mod_form::mock_submit(array_replace($post, $changes));
            [$form, $mform] = $this->open_form($googlemeet);
            return $form->validation($mform->exportValues(), []);
        };
        $this->assertSame([], $errors([]));

        $day = static fn(int $time): array => ['day' => (int)userdate($time, '%d', 'Europe/Madrid'),
            'month' => (int)userdate($time, '%m', 'Europe/Madrid'), 'year' => (int)userdate($time, '%Y', 'Europe/Madrid')];
        $first = (int)$googlemeet->eventdate;
        $this->assertArrayHasKey('holidayenddate[0]', $errors(['holidayenddate' => [$day($first)]]));
        $this->assertArrayHasKey('days', $errors([
            'holidaystartdate' => [$day($first)],
            'holidayenddate' => [$day((int)$googlemeet->eventenddate)],
        ]));
    }
}
