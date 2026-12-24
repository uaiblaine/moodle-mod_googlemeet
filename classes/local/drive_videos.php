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

use mod_googlemeet\client;
use mod_googlemeet\helper;
use mod_googlemeet\local\attendance\meet_api_source;
use stdClass;

/**
 * The videos of the linked Google account, as a person looks for one of them by hand.
 *
 * The sync searches by the names of the activity ({@see client::list_drive_recordings()}); here a person
 * chooses. {@see client::own_videos()} is the only way in: it checks whose account is linked.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class drive_videos {
    /** @var int Videos one search returns. */
    public const LIMIT = 25;

    /** @var int Pages one search reads: Drive may answer one with nothing in it and more to come. */
    private const MAX_PAGES = 5;

    /** @var string Drive fields that say what a file is, whose, and what a recording row keeps. */
    private const FIELDS = 'id,name,mimeType,createdTime,videoMediaMetadata(durationMillis),webViewLink,trashed,owners(me)';

    /** @var object Drive REST service of the linked account. */
    private $service;

    /**
     * Constructor.
     *
     * @param object $service {@see \mod_googlemeet\rest}, or a test double answering call().
     */
    public function __construct($service) {
        $this->service = $service;
    }

    /**
     * The newest videos the account owns, by name or by the time they were saved.
     *
     * @param string $name Part of the name, '' for any.
     * @param int $from Saved from this time on, 0 for any.
     * @param int $to Saved up to this time, 0 for any.
     * @return array 'files' (Drive files, newest first, at most LIMIT) and 'more' (whether there may be others).
     */
    public function search(string $name, int $from = 0, int $to = 0): array {
        $conditions = ['trashed = false', 'mimeType contains "video/"', '"me" in owners'];
        if ($name !== '') {
            $conditions[] = 'name contains "' . client::drive_quote($name) . '"';
        }
        if ($from > 0) {
            $conditions[] = 'createdTime >= "' . gmdate('Y-m-d\TH:i:s\Z', $from) . '"';
        }
        if ($to > 0) {
            $conditions[] = 'createdTime <= "' . gmdate('Y-m-d\TH:i:s\Z', $to) . '"';
        }
        $params = [
            'q' => implode(' and ', $conditions),
            'orderBy' => 'createdTime desc',
            'pageSize' => self::LIMIT,
            'fields' => 'nextPageToken, files(' . self::FIELDS . ')',
        ];
        $files = [];
        $next = '';
        for ($page = 0; $page < self::MAX_PAGES && count($files) < self::LIMIT; $page++) {
            $response = helper::request($this->service, 'list', $params);
            array_push($files, ...array_values((array)($response->files ?? [])));
            $next = (string)($response->nextPageToken ?? '');
            if ($next === '') {
                break;
            }
            $params['pageToken'] = $next;
        }
        return ['files' => array_slice($files, 0, self::LIMIT), 'more' => $next !== '' || count($files) > self::LIMIT];
    }

    /**
     * One file of Drive.
     *
     * @param string $driveid Drive id, already checked to be one ({@see self::is_id()}).
     * @return stdClass|null Null when Drive does not show it to the account.
     */
    public function read(string $driveid): ?stdClass {
        try {
            $file = helper::request($this->service, 'filemetadata', ['fileid' => $driveid, 'fields' => self::FIELDS]);
        } catch (\Throwable $e) {
            if (preg_match('/^\s*40[34]\b/', $e->getMessage()) && !helper::is_infrastructure_error($e)) {
                return null;
            }
            throw $e;
        }
        if (!is_object($file)) {
            return null;
        }
        $file->id = $driveid;
        return $file;
    }

    /**
     * Whether a text can be a Drive file id: it becomes part of an address, so nothing else is asked for.
     *
     * @param string $driveid Text.
     * @return bool
     */
    public static function is_id(string $driveid): bool {
        return preg_match('/^[\w-]{1,255}$/D', $driveid) === 1;
    }

    /**
     * Why a file cannot be a recording.
     *
     * @param stdClass|null $file File as {@see self::search()} or {@see self::read()} returned it.
     * @return string Lang string id, '' when it can.
     */
    public static function problem(?stdClass $file): string {
        if ($file === null || !empty($file->trashed)) {
            return 'linkrecording_notfound';
        }
        if (!client::owned_by_linked_account($file)) {
            return 'linkrecording_notowner';
        }
        if (!str_starts_with((string)($file->mimeType ?? ''), 'video/')) {
            return 'linkrecording_notvideo';
        }
        // Drive tells the duration once it has processed the video; before that it cannot be played.
        return isset($file->videoMediaMetadata->durationMillis) ? '' : 'linkrecording_notready';
    }

    /**
     * A Drive file with the fields {@see recordings::row_from_file()} reads.
     *
     * @param stdClass $file Drive file without a {@see self::problem()}.
     * @return stdClass
     */
    public static function as_recording(stdClass $file): stdClass {
        return (object)[
            'recordingId' => (string)$file->id,
            'name' => (string)($file->name ?? ''),
            'createdTime' => meet_api_source::parse_time((string)($file->createdTime ?? '')),
            'duration' => client::formatseconds((int)$file->videoMediaMetadata->durationMillis),
            'webViewLink' => (string)($file->webViewLink ?? ''),
        ];
    }
}
