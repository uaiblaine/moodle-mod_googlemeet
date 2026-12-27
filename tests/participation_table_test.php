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

use core_external\external_api;
use mod_googlemeet\local\attendance\service;
use mod_googlemeet\local\participation\classes_table;
use mod_googlemeet\local\participation\column_choice;
use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\facts;
use mod_googlemeet\local\participation\questions_table;
use mod_googlemeet\local\participation\staff_table;
use mod_googlemeet\local\participation\students_table;
use mod_googlemeet\local\participation\table;
use mod_googlemeet\local\practice_attempts;
use mod_googlemeet\local\recording_progress;
use mod_googlemeet\output\participation_page;
use mod_googlemeet\output\participation_student_page;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/participation_fixture.php');

/**
 * The tables of the participation page: who is listed, counted, sorted and downloaded, and for whom.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 Anderson Blaine
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(table::class)]
#[CoversClass(students_table::class)]
#[CoversClass(classes_table::class)]
#[CoversClass(questions_table::class)]
#[CoversClass(staff_table::class)]
#[CoversClass(criteria::class)]
#[CoversClass(column_choice::class)]
#[CoversClass(participation_page::class)]
final class participation_table_test extends \advanced_testcase {
    use participation_fixture;

    /** @var \stdClass[] People, by first name. */
    private array $people = [];

    /** @var \stdClass[] Groups, by name. */
    private array $groups = [];

    /** @var int[] Classes, by what happened in them. */
    private array $sessions = [];

    /**
     * Two groups with two students each, and three classes read.
     *
     * Ana (morning) came to all of them, Bia (morning) to one and watched another, Caio (evening) to none and watched
     * two, Davi (evening) did nothing.
     *
     * @param int $groupmode Group mode of the course.
     * @return void
     */
    private function build(int $groupmode = NOGROUPS): void {
        $this->create_activity(['groupmode' => $groupmode]);
        $generator = $this->getDataGenerator();
        foreach (['Ana Zanetti', 'Bia Rocha', 'Caio Álvares', 'Davi Moura'] as $i => $name) {
            $this->people[strtok($name, ' ')] = $this->enrol($name);
            $group = $i < 2 ? 'Morning' : 'Evening';
            $this->groups[$group] ??= $generator->create_group(['courseid' => $this->course->id, 'name' => $group]);
            groups_add_member($this->groups[$group]->id, $this->people[strtok($name, ' ')]->id);
        }
        $this->people['Olga'] = $this->enrol('Olga Organiser', 'editingteacher');
        $this->people['Tito'] = $this->enrol('Tito Tutor', 'teacher');
        groups_add_member($this->groups['Morning']->id, $this->people['Tito']->id);

        $this->sessions = ['first' => $this->session(20), 'second' => $this->session(10), 'third' => $this->session(5)];
        foreach ($this->sessions as $session) {
            $this->attend($session, $this->id('Ana'), 50, 5);
            $this->attend($session, $this->id('Olga'));
        }
        $this->attend($this->sessions['first'], $this->id('Bia'), 10);
        $this->attend($this->sessions['third'], 0);
        $recordings = array_map(fn(int $session): int => $this->recording($session), $this->sessions);
        $this->watch($recordings['second'], $this->id('Bia'), 360, 2);
        $this->watch($recordings['first'], $this->id('Caio'), 360, 19);
        $this->watch($recordings['second'], $this->id('Caio'), 360, 18);
        $this->setUser($this->people['Olga']);
    }

    /**
     * Id of somebody.
     *
     * @param string $name First name.
     * @return int
     */
    private function id(string $name): int {
        return (int)$this->people[$name]->id;
    }

    /**
     * First names of the students listed, in order.
     *
     * @param array $params Request parameters.
     * @return string[]
     */
    private function listed(array $params = []): array {
        return array_map(static fn(\stdClass $row): string => strtok($row->name, ' '), $this->table($params)->sorted());
    }

    /**
     * What an option of each filter would list.
     *
     * @param array $params Request parameters.
     * @param string $key Filter.
     * @return int[]
     */
    private function counts(array $params, string $key): array {
        $table = $this->table($params);
        return $table->counts($table->facets()[$key]);
    }

    /**
     * Whoever follows least comes first; every column sorts both ways, and equals keep the order of the names.
     */
    public function test_order_of_the_students(): void {
        $this->build();
        $this->assertSame(['Davi', 'Caio', 'Bia', 'Ana'], $this->listed());
        $this->assertSame(['Ana', 'Caio', 'Bia', 'Davi'], $this->listed(['order' => 'followed-desc']));
        // By last name: Álvares, Moura, Rocha, Zanetti, whatever the accent.
        $this->assertSame(['Caio', 'Davi', 'Bia', 'Ana'], $this->listed(['order' => 'name-asc']));
        $this->assertSame(['Ana', 'Bia', 'Davi', 'Caio'], $this->listed(['order' => 'name-desc']));
        // Caio and Davi never came: a tie goes by name in both directions.
        $this->assertSame(['Caio', 'Davi', 'Bia', 'Ana'], $this->listed(['order' => 'live-asc']));
        $this->assertSame(['Ana', 'Bia', 'Caio', 'Davi'], $this->listed(['order' => 'live-desc']));
        $this->assertSame(['Davi', 'Caio', 'Ana', 'Bia'], $this->listed(['order' => 'last-asc']));
    }

    /**
     * An order by a column that is not shown is not taken: the reader would not see why.
     */
    public function test_order_by_what_is_not_shown(): void {
        $this->build();
        $default = $this->listed();
        $byemail = ['Ana', 'Bia', 'Caio', 'Davi'];
        foreach (['email-asc', 'time-asc', 'nothing-asc', 'strip-asc', 'followed'] as $order) {
            $this->assertSame($default, $this->listed(['order' => $order]), $order);
        }
        column_choice::set('students', ['email']);
        $this->assertSame($byemail, $this->listed(['order' => 'email-asc']));
        // The preference stays when the right to see the field goes, and gives nothing.
        assign_capability('moodle/site:viewuseridentity', CAP_PROHIBIT, $this->role_id('editingteacher'), $this->context);
        $this->assertSame($default, $this->listed(['order' => 'email-asc']));
        $this->assertArrayNotHasKey('email', $this->table()->columns());
        $this->assertSame(['name'], array_keys($this->table()->file()['columns']));
    }

    /**
     * Each filter lists what it says, and each option counts what it would list under the others.
     */
    public function test_filters_and_their_counts(): void {
        $this->build();
        $morning = (string)$this->groups['Morning']->id;
        $evening = (string)$this->groups['Evening']->id;
        $this->assertEqualsCanonicalizing(['Ana', 'Bia'], $this->listed(['group' => $morning]));
        $this->assertSame(['Davi'], $this->listed(['attention' => 'missed']));
        $this->assertEqualsCanonicalizing(['Caio', 'Davi'], $this->listed(['attention' => 'neverlive']));
        $this->assertEqualsCanonicalizing(['Ana', 'Davi'], $this->listed(['attention' => 'neverrecording']));
        $this->assertEqualsCanonicalizing(['Caio', 'Davi'], $this->listed(['attention' => 'inactive']));
        $this->assertSame(['Ana'], $this->listed(['followed' => 'most']));
        $this->assertEqualsCanonicalizing(['Bia', 'Caio'], $this->listed(['followed' => 'half']));
        $this->assertSame(['Davi'], $this->listed(['followed' => 'few']));

        $this->assertSame([$evening => 2, $morning => 2], $this->counts([], 'group'));
        $this->assertSame([$evening => 1, $morning => 0], $this->counts(['attention' => 'missed'], 'group'));
        // The chosen option is not counted under itself.
        $this->assertSame(
            ['missed' => 1, 'inactive' => 2, 'neverlive' => 2, 'neverrecording' => 1],
            $this->counts(['group' => $evening, 'attention' => 'missed'], 'attention')
        );
        $this->assertSame([], $this->counts([], 'period'), 'It lists the same students whatever its value.');

        // Two filters at once, and values nobody has.
        $this->assertSame(['Caio'], $this->listed(['group' => $evening, 'followed' => 'half']));
        $this->assertCount(4, $this->listed(['group' => '999999', 'attention' => 'x', 'followed' => '0']));
    }

    /**
     * The search looks in the name alone, whatever the case and the accents.
     */
    public function test_search(): void {
        $this->build();
        $this->assertSame(['Caio'], $this->listed(['q' => 'alvares']));
        $this->assertSame(['Caio'], $this->listed(['q' => ' ÁLVARES  caio ']));
        $this->assertSame([], $this->listed(['q' => 'caio rocha']));
        $this->assertSame([], $this->listed(['q' => 'example.com']), 'The e-mail is not searched.');
        $this->assertSame(
            ['q' => get_string('participation_search_for', 'googlemeet', 'bia')],
            $this->table(['q' => 'bia'])->in_force()
        );
    }

    /**
     * The period changes the figures and lists the same students.
     */
    public function test_the_period_changes_the_figures(): void {
        $this->build();
        $this->sessions['fourth'] = $this->session(60);
        $this->attend($this->sessions['fourth'], $this->id('Davi'));
        $total = fn(array $params): array => array_map(
            static fn(\stdClass $row): string => strtok($row->name, ' ') . $row->figures->followed . '/'
                . $row->figures->followedtotal,
            $this->table($params)->sorted()
        );
        $this->assertSame(['Davi1/4', 'Caio2/4', 'Bia2/4', 'Ana3/4'], $total(['order' => 'followed-asc']));
        $this->assertSame(['Davi0/3', 'Caio2/3', 'Bia2/3', 'Ana3/3'], $total(['order' => 'followed-asc', 'period' => 'weeks4']));
    }

    /**
     * A page is cut after the filters, and one past the end is the last one.
     */
    public function test_pages(): void {
        $this->build();
        for ($i = 0; $i < 60; $i++) {
            $this->enrol("Extra{$i} Student");
        }
        $first = $this->table(['order' => 'name-asc']);
        $this->assertCount(table::PAGE_SIZE, $first->page_rows());
        $last = $this->table(['order' => 'name-asc', 'page' => 99]);
        $this->assertSame(2, $last->page());
        $this->assertCount(4, $last->page_rows());
        $this->assertCount(64, $first->file()['rows'], 'The file has every page.');
        $found = $this->table(['q' => 'ana', 'page' => 2]);
        $this->assertSame([0, 1], [$found->page(), count($found->page_rows())]);
        $this->assertSame([], $this->table(['q' => 'nobody', 'page' => 2])->page_rows());
    }

    /**
     * In separate groups a teacher has their own students in the list, the options, the figures, the classes, the
     * questions and the file, and nobody else.
     */
    public function test_a_fenced_teacher(): void {
        global $DB;
        $this->build(SEPARATEGROUPS);
        $recordings = array_keys($this->facts()->recordings());
        foreach (['Ana' => false, 'Caio' => false, 'Davi' => true] as $name => $right) {
            practice_attempts::record((int)$this->googlemeet->id, $recordings[0], 77, $this->id($name), $right);
        }
        $count = fn(array $params): array => array_map(
            static fn(array $tile): string => $tile['value'],
            $this->table($params)->band()
        );
        $practised = fn(): bool => isset($this->table()->columns()['practice']);
        // Control: an editing teacher has everybody.
        $this->assertCount(4, $this->listed());
        // Answering a question is activity: nobody is idle.
        $this->assertSame(['1', '0', '58%', '33%', '25%'], $count([]));

        $this->setUser($this->people['Tito']);
        $morning = (string)$this->groups['Morning']->id;
        $this->assertSame(['Bia', 'Ana'], $this->listed());
        $this->assertSame([$morning => 2], $this->counts([], 'group'));
        $this->assertSame(['Bia', 'Ana'], $this->listed(['group' => (string)$this->groups['Evening']->id]));
        $this->assertSame([], $this->listed(['q' => 'davi']));
        $this->assertSame(['0', '0', '83%', '67%', '17%'], $count([]));
        $this->assertCount(2, $this->table()->file()['rows']);
        $this->assertTrue($practised());
        $DB->delete_records('googlemeet_practice_attempts', ['userid' => $this->id('Ana')]);
        $this->assertFalse($practised(), 'That somebody of another group practised is told.');
        practice_attempts::record((int)$this->googlemeet->id, $recordings[0], 77, $this->id('Ana'), false);

        $classes = $this->table(['tab' => 'classes'])->rows();
        $first = $classes['s' . $this->sessions['first']];
        $this->assertSame([2, 2, 2, 0, 2], [$first->came, $first->expected, $first->followed, $first->watched, $first->students]);
        $evening = $this->table(['tab' => 'classes', 'group' => (string)$this->groups['Evening']->id]);
        $this->assertSame(2, $evening->rows()['s' . $this->sessions['first']]->students, 'A group of others is not taken.');

        $questions = array_values($this->table(['tab' => 'questions'])->rows());
        $this->assertSame([[1, 1, 1]], array_map(
            static fn(\stdClass $row): array => [$row->answers, $row->wrong, $row->students],
            $questions
        ));

        groups_remove_member($this->groups['Morning']->id, $this->id('Tito'));
        $this->assertSame([], $this->listed(), 'In no group, a fenced teacher has nobody.');
        $this->assertSame([], $this->table(['tab' => 'questions'])->rows());
    }

    /**
     * A group whose members the viewer may not see is no filter and no column.
     */
    public function test_a_group_with_hidden_members(): void {
        global $DB;
        $this->build();
        assign_capability('moodle/course:viewhiddengroups', CAP_PROHIBIT, $this->role_id('editingteacher'), $this->context);
        assign_capability(
            'moodle/course:viewhiddengroups',
            CAP_PROHIBIT,
            $this->role_id('editingteacher'),
            \context_course::instance($this->course->id)
        );
        $names = fn(): array => array_values($this->facts()->groups());
        $this->assertSame(['Evening', 'Morning'], $names());
        foreach ([GROUPS_VISIBILITY_OWN, GROUPS_VISIBILITY_NONE] as $visibility) {
            $DB->set_field('groups', 'visibility', $visibility, ['id' => $this->groups['Evening']->id]);
            \cache_helper::purge_by_definition('core', 'coursehiddengroups');
            groups_add_member($this->groups['Evening']->id, $this->id('Olga'));
            $this->assertSame(['Morning'], $names());
            $this->assertCount(4, $this->listed(['group' => (string)$this->groups['Evening']->id]));
            $this->assertSame([], $this->facts()->groups_of($this->id('Caio')));
        }
    }

    /**
     * The columns the reader chose, for each table apart; what a table does not have is not kept.
     */
    public function test_choice_of_columns(): void {
        $this->build();
        $shown = fn(string $tab = 'students'): array => array_keys($this->table(['tab' => $tab])->shown_columns());
        $default = ['name', 'group', 'strip', 'followed', 'live', 'recordings', 'last'];
        $this->assertSame($default, $shown());
        column_choice::set('students', ['late', 'email', 'nothing', 'live']);
        $this->assertSame(['name', 'live', 'late', 'email'], $shown());
        $this->assertSame(['class', 'followed', 'came', 'median', 'unmatched', 'watched'], $shown('classes'));
        column_choice::set('classes', []);
        $this->assertSame(['class'], $shown('classes'));
        $this->assertSame(['name', 'live', 'late', 'email'], $shown());
        column_choice::set('students', null);
        $this->assertSame($default, $shown());
        column_choice::set('classes', null);
        $this->assertNull(get_user_preferences(column_choice::PREFERENCE));
        set_user_preference(column_choice::PREFERENCE, '{"students":"live"}');
        $this->assertSame($default, $shown());
    }

    /**
     * The file says in words what the list shows, and the map has a column for each class.
     */
    public function test_the_file(): void {
        $this->build();
        column_choice::set('students', ['followed', 'live', 'time', 'late', 'email']);
        $file = $this->table(['order' => 'name-asc', 'group' => (string)$this->groups['Morning']->id])->file();
        $this->assertSame(['name', 'followed', 'live', 'time', 'late', 'email'], array_keys($file['columns']));
        $this->assertSame([
            ['Bia Rocha', '2 of 3', '1 of 3', 10, '0.0', 'bia@example.com'],
            ['Ana Zanetti', '3 of 3', '3 of 3', 150, '5.0', 'ana@example.com'],
        ], array_map('array_values', $file['rows']));

        $map = $this->table(['view' => 'map', 'q' => 'bia'])->file();
        $keys = array_map(static fn(int $id): string => 's' . $id, array_values(array_reverse($this->sessions)));
        $this->assertSame(['name', 'total', ...$keys], array_keys($map['columns']));
        $string = static fn(string $id, $a = null): string => get_string($id, 'googlemeet', $a);
        $this->assertSame([[
            'Bia Rocha',
            '2 of 3',
            $string('attendance_kind_absent') . ' · ' . $string('participation_recording_unseen'),
            $string('attendance_kind_absent') . ' · ' . $string('participation_recording_watched'),
            $string('participation_live_for', ['time' => '10 min', 'length' => '60 min']) . ' · '
                . $string('participation_recording_unseen'),
        ]], array_map('array_values', $map['rows']));
    }

    /**
     * A started recording says what is left, and one the student marked says so, in the map and in the file.
     */
    public function test_a_mark_and_what_is_left_are_told(): void {
        $this->build();
        $recording = (int)array_key_last($this->facts()->recordings());
        $this->watch($recording, $this->id('Davi'), 120, 1, true);
        $file = $this->table(['view' => 'map', 'q' => 'davi'])->file();
        $string = static fn(string $id, $a = null): string => get_string($id, 'googlemeet', $a);
        $this->assertSame(
            implode(' · ', [$string('attendance_kind_absent'), $string('participation_recording_started'),
                $string('recording_progress_left', 4), $string('report_cell_marked')]),
            $file['rows'][0]['s' . $this->sessions['third']]
        );
        $this->assertSame('0 of 3', $file['rows'][0]['total']);
    }

    /**
     * Each class with who came, who watched and what is left to resolve.
     */
    public function test_classes(): void {
        $this->build();
        $pending = $this->session(1, service::STATUS_PENDING);
        $failed = $this->session(2, service::STATUS_SCOPE);
        $hidden = $this->recording($failed, ['visible' => 0, 'name' => 'Tides']);
        $loose = $this->recording(0, ['name' => 'Extra talk']);
        $table = $this->table(['tab' => 'classes']);
        $this->assertSame(
            ['s' . $pending, 's' . $failed, 's' . $this->sessions['third'], 's' . $this->sessions['second'],
                's' . $this->sessions['first'], 'r' . $loose],
            array_column($table->sorted(), 'id')
        );
        $third = $table->rows()['s' . $this->sessions['third']];
        $this->assertSame([1, 4, 1, 4, 0, 1], [$third->came, $third->expected, $third->followed, $third->followedtotal,
            $third->watched, $third->unmatched]);
        $first = $table->rows()['s' . $this->sessions['first']];
        $this->assertSame([2, 3, 1, 50 * MINSECS], [$first->came, $first->followed, $first->watched, $first->median]);
        $this->assertNotContains($hidden, array_keys($table->rows()['s' . $failed]->class->recordings));

        $listed = fn(array $params): array => array_column($this->table(['tab' => 'classes'] + $params)->sorted(), 'id');
        $this->assertSame(['s' . $pending], $listed(['reading' => 'pending']));
        $this->assertSame(['s' . $failed], $listed(['reading' => 'failed']));
        $this->assertSame(['s' . $failed], $listed(['recording' => 'hidden']));
        $this->assertSame(['s' . $pending], $listed(['recording' => 'none']));
        $this->assertSame(['s' . $this->sessions['third']], $listed(['pending' => 'unmatched']));
        $this->assertSame(['s' . $this->sessions['third']], $listed(['pending' => 'few']));
        $this->assertSame(['s' . $failed], $listed(['q' => 'tides']));
        // Twenty days before the 16th of December is November; fifty, October.
        $this->assertSame(['s' . $this->sessions['first']], $listed(['period' => 'lastmonth']));

        // A class of one group has its students as the base.
        $morning = $this->table(['tab' => 'classes', 'group' => (string)$this->groups['Morning']->id])->rows();
        $third = $morning['s' . $this->sessions['third']];
        $this->assertSame([1, 2], [$third->came, $third->expected]);
    }

    /**
     * Whoever may not match participants is told of none: no column, no filter, no figure.
     */
    public function test_unmatched_participants_need_the_right_to_match(): void {
        $this->build();
        // Somebody erased from a class with others in it is no participant to match.
        $this->attend($this->sessions['third'], 0, 60, 0, service::MATCH_ERASED);
        $names = fn(): array => [
            isset($this->table(['tab' => 'classes'])->columns()['unmatched']),
            isset($this->table(['tab' => 'classes'])->facets()['pending']->options['unmatched']),
            array_sum(array_column($this->table(['tab' => 'classes'])->rows(), 'unmatched')),
            count($this->table(['tab' => 'classes'])->band()),
        ];
        $this->assertSame([true, true, 1, 4], $names());
        $this->setUser($this->people['Tito']);
        $this->assertSame([false, false, 0, 3], $names());
        $this->assertCount(3, $this->table(['tab' => 'classes', 'pending' => 'unmatched'])->sorted());
    }

    /**
     * The questions most got wrong come first, with the class of each one.
     */
    public function test_questions(): void {
        $this->build();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_googlemeet');
        $recordings = array_keys($this->facts()->recordings());
        $this->setAdminUser();
        $create = static fn(int $recordingid, string $stem): int => (int)$generator->create_practice_question(
            ['recordingid' => $recordingid, 'stem' => $stem, 'options' => 'A,B,C,D', 'correct' => 1]
        )->id;
        $easy = $create($recordings[0], 'Easy');
        $hard = $create($recordings[1], 'Hard');
        $answer = fn(int $recording, int $question, string $name, bool $right) => practice_attempts::record(
            (int)$this->googlemeet->id,
            $recording,
            $question,
            $this->id($name),
            $right
        );
        foreach (['Ana', 'Bia', 'Caio'] as $name) {
            $answer($recordings[0], $easy, $name, $name !== 'Ana');
            $answer($recordings[1], $hard, $name, $name === 'Ana');
        }
        // An answer of the teacher is no student's, and one to a question of a video in the trash is of no class.
        $answer($recordings[0], $easy, 'Olga', false);
        $answer($this->recording(0, ['deleted' => 1]), 987654, 'Ana', false);
        $this->setUser($this->people['Olga']);

        $rows = $this->table(['tab' => 'questions'])->sorted();
        $this->assertSame([$hard, $easy], array_column($rows, 'id'));
        $this->assertSame([[3, 2, 3, 67], [3, 1, 3, 33]], array_map(
            static fn(\stdClass $row): array => [$row->answers, $row->wrong, $row->students, $row->percent],
            $rows
        ));
        $this->assertStringContainsString('Hard', $rows[0]->name);
        $listed = fn(array $params): array => array_column($this->table(['tab' => 'questions'] + $params)->sorted(), 'id');
        $this->assertSame([$hard], $listed(['wrong' => 'half']));
        $this->assertSame([$easy], $listed(['wrong' => 'some']));
        $this->assertSame([$easy], $listed(['class' => (string)$recordings[0]]));
        $this->assertSame([], $listed(['answers' => 'enough']));
        $this->assertSame([$easy], $listed(['q' => 'easy']));
        $evening = $this->table(['tab' => 'questions', 'group' => (string)$this->groups['Evening']->id])->rows();
        $this->assertSame([1, 1], array_values(array_column($evening, 'answers')));
    }

    /**
     * The staff are for whoever may see their attendance, and nobody of them is a student.
     */
    public function test_staff(): void {
        $this->build();
        $names = fn(): array => array_column($this->table(['tab' => 'staff'])->sorted(), 'name');
        $this->assertSame(['Olga Organiser', 'Tito Tutor'], $names());
        $olga = $this->table(['tab' => 'staff'])->sorted()[0];
        $this->assertSame([3, 3, 180], [$olga->attended, $olga->held, $olga->minutes]);
        $this->setUser($this->people['Tito']);
        $this->assertSame([], $names());

        // A role that grades and does not read the reports runs the class too.
        $this->setUser($this->people['Olga']);
        $this->assertCount(4, $this->listed());
        assign_capability('moodle/grade:edit', CAP_ALLOW, $this->role_id('student'), $this->context);
        $this->assertSame([], $this->listed());
    }

    /**
     * What a student marks as viewed, with the button they have, is told to the teacher and counted nowhere.
     */
    public function test_the_button_of_the_student(): void {
        global $DB;
        $this->build();
        $recording = (int)array_key_last($this->facts()->recordings());
        $this->watch($recording, $this->id('Bia'), 120);
        foreach (['Ana', 'Bia'] as $name) {
            $this->setUser($this->people[$name]);
            $_POST['sesskey'] = sesskey();
            $result = external_api::call_external_function('mod_googlemeet_mark_recording_progress', [
                'recordingid' => $recording, 'coursemoduleid' => $this->cm->id, 'watchedsecondsdelta' => 0, 'completed' => true,
            ]);
            $this->assertFalse($result['error'], json_encode($result));
            $progress = $DB->get_record(
                'googlemeet_recording_progress',
                ['recordingid' => $recording, 'userid' => $this->id($name)],
                '*',
                MUST_EXIST
            );
            $state = recording_progress::recording_progress_state((object)['duration' => '00:10:00'], $progress);
            $this->assertTrue($state['progresscompleted'], 'The student reads "Viewed".');
        }
        $this->setUser($this->people['Olga']);
        $rows = $this->table(['view' => 'map', 'order' => 'name-asc'])->file()['rows'];
        $string = static fn(string $id, $a = null): string => get_string($id, 'googlemeet', $a);
        $this->assertStringEndsWith(
            implode(' · ', [$string('participation_recording_started'), $string('recording_progress_left', 4),
                $string('report_cell_marked')]),
            $rows[2]['s' . $this->sessions['third']]
        );
        $this->assertStringEndsWith(
            $string('participation_recording_unseen') . ' · ' . $string('report_cell_marked'),
            $rows[3]['s' . $this->sessions['third']]
        );
        $figures = $this->table()->rows();
        $this->assertSame(1, $figures[$this->id('Bia')]->figures->recordings);
        $this->assertSame(0, $figures[$this->id('Ana')]->figures->recordings);
    }

    /**
     * Every tab, the map and the page of a student render with whatever a class can be, for each period.
     */
    public function test_everything_renders(): void {
        global $PAGE;
        $this->build();
        $this->recording($this->session(4, service::STATUS_ERROR), ['visible' => 0]);
        $this->recording(0);
        $this->session(1, null);
        $PAGE->set_url('/mod/googlemeet/participation.php', ['id' => $this->cm->id]);
        $output = $PAGE->get_renderer('core');
        $pages = [['tab' => 'classes'], ['tab' => 'questions'], ['tab' => 'staff']];
        foreach (facts::PERIODS as $period) {
            array_push($pages, ['period' => $period], ['view' => 'map', 'period' => $period]);
            $student = new participation_student_page($this->facts(), new criteria(['period' => $period]), $this->people['Bia']);
            $this->assertStringNotContainsString('[[', $output->render($student));
        }
        foreach ($pages as $params) {
            $criteria = new criteria($params);
            $table = table::of($this->facts(), $criteria);
            $html = $output->render(new participation_page($table, $criteria, $this->cm, ['students' => 'S']));
            $this->assertStringNotContainsString('[[', $html, json_encode($params));
            $this->assertCount(count($table->file()['columns']), $table->file()['rows'][0] ?? $table->file()['columns']);
        }
        $this->assertDebuggingNotCalled();
    }

    /**
     * Every text somebody else wrote is escaped once in the page.
     */
    public function test_names_are_escaped_once(): void {
        global $DB, $PAGE;
        $this->build();
        $DB->set_field('user', 'firstname', 'Q&A <b>Ana</b>', ['id' => $this->id('Ana')]);
        $DB->set_field('user', 'email', 'r&d@example.com', ['id' => $this->id('Ana')]);
        column_choice::set('students', ['group', 'email']);
        $DB->set_field('groups', 'name', 'Red & <i>blue</i>', ['id' => $this->groups['Morning']->id]);
        $DB->set_field('googlemeet_recordings', 'name', 'R&D < 3', ['googlemeetid' => $this->googlemeet->id]);
        \cache_helper::purge_by_definition('core', 'groupdata');
        $PAGE->set_url('/mod/googlemeet/participation.php', ['id' => $this->cm->id]);
        $output = $PAGE->get_renderer('core');
        $render = function (array $params) use ($output): string {
            $criteria = new criteria($params);
            return $output->render(new participation_page(table::of($this->facts(), $criteria), $criteria, $this->cm, []));
        };
        foreach ([[], ['view' => 'map'], ['q' => 'q&a <b>'], ['tab' => 'classes']] as $params) {
            $html = $render($params);
            foreach (['&amp;amp;', '&amp;lt;', '<b>Ana', '<i>blue', 'R&D <'] as $wrong) {
                $this->assertStringNotContainsString($wrong, $html, json_encode($params));
            }
            // The groups are a column of the table of students, and with so few rows there are no filters.
            $groups = isset($params['view']) || isset($params['tab']) ? 0 : 1;
            $this->assertSame($groups, preg_match('/Red &amp; /', $html), json_encode($params));
        }
        $this->assertStringContainsString('Q&amp;A &lt;b&gt;Ana&lt;/b&gt;', $render([]));
        $this->assertStringContainsString('r&amp;d@example.com', $render([]));
        $this->assertStringContainsString('R&amp;D &lt; 3', $render(['tab' => 'classes']));
    }

    /**
     * Id of a role.
     *
     * @param string $shortname Role.
     * @return int
     */
    private function role_id(string $shortname): int {
        global $DB;
        return (int)$DB->get_field('role', 'id', ['shortname' => $shortname], MUST_EXIST);
    }
}
