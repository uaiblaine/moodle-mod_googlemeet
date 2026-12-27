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

use mod_googlemeet\local\attendance\passes;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\task\forget_attendance_passes;
use mod_googlemeet\tests\attendance_source_double;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/googlemeet/lib.php');
require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/attendance_source_double.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * Each pass in the room and who ran the class: kept at the read, filled in later, moved, emptied, never lost by a read.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(passes::class)]
#[CoversClass(service::class)]
#[CoversClass(forget_attendance_passes::class)]
#[CoversClass(\restore_googlemeet_activity_structure_step::class)]
final class attendance_passes_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass Activity record. */
    private $googlemeet;
    /** @var \stdClass Organiser, an editing teacher. */
    private $olga;
    /** @var \stdClass Non-editing teacher. */
    private $paulo;
    /** @var \stdClass Student. */
    private $ana;
    /** @var \stdClass Student. */
    private $luis;

    /**
     * An activity with attendance on, two teachers and two students.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('attendanceenabled', 1, 'googlemeet');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $enrol = fn(string $first, string $last, string $role): \stdClass => $gen->create_and_enrol(
            $this->course,
            $role,
            ['firstname' => $first, 'lastname' => $last, 'email' => strtolower($first) . '@example.com']
        );
        $this->olga = $enrol('Olga', 'Docente', 'editingteacher');
        $this->paulo = $enrol('Paulo', 'Monitor', 'teacher');
        $this->ana = $enrol('Ana', 'Costa', 'student');
        $this->luis = $enrol('Luis', 'Prado', 'student');
        $this->googlemeet = $this->activity();
    }

    /**
     * An activity of the course with attendance on and no session.
     *
     * @return \stdClass
     */
    private function activity(): \stdClass {
        global $DB;
        $gm = $this->getDataGenerator()->create_module('googlemeet', ['course' => $this->course->id]);
        $DB->delete_records('googlemeet_events', ['googlemeetid' => $gm->id]);
        $DB->update_record('googlemeet', (object)['id' => $gm->id, 'attendanceenabled' => 1,
            'url' => 'https://meet.google.com/abc-defg-hij', 'creatoremail' => 'olga@example.com',
            'creatoruserid' => $this->olga->id]);
        return $DB->get_record('googlemeet', ['id' => $gm->id]);
    }

    /**
     * Insert a session of one hour.
     *
     * @param int $start Start.
     * @param \stdClass|null $googlemeet Activity, the one of setUp() by default.
     * @return int
     */
    private function session(int $start, ?\stdClass $googlemeet = null): int {
        global $DB;
        return (int)$DB->insert_record('googlemeet_events', (object)['googlemeetid' => ($googlemeet ?? $this->googlemeet)->id,
            'eventdate' => $start, 'duration' => HOURSECS, 'timemodified' => time()]);
    }

    /**
     * A participant as a source returns it.
     *
     * @param string $name Display name.
     * @param string $gid Google id, '' for an anonymous one.
     * @param array $sessions [[start, end], ...].
     * @return array
     */
    private static function person(string $name, string $gid, array $sessions): array {
        return ['type' => $gid === '' ? 'anonymous' : 'signedin', 'displayname' => $name, 'googleuserid' => $gid,
            'email' => '', 'sessions' => $sessions];
    }

    /**
     * A source holding these meetings.
     *
     * @param array $meetings List of [start, end, participants].
     * @return attendance_source_double
     */
    private static function source(array $meetings): attendance_source_double {
        $source = new attendance_source_double();
        foreach ($meetings as $i => [$start, $end, $people]) {
            $source->conferences[] = ['name' => 'conferenceRecords/' . $i, 'start' => $start, 'end' => $end];
            $source->participants['conferenceRecords/' . $i] = $people;
        }
        return $source;
    }

    /**
     * Read a session as the task does.
     *
     * @param int $eventid Session.
     * @param attendance_source_double $source Source.
     * @param int|null $now Current time.
     * @param bool $asked A teacher asked for it; otherwise its row is read as it is.
     * @return \stdClass The sync row afterwards.
     */
    private function read(int $eventid, attendance_source_double $source, ?int $now = null, bool $asked = true): \stdClass {
        global $DB;
        if ($asked) {
            service::request_refetch((int)$this->googlemeet->id, $eventid);
        }
        $sync = $DB->get_record_sql('SELECT s.*, ge.eventdate, ge.duration FROM {googlemeet_attendance_sync} s
            JOIN {googlemeet_events} ge ON ge.id = s.eventid WHERE s.eventid = ?', [$eventid], MUST_EXIST);
        $status = service::process($this->googlemeet, $sync, $source, $now ?? time());
        $after = $DB->get_record('googlemeet_attendance_sync', ['eventid' => $eventid], '*', MUST_EXIST);
        $this->assertSame($after->status, $status);
        return $after;
    }

    /**
     * Rows of a session by display name.
     *
     * @param int $eventid Session.
     * @return \stdClass[]
     */
    private function rows(int $eventid): array {
        global $DB;
        return array_column($DB->get_records('googlemeet_attendance', ['eventid' => $eventid], 'displayname'), null, 'displayname');
    }

    /**
     * Every pass is kept as Google said it, of each account on its own; two devices at once are one pass, and for whoever
     * has one account the passes add up to the total of the row.
     */
    public function test_a_read_keeps_every_pass(): void {
        $t = time() - DAYSECS;
        $sid = $this->session($t);
        $this->read($sid, self::source([
            [$t - 300, $t + 1200, [
                self::person('Ana Costa', 'users/1', [[$t - 300, $t + 600], [$t + 700, $t + 1200]]),
                self::person('Luis Prado', 'users/2', [[$t, $t + 900], [$t + 100, $t + 1000]]),
                self::person('Visitor', '', [[$t + 60, $t + 90]]),
            ]],
            [$t + 1500, $t + 3600, [
                self::person('Ana Costa', 'users/1', [[$t + 1500, $t + 3600]]),
                self::person('Luis', 'users/3', [[$t + 1500, $t + 3000]]),
            ]],
        ]));

        $rows = $this->rows($sid);
        $this->assertSame('0-900,1000-1500,1800-3900', $rows['Ana Costa']->spans);
        $this->assertSame('0-1000', $rows['Luis Prado']->spans);
        $this->assertSame('0-1500', $rows['Luis']->spans);
        $this->assertSame('0-30', $rows['Visitor']->spans);
        $this->assertSame(
            [[$t - 300, $t + 600], [$t + 700, $t + 1200], [$t + 1500, $t + 3600]],
            passes::decode($rows['Ana Costa']->spans, (int)$rows['Ana Costa']->timejoined)
        );
        foreach ($rows as $name => $row) {
            $passes = passes::decode($row->spans, (int)$row->timejoined);
            $this->assertEquals($row->durationseconds, service::union_seconds($passes), $name);
            $this->assertEquals($row->timeleft, end($passes)[1], $name);
        }
    }

    /**
     * Two accounts of one person at the same time: the shared minutes count once in the totals, and the passes of each
     * account are still its own.
     */
    public function test_each_account_keeps_its_own_passes(): void {
        $t = time() - DAYSECS;
        $sid = $this->session($t);
        $source = self::source([[$t, $t + 3600, [
            self::person('Ana Costa', 'users/1', [[$t, $t + 1800]]),
            self::person('Costa Ana', 'users/9', [[$t + 600, $t + 3600]]),
        ]]]);
        $this->read($sid, $source);

        $rows = $this->rows($sid);
        $this->assertEquals([$this->ana->id, $this->ana->id], [$rows['Ana Costa']->userid, $rows['Costa Ana']->userid]);
        $this->assertEquals([1800, 1800], [$rows['Ana Costa']->durationseconds, $rows['Costa Ana']->durationseconds]);
        $this->assertSame(['0-1800', '0-3000'], [$rows['Ana Costa']->spans, $rows['Costa Ana']->spans]);
    }

    /**
     * Texts that say no passes.
     *
     * @return array[]
     */
    public static function unreadable_provider(): array {
        return [
            'never kept' => [null], 'empty' => [''], 'words' => ['yes'], 'half a pass' => ['0-10,20'],
            'backwards' => ['10-0'], 'a second pass backwards' => ['0-5,100-50'],
            'not from the first join' => ['5-10'], 'out of order' => ['0-10,50-60,20-30'],
            'overlapping' => ['0-10,5-20'], 'a sign' => ['0--10'], 'a line more' => ["0-10\n"], 'too large' => ['0-99999999999'],
        ];
    }

    /**
     * What is not a text the class writes says "not known", which is not the same as "nobody was there".
     *
     * @param string|null $text Stored text.
     */
    #[DataProvider('unreadable_provider')]
    public function test_an_unreadable_text_is_not_known(?string $text): void {
        $this->assertNull(passes::decode($text, 1000));
        $this->assertNull(passes::clean($text, 1000, 1010));
        $this->assertSame([[1000, 1010], [1020, 1020]], passes::decode('0-10,20-20', 1000), 'Control: one it writes.');
        $this->assertNull(passes::encode([]));
        // From a file, it also has to be about that row.
        $this->assertSame('0-10,20-20', passes::clean('0-10,20-20', 1000, 1020));
        $this->assertNull(passes::clean('0-10,20-20', 1000, 1030));
        $this->assertNull(passes::clean('0-0', 0, 0));
    }

    /**
     * Who ran the class is the fact of the first read: whoever is no teacher any more did run it, and whoever became one
     * since did not. Somebody matched to nobody is neither.
     */
    public function test_who_ran_the_class_is_recorded_once(): void {
        global $DB;
        $t = time() - DAYSECS;
        $sid = $this->session($t);
        $pass = [[$t, $t + 3600]];
        $source = self::source([[$t, $t + 3600, [
            self::person('Olga Docente', 'users/1', $pass), self::person('Paulo Monitor', 'users/2', $pass),
            self::person('Ana Costa', 'users/3', $pass), self::person('Visitor', '', $pass),
        ]]]);
        $this->read($sid, $source);
        $recorded = fn(): array => array_map(static fn(\stdClass $row): ?string => $row->isstaff, $this->rows($sid));
        $expected = ['Ana Costa' => '0', 'Olga Docente' => '1', 'Paulo Monitor' => '1', 'Visitor' => null];
        $this->assertEquals($expected, $recorded());

        // They change places.
        $context = \context_course::instance($this->course->id);
        $roles = $DB->get_records_menu('role', null, '', 'shortname, id');
        role_unassign($roles['teacher'], $this->paulo->id, $context->id);
        role_assign($roles['student'], $this->paulo->id, $context->id);
        role_unassign($roles['student'], $this->ana->id, $context->id);
        role_assign($roles['teacher'], $this->ana->id, $context->id);
        $today = \mod_googlemeet\local\attendance\report::staff($this->googlemeet);
        $this->assertArrayNotHasKey($this->paulo->id, $today);
        $this->assertArrayHasKey($this->ana->id, $today);

        $this->read($sid, $source);
        $this->assertEquals($expected, $recorded());

        // Another class, read now, is about who they are now.
        $later = $this->session($t + 7200);
        $this->read($later, self::source([[$t + 7200, $t + 9000, [
            self::person('Paulo Monitor', 'users/2', [[$t + 7200, $t + 9000]]),
            self::person('Ana Costa', 'users/3', [[$t + 7200, $t + 9000]]),
        ]]]));
        $this->assertEquals([1, 0], [$this->rows($later)['Ana Costa']->isstaff, $this->rows($later)['Paulo Monitor']->isstaff]);
    }

    /**
     * A teacher who says who a participant is changes the answer with the person, and "nobody" has none.
     */
    public function test_a_link_records_who_that_person_is(): void {
        global $DB;
        $t = time() - DAYSECS;
        $sid = $this->session($t);
        $this->read($sid, self::source([[$t, $t + 3600, [self::person('iPhone', 'users/7', [[$t, $t + 3600]])]]]));
        $id = (int)$this->rows($sid)['iPhone']->id;
        $link = function (int $userid) use ($id, $sid): ?string {
            service::link_manually($this->googlemeet, $id, $userid);
            return $this->rows($sid)['iPhone']->isstaff;
        };
        $this->assertNull($this->rows($sid)['iPhone']->isstaff);
        $this->assertSame('1', $link((int)$this->paulo->id));
        $this->assertSame('0', $link((int)$this->ana->id));
        $DB->set_field('googlemeet_attendance', 'isstaff', null, ['id' => $id]);
        $this->assertNull($link((int)$this->ana->id), 'The same person: what nobody recorded stays not known.');
        $this->assertNull($link(0));
        $this->assertSame('0-3600', $this->rows($sid)['iPhone']->spans, 'The passes are of the participant, whoever it is.');
    }

    /**
     * Reads of a class of two meetings, asked again when it is old.
     *
     * @return array[] Days after the class, meetings Google still has, who is stored afterwards, whether the page is told.
     */
    public static function old_read_provider(): array {
        $both = ['Ana Costa', 'Luis Prado'];
        return [
            'one of the two is gone' => [30, [1], $both, true],
            'both are gone' => [31, [], $both, true],
            'both are there' => [30, [0, 1], $both, false],
            'a recent class with one meeting less' => [20, [1], ['Luis Prado'], false],
        ];
    }

    /**
     * Google deletes the meetings of a class one by one: a read that finds fewer than before deletes nobody of an old class.
     *
     * @param int $days Days after the class.
     * @param int[] $left Meetings Google still has.
     * @param string[] $expected Who is stored afterwards.
     * @param bool $kept Whether the page says that the attendance read before was kept.
     */
    #[DataProvider('old_read_provider')]
    public function test_a_poorer_read_of_an_old_class_deletes_nobody(int $days, array $left, array $expected, bool $kept): void {
        $t = time() - 40 * DAYSECS;
        $sid = $this->session($t);
        $meetings = [
            [$t, $t + 1200, [self::person('Ana Costa', 'users/1', [[$t, $t + 1200]])]],
            [$t + 1300, $t + 3600, [self::person('Luis Prado', 'users/2', [[$t + 1300, $t + 3600]])]],
        ];
        $first = $this->read($sid, self::source($meetings), $t + 2 * HOURSECS);
        $this->assertEquals([service::STATUS_DONE, 2, null], [$first->status, $first->conferences, $first->message]);
        $before = $this->rows($sid);
        $this->assertSame(['Ana Costa', 'Luis Prado'], array_keys($before));

        $source = self::source(array_values(array_intersect_key($meetings, array_flip($left))));
        $again = $this->read($sid, $source, $t + $days * DAYSECS);
        $this->assertSame(service::STATUS_DONE, $again->status);
        $this->assertSame($kept ? service::MESSAGE_KEPT : null, $again->message);
        $this->assertEquals(0, $again->nextattempt);
        $this->assertSame($expected, array_keys($this->rows($sid)));
        $this->assertEquals(count($expected), $again->participants);
        if ($kept) {
            $this->assertEquals($before, $this->rows($sid));
            $this->assertEquals(2, $again->conferences);
        }
    }

    /**
     * An old class nothing was read of has nothing to lose: what is left of it is stored, or it says that there is no meeting.
     */
    public function test_an_old_class_never_read_is_read(): void {
        $t = time() - 40 * DAYSECS;
        [$one, $two] = [$this->session($t), $this->session($t + DAYSECS)];
        $people = [self::person('Ana Costa', 'users/1', [[$t, $t + 1200]])];
        $sync = $this->read($one, self::source([[$t, $t + 1200, $people]]), $t + 30 * DAYSECS);
        $this->assertSame([service::STATUS_DONE, null], [$sync->status, $sync->message]);
        $this->assertSame(['Ana Costa'], array_keys($this->rows($one)));
        $this->assertSame(service::STATUS_NODATA, $this->read($two, self::source([]), $t + 32 * DAYSECS)->status);
    }

    /**
     * A copy of an old class does not know from how many meetings its attendance came, so no read replaces it.
     */
    public function test_an_old_class_of_unknown_meetings_is_kept(): void {
        global $DB;
        $t = time() - 40 * DAYSECS;
        $sid = $this->session($t);
        $source = self::source([[$t, $t + 1200, [self::person('Ana Costa', 'users/1', [[$t, $t + 1200]])]]]);
        $this->read($sid, $source, $t + 2 * HOURSECS);
        $DB->set_field('googlemeet_attendance_sync', 'conferences', 0, ['eventid' => $sid]);
        $source->participants['conferenceRecords/0'] = [self::person('Luis Prado', 'users/2', [[$t, $t + 1200]])];

        $this->assertSame(service::MESSAGE_KEPT, $this->read($sid, $source, $t + 30 * DAYSECS)->message);
        $this->assertSame(['Ana Costa'], array_keys($this->rows($sid)));
        $this->read($sid, $source, $t + 10 * DAYSECS);
        $this->assertSame(['Luis Prado'], array_keys($this->rows($sid)), 'Control: a recent one is replaced.');
    }

    /**
     * A class read by an earlier version, marked by the upgrade.
     *
     * @param int $t Start.
     * @param attendance_source_double $source What Google has.
     * @return int Session id.
     */
    private function class_without_passes(int $t, attendance_source_double $source): int {
        global $DB;
        $sid = $this->session($t);
        $this->read($sid, $source);
        $DB->execute('UPDATE {googlemeet_attendance} SET spans = NULL, isstaff = NULL WHERE eventid = ?', [$sid]);
        $this->assertSame([], service::get_due(time()), 'A class already read is not due.');
        $DB->execute('UPDATE {googlemeet_attendance_sync} SET attempts = 0, nextattempt = ? WHERE eventid = ?', [time() - 1, $sid]);
        return $sid;
    }

    /**
     * Completing a class fills in its passes and who ran it, and changes nothing else: a student who left the course since
     * stays matched, whoever is not in the class any more stays, nobody comes in, and no decision looks newer.
     */
    public function test_completing_a_class_only_fills_what_it_lacks(): void {
        global $DB;
        $t = time() - 5 * DAYSECS;
        $people = [
            self::person('Olga Docente', 'users/1', [[$t, $t + 3600]]),
            self::person('Ana Costa', 'users/2', [[$t, $t + 600], [$t + 900, $t + 3600]]),
            self::person('Luis Prado', 'users/3', [[$t + 60, $t + 3000]]),
            self::person('Visitor', '', [[$t + 100, $t + 200]]),
        ];
        $source = self::source([[$t, $t + 3600, $people]]);
        $sid = $this->class_without_passes($t, $source);
        // Two answers already recorded, which are not the ones a new read would give.
        $DB->set_field('googlemeet_attendance', 'isstaff', 1, ['eventid' => $sid, 'displayname' => 'Luis Prado']);
        $DB->set_field('googlemeet_attendance', 'spans', '0-40,60-100', ['eventid' => $sid, 'displayname' => 'Visitor']);
        $before = $this->rows($sid);
        $this->assertEquals($this->ana->id, $before['Ana Costa']->userid);
        $enrol = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $enrol->unenrol_user($instance, (int)$this->ana->id);
        $this->assertArrayNotHasKey($this->ana->id, service::get_candidates($this->googlemeet));
        // Google says another time for one of them, and names somebody who was not stored.
        $source->participants['conferenceRecords/0'][2]['sessions'] = [[$t + 60, $t + 3100]];
        $source->participants['conferenceRecords/0'][] = self::person('Paulo Monitor', 'users/4', [[$t, $t + 3600]]);

        $this->assertSame([(int)$this->googlemeet->id], array_keys(service::get_due(time())));
        $stored = $DB->get_record('googlemeet_attendance_sync', ['eventid' => $sid]);
        $sync = $this->read($sid, $source, null, false);

        $after = $this->rows($sid);
        $values = static fn(string $field): array => array_map(static fn(\stdClass $row): ?string => $row->$field, $after);
        $this->assertSame(['Ana Costa' => '0-600,900-3600', 'Luis Prado' => null, 'Olga Docente' => '0-3600',
            'Visitor' => '0-40,60-100'], $values('spans'));
        $this->assertSame(['Ana Costa' => '0', 'Luis Prado' => '1', 'Olga Docente' => '1', 'Visitor' => null], $values('isstaff'));
        foreach ([&$before, &$after] as &$rows) {
            foreach ($rows as $row) {
                unset($row->spans, $row->isstaff);
            }
        }
        $this->assertEquals($before, $after);
        $this->assertEquals(
            [$stored->status, $stored->participants, $stored->matched, $stored->conferences, null, 0],
            [$sync->status, $sync->participants, $sync->matched, $sync->conferences, $sync->message, $sync->nextattempt]
        );
        $this->assertSame([], service::get_due(time() + YEARSECS));
    }

    /**
     * A class that cannot be completed stays read for whoever looks, is tried a few times and then left alone.
     */
    public function test_a_class_that_cannot_be_completed_stays_read(): void {
        global $DB;
        $t = time() - 5 * DAYSECS;
        $source = self::source([[$t, $t + 3600, [self::person('Ana Costa', 'users/1', [[$t, $t + 3600]])]]]);
        $sid = $this->class_without_passes($t, $source);
        $source->scopeerror = true;
        $now = time();
        for ($tries = 1; $tries <= service::MAX_ATTEMPTS; $tries++) {
            $this->assertCount(1, service::get_due($now), "Try {$tries}");
            $sync = $this->read($sid, $source, $now, false);
            $this->assertEquals([service::STATUS_DONE, null, $tries], [$sync->status, $sync->message, $sync->attempts]);
            $this->assertSame([], service::get_due($now), 'Not again at once.');
            $now += service::RETRY_INTERVAL;
        }
        $this->assertSame([], service::get_due($now + YEARSECS));
        $this->assertCount(1, $this->rows($sid));

        // Control: a teacher who asks is told.
        $this->assertSame(service::STATUS_SCOPE, $this->read($sid, $source)->status);
    }

    /**
     * An erased person's passes go with them, and completing the class does not bring them back.
     */
    public function test_an_erased_person_has_no_passes(): void {
        global $DB;
        $t = time() - 5 * DAYSECS;
        $source = self::source([[$t, $t + 3600, [
            self::person('Ana Costa', 'users/1', [[$t, $t + 3600]]), self::person('Luis Prado', 'users/2', [[$t, $t + 3600]]),
        ]]]);
        $sid = $this->session($t);
        $this->read($sid, $source);
        \mod_googlemeet\local\attendance\privacy::delete((int)$this->googlemeet->id, [(int)$this->ana->id]);
        $erased = fn(): \stdClass => $DB->get_record('googlemeet_attendance', ['eventid' => $sid,
            'matchedby' => service::MATCH_ERASED], '*', MUST_EXIST);
        $this->assertSame([null, null], [$erased()->spans, $erased()->isstaff]);
        $this->assertSame('0-3600', $this->rows($sid)['Luis Prado']->spans, 'Control: of the others they stay.');

        $DB->execute('UPDATE {googlemeet_attendance} SET spans = NULL WHERE eventid = ?', [$sid]);
        $DB->execute('UPDATE {googlemeet_attendance_sync} SET attempts = 0, nextattempt = 1 WHERE eventid = ?', [$sid]);
        $this->read($sid, $source, null, false);
        $this->assertSame([null, null], [$erased()->spans, $erased()->isstaff]);
        $this->assertSame('0-3600', $this->rows($sid)['Luis Prado']->spans);
        $this->assertEquals(2, $DB->count_records('googlemeet_attendance', ['eventid' => $sid]));
    }

    /**
     * Values of the setting and the days they keep.
     *
     * @return array[]
     */
    public static function days_provider(): array {
        return ['never saved' => [null, 180], 'thirty' => ['30', 30], 'always' => ['0', 0], 'negative' => ['-1', 180],
            'no number' => ['', 180]];
    }

    /**
     * The passes are kept for as long as the site says; what is no number of days keeps the default, never "always".
     *
     * @param string|null $value Stored value.
     * @param int $days Days.
     */
    #[DataProvider('days_provider')]
    public function test_days_the_passes_are_kept(?string $value, int $days): void {
        unset_config('attendancepassdays', 'googlemeet');
        if ($value !== null) {
            set_config('attendancepassdays', $value, 'googlemeet');
        }
        $this->assertSame($days, service::pass_days());
    }

    /**
     * The task empties the passes past their time, also on a site that no longer reads attendance; the rest of the row
     * stays, and a newer class is not touched.
     */
    public function test_the_task_empties_old_passes_only(): void {
        $now = time();
        $ids = [];
        foreach (['old' => 181, 'new' => 179] as $key => $days) {
            $t = $now - $days * DAYSECS;
            $ids[$key] = $this->session($t);
            $this->read($ids[$key], self::source([[$t, $t + 3600, [
                self::person('Ana Costa', 'users/1', [[$t, $t + 600], [$t + 900, $t + 3600]]),
            ]]]), $t + 2 * HOURSECS);
        }
        $before = array_map(fn(int $id): \stdClass => $this->rows($id)['Ana Costa'], $ids);
        $this->assertSame(['0-600,900-3600', '0-600,900-3600'], array_values(array_column($before, 'spans')));

        set_config('attendancepassdays', 0, 'googlemeet');
        (new forget_attendance_passes())->execute();
        $this->assertEquals($before['old'], $this->rows($ids['old'])['Ana Costa'], 'Control: 0 keeps them.');

        set_config('attendancepassdays', 180, 'googlemeet');
        set_config('attendanceenabled', 0, 'googlemeet');
        $this->expectOutputRegex('/emptied in 1 activity/');
        (new forget_attendance_passes())->execute();
        $before['old']->spans = null;
        $this->assertEquals($before['old'], $this->rows($ids['old'])['Ana Costa']);
        $this->assertEquals($before['new'], $this->rows($ids['new'])['Ana Costa']);
        $this->assertSame(0, service::forget_passes($now));
    }

    /**
     * An activity whose attendance somebody is writing keeps its passes until the next run, and does not stop the others.
     */
    public function test_a_busy_activity_waits_for_the_next_run(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/googlemeet/tests/fixtures/impatient_file_lock_factory.php');
        $t = time() - 200 * DAYSECS;
        $busy = $this->googlemeet;
        foreach ([$busy, $this->activity()] as $this->googlemeet) {
            $sid = $this->session($t);
            $this->read($sid, self::source([[$t, $t + 60, [self::person('Ana Costa', 'users/1', [[$t, $t + 60]])]]]), $t + DAYSECS);
        }
        $left = fn(): array => array_map(
            'intval',
            $DB->get_fieldset_select('googlemeet_attendance', 'googlemeetid', 'spans IS NOT NULL')
        );
        $this->assertCount(2, $left());

        $CFG->lock_factory = \mod_googlemeet\tests\impatient_file_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet_attendance')->get_lock('activity_' . $busy->id, 0);
        try {
            $this->assertSame(1, service::forget_passes(time()));
        } finally {
            $lock->release();
        }
        $this->assertSame([(int)$busy->id], $left());
        $this->assertSame(1, service::forget_passes(time()));
        $this->assertSame([], $left());
    }

    /**
     * Back up the course with its users and restore it with another start date.
     *
     * @param int $shift Seconds between the two start dates.
     * @return int New course id.
     */
    private function copy_course(int $shift): int {
        global $USER;
        set_config('backup_general_users', 1, 'backup');
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();
        $dir = 'googlemeet-passes-' . random_string(6);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($dir));
        $newid = (int)\restore_dbops::create_new_course('Copy', 'passescopy', $this->course->category);
        $rc = new \restore_controller(
            $dir,
            $newid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_value(true);
        $rc->get_plan()->get_setting('course_startdate')->set_value($this->course->startdate + $shift);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return $newid;
    }

    /**
     * A copy keeps who ran the class and each pass at the same distance from it, also with its dates moved; a text no
     * read writes, and an answer about nobody, are left out.
     */
    public function test_a_copy_keeps_the_passes_beside_their_class(): void {
        global $DB;
        $t = time() - 5 * DAYSECS;
        $sid = $this->session($t);
        $this->read($sid, self::source([[$t, $t + 3600, [
            self::person('Olga Docente', 'users/1', [[$t, $t + 3600]]),
            self::person('Ana Costa', 'users/2', [[$t + 60, $t + 600], [$t + 900, $t + 3600]]),
            self::person('Luis Prado', 'users/3', [[$t, $t + 3600]]),
            self::person('Visitor', '', [[$t, $t + 60]]),
        ]]]));
        $DB->set_field('googlemeet_attendance', 'spans', '0-10,5-20', ['eventid' => $sid, 'displayname' => 'Luis Prado']);
        $DB->set_field('googlemeet_attendance', 'isstaff', 1, ['eventid' => $sid, 'displayname' => 'Visitor']);

        $copy = $DB->get_record('googlemeet', ['course' => $this->copy_course(-7 * DAYSECS)], '*', MUST_EXIST);
        $session = $DB->get_record('googlemeet_events', ['googlemeetid' => $copy->id], '*', MUST_EXIST);
        $this->assertNotEquals($t, $session->eventdate, 'The dates moved.');
        $rows = $this->rows((int)$session->id);
        $this->assertSame('0-540,840-3540', $rows['Ana Costa']->spans);
        $this->assertSame(
            [[60, 600], [900, 3600]],
            array_map(
                static fn(array $pass): array => [$pass[0] - (int)$session->eventdate, $pass[1] - (int)$session->eventdate],
                passes::decode($rows['Ana Costa']->spans, (int)$rows['Ana Costa']->timejoined)
            )
        );
        $this->assertNull($rows['Luis Prado']->spans);
        $this->assertSame(['1', '0'], [$rows['Olga Docente']->isstaff, $rows['Ana Costa']->isstaff]);
        $this->assertNull($rows['Visitor']->isstaff);
        $this->assertEquals($this->rows($sid)['Ana Costa']->timecreated, $rows['Ana Costa']->timecreated, 'When it was read.');
    }

    /**
     * A course reset that moves the dates and keeps the attendance moves the times of each class with it, and only those.
     */
    public function test_a_reset_moves_the_times_with_their_class(): void {
        global $DB;
        $t = time() - 60 * DAYSECS;
        $sid = $this->session($t);
        $this->read($sid, self::source([[$t, $t + 3600, [
            self::person('Ana Costa', 'users/1', [[$t + 60, $t + 600], [$t + 900, $t + 3600]]),
        ]]]), $t + DAYSECS);
        $DB->insert_record('googlemeet_attendance', (object)['googlemeetid' => $this->googlemeet->id, 'eventid' => $sid,
            'googleuserid' => 'erased:x', 'matchedby' => service::MATCH_ERASED]);
        $other = $this->activity();
        $elsewhere = $this->session($t, $other);
        $DB->insert_record('googlemeet_attendance', (object)['googlemeetid' => $other->id, 'eventid' => $elsewhere,
            'displayname' => 'Elsewhere', 'matchedby' => '', 'timejoined' => $t, 'timeleft' => $t + 60]);

        \mod_googlemeet\local\schedule::shift_dates([(int)$this->googlemeet->id], 7 * DAYSECS, time());

        $start = (int)$DB->get_field('googlemeet_events', 'eventdate', ['id' => $sid]);
        $this->assertGreaterThan($t, $start);
        $row = $this->rows($sid)['Ana Costa'];
        $this->assertEquals([$start + 60, $start + 3600, '0-540,840-3540'], [$row->timejoined, $row->timeleft, $row->spans]);
        $erased = $DB->get_record('googlemeet_attendance', ['eventid' => $sid, 'matchedby' => service::MATCH_ERASED]);
        $this->assertEquals([0, 0], [$erased->timejoined, $erased->timeleft], 'The empty row has no time to move.');
        $this->assertEquals($t, $this->rows($elsewhere)['Elsewhere']->timejoined);

        // The passes are not kept a day longer, nor a day less, for having moved.
        $read = $t + DAYSECS;
        foreach ([YEARSECS, -2 * YEARSECS] as $shift) {
            \mod_googlemeet\local\schedule::shift_dates([(int)$this->googlemeet->id], $shift, time());
            $this->assertSame(0, service::forget_passes($read + 180 * DAYSECS - 1));
        }
        \mod_googlemeet\local\schedule::shift_dates([(int)$this->googlemeet->id], 3 * YEARSECS, time());
        $this->assertSame(1, service::forget_passes($read + 180 * DAYSECS + 1));
    }
}
