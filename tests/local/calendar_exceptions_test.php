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

use mod_googlemeet\calendar_sync_test_fake_rest;
use mod_googlemeet\task\calendar_update_event;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/calendar_sync_test_fake_rest.php');

/**
 * What an edit of the holidays, the cancelled dates or anything else sends to the Google Calendar series.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(calendar_sync::class)]
final class calendar_exceptions_test extends \advanced_testcase {
    /** @var calendar_sync_test_fake_rest Google. */
    private calendar_sync_test_fake_rest $rest;

    /**
     * An organiser in Madrid and a fake Google.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('Europe/London', 'Europe/London');
        $this->rest = new calendar_sync_test_fake_rest();
        calendar_sync::set_service_factory(fn() => $this->rest);
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => 'Europe/Madrid', 'email' => 'organiser@example.com']));
    }

    /**
     * Restore the default service factory (it is static state shared by every test).
     */
    protected function tearDown(): void {
        calendar_sync::set_service_factory(null);
        parent::tearDown();
    }

    /**
     * Midnight in Madrid.
     *
     * @param string $day Date.
     * @return int
     */
    private static function midnight(string $day): int {
        return (new \DateTime($day, new \DateTimeZone('Europe/Madrid')))->getTimestamp();
    }

    /**
     * Form data of a class at 18:30 on Mondays and Wednesdays of March and April 2026, with a week off and a cancelled day.
     *
     * @return array
     */
    private static function form(): array {
        return [
            'name' => 'Law', 'creatoremail' => 'organiser@example.com',
            'eventdate' => self::midnight('2026-03-02'), 'eventenddate' => self::midnight('2026-04-29'),
            'starthour' => 18, 'startminute' => 30, 'endhour' => 20, 'endminute' => 0,
            'addmultiply' => 1, 'days' => ['Mon' => '1', 'Wed' => '1'], 'period' => 1,
            'holiday_repeats' => 1, 'holidayname' => ['Easter'],
            'holidaystartdate' => [self::midnight('2026-03-30')], 'holidayenddate' => [self::midnight('2026-04-05')],
            'cancelled_repeats' => 2, 'cancelledreason' => ['Strike', 'No class that day'],
            'cancelleddate' => [self::midnight('2026-03-11'), self::midnight('2026-03-12')],
        ];
    }

    /** @var string The dates left out of that series: a cancelled class before the clock change, two holidays after it. */
    private const LEFT_OUT = 'EXDATE;TZID=Europe/Madrid:20260311T183000,20260330T183000,20260401T183000';

    /**
     * Create the activity and link it to a Google event.
     *
     * @return array [activity id, form data ready to be saved again]
     */
    private function create_linked(): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['startdate' => 1700000000]);
        $created = $this->getDataGenerator()->create_module('googlemeet', self::form() + ['course' => $course->id]);
        $DB->set_field('googlemeet', 'eventid', 'evt0123abc', ['id' => $created->id]);
        $data = $DB->get_record('googlemeet', ['id' => $created->id]);
        $data->instance = $created->id;
        $data->coursemodule = $created->cmid;
        foreach (self::form() as $field => $value) {
            $data->$field = $value;
        }
        return [(int)$created->id, $data];
    }

    /**
     * Patches waiting for cron.
     *
     * @return int
     */
    private static function waiting(): int {
        return count(\core\task\manager::get_adhoc_tasks(calendar_update_event::class, false, true));
    }

    /**
     * Run the waiting patches and return what Google got.
     *
     * @return array[] Bodies.
     */
    private function run_patches(): array {
        ob_start();
        $this->runAdhocTasks(calendar_update_event::class);
        ob_end_clean();
        return array_column($this->rest->calls, 'body');
    }

    /**
     * The event is created with the form's holidays and cancelled dates left out, though nothing is stored yet, and it is
     * the same event the stored activity describes.
     */
    public function test_the_new_series_leaves_the_forms_dates_out(): void {
        global $DB;
        $form = (object)(self::form() + ['timezone' => 'Europe/Madrid']);
        $body = calendar_sync::form_body($form);
        $this->assertSame([
            'RRULE:FREQ=WEEKLY;INTERVAL=1;UNTIL=20260429T215959Z;BYDAY=MO,WE',
            self::LEFT_OUT,
        ], $body['recurrence']);
        $this->assertSame(['dateTime' => '2026-03-02T18:30:00', 'timeZone' => 'Europe/Madrid'], $body['start']);

        [$id] = $this->create_linked();
        $stored = calendar_sync::current_body($DB->get_record('googlemeet', ['id' => $id]));
        $this->assertSame($body, $stored);
        $this->assertFalse(calendar_sync::needs_patch($body, $stored));

        // Control: without them the series has only its rule.
        $form->holiday_repeats = 0;
        $form->cancelled_repeats = 0;
        $this->assertCount(1, calendar_sync::form_body($form)['recurrence']);
    }

    /**
     * Changing only a cancelled date, or only a holiday, queues one patch that carries the new dates; saving the same does not.
     */
    public function test_changing_only_the_dates_left_out_queues_a_patch(): void {
        [, $data] = $this->create_linked();

        googlemeet_update_instance(clone $data);
        $this->assertSame(0, self::waiting());

        $data->cancelled_repeats = 1;
        $data->cancelleddate = [self::midnight('2026-03-18')];
        googlemeet_update_instance(clone $data);
        $this->assertSame(1, self::waiting());
        $this->assertSame(
            'EXDATE;TZID=Europe/Madrid:20260318T183000,20260330T183000,20260401T183000',
            $this->run_patches()[0]['recurrence'][1]
        );

        $data->holiday_repeats = 0;
        googlemeet_update_instance(clone $data);
        $this->assertSame('EXDATE;TZID=Europe/Madrid:20260318T183000', $this->run_patches()[1]['recurrence'][1]);
    }

    /**
     * A save made while the patch of the previous one is running is sent too; one made before it starts joins it.
     */
    public function test_a_save_during_the_patch_is_not_lost(): void {
        global $DB;
        [, $data] = $this->create_linked();
        $save = static function (string $name) use ($data): void {
            $data->name = $name;
            googlemeet_update_instance(clone $data);
        };

        $save('First');
        $save('Second');
        $this->assertSame(1, self::waiting(), 'Control: two saves before cron are one patch.');

        $DB->set_field('task_adhoc', 'timestarted', time(), ['classname' => '\\' . calendar_update_event::class]);
        $this->assertSame(0, self::waiting());
        $save('Third');
        $this->assertSame(1, self::waiting());

        $DB->delete_records_select('task_adhoc', 'timestarted IS NOT NULL');
        $this->assertSame('Third', $this->run_patches()[0]['summary']);
    }

    /**
     * Another organiser never gets the event of the first one's calendar, also with a patch already waiting; the same
     * organiser written another way keeps it.
     */
    public function test_a_new_organiser_does_not_get_the_old_ones_event(): void {
        global $DB;
        [$id, $data] = $this->create_linked();
        $stored = static fn() => $DB->get_field('googlemeet', 'eventid', ['id' => $id]);
        $data->name = 'First';
        $data->creatoremail = ' Organiser@Example.com ';
        googlemeet_update_instance(clone $data);
        $this->assertSame('evt0123abc', $stored());
        $this->assertSame(['First'], array_column($this->run_patches(), 'summary'), 'Control: the organiser gets it.');

        $data->name = 'Second';
        googlemeet_update_instance(clone $data);
        $this->assertSame(1, self::waiting());
        $this->setUser($this->getDataGenerator()->create_user(['email' => 'other@example.com']));
        $data->name = 'Third';
        $data->creatoremail = 'other@example.com';
        googlemeet_update_instance(clone $data);

        $this->assertNull($stored());
        $this->assertSame('other@example.com', $DB->get_field('googlemeet', 'creatoremail', ['id' => $id]));
        $this->assertCount(1, $this->run_patches(), 'Nothing more is sent.');
        $this->assertFalse(calendar_sync::queue_delete($DB->get_record('googlemeet', ['id' => $id]), 0, 'activity'));
        $data->name = 'Fourth';
        googlemeet_update_instance(clone $data);
        $this->assertSame(0, self::waiting());
    }

    /**
     * A fortnightly rule tells Google which day starts the week when it is not the rule's own default.
     */
    public function test_a_fortnightly_rule_names_the_first_day_of_the_week(): void {
        global $CFG;
        $form = (object)(['timezone' => 'Europe/Madrid', 'period' => 2, 'holiday_repeats' => 0, 'cancelled_repeats' => 0]
            + self::form());
        $CFG->calendar_startwday = '0';
        $this->assertStringEndsWith(';BYDAY=MO,WE;WKST=SU', calendar_sync::form_body($form)['recurrence'][0]);
        $CFG->calendar_startwday = '1';
        $this->assertStringEndsWith(';BYDAY=MO,WE', calendar_sync::form_body($form)['recurrence'][0]);
    }
}
