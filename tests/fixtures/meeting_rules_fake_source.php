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

namespace mod_googlemeet\local\attendance;

/**
 * Meet REST API double with one room that keeps what is written to it.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class meeting_rules_fake_source extends meet_api_source {
    /** @var array Settings of the room: path => value. */
    public array $settings = [];

    /** @var string[] What was asked, in order: "get <code>" and "patch <last key>=<value>". */
    public array $log = [];

    /** @var int[] Moodle user ($USER) of each call. */
    public array $users = [];

    /** @var array Path => message of the Google error its patch throws; 'scope' for a missing permission. */
    public array $errors = [];

    /** @var string[] Paths whose patch is accepted and changes nothing. */
    public array $ignored = [];

    /** @var string[] Paths whose patch is taken and whose answer is lost on the way. */
    public array $lost = [];

    /** @var string Message of the Google error get_space() throws, '' for none. */
    public string $geterror = '';

    /** @var callable|null fn(string $entry): void, run while a call is on its way: what others do meanwhile. */
    public $meanwhile = null;

    /**
     * Constructor; no REST client behind it.
     *
     * @param array $settings Settings of the room: path => value.
     */
    public function __construct(array $settings = []) {
        $this->settings = $settings;
    }

    /**
     * Note a call.
     *
     * @param string $entry What was asked.
     * @return void
     */
    private function note(string $entry): void {
        global $USER;
        $this->log[] = $entry;
        $this->users[] = (int)$USER->id;
        if ($this->meanwhile !== null) {
            ($this->meanwhile)($entry);
        }
    }

    /**
     * The changes asked for.
     *
     * @return string[]
     */
    public function patches(): array {
        return array_values(array_filter($this->log, static fn(string $entry): bool => str_starts_with($entry, 'patch ')));
    }

    /**
     * The room.
     *
     * @param string $meetingcode Meeting code.
     * @return \stdClass
     */
    public function get_space(string $meetingcode): \stdClass {
        $this->note('get ' . $meetingcode);
        if ($this->geterror !== '') {
            throw new \core\oauth2\rest_exception($this->geterror);
        }
        $config = [];
        foreach ($this->settings as $path => $value) {
            $nested = $value;
            foreach (array_reverse(explode('.', $path)) as $key) {
                $nested = [$key => $nested];
            }
            $config = array_merge_recursive($config, $nested);
        }
        return json_decode(json_encode(['name' => 'spaces/room1', 'config' => (object)$config]));
    }

    /**
     * Change a setting.
     *
     * @param string $name Room.
     * @param string $setting Path.
     * @param string $value Value, '' to clear it.
     * @return void
     */
    public function patch_space(string $name, string $setting, string $value): void {
        $keys = explode('.', $setting);
        $this->note('patch ' . end($keys) . '=' . $value);
        $error = $this->errors[$setting] ?? '';
        if ($error === 'scope') {
            throw new scope_exception('403: Request had insufficient authentication scopes.');
        }
        if ($error !== '') {
            throw new \core\oauth2\rest_exception($error);
        }
        if (in_array($setting, $this->ignored, true)) {
            return;
        }
        if ($value === '') {
            unset($this->settings[$setting]);
        } else {
            $this->settings[$setting] = $value;
        }
        if (in_array($setting, $this->lost, true)) {
            throw new \core\oauth2\rest_exception('503: The service is currently unavailable');
        }
    }
}
