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

namespace mod_googlemeet\output;

use mod_googlemeet\local\participation\class_text;
use mod_googlemeet\local\participation\column;
use mod_googlemeet\local\participation\criteria;
use mod_googlemeet\local\participation\facet;
use mod_googlemeet\local\participation\facts;
use mod_googlemeet\local\participation\page_url;
use mod_googlemeet\local\participation\students_table;
use mod_googlemeet\local\participation\table;
use moodle_url;
use renderer_base;

/**
 * Body of participation.php below the page heading: template context for mod_googlemeet/participation_page.
 *
 * The tables decide what the viewer may see; this class only formats. Every text is plain, and Mustache escapes it once;
 * the *html values are core renderer output.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class participation_page implements \renderable, \templatable {
    /** @var table Table of the tab. */
    protected table $table;

    /** @var criteria What the reader asked. */
    protected criteria $criteria;

    /** @var \stdClass Course-module. */
    protected \stdClass $cm;

    /** @var string[] Tabs the viewer has: tab => name. */
    protected array $tabs;

    /** @var string[] Rendered notifications above the table. */
    protected array $notices;

    /** @var string Rendered Google login button, '' for none. */
    protected string $loginpopup;

    /**
     * Constructor.
     *
     * @param table $table Table of the tab.
     * @param criteria $criteria What the reader asked.
     * @param \stdClass $cm Course-module.
     * @param string[] $tabs Tabs the viewer has: tab => name.
     * @param string[] $notices Rendered notifications to show above the table, in order.
     * @param string $loginpopup Rendered Google login button, '' when the viewer needs none.
     */
    public function __construct(
        table $table,
        criteria $criteria,
        \stdClass $cm,
        array $tabs,
        array $notices = [],
        string $loginpopup = ''
    ) {
        $this->table = $table;
        $this->criteria = $criteria;
        $this->cm = $cm;
        $this->tabs = $tabs;
        $this->notices = $notices;
        $this->loginpopup = $loginpopup;
    }

    /**
     * Export for template.
     *
     * @param renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $table = $this->table;
        $total = count($table->rows());
        $listed = count($table->matching());
        $inforce = $table->in_force();
        $short = $total <= table::SHORT && !$inforce;
        $map = $this->criteria->map && $table instanceof students_table && $table->map_classes();
        $columns = $map ? [] : $this->export_column_choice();
        $first = $table->page() * table::PAGE_SIZE;
        $params = $this->criteria->params(['page' => '']);

        return [
            'cmid' => (int)$this->cm->id,
            'formaction' => (new moodle_url('/mod/googlemeet/participation.php'))->out(false),
            'sesskey' => sesskey(),
            'tab' => $this->criteria->tab,
            'tabs' => $this->export_tabs(),
            'notices' => array_map(static fn(string $html): array => ['html' => $html], array_values($this->notices)),
            'hasloginpopup' => $this->loginpopup !== '',
            'loginpopup' => $this->loginpopup,
            'hasrows' => $total > 0,
            'emptytext' => $table->empty_text(),
            'tiles' => $total ? $this->export_tiles() : [],
            'hastiles' => $total && $table->band(),
            'counttext' => $table->count_text($listed),
            'hasfilters' => !$short,
            'hassearch' => $table->search_label() !== '',
            'searchlabel' => $table->search_label(),
            'search' => $this->criteria->search,
            'facets' => $short ? [] : $this->export_facets(),
            'filtercount' => count(array_diff_key($inforce, ['q' => true])),
            'orders' => $this->export_orders(),
            'view' => $this->criteria->map ? 'map' : '',
            'chips' => $this->export_chips($inforce),
            'haschips' => (bool)$inforce,
            'clearurl' => page_url::of($this->cm, $this->criteria->params(
                array_fill_keys(array_keys($inforce), '')
            ))->out(false),
            'views' => $this->export_views(),
            'hascolumns' => (bool)$columns,
            'columns' => $columns,
            'returnparams' => array_map(
                static fn(string $name, string $value): array => ['name' => $name, 'value' => $value],
                array_keys($params),
                $params
            ),
            'haslisted' => $listed > 0,
            'legend' => $this->export_legend(),
            'ismap' => (bool)$map,
            'map' => $map && $listed ? $this->export_map() : null,
            'grid' => !$map && $listed ? $this->export_grid($output) : null,
            'rangetext' => $listed > table::PAGE_SIZE ? get_string('participation_range', 'googlemeet', [
                'first' => $first + 1,
                'last' => min($listed, $first + table::PAGE_SIZE),
                'total' => $listed,
            ]) : '',
            'paginghtml' => $output->paging_bar($listed, $table->page(), table::PAGE_SIZE, page_url::of($this->cm, $params)),
            'downloadhtml' => $listed ? $output->download_dataformat_selector(
                get_string('report_download', 'googlemeet'),
                '/mod/googlemeet/participation.php',
                'download',
                ['id' => $this->cm->id] + $params
            ) : '',
        ];
    }

    /**
     * The tabs. The group goes from one to the next, since it says which students the reader is looking at.
     *
     * @return array[]
     */
    protected function export_tabs(): array {
        $group = $this->table->chosen('group');
        $tabs = [];
        foreach ($this->tabs as $tab => $name) {
            $url = page_url::of($this->cm, (new criteria(['tab' => $tab, 'group' => $tab === 'staff' ? '' : $group]))->params());
            $tabs[] = ['name' => $name, 'url' => $url->out(false), 'active' => $tab === $this->criteria->tab];
        }
        return $tabs;
    }

    /**
     * The figures above the table. One that names rows leads to them, and takes its filter away when it is on.
     *
     * @return array[]
     */
    protected function export_tiles(): array {
        $tiles = [];
        foreach ($this->table->band() as $tile) {
            $url = '';
            $on = false;
            if (!empty($tile['filter']) && isset($this->table->facets()[$tile['filter'][0]])) {
                [$key, $value] = $tile['filter'];
                $on = $this->table->chosen($key) === $value;
                $url = $on || $tile['value'] !== '0'
                    ? page_url::of($this->cm, $this->criteria->params([$key => $on ? '' : $value]))->out(false) : '';
            }
            $tiles[] = [
                'label' => $tile['label'],
                'value' => $tile['value'],
                'sub' => match (true) {
                    empty($tile['filter']) => $tile['sub'],
                    $url === '' => '',
                    $on => get_string('participation_filter_remove', 'googlemeet'),
                    default => get_string('participation_tile_see', 'googlemeet'),
                },
                'warning' => !empty($tile['warning']),
                'url' => $url,
                'hasmeter' => isset($tile['percent']),
                'percent' => $tile['percent'] ?? 0,
            ];
        }
        return $tiles;
    }

    /**
     * The filters, each option with the rows it would list. One that would list nobody is not offered.
     *
     * @return array[]
     */
    protected function export_facets(): array {
        $facets = [];
        foreach ($this->table->facets() as $key => $facet) {
            $options = $this->export_facet_options($facet);
            if (!$options) {
                continue;
            }
            $facets[] = [
                'key' => $key,
                'title' => $facet->title,
                'any' => $facet->any,
                'options' => $options,
                'hasnote' => $facet->test === null,
            ];
        }
        return $facets;
    }

    /**
     * The options of a filter.
     *
     * @param facet $facet Filter.
     * @return array[]
     */
    private function export_facet_options(facet $facet): array {
        $chosen = $this->table->chosen($facet->key);
        $counts = $this->table->counts($facet);
        $options = [];
        foreach ($facet->options as $value => $label) {
            $selected = (string)$value === $chosen;
            if ($facet->test && !$counts[$value] && !$selected) {
                continue;
            }
            $options[] = [
                'value' => (string)$value,
                'label' => $facet->test ? $label . ' (' . $counts[$value] . ')' : $label,
                'selected' => $selected,
            ];
        }
        return $options;
    }

    /**
     * What a narrow screen can be sorted by: there the table is a list of cards, with no heading to press.
     *
     * @return array[]
     */
    protected function export_orders(): array {
        [$key, $direction] = $this->table->order();
        $orders = [];
        foreach ($this->table->shown_columns() as $column) {
            foreach ($column->sort ? ['asc' => get_string('asc'), 'desc' => get_string('desc')] : [] as $way => $name) {
                $orders[] = [
                    'value' => $column->key . '-' . $way,
                    'label' => $column->title . ' (' . \core_text::strtolower($name) . ')',
                    'selected' => $column->key === $key && $way === $direction,
                ];
            }
        }
        return $orders;
    }

    /**
     * What is in force, each with the address of the page without it.
     *
     * @param string[] $inforce Result of {@see table::in_force()}.
     * @return array[]
     */
    protected function export_chips(array $inforce): array {
        $chips = [];
        foreach ($inforce as $name => $label) {
            $chips[] = ['label' => $label, 'url' => page_url::of($this->cm, $this->criteria->params([$name => '']))->out(false)];
        }
        return $chips;
    }

    /**
     * The two views of the students.
     *
     * @return array[]
     */
    protected function export_views(): array {
        if (!$this->table instanceof students_table || !$this->table->map_classes()) {
            return [];
        }
        $views = [];
        $names = [
            '' => get_string('participation_view_table', 'googlemeet'),
            'map' => get_string('participation_view_map', 'googlemeet'),
        ];
        foreach ($names as $view => $name) {
            $views[] = [
                'name' => $name,
                'url' => page_url::of($this->cm, $this->criteria->params(['view' => $view]))->out(false),
                'active' => $this->criteria->map === ($view === 'map'),
            ];
        }
        return $views;
    }

    /**
     * The columns the reader can choose.
     *
     * @return array[]
     */
    protected function export_column_choice(): array {
        $shown = $this->table->shown_columns();
        $columns = [];
        foreach ($this->table->columns() as $key => $column) {
            if (!$column->fixed) {
                $columns[] = ['key' => $key, 'title' => $column->title, 'checked' => isset($shown[$key])];
            }
        }
        return $columns;
    }

    /**
     * What each mark means, for the strip and the map.
     *
     * @return array[]
     */
    protected function export_legend(): array {
        $students = $this->table instanceof students_table;
        if (!$students || (!$this->criteria->map && !isset($this->table->shown_columns()['strip']))) {
            return [];
        }
        $states = $this->table->has_live()
            ? [facts::STATE_LIVE, facts::STATE_RECORDING, facts::STATE_PART, facts::STATE_NONE, facts::STATE_UNREAD]
            : [facts::STATE_RECORDING, facts::STATE_PART, facts::STATE_NONE];
        return array_map(static fn(string $state): array => self::export_mark($state)
            + ['name' => class_text::state_name($state)], $states);
    }

    /**
     * The table.
     *
     * @param renderer_base $output Renderer.
     * @return array
     */
    protected function export_grid(renderer_base $output): array {
        [$sorted, $direction] = $this->table->order();
        $columns = $this->table->shown_columns();
        $headings = [];
        foreach ($columns as $key => $column) {
            $on = $key === $sorted;
            $next = $on ? ($direction === 'asc' ? 'desc' : 'asc') : $column->first;
            $headings[] = [
                'title' => $column->title,
                'fixed' => $column->fixed,
                'numeric' => $column->numeric,
                'sorturl' => $column->sort
                    ? page_url::of($this->cm, $this->criteria->params(['order' => $key . '-' . $next]))->out(false) : '',
                'ascending' => $on && $direction === 'asc',
                'descending' => $on && $direction === 'desc',
                'sorted' => $on,
                'helphtml' => $column->help === '' ? '' : $output->help_icon($column->help, 'googlemeet'),
            ];
        }
        $rows = [];
        foreach ($this->table->page_rows() as $row) {
            $rows[] = ['cells' => array_values(array_map(static fn(column $column): array => self::export_cell(
                ($column->cell)($row)
            ) + [
                'title' => $column->title,
                'fixed' => $column->fixed,
                'class' => $column->numeric ? 'googlemeet-part-numeric' : '',
            ], $columns))];
        }
        return ['headings' => $headings, 'rows' => $rows];
    }

    /**
     * The students by classes.
     *
     * @return array
     */
    protected function export_map(): array {
        /** @var students_table $table */
        $table = $this->table;
        $classes = $table->map_classes();
        $count = $table->class_count();
        $rows = [];
        foreach ($table->page_rows() as $row) {
            $marks = [];
            foreach ($classes as $class) {
                $mark = $table->mark($row->id, $class);
                $marks[] = self::export_mark($mark['state']) + ['text' => $mark['text']];
            }
            $rows[] = [
                'name' => $row->name,
                'url' => page_url::of($this->cm, $this->criteria->params() + ['student' => $row->id])->out(false),
                'total' => $table->map_total($row),
                'marks' => $marks,
            ];
        }
        return [
            'totaltitle' => $table->map_total_title(),
            'note' => $count > count($classes) ? get_string('participation_map_note', 'googlemeet', [
                'shown' => count($classes),
                'total' => $count,
            ]) : '',
            'classes' => array_values(array_map(fn(\stdClass $class): array => $this->export_map_heading($class), $classes)),
            'rows' => $rows,
        ];
    }

    /**
     * The heading of a class in the map.
     *
     * @param \stdClass $class A class of {@see students_table::map_classes()}.
     * @return array
     */
    private function export_map_heading(\stdClass $class): array {
        $date = userdate($class->time, get_string('strftimedatetimeshort', 'langconfig'));
        $title = $this->table->class_title($class);
        return [
            // Two digits always, so that every class is as wide.
            'day' => userdate($class->time, get_string('participation_strftimeday', 'googlemeet'), 99, false),
            'text' => $title === '' ? $date : $date . ' · ' . $title,
        ];
    }

    /**
     * How a mark is drawn: its class and its icon. The icon says it without the colour.
     *
     * @param string $state One of facts::STATE_*.
     * @return string[] state and icon.
     */
    public static function export_mark(string $state): array {
        return ['state' => $state, 'icon' => match ($state) {
            facts::STATE_LIVE => 'fa-video',
            facts::STATE_RECORDING => 'fa-play',
            facts::STATE_PART => 'fa-circle-half-stroke',
            facts::STATE_UNREAD => 'fa-question',
            facts::STATE_BEFORE => '',
            default => 'fa-minus',
        }];
    }

    /**
     * A cell with every field the template asks for: Mustache looks for a missing one in the row and in the page.
     *
     * @param array $cell A cell of {@see \mod_googlemeet\local\participation\cell}.
     * @return array
     */
    public static function export_cell(array $cell): array {
        $value = (string)($cell['value'] ?? '');
        return [
            'hasvalue' => $value !== '',
            'value' => $value,
            'url' => $cell['url'] ?? '',
            'strong' => !empty($cell['strong']),
            'sub' => $cell['sub'] ?? '',
            'labels' => $cell['labels'] ?? [],
            'below' => !empty($cell['below']),
            'hasmeter' => isset($cell['meter']),
            'percent' => $cell['meter']['percent'] ?? 0,
            'none' => $cell['none'] ?? '',
            'hasstrip' => isset($cell['strip']),
            'strip' => array_map(static fn(array $mark): array => self::export_mark($mark['state']), $cell['strip'] ?? []),
            'striptext' => $cell['striptext'] ?? '',
            'hasaction' => isset($cell['action']),
            'action' => $cell['action'] ?? null,
        ];
    }
}
