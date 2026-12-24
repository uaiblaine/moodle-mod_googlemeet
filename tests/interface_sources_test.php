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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Rules the templates and the scripts keep, read from the files: no page shows them all.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class interface_sources_test extends \advanced_testcase {
    /**
     * Files of the plugin.
     *
     * @param string $pattern Glob pattern under the plugin.
     * @return array Path under the plugin => content.
     */
    private static function sources(string $pattern): array {
        $root = dirname(__DIR__) . '/';
        $sources = [];
        foreach (glob($root . $pattern, GLOB_BRACE) as $file) {
            $sources[substr($file, strlen($root))] = file_get_contents($file);
        }
        return $sources;
    }

    /**
     * Every template with its example.
     *
     * @return array
     */
    public static function templates(): array {
        $cases = [];
        foreach (self::sources('templates/{,local/}*.mustache') as $file => $source) {
            $cases[substr($file, strlen('templates/'), -strlen('.mustache'))] = [$source];
        }
        return $cases;
    }

    /**
     * The example of a template is JSON and renders, and something renders the template.
     *
     * @param string $source Template source.
     */
    #[DataProvider('templates')]
    public function test_templates_render_their_example_and_are_used(string $source): void {
        global $OUTPUT, $PAGE;
        $this->resetAfterTest();
        $PAGE->set_url('/mod/googlemeet/view.php');
        $this->assertSame(1, preg_match('/@template mod_googlemeet\/(\S+)/', $source, $name));
        $this->assertSame(1, preg_match('/Example context \(json\):\s*(\{.*?\n\s*\})\s*\n\}\}/s', $source, $example), $name[1]);
        $context = json_decode($example[1]);
        $this->assertNotNull($context, $name[1] . ': ' . json_last_error_msg());
        $html = $OUTPUT->render_from_template('mod_googlemeet/' . $name[1], $context);
        $this->assertNotSame('', trim($html));
        $this->assertStringNotContainsString('[[', $html);

        $files = '{*.php,classes/{,*/,*/*/}*.php,amd/src/*.js,templates/{,local/}*.mustache}';
        $named = '/mod_googlemeet\/' . preg_quote($name[1], '/') . '\b/';
        $callers = array_filter(
            self::sources($files),
            static fn($caller) => $caller !== $source && preg_match($named, $caller)
        );
        $this->assertNotEmpty($callers, 'Nothing renders ' . $name[1]);
    }

    /**
     * One component says what state an item is in, not core's coloured badges nor a class for each label.
     */
    public function test_states_use_the_status_label(): void {
        $old = '/\bbadge (?:rounded-pill )?bg-|googlemeet-(?:badge|(?:progress|lesson-test)-badge|card-(?:new|ai)badge'
            . '|ai-statuschip|ai-review-chip|listitem-hidden-tag|recording-hidden-badge|tab-count-warning'
            . '|schedule-(?:next|cancelled))/';
        $labels = 0;
        foreach (self::sources('{templates/{,local/}*.mustache,amd/src/*.js,styles.css}') as $file => $source) {
            $this->assertDoesNotMatchRegularExpression($old, $source, $file);
            $labels += substr_count($source, 'googlemeet-status--');
        }
        $this->assertGreaterThan(20, $labels);
        $this->assertMatchesRegularExpression($old, '<span class="badge bg-secondary">', 'The pattern sees an old label.');
    }

    /**
     * What a script moves asks first whether the reader wants motion.
     */
    public function test_scripts_respect_reduced_motion(): void {
        $moving = 0;
        foreach (self::sources('amd/src/*.js') as $file => $source) {
            foreach (explode("\n", $source) as $line) {
                if (preg_match("/'smooth'/", $line)) {
                    $this->assertStringContainsString("prefersReducedMotion() ? 'auto' : 'smooth'", $line, $file);
                    $moving++;
                }
            }
            if (str_contains($source, '.animate(')) {
                $asked = '/if \(prefersReducedMotion\(\)\) \{.*?return;.*?\.animate\(/s';
                $this->assertMatchesRegularExpression($asked, $source, $file);
                $moving++;
            }
        }
        $this->assertGreaterThan(4, $moving);
    }

    /**
     * Scripts write no style but the sizes and the display they compute, and no unit of time in one language.
     */
    public function test_scripts_write_no_style_and_no_unit(): void {
        foreach (self::sources('amd/src/*.js') as $file => $source) {
            $this->assertDoesNotMatchRegularExpression('/style="|\.opacity\b/', $source, $file);
            $this->assertDoesNotMatchRegularExpression("/\+ '(?:[dhms]|min)(?: '|')/", $source, $file);
        }
        $this->assertMatchesRegularExpression("/\+ '(?:[dhms]|min)(?: '|')/", "hours + 'h ' + minutes + 'm'");
    }

    /**
     * A script that reloads the page says where the focus goes, but for the reader's own "Reload".
     */
    public function test_reloads_keep_the_focus(): void {
        $reloads = [];
        foreach (self::sources('amd/src/*.js') as $file => $source) {
            $count = substr_count($source, 'location.reload()');
            if ($count) {
                $reloads[basename($file)] = $count;
            }
        }
        $this->assertSame(['sync.js' => 1, 'ui.js' => 1], $reloads);
    }
}
