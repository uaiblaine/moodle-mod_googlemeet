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

/**
 * Google Drive addresses of a recording: its page, its preview player and the preview that starts at
 * a given second.
 *
 * A stored link is never printed as it is: a restored backup can carry any text in it. Every address
 * the pages, the scripts and the app receive comes from {@see self::drive_url()} or one built on it.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_media {
    /**
     * The Google Drive page of a stored link, rebuilt from the file id alone.
     *
     * @param string|null $webviewlink Stored link.
     * @return string https://drive.google.com/file/d/<id>/view, or '' when the link names no Drive file.
     */
    public static function drive_url(?string $webviewlink): string {
        $fileid = \mod_googlemeet\task\process_video_analysis::extract_drive_file_id((string)$webviewlink);
        return $fileid === null ? '' : 'https://drive.google.com/file/d/' . $fileid . '/view';
    }

    /**
     * Whether a stored link names a Google Drive file, which the preview player can embed.
     *
     * @param string $webviewlink Stored link.
     * @return bool
     */
    public static function recording_can_embed(string $webviewlink): bool {
        return self::drive_url($webviewlink) !== '';
    }

    /**
     * The embeddable preview address of a stored link.
     *
     * @param string $webviewlink Stored link.
     * @return string '' when the link names no Drive file.
     */
    public static function get_recording_embed_url(string $webviewlink): string {
        $url = self::drive_url($webviewlink);
        return $url === '' ? '' : substr($url, 0, -strlen('view')) . 'preview';
    }

    /**
     * Build the Drive preview URL that starts playback at a given second.
     *
     * Google Drive's /preview player honours a `t` query parameter (seconds), so seeking is done by
     * reloading the iframe with `?t=<seconds>`. Returns the plain embed URL when no offset is needed.
     *
     * @param string $webviewlink Stored link.
     * @param int $seconds Start offset in seconds (negative values are clamped to 0).
     * @return string '' when the link names no Drive file.
     */
    public static function get_recording_seek_url(string $webviewlink, int $seconds): string {
        $url = self::get_recording_embed_url($webviewlink);
        return ($url !== '' && $seconds > 0) ? $url . '?t=' . $seconds : $url;
    }
}
