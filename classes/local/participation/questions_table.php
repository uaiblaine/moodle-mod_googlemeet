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

namespace mod_googlemeet\local\participation;

use mod_googlemeet\local\practice_attempts;
use mod_googlemeet\local\recording_format;

/**
 * The practice questions of an activity: which ones the students get wrong.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class questions_table extends table {
    /** @var int From how many answers a question has enough of them to be judged by. */
    public const ENOUGH_ANSWERS = 10;

    #[\Override]
    protected function make_rows(): array {
        $students = array_map('intval', array_keys($this->facts->students_of((int)$this->chosen('group'))));
        $recordings = $this->facts->recordings();
        $stats = array_filter(
            practice_attempts::get_question_stats((int)$this->facts->googlemeet->id, null, $students),
            static fn(array $stat): bool => isset($recordings[$stat['recordingid']])
        );
        $names = practice_attempts::question_names(array_keys($stats));
        $rows = [];
        foreach ($stats as $questionid => $stat) {
            $rows[$questionid] = (object)[
                'id' => $questionid,
                'name' => $names[$questionid],
                'recording' => $recordings[$stat['recordingid']],
                'answers' => $stat['attempts'],
                'wrong' => $stat['wrong'],
                'students' => $stat['users'],
                'percent' => cell::percent($stat['wrong'], $stat['attempts']),
            ];
        }
        return $rows;
    }

    #[\Override]
    protected function make_columns(): array {
        return [new column(
            'question',
            get_string('question'),
            fn(\stdClass $row): array => cell::text($row->name) + ['strong' => true, 'action' => [
                'label' => get_string('participation_open', 'googlemeet'),
                'of' => $row->name,
                'url' => $this->recording_url($row->recording, ['tab' => 'questions']),
            ]],
            static fn(\stdClass $row): string => $row->name,
            static fn(\stdClass $row): string => \core_text::strtolower($row->name),
            fixed: true
        ), new column(
            'wrong',
            get_string('participation_col_wrong', 'googlemeet'),
            static fn(\stdClass $row): array => ['value' => $row->percent . '%', 'strong' => true,
                'meter' => ['percent' => $row->percent]],
            static fn(\stdClass $row): string => $row->percent . '%',
            static fn(\stdClass $row): float => $row->wrong / $row->answers,
            'desc'
        ), new column(
            'answers',
            get_string('participation_col_answers', 'googlemeet'),
            static fn(\stdClass $row): array => cell::text(
                get_string('participation_wrong', 'googlemeet', $row->wrong),
                get_string('participation_of_length', 'googlemeet', $row->answers)
            ) + ['strong' => true],
            static fn(\stdClass $row): string => cell::of($row->wrong, $row->answers),
            static fn(\stdClass $row): int => $row->answers,
            'desc'
        ), new column(
            'students',
            get_string('participation_tab_students', 'googlemeet'),
            static fn(\stdClass $row): array => cell::text((string)$row->students),
            static fn(\stdClass $row): int => $row->students,
            static fn(\stdClass $row): int => $row->students,
            'desc',
            numeric: true
        ), new column(
            'class',
            get_string('participation_col_class', 'googlemeet'),
            fn(\stdClass $row): array => $this->class_cell($row->recording),
            fn(\stdClass $row): string => $this->facts->recording_name($row->recording),
            static fn(\stdClass $row): int => (int)$row->recording->createdtime,
            'desc'
        )];
    }

    #[\Override]
    protected function make_facets(): array {
        $facets = [];
        $groups = $this->facts->groups();
        if ($groups) {
            $facets[] = new facet(
                'group',
                get_string('participation_facet_students', 'googlemeet'),
                get_string('participation_any_group', 'googlemeet'),
                $groups
            );
        }
        $any = get_string('participation_any_question', 'googlemeet');
        $facets[] = new facet(
            'wrong',
            get_string('participation_facet_wrong', 'googlemeet'),
            $any,
            [
                'half' => get_string('participation_wrong_half', 'googlemeet'),
                'some' => get_string('participation_wrong_some', 'googlemeet'),
                'none' => get_string('participation_wrong_none', 'googlemeet'),
            ],
            static fn(\stdClass $row, string $value): bool => $value === match (true) {
                2 * $row->wrong >= $row->answers => 'half',
                $row->wrong > 0 => 'some',
                default => 'none',
            }
        );
        $facets[] = new facet(
            'answers',
            get_string('participation_col_answers', 'googlemeet'),
            $any,
            ['enough' => get_string('participation_answers_enough', 'googlemeet', self::ENOUGH_ANSWERS)],
            static fn(\stdClass $row, string $value): bool => $row->answers >= self::ENOUGH_ANSWERS
        );
        $facets[] = new facet(
            'class',
            get_string('participation_col_class', 'googlemeet'),
            $any,
            array_map(fn(\stdClass $recording): string => $this->facts->recording_name($recording), $this->facts->recordings()),
            static fn(\stdClass $row, string $value): bool => (int)$row->recording->id === (int)$value
        );
        return $facets;
    }

    #[\Override]
    protected function default_order(): array {
        return ['wrong', 'desc'];
    }

    #[\Override]
    protected function tie(\stdClass $row): int {
        // Of two questions failed alike, the one with more answers says more.
        return -$row->wrong;
    }

    #[\Override]
    protected function search_text(\stdClass $row): string {
        return $row->name;
    }

    #[\Override]
    public function search_label(): string {
        return get_string('participation_search_question', 'googlemeet');
    }

    #[\Override]
    public function empty_text(): string {
        return get_string('participation_empty_questions', 'googlemeet');
    }

    #[\Override]
    public function count_text(int $count): string {
        return get_string($count === 1 ? 'participation_count_question' : 'participation_count_questions', 'googlemeet', $count);
    }

    /**
     * The class a question is of.
     *
     * @param \stdClass $recording One of {@see facts::recordings()}.
     * @return array
     */
    private function class_cell(\stdClass $recording): array {
        return cell::text(
            $this->facts->recording_name($recording),
            recording_format::short_date((int)$recording->createdtime, 'strftimedmy'),
            $this->recording_url($recording)
        ) + ['labels' => empty($recording->visible) ? [['label' => get_string('hiddenfromstudents'), 'tone' => 'danger']] : []];
    }

    /**
     * The page of a recording.
     *
     * @param \stdClass $recording One of {@see facts::recordings()}.
     * @param string[] $params Other parameters.
     * @return string
     */
    private function recording_url(\stdClass $recording, array $params = []): string {
        $params += ['id' => $this->facts->cm->id, 'recording' => $recording->id];
        return (new \moodle_url('/mod/googlemeet/view.php', $params))->out(false);
    }
}
