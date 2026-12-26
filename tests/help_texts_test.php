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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->dirroot . '/mod/googlemeet/mod_form.php');

/**
 * The help texts of the activity form and the settings page have the fleet's shape, and every setting is used.
 *
 * It reads settings.php, lang files and the README, so there is no class to name as covered.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class help_texts_test extends \advanced_testcase {
    /**
     * The strings of one language file of the plugin.
     *
     * @param string $lang Language code.
     * @return array String id => text.
     */
    private static function strings(string $lang): array {
        $string = [];
        include(__DIR__ . "/../lang/{$lang}/googlemeet.php");
        return $string;
    }

    /**
     * Languages whose help texts follow the shape.
     *
     * @return array
     */
    public static function languages(): array {
        return ['en' => ['en', 'Example'], 'pt_br' => ['pt_br', 'Exemplo']];
    }

    /**
     * Names of the settings settings.php stores, headings left out.
     *
     * @return string[]
     */
    private static function setting_names(): array {
        $source = file_get_contents(__DIR__ . '/../settings.php');
        preg_match_all('~new admin_setting_conf\w+\(\s*\'googlemeet/(\w+)\'~', $source, $matches);
        return $matches[1];
    }

    /**
     * Help string ids of the activity form, keyed by the element they belong to.
     *
     * @return array Element name => help string id without _help.
     */
    private static function form_helps(): array {
        $source = file_get_contents(__DIR__ . '/../mod_form.php')
            . file_get_contents(__DIR__ . '/../classes/local/attendance/settings_form.php');
        preg_match_all('~addHelpButton\(\s*\'(\w+)\',\s*\'(\w+)\',\s*\'googlemeet\'~', $source, $matches);
        $helps = array_combine($matches[1], $matches[2]);
        // The completion rules name their help through a variable.
        foreach (['completionrecordings', 'completionwatchpercent', 'completionpractice'] as $rule) {
            $helps[$rule] = $rule;
        }
        return $helps;
    }

    /**
     * The "add activity" form.
     *
     * @return \MoodleQuickForm
     */
    private function build_form(): \MoodleQuickForm {
        global $PAGE;
        $course = $this->getDataGenerator()->create_course();
        $PAGE->set_course($course);
        $current = (object)[
            'instance' => '',
            'course' => $course->id,
            'section' => 0,
            'coursemodule' => '',
            'add' => 'googlemeet',
            'modulename' => 'googlemeet',
        ];
        $form = new \mod_googlemeet_mod_form($current, 0, null, $course);
        return (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
    }

    /**
     * Assert that a text explains every worded option of a choice, with the option's own label in bold.
     *
     * Options that are plain amounts ("10", "24 hours") are left to the prose.
     *
     * @param string[] $labels Option labels in English.
     * @param string $key Id of the string that explains them.
     * @return int Number of labels checked.
     */
    private function assert_options_explained(array $labels, string $key): int {
        $en = self::strings('en');
        $ptbr = self::strings('pt_br');
        $checked = 0;
        foreach ($labels as $label) {
            $label = trim((string)$label);
            if ($label === '' || preg_match('/^\d/', $label)) {
                continue;
            }
            $this->assertStringContainsString("* **{$label}**", $en[$key], "{$key} (en) does not explain \"{$label}\"");
            $id = array_search($label, $en, true);
            if ($id !== false) {
                $this->assertStringContainsString("* **{$ptbr[$id]}**", $ptbr[$key], "{$key} (pt_br) does not explain {$id}");
            }
            $checked++;
        }
        return $checked;
    }

    /**
     * Each setting is read by the plugin's code and named in the README.
     */
    public function test_every_setting_is_read_and_documented(): void {
        $root = realpath(__DIR__ . '/..');
        $code = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || preg_match('~^(settings\.php$|(tests|lang|db|docs|mutations)/)~', $path)) {
                continue;
            }
            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                // A comment that names a setting does not read it.
                if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $code .= is_array($token) ? $token[1] : $token;
                }
            }
        }
        $readme = file_get_contents($root . '/README.md');

        $names = self::setting_names();
        $this->assertGreaterThan(20, count($names));
        foreach ($names as $name) {
            $read = '~config->' . $name . '\b|(get_config|window_minutes)\([^;]*?\'' . $name . '\'~';
            $this->assertMatchesRegularExpression($read, $code, "Nothing reads googlemeet/{$name}");
            $this->assertStringContainsString("`{$name}`", $readme, "The README does not name {$name}");
        }
    }

    /**
     * Form helps and setting descriptions are Markdown that opens with a sentence; a help also gives an
     * example, or says when to use each option.
     *
     * @param string $lang Language code.
     * @param string $example The word for "Example" in that language.
     */
    #[DataProvider('languages')]
    public function test_help_texts_have_the_fleet_shape(string $lang, string $example): void {
        $strings = self::strings($lang);
        $helps = array_map(static fn(string $id): string => $id . '_help', array_values(self::form_helps()));
        $this->assertGreaterThan(15, count($helps));
        $texts = $helps;
        foreach (self::setting_names() as $name) {
            $texts[] = $name . '_desc';
        }

        foreach (array_unique($texts) as $key) {
            $this->assertArrayHasKey($key, $strings);
            $text = $strings[$key];
            $markup = '~<(br|ul|ol|li|p|b|strong|em)\b|•~i';
            $this->assertDoesNotMatchRegularExpression($markup, $text, "{$key} uses HTML or drawn bullets");
            $this->assertMatchesRegularExpression('~^[^*<\n][^<\n]+[.:](\n|$)~', $text, "{$key} does not open with a sentence");
            // Markdown reads a list only after a blank line.
            $this->assertDoesNotMatchRegularExpression('~\n(?!\* )[^\n]+\n\* ~', $text, "{$key} has a list glued to a paragraph");
            if (in_array($key, $helps, true)) {
                $this->assertStringContainsString("**{$example}**", $text . $this->options_note($text, $example), $key);
            }
        }
    }

    /**
     * The OAuth setting names the three APIs to turn on as Google's console does, with no condition on any.
     *
     * @param string $lang Language code.
     */
    #[DataProvider('languages')]
    public function test_the_apis_to_turn_on_are_named_as_in_the_console(string $lang): void {
        $text = self::strings($lang)['issuerid_desc'];
        $lines = array_values(array_filter(
            explode("\n", $text),
            static fn(string $line): bool => str_contains($line, ' API')
        ));
        $this->assertCount(1, $lines, 'One sentence names them all.');
        foreach (['Google Calendar API', 'Google Drive API', 'Google Meet API'] as $api) {
            $this->assertStringContainsString($api, $lines[0]);
        }
        $this->assertStringStartsNotWith('* ', $lines[0]);
    }

    /**
     * A room Google refuses to close is explained: the state, the form help and the setting name the personal account.
     *
     * @param string $lang Language code.
     */
    #[DataProvider('languages')]
    public function test_a_refused_room_names_the_personal_account(string $lang): void {
        $strings = self::strings($lang);
        $fact = ['en' => 'personal account', 'pt_br' => 'conta pessoal'][$lang];
        $this->assertStringContainsString($fact, $strings['meetingaccess_state_refused']);
        foreach (['meetingrule_access_help', 'meetingaccess_desc'] as $key) {
            $paragraphs = explode("\n\n", $strings[$key]);
            $this->assertStringContainsString($fact, end($paragraphs), $key);
        }
    }

    /**
     * The refusal for an API that is off, and the notice to the administrator, name the three as Google's console does.
     *
     * @param string $lang Language code.
     */
    #[DataProvider('languages')]
    public function test_the_disabled_api_refusal_names_the_three(string $lang): void {
        $strings = self::strings($lang);
        foreach (['servicenotenabled', 'autosync_authalert_action_api'] as $key) {
            foreach (['Google Calendar API', 'Google Drive API', 'Google Meet API'] as $api) {
                $this->assertStringContainsString($api, $strings[$key], $key);
            }
        }
    }

    /**
     * The example marker, for a help that lists when to use each option instead of giving one.
     *
     * @param string $text Help text.
     * @param string $example The word for "Example".
     * @return string
     */
    private function options_note(string $text, string $example): string {
        return preg_match('~^\*\*(When to use|Quando usar)[^*]*\*\*$~m', $text) ? "**{$example}**" : '';
    }

    /**
     * A choice of the form lists its options in its help, and one of the settings page in its description.
     */
    public function test_choices_explain_their_options(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // The form first: building the admin tree sets the theme up, and the course can no longer change.
        $mform = $this->build_form();
        $checked = 0;
        foreach (self::form_helps() as $field => $id) {
            if (!$mform->elementExists($field) || !($mform->getElement($field) instanceof \MoodleQuickForm_select)) {
                continue;
            }
            $labels = array_column($mform->getElement($field)->_options, 'text');
            $checked += $this->assert_options_explained($labels, $id . '_help');
        }
        $this->assertSame(3, $checked);

        $checked = 0;
        foreach (admin_get_root(true, true)->locate('modsettinggooglemeet')->settings as $setting) {
            // The OAuth services are the site's own data.
            if (
                $setting->name === 'issuerid' || !($setting instanceof \admin_setting_configselect
                    || $setting instanceof \admin_setting_configmulticheckbox)
            ) {
                continue;
            }
            $setting->load_choices();
            $checked += $this->assert_options_explained($setting->choices, $setting->name . '_desc');
        }
        $this->assertSame(13, $checked);
    }

    /**
     * The recording sync fields have a section of their own, and an empty session window shows the site value.
     */
    public function test_recording_sync_section(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('sessionwindowbefore', 45, 'googlemeet');
        set_config('sessionwindowafter', 200, 'googlemeet');

        $mform = $this->build_form();

        $section = '';
        $sections = [];
        foreach ($mform->_elements as $element) {
            if ($element->getType() === 'header') {
                $section = $element->getName();
            }
            $sections[$element->getName()] = $section;
        }
        foreach (['recordingfilter', 'autosynchours', 'sessionwindowbefore', 'sessionwindowafter'] as $field) {
            $this->assertSame('headerrecordingsync', $sections[$field], $field);
        }
        $this->assertSame('headerrecordingssettings', $sections['recordingsorder']);

        $this->assertEquals(45, $mform->getElement('sessionwindowbefore')->getAttribute('placeholder'));
        $this->assertEquals(200, $mform->getElement('sessionwindowafter')->getAttribute('placeholder'));
    }
}
