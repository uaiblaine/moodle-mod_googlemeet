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

namespace mod_googlemeet\task;

use mod_googlemeet\gemini_client;
use mod_googlemeet\gemini_transient_exception;
use mod_googlemeet\ai_service;
use mod_googlemeet\subtitle_extractor;
use core\task\adhoc_task;
use stdClass;

/**
 * Adhoc task to process video analysis in the background.
 *
 * Analysis paths (in order of preference):
 * 1. Existing transcript text (fastest - already in DB)
 * 2. Google Drive auto-generated subtitles via yt-dlp (fast - no video download)
 * 3. Video download + Gemini File API upload (slowest), only when the task's forcedownload
 *    flag is set; otherwise the analysis fails with 'ai_subtitles_unavailable'
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_video_analysis extends adhoc_task {
    /** @var int Largest video the task downloads and uploads (2 GiB, the Gemini File API limit). */
    const MAX_VIDEO_BYTES = 2147483648;

    /**
     * Get the task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('ai_process_video_task', 'googlemeet');
    }

    /**
     * Execute the task.
     */
    public function execute() {
        global $DB;

        $data = $this->get_custom_data();
        $recordingid = $data->recordingid;
        $analysisid = $data->analysisid;
        $forcedownload = !empty($data->forcedownload);

        mtrace("Processing video analysis for recording {$recordingid}...");

        // Get the recording and analysis records.
        $recording = $DB->get_record('googlemeet_recordings', ['id' => $recordingid]);
        if (!$recording) {
            mtrace("Recording {$recordingid} not found, aborting.");
            return;
        }

        $analysis = $DB->get_record('googlemeet_ai_analysis', ['id' => $analysisid]);
        if (!$analysis) {
            mtrace("Analysis {$analysisid} not found, aborting.");
            return;
        }

        if (!empty($recording->deleted)) {
            mtrace("Recording {$recordingid} is in trash, marking analysis as non-processable.");
            $aiservice = new ai_service();
            $aiservice->record_permanent_failure($analysisid, 'recording_deleted');
            return;
        }

        // Update status to processing.
        $analysis->status = 'processing';
        $analysis->timemodified = time();
        $DB->update_record('googlemeet_ai_analysis', $analysis);

        try {
            $client = new gemini_client();

            if (!$client->is_configured()) {
                throw new \moodle_exception('ai_not_configured', 'googlemeet');
            }

            // Path 1: Use existing transcript if available.
            if (!empty($recording->transcripttext)) {
                mtrace("Transcript available, using fast text-based analysis...");
                $result = $this->analyze_with_transcript($client, $recording);
            } else {
                // Path 2: Try to extract subtitles from Google Drive (no video download needed).
                mtrace("No transcript in DB. Trying subtitle extraction from Google Drive...");
                $transcript = $this->try_extract_subtitles($recording);

                if (!empty($transcript)) {
                    mtrace("Subtitles extracted (" . strlen($transcript) . " chars). Using text-based analysis...");

                    // Save transcript to recording for future use.
                    $active = ['id' => $recording->id, 'deleted' => 0];
                    $DB->set_field('googlemeet_recordings', 'transcripttext', $transcript, $active);
                    $recording->transcripttext = $transcript;

                    $result = $this->analyze_with_transcript($client, $recording);
                } else if ($forcedownload) {
                    // Path 3: Fall back to video download + Gemini File API (opt-in).
                    mtrace("Subtitle extraction failed. Forcedownload=true, falling back to video-based analysis...");
                    $result = $this->analyze_with_video($client, $recording);
                } else {
                    // Without the opt-in, fail with a stable error code so the UI can offer
                    // "Transcribe from video". This waits for a user, so clear nextretry: a row left
                    // in a transient-retry state would otherwise be re-picked by
                    // ai_service::get_due_analyses() on every run.
                    mtrace("Subtitle extraction failed and forcedownload=false. Aborting without video download.");
                    $analysis->status = 'failed';
                    $analysis->error = 'ai_subtitles_unavailable';
                    $analysis->nextretry = 0;
                    $analysis->timemodified = time();
                    $DB->update_record('googlemeet_ai_analysis', $analysis);
                    return;
                }
            }

            // Update the analysis record with results.
            $analysis->summary = $result->summary;
            $analysis->keypoints = json_encode($result->keypoints);
            $analysis->topics = json_encode($result->topics);
            $analysis->chapters = json_encode($result->chapters ?? []);
            // The analysis transcript is Gemini's (empty for a transcript-based analysis); readers fall
            // back to the recording's own transcript, which is not copied here.
            $analysis->transcript = $result->transcript;
            $analysis->language = $result->language;
            $analysis->status = 'completed';
            $analysis->error = null;
            $analysis->aimodel = $client->get_last_used_model() ?? $client->get_model();
            // Clear the retry bookkeeping now the analysis has succeeded.
            $analysis->retrycount = 0;
            $analysis->nextretry = 0;
            $analysis->timemodified = time();
            // New AI text waits for a teacher review before students see it.
            foreach (\mod_googlemeet\local\ai_review::unreviewed_fields() as $key => $value) {
                $analysis->$key = $value;
            }
            $DB->update_record('googlemeet_ai_analysis', $analysis);

            mtrace("Analysis saved successfully.");
        } catch (gemini_transient_exception $e) {
            // Transient error (rate limit / overload): schedule a bounded retry with back-off. The
            // scheduled process_ai_analysis task re-picks the row once nextretry elapses, up to
            // ai_service::MAX_TRANSIENT_RETRIES.
            mtrace("Transient error: " . $e->getMessage() . " (scheduling retry if attempts remain).");
            $aiservice = new ai_service();
            $aiservice->record_transient_failure($analysisid, (int) ($analysis->retrycount ?? 0), $e->getMessage());
        } catch (\mod_googlemeet\gemini_safety_exception $e) {
            // Content blocked by Gemini's safety filters. Retrying the same content gives the same
            // result, so no automatic retry, but the stored error explains it to the teacher.
            mtrace("Blocked by Gemini safety filters: " . ($e->debuginfo ?? ''));
            $aiservice = new ai_service();
            $aiservice->record_permanent_failure($analysisid, $e->get_user_message());
        } catch (\Throwable $e) {
            mtrace("Error: " . $e->getMessage());

            // Permanent error, PHP errors included (they would leave the row 'processing' until the stuck
            // check): mark failed and do not retry automatically.
            $aiservice = new ai_service();
            $aiservice->record_permanent_failure($analysisid, $e->getMessage());
        }
    }

    /**
     * Analyze using the transcript text (fast path).
     *
     * @param gemini_client $client The Gemini client
     * @param stdClass $recording The recording record
     * @return stdClass The analysis result
     */
    private function analyze_with_transcript(gemini_client $client, stdClass $recording): stdClass {
        return $client->analyze_transcript(
            $recording->transcripttext,
            $recording->name,
            $recording->duration
        );
    }

    /**
     * Try to extract subtitles from Google Drive using yt-dlp.
     *
     * @param stdClass $recording The recording record
     * @return string|null The parsed transcript or null on failure
     */
    private function try_extract_subtitles(stdClass $recording): ?string {
        $extractor = new subtitle_extractor(get_config('googlemeet', 'subtitlelanguage') ?: 'es');
        return $extractor->extract($recording->webviewlink);
    }

    /**
     * Analyze by downloading and uploading the video (slow path).
     *
     * @param gemini_client $client The Gemini client
     * @param stdClass $recording The recording record
     * @return stdClass The analysis result
     */
    private function analyze_with_video(gemini_client $client, stdClass $recording): stdClass {
        // Extract file ID from Google Drive URL.
        $fileid = self::extract_drive_file_id((string) $recording->webviewlink);
        if (!$fileid) {
            throw new \moodle_exception('ai_error', 'googlemeet', '', 'Could not extract file ID from Drive URL');
        }

        mtrace("Extracted Drive file ID: {$fileid}");

        $tempfile = null;
        $filedata = null;

        try {
            // Download the video from Google Drive.
            $tempfile = $this->download_from_drive($fileid, $recording->name);
            mtrace("Downloaded video to: {$tempfile}");

            // Determine MIME type.
            $mimetype = $this->get_video_mimetype($tempfile, $recording->name);
            mtrace("Video MIME type: {$mimetype}");

            // Upload to Gemini File API.
            mtrace("Uploading to Gemini File API...");
            $filedata = $client->upload_video_file($tempfile, $mimetype, $recording->name);
            mtrace("Uploaded successfully. File name: {$filedata->name}");

            // Wait for file to be processed.
            mtrace("Waiting for file processing...");
            $processedfile = $client->wait_for_file_processing($filedata->name, 900); // 15 minutes max.
            mtrace("File is ready for analysis.");

            // Generate the analysis.
            mtrace("Generating analysis...");
            $result = $client->analyze_video_with_file(
                $processedfile->uri,
                $mimetype,
                $recording->name,
                $recording->duration
            );
            mtrace("Analysis completed.");

            return $result;
        } finally {
            // Delete the uploaded Gemini file regardless of whether analysis succeeded — it is
            // retained server-side and must not leak if wait_for_file_processing() or
            // analyze_video_with_file() threw. $filedata is only set once the upload succeeded.
            if ($filedata && !empty($filedata->name)) {
                try {
                    $client->delete_file($filedata->name);
                    mtrace("Cleaned up Gemini file.");
                } catch (\Throwable $e) {
                    mtrace("Warning: could not delete Gemini file {$filedata->name}: " . $e->getMessage());
                }
            }

            // Clean up: delete the temp file.
            if ($tempfile && file_exists($tempfile)) {
                unlink($tempfile);
                mtrace("Cleaned up temp file.");
            }
        }
    }

    /**
     * Extract the file ID from a Google Drive URL.
     *
     * Only drive.google.com links count: /file/d/<id>[/...] (the Drive API webViewLink), and
     * /open?id=<id> or /uc?id=<id>. A matching path or id parameter on any other host, or another
     * parameter that merely ends in "id=", yields nothing.
     *
     * @param string $url The Google Drive URL
     * @return string|null The file ID or null if not found
     */
    public static function extract_drive_file_id(string $url): ?string {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }
        if (strtolower($parts['host'] ?? '') !== 'drive.google.com' || isset($parts['user']) || isset($parts['port'])) {
            return null;
        }

        $path = $parts['path'] ?? '';
        // Multi-account links carry a /u/<n> prefix before the file path.
        if (preg_match('~^(?:/u/\d+)?/file/d/([A-Za-z0-9_-]+)(?:/|$)~', $path, $matches)) {
            return $matches[1];
        }
        if ($path === '/open' || $path === '/uc') {
            parse_str($parts['query'] ?? '', $query);
            $id = $query['id'] ?? null;
            if (is_string($id) && preg_match('~^[A-Za-z0-9_-]+$~', $id)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Find the confirm token in Drive's virus-scan interstitial page.
     *
     * @param string $html The page Drive served instead of the file.
     * @return string|null The raw (not URL-encoded) token, or null when the page has none.
     */
    public static function extract_confirm_token(string $html): ?string {
        if (preg_match('/confirm=([^&"\'\s<>]+)/', $html, $matches)) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Build the direct-download URL of a Drive file.
     *
     * The token comes from a remote page, so it is URL-encoded like the id.
     *
     * @param string $fileid The Google Drive file ID.
     * @param string|null $confirm The interstitial's confirm token, if any.
     * @return string
     */
    public static function build_drive_download_url(string $fileid, ?string $confirm): string {
        $url = 'https://drive.google.com/uc?export=download';
        if ($confirm !== null) {
            $url .= '&confirm=' . rawurlencode($confirm);
        }
        return $url . '&id=' . rawurlencode($fileid);
    }

    /**
     * The \curl options of a Drive download: timeouts, redirects and the byte cap.
     *
     * A huge response is cut early instead of filling the disk before the size check after the
     * download. CURLOPT_MAXFILESIZE_LARGE refuses a body whose announced length is above
     * {@see self::MAX_VIDEO_BYTES}; libcurl before 8.4.0 does not apply it to a body of unknown length
     * (chunked), so the progress callback aborts the transfer once it passes the cap.
     *
     * @param int $timeout Total timeout in seconds.
     * @param int $maxredirs Most redirects to follow.
     * @return array
     */
    public static function download_curl_options(int $timeout, int $maxredirs): array {
        return [
            'CURLOPT_CONNECTTIMEOUT' => 60,
            'CURLOPT_TIMEOUT' => $timeout,
            'CURLOPT_FOLLOWLOCATION' => true,
            'CURLOPT_MAXREDIRS' => $maxredirs,
            'CURLOPT_MAXFILESIZE_LARGE' => self::MAX_VIDEO_BYTES,
            'CURLOPT_NOPROGRESS' => false,
            'CURLOPT_PROGRESSFUNCTION' => [self::class, 'download_progress'],
        ];
    }

    /**
     * cURL progress callback of a Drive download: abort once the body passes the byte cap.
     *
     * @param mixed $handle The cURL handle (unused).
     * @param int|float $downloadtotal Bytes expected, 0 when unknown (unused).
     * @param int|float $downloaded Bytes received so far.
     * @param int|float $uploadtotal Bytes to send (unused).
     * @param int|float $uploaded Bytes sent (unused).
     * @return int Non-zero aborts the transfer with CURLE_ABORTED_BY_CALLBACK.
     */
    public static function download_progress($handle, $downloadtotal, $downloaded, $uploadtotal, $uploaded): int {
        return $downloaded > self::MAX_VIDEO_BYTES ? 1 : 0;
    }

    /**
     * Download a file from Google Drive.
     *
     * @param string $fileid The Google Drive file ID
     * @param string $filename The original filename
     * @return string Path to the downloaded temp file
     * @throws \moodle_exception If download fails
     */
    private function download_from_drive(string $fileid, string $filename): string {
        global $CFG;

        // The make_temp_directory() API applies the site's directory permissions; the recording must not sit in a
        // world-writable folder.
        $tempdir = make_temp_directory('googlemeet_ai');

        // Remove leftovers of earlier runs (older than 1 hour) that never reached their cleanup.
        $this->cleanup_old_temp_files($tempdir, 3600);

        // Generate temp filename.
        $ext = pathinfo($filename, PATHINFO_EXTENSION) ?: 'mp4';
        $tempfile = $tempdir . '/' . uniqid('video_') . '.' . $ext;

        // Try to download using the direct download URL.
        // This works for files that are shared publicly or with "anyone with the link".
        $downloadurl = self::build_drive_download_url($fileid, null);

        mtrace("Attempting download from: {$downloadurl}");

        // First, try to get file size with a HEAD request.
        $curl = new \curl();
        $curl->setopt([
            'CURLOPT_NOBODY' => true,
            'CURLOPT_FOLLOWLOCATION' => true,
            'CURLOPT_MAXREDIRS' => 5,
            'CURLOPT_TIMEOUT' => 30,
        ]);
        $curl->head($downloadurl);
        $info = $curl->get_info();
        $expectedsize = isset($info['download_content_length']) ? (int)$info['download_content_length'] : 0;

        // Check disk space if we know the file size.
        if ($expectedsize > 0) {
            mtrace("Expected file size: {$expectedsize} bytes");

            // Need file size + 10% buffer.
            $requiredspace = (int)($expectedsize * 1.1);
            $freespace = disk_free_space($tempdir);

            if ($freespace !== false && $freespace < $requiredspace) {
                $freemb = round($freespace / 1048576);
                $needmb = round($requiredspace / 1048576);
                throw new \moodle_exception(
                    'ai_error',
                    'googlemeet',
                    '',
                    "Insufficient disk space. Need {$needmb}MB but only {$freemb}MB available."
                );
            }
        } else {
            // Unknown file size - check for minimum 500MB free as safety.
            $freespace = disk_free_space($tempdir);
            if ($freespace !== false && $freespace < 500 * 1024 * 1024) {
                throw new \moodle_exception(
                    'ai_error',
                    'googlemeet',
                    '',
                    'Insufficient disk space. Need at least 500MB free for video download.'
                );
            }
        }

        // Google Drive serves files above its virus-scan limit behind a confirmation interstitial
        // (an HTML page) instead of the file. Probe the URL once: if the response is that page,
        // take its confirm token into the download URL. A direct (small-file) response is
        // discarded; the real download is the streaming pass below. The probe asks for the first
        // MiB only, so a file Drive serves directly is never buffered whole in memory.
        $probe = new \curl();
        $probehtml = $probe->get(
            $downloadurl,
            [],
            self::download_curl_options(120, 5) + ['CURLOPT_RANGE' => '0-1048575']
        );
        $confirm = is_string($probehtml) ? self::extract_confirm_token($probehtml) : null;
        if ($confirm !== null) {
            $downloadurl = self::build_drive_download_url($fileid, $confirm);
            mtrace("Large file detected, using confirm token...");
        }

        // Stream straight to disk via CURLOPT_FILE. analyze_with_video() only learns the path
        // when this method returns, so the checks below unlink a rejected file themselves.
        $fp = fopen($tempfile, 'w');
        if (!$fp) {
            throw new \moodle_exception('ai_error', 'googlemeet', '', 'Cannot create temp file');
        }

        $curl2 = new \curl();
        $curl2->setopt(self::download_curl_options(1800, 10) + ['CURLOPT_FILE' => $fp]);

        try {
            $curl2->get($downloadurl);
        } finally {
            // Guarantee the handle is closed even if get() throws.
            if (is_resource($fp)) {
                fclose($fp);
            }
        }

        // A transfer cut by the byte cap (or by a timeout) leaves a truncated file: never upload it.
        $errno = $curl2->get_errno();
        if ($errno) {
            if (file_exists($tempfile)) {
                unlink($tempfile);
            }
            if ($errno === CURLE_FILESIZE_EXCEEDED || $errno === CURLE_ABORTED_BY_CALLBACK) {
                throw new \moodle_exception('ai_error', 'googlemeet', '', 'Video file exceeds 2GB limit');
            }
            throw new \moodle_exception('ai_error', 'googlemeet', '', 'Download failed: ' . $curl2->error);
        }

        $info = $curl2->get_info();
        $contenttype = isset($info['content_type']) ? strtolower((string)$info['content_type']) : '';

        if (!file_exists($tempfile)) {
            throw new \moodle_exception('ai_error', 'googlemeet', '', 'Download failed: no file was written');
        }

        $filesize = filesize($tempfile);

        // When the recording is not shared publicly (admin setting googlemeet/makerecordingspublic
        // off), Drive answers HTTP 200 with an HTML page instead of the video. Sniff the first bytes
        // and fail with 'ai_video_not_public' rather than upload that page to Gemini.
        $head = '';
        $sniff = fopen($tempfile, 'rb');
        if ($sniff) {
            try {
                $head = (string)fread($sniff, 1024);
            } finally {
                if (is_resource($sniff)) {
                    fclose($sniff);
                }
            }
        }
        $lowerhead = strtolower(ltrim($head));
        $lookslikehtml = (strpos($contenttype, 'text/html') !== false)
            || (strpos($lowerhead, '<!doctype html') === 0)
            || (strpos($lowerhead, '<html') === 0)
            || (strpos($lowerhead, '<html') !== false && strpos($lowerhead, '<body') !== false);

        if ($lookslikehtml || $filesize < 1000) {
            unlink($tempfile);
            if ($lookslikehtml) {
                // Most likely the recording is not public.
                throw new \moodle_exception('ai_video_not_public', 'googlemeet');
            }
            throw new \moodle_exception('ai_error', 'googlemeet', '', 'Download failed or file too small');
        }

        mtrace("Downloaded {$filesize} bytes (content-type: " . ($contenttype ?: 'unknown') . ")");

        // Check file size limit (2GB for Gemini).
        if ($filesize > self::MAX_VIDEO_BYTES) {
            unlink($tempfile);
            throw new \moodle_exception('ai_error', 'googlemeet', '', 'Video file exceeds 2GB limit');
        }

        return $tempfile;
    }

    /**
     * Determine the MIME type of a video file.
     *
     * @param string $filepath Path to the file
     * @param string $filename Original filename
     * @return string The MIME type
     */
    private function get_video_mimetype(string $filepath, string $filename): string {
        // Try to detect from file content.
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimetype = finfo_file($finfo, $filepath);
        finfo_close($finfo);

        if ($mimetype && strpos($mimetype, 'video/') === 0) {
            return $mimetype;
        }

        // Fall back to extension-based detection.
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mimetypes = [
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'avi' => 'video/x-msvideo',
            'mkv' => 'video/x-matroska',
            'wmv' => 'video/x-ms-wmv',
            'flv' => 'video/x-flv',
            'm4v' => 'video/x-m4v',
        ];

        return $mimetypes[$ext] ?? 'video/mp4';
    }

    /**
     * Clean up old temporary files from the temp directory.
     *
     * @param string $tempdir The temporary directory path
     * @param int $maxage Maximum age in seconds (files older than this will be deleted)
     */
    private function cleanup_old_temp_files(string $tempdir, int $maxage): void {
        if (!is_dir($tempdir)) {
            return;
        }

        $now = time();
        $files = scandir($tempdir);

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $filepath = $tempdir . '/' . $file;

            // Only delete files, not directories.
            if (!is_file($filepath)) {
                continue;
            }

            // Check if file is older than maxage.
            $filemtime = filemtime($filepath);
            if ($filemtime !== false && ($now - $filemtime) > $maxage) {
                if (unlink($filepath)) {
                    mtrace("Cleaned up old temp file: {$file}");
                }
            }
        }
    }
}
