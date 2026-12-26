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

/**
 * Google Drive double for the whole recording sync: list answers by query kind, files by id.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_locator_fake_drive_service {
    /** @var array Query kind (folders, videos, ownvideos, captions, docs) => files listed. */
    private array $lists;

    /** @var array File id => metadata (array), or a string thrown as a Google error. */
    private array $files;

    /** @var array "fileid|mimeType" => exported body. */
    private array $exports;

    /** @var array File id => downloaded body. */
    private array $downloads;

    /** @var array Captured calls: api, params and the Moodle user ($USER) each was made as. */
    public array $calls = [];

    /** @var callable|null fn(string $api): void, run while a call is on its way: what others do meanwhile. */
    public $meanwhile = null;

    /** @var array Pages the next lists of the owner's videos answer one by one, each a list of files; more follow a page but the last. */
    public array $pages = [];

    /** @var string Message of the Google error create_permission throws, '' for none. */
    public string $shareerror = '';

    /**
     * Constructor.
     *
     * @param array $lists Query kind => list of file arrays: 'folders' (Meet Recordings folders), 'videos' (the name
     *     search), 'ownvideos' (the videos a person chooses from), 'captions' (text, VTT or SubRip transcripts), 'docs'
     *     (every Google Doc, the notes search).
     * @param array $files File id => metadata answered by filemetadata; a string is thrown as "403: ..." would be.
     * @param array $exports "fileid|mimeType" => body answered by export.
     * @param array $downloads File id => body answered by get.
     */
    public function __construct(array $lists, array $files = [], array $exports = [], array $downloads = []) {
        $this->lists = $lists;
        $this->files = $files;
        $this->exports = $exports;
        $this->downloads = $downloads;
    }

    /**
     * The API names called, in order.
     *
     * @return string[]
     */
    public function apis(): array {
        return array_column($this->calls, 'api');
    }

    /**
     * Whether anybody with the link may open a file.
     *
     * @param string $fileid Drive id.
     * @return bool
     */
    public function is_public(string $fileid): bool {
        return in_array('anyoneWithLink', $this->files[$fileid]['permissionIds'] ?? [], true);
    }

    /**
     * Fake core\oauth2\rest::call().
     *
     * @param string $api API name.
     * @param array $params Request params.
     * @param mixed $rawpost Raw body.
     * @return mixed A decoded JSON object, or an exported body.
     * @throws \core\oauth2\rest_exception "404: ..." for a file the test did not plan, or the planned error.
     */
    public function call($api, $params, $rawpost = false): mixed {
        global $USER;
        $this->calls[] = ['api' => $api, 'params' => $params, 'userid' => (int)$USER->id];
        if ($this->meanwhile !== null) {
            ($this->meanwhile)($api);
        }
        switch ($api) {
            case 'list':
                $q = (string)($params['q'] ?? '');
                if (strpos($q, 'vnd.google-apps.folder') !== false) {
                    $kind = 'folders';
                } else if (strpos($q, 'mimeType contains "video/"') !== false) {
                    if ($this->pages) {
                        $page = ['files' => array_shift($this->pages)];
                        return json_decode(json_encode($page + ($this->pages ? ['nextPageToken' => 'more'] : [])));
                    }
                    $kind = 'ownvideos';
                } else if (strpos($q, 'video/mp4') !== false) {
                    $kind = 'videos';
                } else if (strpos($q, 'text/plain') !== false) {
                    $kind = 'captions';
                } else {
                    $kind = 'docs';
                }
                $files = $this->lists[$kind] ?? [];
                if ($kind === 'folders') {
                    // A folder with a name is found by that name, and answers it only when the name is asked for.
                    $files = array_filter($files, static fn(array $folder): bool => !isset($folder['name'])
                        || str_contains($q, '"' . $folder['name'] . '"'));
                    if (!preg_match('/[(,]name\b/', (string)($params['fields'] ?? ''))) {
                        $files = array_map(static fn(array $folder): array => array_diff_key($folder, ['name' => '']), $files);
                    }
                }
                return json_decode(json_encode(['files' => array_values($files)]));
            case 'filemetadata':
                $file = $this->files[$params['fileid']] ?? null;
                if ($file === null) {
                    throw new \core\oauth2\rest_exception("404: File not found: {$params['fileid']}");
                }
                if (is_string($file)) {
                    throw new \core\oauth2\rest_exception($file);
                }
                return json_decode(json_encode($file));
            case 'export':
                $key = $params['fileid'] . '|' . $params['mimeType'];
                if (!isset($this->exports[$key])) {
                    throw new \core\oauth2\rest_exception("404: File not found: {$params['fileid']}");
                }
                return $this->exports[$key];
            case 'get':
                return $this->downloads[$params['fileid']];
            case 'create_permission':
                if ($this->shareerror !== '') {
                    throw new \core\oauth2\rest_exception($this->shareerror);
                }
                if (is_array($this->files[$params['fileid']] ?? null)) {
                    $this->files[$params['fileid']]['permissionIds'][] = 'anyoneWithLink';
                }
                return (object)['id' => 'anyoneWithLink'];
            case 'delete_permission':
                if (is_array($this->files[$params['fileid']] ?? null)) {
                    $this->files[$params['fileid']]['permissionIds'] = array_values(
                        array_diff($this->files[$params['fileid']]['permissionIds'] ?? [], [$params['permissionid']])
                    );
                }
                return null;
            default:
                throw new \core\oauth2\rest_exception("404: {$api} not planned");
        }
    }
}
