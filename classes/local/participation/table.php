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

/**
 * A table of the participation page: which rows, what they show, and how they are filtered, sorted, cut and downloaded.
 *
 * The rows are already the ones the viewer may see ({@see facts}). A filter, an order or a column that this table does not
 * have for this viewer does nothing: nobody can count, sort or search by what they are not shown.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class table {
    /** @var int Rows of a page. */
    public const PAGE_SIZE = 30;

    /** @var int With this many rows or fewer there is nothing to look for: no filters and no search. */
    public const SHORT = 8;

    /** @var facts Who did what. */
    protected readonly facts $facts;

    /** @var criteria What the reader asked. */
    protected readonly criteria $criteria;

    /** @var array Rows, columns and filters, by name, once asked for. */
    private array $made = [];

    /**
     * Constructor.
     *
     * @param facts $facts Who did what.
     * @param criteria $criteria What the reader asked.
     */
    public function __construct(facts $facts, criteria $criteria) {
        $this->facts = $facts;
        $this->criteria = $criteria;
    }

    /**
     * The table of a tab.
     *
     * @param facts $facts Who did what.
     * @param criteria $criteria What the reader asked.
     * @return self
     */
    public static function of(facts $facts, criteria $criteria): self {
        return match ($criteria->tab) {
            'classes' => new classes_table($facts, $criteria),
            'questions' => new questions_table($facts, $criteria),
            'staff' => new staff_table($facts, $criteria),
            default => new students_table($facts, $criteria),
        };
    }

    /**
     * Every row, in any order.
     *
     * @return \stdClass[] Each with an id that no other row has.
     */
    abstract protected function make_rows(): array;

    /**
     * Every column this viewer may have, the fixed one first.
     *
     * @return column[]
     */
    abstract protected function make_columns(): array;

    /**
     * The filters.
     *
     * @return facet[]
     */
    abstract protected function make_facets(): array;

    /**
     * The order nobody asked for.
     *
     * @return string[] [column key, asc or desc].
     */
    abstract protected function default_order(): array;

    /**
     * What orders two rows with the same value.
     *
     * @param \stdClass $row Row.
     * @return string|int
     */
    abstract protected function tie(\stdClass $row): string|int;

    /**
     * The text the search looks in, '' for a table without a search.
     *
     * @param \stdClass $row Row.
     * @return string
     */
    protected function search_text(\stdClass $row): string {
        return '';
    }

    /**
     * What the table says when it has no row at all.
     *
     * @return string
     */
    abstract public function empty_text(): string;

    /**
     * How many rows are listed, in words.
     *
     * @param int $count Rows.
     * @return string
     */
    abstract public function count_text(int $count): string;

    /**
     * Label of the search box, '' for a table without a search.
     *
     * @return string
     */
    public function search_label(): string {
        return '';
    }

    /**
     * The figures above the table.
     *
     * @return array[] Each: label, value, and either sub or the filter that lists what it counts ([key, value]); warning
     *     (bool) and percent (int) where there is one.
     */
    public function band(): array {
        return [];
    }

    /**
     * Every row of the table, whatever the filters.
     *
     * @return \stdClass[]
     */
    final public function rows(): array {
        return $this->made['rows'] ??= $this->make_rows();
    }

    /**
     * Every column this viewer may have.
     *
     * @return column[] By key.
     */
    final public function columns(): array {
        return $this->made['columns'] ??= array_column($this->make_columns(), null, 'key');
    }

    /**
     * The columns shown: the reader's choice, or the default ones.
     *
     * @return column[] By key, in the order of the table.
     */
    final public function shown_columns(): array {
        $chosen = column_choice::get($this->criteria->tab);
        return array_filter($this->columns(), static fn(column $column): bool => $column->fixed
            || ($chosen === null ? $column->default : in_array($column->key, $chosen, true)));
    }

    /**
     * The filters of the table.
     *
     * @return facet[] By key.
     */
    final public function facets(): array {
        return $this->made['facets'] ??= array_column($this->make_facets(), null, 'key');
    }

    /**
     * The value in force of a filter.
     *
     * @param string $key Filter.
     * @return string '' when the reader chose none, or one that the filter does not have.
     */
    final public function chosen(string $key): string {
        $value = $this->criteria->filter($key);
        return isset($this->facets()[$key]->options[$value]) ? $value : '';
    }

    /**
     * The filters and the search in force.
     *
     * @return string[] Parameter of the address => what it is, plain text.
     */
    final public function in_force(): array {
        $names = [];
        foreach ($this->facets() as $key => $facet) {
            $value = $this->chosen($key);
            if ($value !== '') {
                $names[$key] = $facet->options[$value];
            }
        }
        if ($this->searches()) {
            $names['q'] = get_string('participation_search_for', 'googlemeet', $this->criteria->search);
        }
        return $names;
    }

    /**
     * The rows under the search and the filters.
     *
     * @param string $except A filter to leave out, to count what each of its options would list.
     * @return \stdClass[]
     */
    final public function matching(string $except = ''): array {
        if (isset($this->made['matching'][$except])) {
            return $this->made['matching'][$except];
        }
        $tests = [];
        foreach ($this->facets() as $key => $facet) {
            $value = $this->chosen($key);
            if ($value !== '' && $key !== $except && $facet->test) {
                $tests[] = static fn(\stdClass $row): bool => ($facet->test)($row, $value);
            }
        }
        if ($this->searches()) {
            $words = preg_split('/\s+/u', self::fold($this->criteria->search), -1, PREG_SPLIT_NO_EMPTY);
            $tests[] = function (\stdClass $row) use ($words): bool {
                $text = self::fold($this->search_text($row));
                return !array_filter($words, static fn(string $word): bool => !str_contains($text, $word));
            };
        }
        $rows = array_filter($this->rows(), static fn(\stdClass $row): bool
            => !array_filter($tests, static fn(\Closure $test): bool => !$test($row)));
        return $this->made['matching'][$except] = $rows;
    }

    /**
     * How many rows each option of a filter would list, under every other filter and the search.
     *
     * @param facet $facet Filter.
     * @return int[] Value => rows; empty for a filter that lists the same rows whatever its value.
     */
    final public function counts(facet $facet): array {
        if (!$facet->test) {
            return [];
        }
        $rows = $this->matching($facet->key);
        $counts = [];
        foreach (array_keys($facet->options) as $value) {
            $counts[$value] = count(array_filter($rows, static fn(\stdClass $row): bool => ($facet->test)($row, (string)$value)));
        }
        return $counts;
    }

    /**
     * The order in force: what the reader asked, when it is a column they are shown and that has one.
     *
     * @return string[] [column key, asc or desc].
     */
    final public function order(): array {
        $column = $this->shown_columns()[$this->criteria->sort] ?? null;
        return $column?->sort ? [$column->key, $this->criteria->direction] : $this->default_order();
    }

    /**
     * The rows under the filters, in order.
     *
     * @return \stdClass[]
     */
    final public function sorted(): array {
        [$key, $direction] = $this->order();
        $sort = $this->columns()[$key]->sort;
        $sign = $direction === 'desc' ? -1 : 1;
        $rows = array_map(
            fn(\stdClass $row): array => [$sort($row), $this->tie($row), $row->id, $row],
            array_values($this->matching())
        );
        usort($rows, static fn(array $a, array $b): int => $sign * ($a[0] <=> $b[0]) ?: [$a[1], $a[2]] <=> [$b[1], $b[2]]);
        return array_column($rows, 3);
    }

    /**
     * Number of the page in force: one past the end is the last one.
     *
     * @return int From 0.
     */
    final public function page(): int {
        return min($this->criteria->page, max(0, (int)ceil(count($this->matching()) / self::PAGE_SIZE) - 1));
    }

    /**
     * The rows of the page in force.
     *
     * @return \stdClass[]
     */
    final public function page_rows(): array {
        return array_slice($this->sorted(), $this->page() * self::PAGE_SIZE, self::PAGE_SIZE);
    }

    /**
     * Headings and rows of the file: what the list shows, every page of it.
     *
     * @return array ['columns' => string[], 'rows' => array[]], plain text or numbers.
     */
    public function file(): array {
        $columns = $this->shown_columns();
        return [
            'columns' => array_map(static fn(column $column): string => $column->title, $columns),
            'rows' => array_map(
                static fn(\stdClass $row): array => array_map(static fn(column $column) => ($column->file)($row), $columns),
                $this->sorted()
            ),
        ];
    }

    /**
     * Over how many classes a figure is.
     *
     * @param int $n Classes whose attendance was read.
     * @return string
     */
    final protected static function of_classes(int $n): string {
        return get_string($n === 1 ? 'participation_tile_live_one' : 'participation_tile_live', 'googlemeet', $n);
    }

    /**
     * Whether the reader is searching.
     *
     * @return bool
     */
    private function searches(): bool {
        return $this->criteria->search !== '' && $this->search_label() !== '';
    }

    /**
     * A text as the search compares it: in lower case, without accents.
     *
     * @param string $text Text.
     * @return string
     */
    private static function fold(string $text): string {
        return \core_text::specialtoascii(\core_text::strtolower($text));
    }

    /**
     * Places of texts in the order of the language, to sort rows by.
     *
     * @param string[] $texts Key => text.
     * @return int[] Key => place.
     */
    final protected static function places(array $texts): array {
        \core_collator::asort($texts);
        return array_flip(array_keys($texts));
    }
}
