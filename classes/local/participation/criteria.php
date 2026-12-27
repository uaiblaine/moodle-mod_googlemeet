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
 * What the reader asked of the participation page: tab, filters, search, order and page.
 *
 * Everything here comes from the address and is only a wish: a table takes a filter, an option or an order it has
 * ({@see table}), and drops the rest.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class criteria {
    /** @var string[] Tabs, in order. */
    public const TABS = ['students', 'classes', 'questions', 'staff'];

    /** @var string[] Names of the filters of every tab. */
    public const FILTERS = ['group', 'attention', 'followed', 'period', 'reading', 'recording', 'pending', 'wrong', 'answers',
        'class'];

    /** @var int Longest search, in characters. */
    public const SEARCH_LENGTH = 100;

    /** @var string One of TABS. */
    public readonly string $tab;

    /** @var string[] Filter => value, without the empty ones. */
    public readonly array $filters;

    /** @var string Search text. */
    public readonly string $search;

    /** @var string Column to sort by, '' for the order of the table. */
    public readonly string $sort;

    /** @var string asc or desc. */
    public readonly string $direction;

    /** @var int Page, from 0. */
    public readonly int $page;

    /** @var bool Whether the students are shown as a map of the classes. */
    public readonly bool $map;

    /**
     * Constructor.
     *
     * @param array $params Request parameters: tab, the FILTERS, q, order (column-direction), page and view.
     */
    public function __construct(array $params = []) {
        $this->tab = in_array($params['tab'] ?? '', self::TABS, true) ? $params['tab'] : self::TABS[0];
        $filters = [];
        foreach (self::FILTERS as $key) {
            $value = (string)($params[$key] ?? '');
            // No option is called 0, which is what "all" was in the old reports.
            if ($value !== '' && $value !== '0') {
                $filters[$key] = $value;
            }
        }
        $this->filters = $filters;
        $this->search = \core_text::substr(trim((string)($params['q'] ?? '')), 0, self::SEARCH_LENGTH);
        preg_match('/^([a-z0-9_]+)-(asc|desc)$/', (string)($params['order'] ?? ''), $order);
        $this->sort = $order[1] ?? '';
        $this->direction = $order[2] ?? 'asc';
        $this->page = max(0, (int)($params['page'] ?? 0));
        $this->map = $this->tab === 'students' && ($params['view'] ?? '') === 'map';
    }

    /**
     * Read the criteria of the current request.
     *
     * @return self
     */
    public static function from_request(): self {
        $params = [
            'tab' => optional_param('tab', '', PARAM_ALPHA),
            'q' => optional_param('q', '', PARAM_TEXT),
            'order' => optional_param('order', '', PARAM_ALPHANUMEXT),
            'page' => optional_param('page', 0, PARAM_INT),
            'view' => optional_param('view', '', PARAM_ALPHA),
        ];
        foreach (self::FILTERS as $key) {
            $params[$key] = optional_param($key, '', PARAM_ALPHANUMEXT);
        }
        return new self($params);
    }

    /**
     * The value of a filter.
     *
     * @param string $key One of FILTERS.
     * @return string '' for none.
     */
    public function filter(string $key): string {
        return $this->filters[$key] ?? '';
    }

    /**
     * Address parameters of these criteria, with some of them changed. Any change goes back to the first page.
     *
     * @param array $changes Parameter => value; '' takes it away.
     * @return string[]
     */
    public function params(array $changes = []): array {
        $params = array_filter($changes + [
            'tab' => $this->tab === self::TABS[0] ? '' : $this->tab,
            'view' => $this->map ? 'map' : '',
        ] + $this->filters + [
            'q' => $this->search,
            'order' => $this->sort === '' ? '' : $this->sort . '-' . $this->direction,
            'page' => $changes || !$this->page ? '' : (string)$this->page,
        ], static fn($value): bool => (string)$value !== '');
        return array_map('strval', $params);
    }
}
