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

use mod_googlemeet\local\attendance\presence;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\participation\facts;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/participation_fixture.php');

/**
 * What counts for a student: which classes, which presence, which recordings.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(facts::class)]
#[CoversClass(presence::class)]
final class participation_facts_test extends \advanced_testcase {
    use participation_fixture;

    /**
     * Create the activity and read it as an editing teacher.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->create_activity();
        $this->setUser($this->enrol('Tea Cher', 'editingteacher'));
    }

    /**
     * The states of a student in the classes, newest first.
     *
     * @param \stdClass $user Student.
     * @param string $period One of facts::PERIODS.
     * @return string[]
     */
    private function states(\stdClass $user, string $period = ''): array {
        $facts = $this->facts();
        return array_values(array_map(
            static fn(\stdClass $class): string => $facts->state((int)$user->id, $class)['state'],
            $facts->counted($period)
        ));
    }

    /**
     * A figure as "n of total".
     *
     * @param \stdClass $user Student.
     * @param string $period One of facts::PERIODS.
     * @return string[] live, followed and recordings.
     */
    private function figures(\stdClass $user, string $period = ''): array {
        $figures = $this->facts()->figures((int)$user->id, $period);
        return ["$figures->live/$figures->livetotal", "$figures->followed/$figures->followedtotal",
            "$figures->recordings/$figures->recordingstotal"];
    }

    /**
     * Each way of following a class, and what it counts for.
     */
    public function test_what_counts(): void {
        $ana = $this->enrol('Ana Alves');
        $other = $this->enrol('Bia Braga');
        $live = $this->session(10);
        $short = $this->session(9);
        $watched = $this->session(8);
        $started = $this->session(7);
        $missed = $this->session(6);
        foreach ([$live, $short, $watched, $started, $missed] as $session) {
            // Somebody else was in every class for the whole hour.
            $this->attend($session, (int)$other->id);
        }
        $this->attend($live, (int)$ana->id, 30);
        $this->attend($short, (int)$ana->id, 29);
        $this->watch($this->recording($watched), (int)$ana->id);
        $this->watch($this->recording($started), (int)$ana->id, 359);
        $this->recording($missed);

        $this->assertSame(
            [facts::STATE_NONE, facts::STATE_PART, facts::STATE_RECORDING, facts::STATE_PART, facts::STATE_LIVE],
            $this->states($ana)
        );
        // Less than half of a class counts as coming; a recording only started does not count as watched.
        $this->assertSame(['2/5', '3/5', '1/3'], $this->figures($ana));
        $this->assertSame(59 * MINSECS, $this->facts()->figures((int)$ana->id)->seconds);
    }

    /**
     * A class whose attendance was not read is nobody's absence, whatever the reason.
     */
    public function test_a_class_not_read_lowers_nothing(): void {
        $ana = $this->enrol('Ana Alves');
        $read = $this->session(5);
        $this->attend($read, (int)$ana->id);
        $before = $this->figures($ana);
        $unread = [
            $this->session(4, null), $this->session(3, service::STATUS_PENDING), $this->session(2, service::STATUS_ERROR),
            $this->session(1, service::STATUS_NODATA),
        ];
        // Read, and then emptied by an erasure.
        $erased = $this->session(6);
        $this->attend($erased, 0, 60, 0, service::MATCH_ERASED);
        $this->assertSame($before, $this->figures($ana));
        $this->assertSame(['1/1', '1/1', '0/0'], $before);
        $this->assertSame(
            [...array_fill(0, 4, facts::STATE_UNREAD), facts::STATE_LIVE, facts::STATE_UNREAD],
            $this->states($ana)
        );

        // Control: the same class read counts, and its recording tells who followed it without a reading.
        $this->watch($this->recording($unread[1]), (int)$ana->id);
        $this->assertSame(facts::STATE_RECORDING, $this->states($ana)[2]);
        $this->assertSame(['1/1', '1/1', '1/1'], $this->figures($ana));
        $this->attend($unread[2], 0);
        $this->assertSame(['1/2', '1/2', '1/1'], $this->figures($ana));
    }

    /**
     * Whoever enrolled after a class did not miss it, unless they were there already.
     */
    public function test_classes_before_the_enrolment(): void {
        global $DB;
        $late = $this->enrol('Lia Lopes', 'student', $this->now - 5 * DAYSECS);
        $first = $this->session(20);
        $second = $this->session(10);
        $third = $this->session(2);
        foreach ([$first, $second, $third] as $session) {
            $this->attend($session, 0);
        }
        $this->assertSame([facts::STATE_NONE, facts::STATE_BEFORE, facts::STATE_BEFORE], $this->states($late));
        $this->assertSame(['0/1', '0/1', '0/0'], $this->figures($late));

        // Watching an old class counts for them.
        $this->watch($this->recording($second), (int)$late->id);
        $this->assertSame(['0/1', '1/2', '1/1'], $this->figures($late));

        // Whoever was in the first class was here since then, whatever a new enrolment says.
        $this->attend($first, (int)$late->id);
        $this->assertSame(['1/3', '2/3', '1/1'], $this->figures($late));
    }

    /**
     * Two accounts of a student in one class are one attendance, with the time of both and the first join.
     */
    public function test_two_accounts_are_one_attendance(): void {
        $ana = $this->enrol('Ana Alves');
        $session = $this->session(3);
        $this->attend($session, (int)$ana->id, 20, 25);
        $this->attend($session, (int)$ana->id, 15, 10);
        $facts = $this->facts();
        $figures = $facts->figures((int)$ana->id);
        $this->assertSame([1, 1, 35 * MINSECS], [$figures->live, $figures->livetotal, $figures->seconds]);
        $this->assertEqualsWithDelta(10, $figures->late, 0.001);
        $this->assertSame(presence::PRESENT, $facts->live((int)$ana->id, $facts->classes()['s' . $session]));
    }

    /**
     * Half of a class that ended early is half of what it was, and not of what was scheduled.
     */
    public function test_half_of_a_class_that_ended_early(): void {
        $ana = $this->enrol('Ana Alves');
        $session = $this->session(3);
        $this->attend($session, (int)$ana->id, 20);
        $this->attend($session, 0, 40);
        $this->assertSame([facts::STATE_LIVE], $this->states($ana));
        // Control: somebody stayed for the scheduled hour, so twenty minutes are less than half.
        $this->attend($session, 0, 90);
        $this->assertSame([facts::STATE_PART], $this->states($ana));
    }

    /**
     * Missing the last three classes read is neither coming nor watching, three times in a row.
     */
    public function test_missed_the_last_three(): void {
        $ana = $this->enrol('Ana Alves');
        $sessions = [$this->session(9), $this->session(8), $this->session(7), $this->session(6)];
        $this->attend($sessions[0], (int)$ana->id);
        foreach (array_slice($sessions, 1) as $session) {
            $this->attend($session, 0);
        }
        // A newer class nobody read yet says nothing.
        $this->session(1, service::STATUS_PENDING);
        $missed = fn(): bool => $this->facts()->figures((int)$ana->id)->missed;
        $this->assertTrue($missed());
        $recording = $this->recording($sessions[2]);
        $this->watch($recording, (int)$ana->id, 100);
        $this->assertTrue($missed());

        $bia = $this->enrol('Bia Braga', 'student', $this->now - 8 * DAYSECS + HOURSECS);
        $this->assertFalse($this->facts()->figures((int)$bia->id)->missed, 'Two classes since the enrolment are not three.');
        $this->watch($recording, (int)$bia->id);
        $this->attend($sessions[3], (int)$ana->id);
        $this->assertFalse($missed());
    }

    /**
     * What the student marked as viewed is told and counts for nothing.
     */
    public function test_a_mark_counts_for_nothing(): void {
        $ana = $this->enrol('Ana Alves');
        $recording = $this->recording($this->session(3, null));
        $this->watch($recording, (int)$ana->id, 0, 1, true);
        $facts = $this->facts();
        $state = $facts->recording_state((int)$ana->id, $facts->recordings()[$recording]);
        $this->assertSame([facts::UNSEEN, 360, true], [$state['state'], $state['left'], $state['marked']]);
        $this->assertSame(['0/0', '0/0', '0/1'], $this->figures($ana));
    }

    /**
     * A recording hidden from students, one of another video of the meeting and one in the trash are in no figure.
     */
    public function test_which_recordings_count(): void {
        $ana = $this->enrol('Ana Alves');
        $session = $this->session(3);
        $this->attend($session, 0);
        foreach ([['visible' => 0], ['placement' => 'extra'], ['deleted' => 1]] as $fields) {
            $this->watch($this->recording($session, $fields), (int)$ana->id);
        }
        $this->assertSame(['0/1', '0/1', '0/0'], $this->figures($ana));
        // One of no session counts as a recording, and as no class read.
        $this->watch($this->recording(0), (int)$ana->id);
        $this->assertSame(['0/1', '0/1', '1/1'], $this->figures($ana));

        // A class in two parts is watched when both are.
        $parts = [$this->recording($session), $this->recording($session)];
        $this->watch($parts[0], (int)$ana->id);
        $this->assertSame([facts::STATE_PART, facts::STATE_RECORDING], $this->states($ana));
        $this->assertSame(['0/1', '0/1', '2/3'], $this->figures($ana));
        $this->watch($parts[1], (int)$ana->id);
        $this->assertSame(['0/1', '1/1', '3/3'], $this->figures($ana));
    }

    /**
     * The period changes which classes count.
     */
    public function test_periods(): void {
        $ana = $this->enrol('Ana Alves');
        foreach ([90, 40, 30, 20, 16, 12, 10, 8, 6, 4, 2, 1] as $days) {
            $this->attend($this->session($days), 0);
        }
        $counted = fn(string $period): int => count($this->facts()->counted($period));
        // Now is the 16th: sixteen days ago was the 30th of November.
        $this->assertSame([12, 10, 9, 7], array_map($counted, facts::PERIODS));
        $this->assertSame(['0/9', '0/9', '0/0'], $this->figures($ana, 'weeks4'));
    }

    /**
     * Watching, practising and coming to a class are activity; fourteen days without any of them is told.
     */
    public function test_last_activity(): void {
        $ana = $this->enrol('Ana Alves');
        $last = fn(): int => intdiv($this->now - $this->facts()->last_activity((int)$ana->id), DAYSECS);
        $this->assertSame(0, $this->facts()->last_activity((int)$ana->id));
        $this->assertTrue($this->facts()->is_inactive((int)$ana->id));
        $extra = $this->recording(0, ['placement' => 'extra']);
        $this->watch($extra, (int)$ana->id, 10, 30);
        $this->assertSame(30, $last());
        local\practice_attempts::record((int)$this->googlemeet->id, $extra, 1, (int)$ana->id, true, $this->now - 15 * DAYSECS);
        $this->assertSame(15, $last());
        $this->assertTrue($this->facts()->is_inactive((int)$ana->id));
        $session = $this->session(13);
        $this->attend($session, (int)$ana->id);
        $this->assertSame(12, $last());
        $this->assertFalse($this->facts()->is_inactive((int)$ana->id));
    }

    /**
     * With the attendance turned off in the site, what was read before is not shown.
     */
    public function test_attendance_off_in_the_site(): void {
        $ana = $this->enrol('Ana Alves');
        $session = $this->session(3);
        $this->attend($session, (int)$ana->id);
        $this->recording($session);
        $this->session(2);
        $this->assertTrue($this->facts()->has_live());
        $this->assertCount(2, $this->facts()->counted());
        set_config('attendanceenabled', 0, 'googlemeet');
        $this->assertFalse($this->facts()->has_live());
        $this->assertSame(['0/0', '0/0', '0/1'], $this->figures($ana));
        // Only the class with a recording has something to say.
        $this->assertSame([facts::STATE_NONE], $this->states($ana));
        $this->assertSame(0, $this->facts()->last_activity((int)$ana->id));
    }
}
