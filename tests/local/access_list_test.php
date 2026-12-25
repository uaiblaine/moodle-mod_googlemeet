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

use core_availability\tree;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Whom the restrictions of an activity leave on a list that shows who takes part.
 *
 * What {@see access_list::certain()} answers is pinned by {@see meeting_people_test}, the guest list being its reader.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(access_list::class)]
final class access_list_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private $course;

    /** @var \stdClass Group of the restriction. */
    private $group;

    /** @var int Course module id of the activity. */
    private $cmid;

    /** @var \stdClass[] The people, by name: a teacher, ana (in the group) and bia (in none). */
    private $people = [];

    /**
     * A course with an activity, a teacher, a student in a group and a student in none.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableavailability', 1);
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['numsections' => 2]);
        foreach (['teacher' => 'editingteacher', 'ana' => 'student', 'bia' => 'student'] as $name => $role) {
            $this->people[$name] = $gen->create_and_enrol($this->course, $role);
        }
        $this->group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $this->group->id, 'userid' => $this->people['ana']->id]);
        $this->cmid = (int)$gen->create_module('googlemeet', ['course' => $this->course->id, 'section' => 1])->cmid;
    }

    /**
     * The names left of the whole list.
     *
     * @return string[]
     */
    private function listed(): array {
        $cm = get_fast_modinfo($this->course->id)->get_cm($this->cmid);
        $left = access_list::narrow($cm, array_column($this->people, null, 'id'));
        return array_keys(array_filter($this->people, static fn(\stdClass $user): bool => isset($left[$user->id])));
    }

    /**
     * Store a restriction and forget what the course cache says.
     *
     * @param string|null $availability Restriction.
     * @param string $table Table of the module or of the section.
     * @param int|null $id Row, the activity of the test by default.
     */
    private function restrict(?string $availability, string $table = 'course_modules', ?int $id = null): void {
        global $DB;
        $DB->set_field($table, 'availability', $availability, ['id' => $id ?? $this->cmid]);
        rebuild_course_cache($this->course->id, true);
    }

    /**
     * A restriction to the members of the group.
     *
     * @return string
     */
    private function in_group(): string {
        return self::json([(object)['type' => 'group', 'id' => (int)$this->group->id]]);
    }

    /**
     * The JSON of a root set.
     *
     * @param \stdClass[] $children Conditions and sets.
     * @param string $op Operator.
     * @return string
     */
    private static function json(array $children, string $op = tree::OP_AND): string {
        return json_encode(tree::get_root_json($children, $op));
    }

    /**
     * Restrictions, and who stays on the list.
     *
     * @return array[]
     */
    public static function restrictions(): array {
        $group = (object)['type' => 'group'];
        $date = (object)['type' => 'date', 'd' => '>=', 't' => time() + WEEKSECS];
        return [
            'none' => [null, ['teacher', 'ana', 'bia']],
            'group' => [self::json([$group]), ['teacher', 'ana']],
            'not in a group' => [self::json([$group], tree::OP_NOT_OR), ['teacher', 'bia']],
            'a date still to come' => [self::json([$date]), ['teacher', 'ana', 'bia']],
            'group and date' => [self::json([$group, $date]), ['teacher', 'ana']],
            'group or date' => [self::json([$group, $date], tree::OP_OR), ['teacher', 'ana', 'bia']],
            'group and a type that is not installed' => [self::json([$group, (object)['type' => 'none']]), ['teacher', 'ana']],
            'not JSON' => ['{', ['teacher', 'ana', 'bia']],
            'malformed condition' => ['{"op":"&","c":[{"type":"group","id":"x"}],"showc":[true]}', ['teacher', 'ana', 'bia']],
        ];
    }

    /**
     * Only a condition that says who somebody is takes them out, and a doubt leaves them in.
     *
     * @param string|null $availability Restriction.
     * @param string[] $expected Who stays.
     */
    #[DataProvider('restrictions')]
    public function test_restrictions(?string $availability, array $expected): void {
        $this->restrict($availability);
        $this->assertSame($expected, $this->listed());

        // The site does not apply restrictions at all.
        set_config('enableavailability', 0);
        $this->assertSame(['teacher', 'ana', 'bia'], $this->listed());
    }

    /**
     * Places a restriction on an activity of a subsection may come from.
     *
     * @return array[]
     */
    public static function places(): array {
        return ['the activity' => ['activity'], 'its section' => ['section'], 'the module of the subsection' => ['delegate'],
            'the section the subsection is in' => ['parent']];
    }

    /**
     * A restriction is applied wherever it is.
     *
     * @param string $place Where the restriction is.
     */
    #[DataProvider('places')]
    public function test_restriction_in_a_subsection(string $place): void {
        $gen = $this->getDataGenerator();
        $delegate = $gen->create_module('subsection', ['course' => $this->course->id, 'section' => 2]);
        $delegateid = (int)$delegate->cmid;
        $section = get_fast_modinfo($this->course->id)
            ->get_section_info_by_component('mod_subsection', (int)$delegate->id, MUST_EXIST);
        $module = ['course' => $this->course->id, 'section' => (int)$section->sectionnum];
        $this->cmid = (int)$gen->create_module('googlemeet', $module)->cmid;
        $modinfo = get_fast_modinfo($this->course->id);
        [$table, $id] = match ($place) {
            'activity' => ['course_modules', $this->cmid],
            'section' => ['course_sections', (int)$modinfo->get_cm($this->cmid)->section],
            'delegate' => ['course_modules', $delegateid],
            'parent' => ['course_sections', (int)$modinfo->get_cm($delegateid)->section],
        };
        $this->assertSame(['teacher', 'ana', 'bia'], $this->listed());

        $this->restrict($this->in_group(), $table, $id);
        $this->assertSame(['teacher', 'ana'], $this->listed());

        // What is above a subsection cannot be read while its plugin is disabled; the rest still is.
        \core\plugininfo\mod::enable_plugin('subsection', 0);
        rebuild_course_cache($this->course->id, true);
        $below = in_array($place, ['activity', 'section'], true);
        $this->assertSame($below ? ['teacher', 'ana'] : ['teacher', 'ana', 'bia'], $this->listed());
    }

    /**
     * Members the viewer may not see are in the group all the same: they are not taken for people it keeps out.
     */
    public function test_group_with_hidden_members(): void {
        $this->restrict($this->in_group());
        $this->setUser($this->people['bia']);
        $this->assertSame(['teacher', 'ana'], $this->listed(), 'Members anybody may see');

        groups_update_group((object)['id' => $this->group->id, 'courseid' => $this->course->id,
            'name' => $this->group->name, 'visibility' => GROUPS_VISIBILITY_NONE, 'participation' => 0]);
        $this->assertSame(['teacher', 'ana', 'bia'], $this->listed());

        $this->setUser($this->people['teacher']);
        $this->assertSame(['teacher', 'ana'], $this->listed(), 'Members a teacher may see');
    }

    /**
     * Nobody is in a group that was deleted.
     */
    public function test_deleted_group(): void {
        $this->restrict($this->in_group());
        groups_delete_group($this->group->id);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(['teacher'], $this->listed());
    }
}
