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

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The colour, radius, type and space contract of styles.css, read from the file.
 *
 * No linter knows a token from a literal, so a colour written into a rule passes every gate and breaks the dark
 * mode. Each test here names one rule of the fleet's design system and the declaration that broke it.
 *
 * @package    mod_googlemeet
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class stylesheet_tokens_test extends \basic_testcase {
    /** @var string The selector of the rule that declares the tokens. */
    private const ROOT = '.path-mod-googlemeet';

    /** @var string The selector of the rule that declares the module's own dark values. */
    private const DARK = '.path-mod-googlemeet[data-bs-theme="dark"], [data-bs-theme="dark"] .path-mod-googlemeet';

    /** @var array The only tokens with a dark value here: no theme variable supplies them. */
    private const DARK_OWNED = ['--googlemeet-scrim', '--googlemeet-elevation-sm', '--googlemeet-elevation-md'];

    /** @var array Tokens the Dimensions family has no name for, so their chain starts one link later. */
    private const NOT_IN_FAMILY = [
        '--googlemeet-progress-started',
        '--googlemeet-media-veil',
        '--googlemeet-radius-round',
    ];

    /** @var array Colour names a rule might be tempted to use. */
    private const COLOUR_NAMES = [
        'white', 'black', 'gray', 'grey', 'silver', 'red', 'green', 'blue', 'navy', 'yellow', 'orange', 'purple',
        'pink', 'brown', 'teal', 'gold', 'maroon', 'lightgray', 'lightgrey', 'darkgray', 'darkgrey', 'whitesmoke',
    ];

    /** @var array What may be round: counters, progress tracks, dots, discs and pictures. Never a control. */
    private const ROUND = [
        '.googlemeet-pulse',
        '.googlemeet-tab-count', '.googlemeet-hub-section-count', '.googlemeet-ai-count-badge',
        '.progress.googlemeet-progress-meter', '.progress.googlemeet-progress-summary-meter',
        '.progress.googlemeet-practice-meter',
        '#googlemeet_picture-user', '#googlemeet_picture-user > img',
        '.googlemeet-card-play', '.googlemeet-no-recordings-icon', '.googlemeet-ai-loading-spinner',
        '.googlemeet-keypoint-number', '.googlemeet-practice-letter',
    ];

    /** @var array The font sizes, in rem. */
    private const FONT_SIZES = ['0.75', '0.8125', '0.875', '1', '1.25', '1.5', '1.75', '2'];

    /** @var array The space steps, in rem; 0.1875 is the padding of a segmented control. */
    private const SPACE = ['0', '0.125', '0.1875', '0.25', '0.375', '0.5', '0.75', '1', '1.25', '2'];

    /**
     * The rules of the stylesheet, comments removed, keyframe steps and rules inside at-rules included.
     *
     * @return array A list of [selector list, [[property, value], ...]].
     */
    private function rules(): array {
        $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(dirname(__DIR__) . '/styles.css'));
        preg_match_all('/([^{};]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER);
        $rules = [];
        foreach ($matches as $match) {
            $declarations = [];
            foreach (explode(';', $match[2]) as $declaration) {
                if (str_contains($declaration, ':')) {
                    [$property, $value] = explode(':', preg_replace('/\s+/', ' ', trim($declaration)), 2);
                    $declarations[] = [trim($property), trim($value)];
                }
            }
            $rules[] = [trim(preg_replace('/\s+/', ' ', $match[1])), $declarations];
        }
        $this->assertGreaterThan(300, count($rules), 'Fewer rules than the sheet has: did the reader break?');
        return $rules;
    }

    /**
     * Every declaration outside the two rules that declare tokens.
     *
     * @param string $property A regular expression matched against the whole property name.
     * @return array A list of [selector list, property, value].
     */
    private function declarations(string $property = '.+'): array {
        $found = [];
        foreach ($this->rules() as [$selector, $declarations]) {
            if ($selector === self::ROOT || $selector === self::DARK) {
                continue;
            }
            foreach ($declarations as [$name, $value]) {
                if (preg_match('/^(?:' . $property . ')$/', $name)) {
                    $found[] = [$selector, $name, $value];
                }
            }
        }
        $this->assertNotEmpty($found);
        return $found;
    }

    /**
     * The tokens a rule declares.
     *
     * @param string $selector The selector list of the rule.
     * @return array Token name => value.
     */
    private function tokens(string $selector): array {
        $rules = array_values(array_filter($this->rules(), static fn($rule) => $rule[0] === $selector));
        $this->assertCount(1, $rules, "One rule and no more declares the tokens of $selector.");
        return array_column($rules[0][1], 1, 0);
    }

    /**
     * No rule carries a colour of its own.
     *
     * @return void
     */
    public function test_no_rule_has_a_literal_colour(): void {
        $literal = '/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color|color-mix)\(|(?<![\w-])(?:'
            . implode('|', self::COLOUR_NAMES) . ')(?![\w-])/i';
        foreach ($this->declarations() as [$selector, $property, $value]) {
            $this->assertDoesNotMatchRegularExpression($literal, $value, "$selector { $property: $value }");
        }
        // The control: the pattern sees the literals of the token rule.
        $this->assertMatchesRegularExpression($literal, implode(' ', $this->tokens(self::ROOT)));
    }

    /**
     * A rule reads the module's tokens, and of Bootstrap's variables only a button's own.
     *
     * @return void
     */
    public function test_rules_read_only_the_modules_tokens(): void {
        $declared = $this->tokens(self::ROOT);
        $read = [];
        foreach ($this->declarations() as [$selector, $property, $value]) {
            preg_match_all('/var\(\s*(--[\w-]+)/', $value, $matches);
            foreach ($matches[1] as $name) {
                if (str_starts_with($property, '--bs-btn-') && str_starts_with($name, '--bs-btn-')) {
                    continue;
                }
                $this->assertArrayHasKey($name, $declared, "$selector { $property: $value }");
                $read[$name] = true;
            }
        }
        preg_match_all('/var\(\s*(--googlemeet-[\w-]+)/', implode(' ', $declared), $matches);
        $read += array_fill_keys($matches[1], true);
        $this->assertSame([], array_values(array_diff(array_keys($declared), array_keys($read))), 'Tokens nothing reads.');
    }

    /**
     * The names of the Dimensions family and of the Moodle Design System belong to them: this sheet only reads them.
     *
     * @return void
     */
    public function test_only_the_modules_own_names_are_declared(): void {
        $names = [];
        foreach ($this->rules() as [$selector, $declarations]) {
            foreach ($declarations as [$property]) {
                if (!str_starts_with($property, '--')) {
                    continue;
                }
                $names[] = $property;
                $istokenrule = $selector === self::ROOT || $selector === self::DARK;
                $prefix = $istokenrule ? '--googlemeet-' : '--bs-btn-';
                $this->assertStringStartsWith($prefix, $property, "$selector declares $property.");
            }
        }
        $this->assertNotEmpty($names);
    }

    /**
     * Each token asks the Dimensions family first, by the same name wherever the family has it.
     *
     * @return void
     */
    public function test_every_token_reads_the_family_first(): void {
        foreach ($this->tokens(self::ROOT) as $name => $value) {
            if (in_array($name, self::NOT_IN_FAMILY)) {
                $this->assertStringNotContainsString('--dimensions-', $value, $name);
                continue;
            }
            $this->assertStringStartsWith('var(--dimensions-', $value, $name);
            // The last link is never another variable, so the token has a value under any theme.
            $this->assertMatchesRegularExpression('/, ?(?:#[0-9a-f]{3,6}|[^#]*[\d.]+(?:px|ms)|[^#]*\([^#]*\))\)*$/', $value, $name);
        }
    }

    /**
     * The dark mode comes from the theme's variables: one rule here adds what no variable supplies.
     *
     * @return void
     */
    public function test_the_dark_rule_holds_only_the_modules_own_values(): void {
        $dark = array_filter($this->rules(), static fn($rule) => str_contains($rule[0], 'data-bs-theme'));
        $this->assertSame([self::DARK], array_values(array_column($dark, 0)));
        $this->assertSame(self::DARK_OWNED, array_keys($this->tokens(self::DARK)));
    }

    /**
     * Labels are written in sentence case and shown as written.
     *
     * @return void
     */
    public function test_nothing_is_set_in_capitals(): void {
        foreach ($this->declarations('text-transform|font-variant|font-variant-caps') as [$selector, , $value]) {
            $this->assertDoesNotMatchRegularExpression('/uppercase|small-caps/', $value, $selector);
        }
    }

    /**
     * Corners take a step of the scale, and only what is no control is round.
     *
     * @return void
     */
    public function test_radius_takes_a_step_of_the_scale(): void {
        $round = [];
        foreach ($this->declarations('border-(?:[a-z-]+-)?radius') as [$selector, $property, $value]) {
            foreach (explode(' ', $value) as $corner) {
                $this->assertMatchesRegularExpression(
                    '/^(?:0|var\(--googlemeet-radius-(?:xs|sm|md|lg|round)\))$/',
                    $corner,
                    "$selector { $property: $value }"
                );
                if (str_contains($corner, 'round')) {
                    $round = array_merge($round, array_map('trim', explode(',', $selector)));
                }
            }
        }
        $this->assertEqualsCanonicalizing(self::ROUND, $round);
    }

    /**
     * Type, weight and space are literals of the scale.
     *
     * @return void
     */
    public function test_type_and_space_take_a_step_of_the_scale(): void {
        foreach ($this->declarations('font-size') as [$selector, , $value]) {
            $this->assertContains($value, array_map(static fn($size) => $size . 'rem', self::FONT_SIZES), $selector);
        }
        foreach ($this->declarations('font-weight') as [$selector, , $value]) {
            $this->assertContains($value, ['400', '500', '600', '700'], $selector);
        }
        $space = '(?:margin|padding)(?:-[a-z]+)*|(?:row-|column-)?gap';
        foreach ($this->declarations($space) as [$selector, $property, $value]) {
            // The full-width player of a phone is a calc() on the viewport.
            foreach (preg_split('/\s+(?![^(]*\))/', $value) as $step) {
                if ($step === 'auto' || str_starts_with($step, 'calc(')) {
                    continue;
                }
                $this->assertContains(preg_replace('/rem$/', '', $step), self::SPACE, "$selector { $property: $value }");
            }
        }
    }

    /**
     * What moves takes its time from the motion tokens, and stops for a reader who asked for less motion.
     *
     * @return void
     */
    public function test_every_transition_stops_under_reduced_motion(): void {
        $moving = [];
        $stopped = [];
        foreach ($this->declarations('transition') as [$selector, , $value]) {
            $selectors = array_map('trim', explode(',', $selector));
            if ($value === 'none') {
                $stopped = array_merge($stopped, $selectors);
                continue;
            }
            $moving = array_merge($moving, $selectors);
            $this->assertStringContainsString('var(--googlemeet-motion-', $value, $selector);
            $this->assertStringNotContainsString('all', $value, $selector);
        }
        $this->assertEqualsCanonicalizing(array_unique($moving), array_unique($stopped));
    }

    /**
     * The blocks of the activity page set no width of their own, so their edges line up.
     *
     * @return void
     */
    public function test_the_blocks_of_the_page_share_one_width(): void {
        $blocks = [
            '.googlemeet-classroom-hero', '.googlemeet-schedule-section', '#googlemeet_recordings',
            '#googlemeet_recordings_table', '.googlemeet-recordings-listview', '.googlemeet-recordings-grid',
            '.googlemeet-recording-extras', '.googlemeet-sync-container', '.googlemeet-sync-panel',
        ];
        $seen = [];
        foreach ($this->declarations() as [$selector, $property]) {
            foreach (array_intersect(array_map('trim', explode(',', $selector)), $blocks) as $block) {
                $this->assertNotContains($property, ['width', 'max-width', 'margin-left', 'margin-right'], $block);
                $seen[$block] = true;
            }
        }
        $this->assertEqualsCanonicalizing($blocks, array_keys($seen));
    }

    /**
     * Three things a reader has to see: that the other videos open, the text of a hidden recording, the live dot.
     *
     * @return void
     */
    public function test_marker_hidden_text_and_live_dot_stay_visible(): void {
        $dot = '';
        $hidden = 0;
        foreach ($this->declarations() as [$selector, $property, $value]) {
            if (preg_match('/\.googlemeet-recording-extras-summary$/', $selector)) {
                // Only list-item, core's display for a summary, draws the marker.
                $this->assertNotContains($property, ['display', 'list-style'], $selector);
            }
            if (str_contains($selector, '.googlemeet-recording-hidden')) {
                $this->assertNotSame('opacity', $property, $selector);
                $hidden += (int) ($property === 'border-style' && $value === 'dashed');
            }
            if ($selector === '.googlemeet-pulse' && $property === 'background') {
                $dot = $value;
            }
        }
        $this->assertSame(2, $hidden, 'The card and row, and the row of the other videos, keep a dashed edge.');
        $this->assertSame('currentcolor', $dot);
    }
}
