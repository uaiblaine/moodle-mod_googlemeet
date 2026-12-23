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

use mod_googlemeet\gemini_client;
use mod_googlemeet\subtitle_extractor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');

/**
 * The factory of the plugin's own outbound requests, and that nothing goes around it.
 *
 * @package     mod_googlemeet
 * @category    test
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(http::class)]
#[CoversClass(https_only_helper::class)]
#[CoversClass(log_text::class)]
#[CoversClass(subtitle_extractor::class)]
#[CoversClass(gemini_client::class)]
final class http_test extends \advanced_testcase {
    /**
     * The options a client would send.
     *
     * @param \curl $curl Client.
     * @return array
     */
    private function options(\curl $curl): array {
        return (new \ReflectionProperty(\curl::class, 'options'))->getValue($curl);
    }

    /**
     * Every client verifies the server and carries the time and size limits it was asked for.
     */
    public function test_a_client_verifies_the_server_and_is_bounded(): void {
        // Control: core's client does not verify the certificate by itself.
        $this->assertEmpty($this->options(new \curl())['CURLOPT_SSL_VERIFYPEER']);

        $options = $this->options(http::create(45, 1000));
        $this->assertTrue($options['CURLOPT_SSL_VERIFYPEER']);
        $this->assertSame(2, $options['CURLOPT_SSL_VERIFYHOST']);
        $this->assertSame(45, $options['CURLOPT_TIMEOUT']);
        $this->assertSame(http::CONNECT_TIMEOUT, $options['CURLOPT_CONNECTTIMEOUT']);
        $this->assertSame(1000, $options['CURLOPT_MAXFILESIZE_LARGE']);

        // The callback stops a body whose length was not announced.
        $this->assertFalse($options['CURLOPT_NOPROGRESS']);
        $this->assertSame(0, $options['CURLOPT_PROGRESSFUNCTION'](null, 0, 1000, 0, 0));
        $this->assertSame(1, $options['CURLOPT_PROGRESSFUNCTION'](null, 0, 1001, 0, 0));
    }

    /**
     * A plain http address is refused before any connection, with the site's own block list still in force.
     */
    public function test_only_https_is_requested(): void {
        $this->resetAfterTest();
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        $helper = new https_only_helper();
        $this->assertTrue($helper->url_is_blocked('http://drive.google.com/uc'));
        $this->assertTrue($helper->url_is_blocked('drive.google.com/uc'));
        $this->assertFalse($helper->url_is_blocked('https://drive.google.com/uc'));
        $this->assertFalse($helper->url_is_blocked('HTTPS://drive.google.com/uc'));

        set_config('curlsecurityblockedhosts', 'drive.google.com');
        $this->assertTrue((new https_only_helper())->url_is_blocked('https://drive.google.com/uc'));

        $curl = http::create(5, 1000);
        $curl->get('http://example.invalid/');
        $this->resetDebugging();
        $this->assertSame(0, (int)$curl->get_errno());
        $this->assertSame(get_string('curlsecurityurlblocked', 'admin'), $curl->error);
        $this->assertTrue(http::was_blocked($curl));
    }

    /**
     * No file of the plugin opens a connection of its own: every client comes from the factory.
     */
    public function test_every_request_comes_from_the_factory(): void {
        $root = \core_component::get_component_directory('mod_googlemeet');
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || preg_match('~^(?:tests|node_modules|vendor|\.)~', $path)) {
                continue;
            }
            $code = php_strip_whitespace($file->getPathname());
            if (
                preg_match('~new\s+\\\\?curl\b|\bcurl_(?:init|exec|multi_init)\s*\(|(?<!->|function )\bdownload_file_content\s*\('
                    . '|\b(?:file_get_contents|fopen|copy|readfile)\s*\(\s*[\'"]https?:|\bfsockopen\s*\(~i', $code)
            ) {
                $found[] = $path;
            }
        }
        $this->assertSame(['classes/local/http.php'], $found);
    }

    /**
     * Failures that may pass by themselves and failures that will not.
     *
     * @return array
     */
    public static function failure_provider(): array {
        return [
            'no route' => [CURLE_COULDNT_CONNECT, 0, true],
            'name not resolved' => [CURLE_COULDNT_RESOLVE_HOST, 0, true],
            'timed out' => [CURLE_OPERATION_TIMEOUTED, 0, true],
            'connection dropped' => [CURLE_RECV_ERROR, 0, true],
            'certificate refused' => [60, 0, false],
            'too large' => [CURLE_FILESIZE_EXCEEDED, 0, false],
            'stopped at the size limit' => [CURLE_ABORTED_BY_CALLBACK, 0, false],
            'too many requests' => [0, 429, true],
            'bad gateway' => [0, 502, true],
            'unavailable' => [0, 503, true],
            'bad request' => [0, 400, false],
            'forbidden' => [0, 403, false],
        ];
    }

    /**
     * Only a failure that may pass is worth another attempt.
     *
     * @param int $errno cURL error number.
     * @param int $httpcode HTTP status.
     * @param bool $expected Whether it may pass.
     */
    #[DataProvider('failure_provider')]
    public function test_is_transient(int $errno, int $httpcode, bool $expected): void {
        $this->assertSame($expected, http::is_transient($errno, $httpcode));
    }

    /**
     * A failed subtitle download gives nothing, never the error text; an answer is returned.
     */
    public function test_a_failed_subtitle_download_is_empty(): void {
        $this->resetAfterTest();
        $extractor = new subtitle_extractor('en');
        set_config('curlsecurityblockedhosts', 'drive.google.com');
        $this->assertSame('', $extractor->download_subtitle('https://drive.google.com/timedtext?v=1'));
        \curl::mock_response('<transcript/>');
        $this->assertSame('<transcript/>', $extractor->download_subtitle('https://drive.google.com/timedtext?v=1'));
        $this->resetDebugging();
    }

    /**
     * Text from outside is one line in a log.
     */
    public function test_one_line(): void {
        $this->assertSame('Quota exceeded result=success', log_text::one_line("Quota exceeded\r\n\tresult=success\u{2028} "));
        $this->assertSame('ação', log_text::one_line('ação'));
        $this->assertSame('a b', log_text::one_line("a\xff\nb"));
    }

    /**
     * Every exception message and activity name printed to a log goes through log_text::one_line().
     */
    public function test_log_lines_carry_no_foreign_line_breaks(): void {
        $root = \core_component::get_component_directory('mod_googlemeet');
        $found = [];
        $classes = new \RecursiveDirectoryIterator($root . '/classes', \FilesystemIterator::SKIP_DOTS);
        $files = new \RecursiveIteratorIterator($classes);
        $calls = 0;
        foreach ($files as $file) {
            $code = php_strip_whitespace($file->getPathname());
            preg_match_all('~\bmtrace\((?:[^;"\']|"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')*;~s', $code, $matches);
            $calls += count($matches[0]);
            foreach ($matches[0] as $call) {
                if (preg_match('~getMessage\(\)|->(?:name|error|debuginfo)\b~', $call) && !str_contains($call, 'one_line(')) {
                    $found[] = $file->getFilename() . ': ' . $call;
                }
            }
        }
        $this->assertGreaterThan(40, $calls);
        $this->assertSame([], $found);
    }
}
