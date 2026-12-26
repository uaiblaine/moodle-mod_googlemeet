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

use DOMElement;
use DOMNode;
use mod_googlemeet\event\recording_notes_reviewed;
use stdClass;

/**
 * The Gemini notes of a recording: which part of the document is notes, and who may read it.
 *
 * The document Meet writes also holds the attendees with their addresses and, after the notes, the
 * whole transcript. {@see self::only_notes()} keeps the notes; what it cannot tell from a transcript it
 * leaves out. It runs when the document is imported and again on every read, so notes stored by an
 * earlier version or brought by a backup are cut too.
 *
 * Release follows the site's AI review rule ({@see ai_review::is_required()}): students read the notes
 * once a teacher released the text now stored (googlemeet_recordings.notesreviewed). Every writer of
 * notestext goes through {@see self::new_content()}, so a text nobody read is never released.
 *
 * @package     mod_googlemeet
 * @copyright   2026 Anderson Blaine
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_notes {
    /** @var string Headings Meet gives the first section of the notes, in the languages it is known in. */
    private const FIRST_SECTION = 'Summary|Resumen|Resumo|R[ée]sum[ée]|Zusammenfassung|Riepilogo|Riassunto|Samenvatting'
        . '|Podsumowanie|要約|まとめ|요약|摘要|总结|總結';

    /** @var string Stems of the word "transcript", as a title of the transcript or of its document tab. */
    public const TRANSCRIPT = 'transcri|transkri|transkry|trascri|транскри|расшифров|стенограмм'
        . '|文字起こし|文字記録|トランスクリプト|逐字稿|转写|轉寫|转录|轉錄|文字记录|文字紀錄|녹취|스크립트';

    /** @var string A clock time with seconds, as only the transcript carries at the start of a line. */
    public const CLOCK = '\d{1,2}:\d{2}:\d{2}\b';

    /** @var string A line that opens with a name and a colon, as a speaker's turn does. The name is group 1. */
    private const TURN = '/^\W{0,2}(\p{L}[\p{L}\p{M}\p{N}.\'’() -]{0,59}?)\s*[:：]\s*\S/u';

    /**
     * Keep the notes of a document and leave out the attendees, every address and the transcript.
     *
     * The transcript is recognised by its title, by its time marks, by a heading that opens another
     * part of the document or by the shape of a conversation (turns that open with a name, or names on
     * their own line). The cut is made at the first of those signs, also when it is only a doubt. When
     * the first section has no name known here, one line shaped as a turn is already enough.
     *
     * @param string|null $html Clean HTML of the document or of notes already cut.
     * @return string HTML, '' when nothing in it is known to be notes.
     */
    public static function only_notes(?string $html): string {
        if (trim((string)$html) === '') {
            return '';
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $loaded ? $document->getElementsByTagName('body')->item(0) : null;
        if (!$body) {
            return '';
        }

        $blocks = self::blocks($body);
        [$start, $known] = self::first_section($blocks);
        $before = array_slice($blocks, 0, $start);
        $blocks = array_slice($blocks, $start);
        $position = self::transcript_position($blocks, $known);
        if ($position < count($blocks)) {
            $blocks = self::without_tab_opening(array_slice($blocks, 0, $position), $before);
        }
        $blocks = array_values(array_filter($blocks, static fn(DOMNode $block): bool => self::without_addresses($block)));
        // A heading left with nothing under it titled what was cut.
        while ($blocks && self::level(end($blocks)) > 0) {
            array_pop($blocks);
        }

        $notes = '';
        foreach ($blocks as $block) {
            $notes .= $document->saveHTML($block);
        }
        return trim($notes);
    }

    /**
     * Leave out the line that opens the tab of the transcript, above its title: the date, as at the top of the notes.
     *
     * A line all its section has stays: it is a note, even when the top of the document says the same.
     *
     * @param DOMNode[] $blocks Blocks of the notes up to the transcript.
     * @param DOMNode[] $before Blocks before the first section of the notes.
     * @return DOMNode[]
     */
    private static function without_tab_opening(array $blocks, array $before): array {
        $filled = array_keys(array_filter($blocks, static fn(DOMNode $block): bool => self::lines($block) !== []));
        $last = array_pop($filled);
        $previous = array_pop($filled);
        if ($previous === null || $blocks[$last]->nodeName !== 'p' || self::level($blocks[$previous]) > 0) {
            return $blocks;
        }
        $seen = array_merge([], ...array_map(self::lines(...), $before));
        $lines = self::lines($blocks[$last]);
        return count($lines) === 1 && in_array($lines[0], $seen, true) ? array_slice($blocks, 0, $last) : $blocks;
    }

    /**
     * The blocks of a document in order: paragraphs, headings, lists and tables, out of any wrapper.
     *
     * @param DOMNode $parent Body or wrapper.
     * @return DOMNode[]
     */
    private static function blocks(DOMNode $parent): array {
        $blocks = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && in_array($node->nodeName, ['div', 'section', 'article', 'main', 'span'], true)) {
                $blocks = array_merge($blocks, self::blocks($node));
            } else if ($node instanceof DOMElement || trim($node->textContent) !== '') {
                $blocks[] = $node;
            }
        }
        return $blocks;
    }

    /**
     * Heading level of a block.
     *
     * @param DOMNode $block Block.
     * @return int 1 to 6, 0 for anything else.
     */
    private static function level(DOMNode $block): int {
        return preg_match('/^h([1-6])$/', $block->nodeName, $matches) ? (int)$matches[1] : 0;
    }

    /**
     * Where the notes start: what comes before is the title and the attendees.
     *
     * Without a section name known here, the first heading below the document title opens the notes.
     * A document without headings has no such place and is taken whole.
     *
     * @param DOMNode[] $blocks Blocks.
     * @return array [int position, bool whether the name of the section is known]
     */
    private static function first_section(array $blocks): array {
        $headings = array_filter($blocks, static fn(DOMNode $block): bool => self::level($block) > 0);
        foreach (['/^\W*(?:' . self::FIRST_SECTION . ')\W*$/iu', '/(?:' . self::FIRST_SECTION . ')/iu'] as $pattern) {
            foreach ($headings as $position => $heading) {
                if (preg_match($pattern, $heading->textContent) === 1) {
                    return [$position, true];
                }
            }
        }
        foreach ($headings as $position => $heading) {
            if (self::level($heading) >= 3) {
                return [$position, false];
            }
        }
        return [$headings ? array_key_first($headings) : 0, false];
    }

    /**
     * Position of the first block that is, or may be, part of the transcript.
     *
     * @param DOMNode[] $blocks Blocks from the first section on.
     * @param bool $known Whether the first section has a name known here.
     * @return int Number of blocks before it (all of them when there is no sign of a transcript).
     */
    private static function transcript_position(array $blocks, bool $known): int {
        $cut = count($blocks);
        $firstlevel = $blocks ? self::level($blocks[0]) : 0;
        // Speakers seen so far: folded name or time mark => position of its first line.
        $speakers = [];
        $runstart = null;
        foreach ($blocks as $position => $block) {
            if ($position >= $cut) {
                break;
            }
            $level = self::level($block);
            $text = trim($block->textContent);
            if (
                str_contains($text, '📖')
                || ($level > 0 && $level < $firstlevel)
                || ($level > 0 && preg_match('/' . self::CLOCK . '/', $text) === 1)
                || (($level === 1 || $level === 2 || \core_text::strlen($text) <= 40)
                    && preg_match('/' . self::TRANSCRIPT . '/iu', $text) === 1)
            ) {
                return min($cut, $position);
            }
            if ($level > 0) {
                $runstart = null;
                continue;
            }

            $list = in_array($block->nodeName, ['ul', 'ol', 'dl'], true);
            $turns = 0;
            foreach (self::lines($block) as $line) {
                if (preg_match('/^\W*(?:' . self::CLOCK . '|\d{1,2}:\d{2}\W*$)/u', $line) === 1) {
                    return min($cut, $position);
                }
                $speaker = self::speaker($line);
                if ($speaker === null) {
                    continue;
                }
                if (isset($speakers[$speaker])) {
                    $cut = min($cut, $speakers[$speaker]);
                }
                $speakers[$speaker] ??= $runstart ?? $position;
                $turns += preg_match(self::TURN, $line) === 1 ? 1 : 0;
            }
            // Lists of the notes open each item with its topic and a colon: there only a repetition counts.
            if ($list || $turns === 0) {
                $runstart = null;
                continue;
            }
            if (!$known || $turns > 1 || $runstart !== null) {
                $cut = min($cut, $runstart ?? $position);
            }
            $runstart ??= $position;
        }
        return $cut;
    }

    /**
     * The speaker a line of a transcript would name: before a colon, or alone on the line.
     *
     * @param string $line Line of text.
     * @return string|null Folded name, or null when the line names nobody.
     */
    private static function speaker(string $line): ?string {
        if (preg_match(self::TURN, $line, $matches) === 1) {
            $name = $matches[1];
        } else if (preg_match('/^\p{L}[\p{L}\p{M}\p{N}\'’() -]*$/u', $line) === 1) {
            $name = $line;
        } else {
            return null;
        }
        return preg_match_all('/[^\s]+/u', $name) <= 5 ? recording_format::fold(trim($name)) : null;
    }

    /**
     * The lines of a block, as a reader sees them.
     *
     * @param DOMNode $block Block.
     * @return string[]
     */
    private static function lines(DOMNode $block): array {
        $html = $block->ownerDocument->saveHTML($block);
        $html = preg_replace('~<br\b[^>]*>|</(?:p|li|td|th|tr|dt|dd|h[1-6])>|<(?:ul|ol|table)\b[^>]*>~i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Non-breaking spaces are what Google Docs indents with.
        return array_values(array_filter(array_map(
            static fn(string $line): string => trim(str_replace("\u{00A0}", ' ', $line)),
            explode("\n", $text)
        ), static fn(string $line): bool => $line !== ''));
    }

    /**
     * Take the items that carry an e-mail address out of a list; any other block with one goes whole.
     *
     * @param DOMNode $block Block, changed in place.
     * @return bool Whether the block stays.
     */
    private static function without_addresses(DOMNode $block): bool {
        $hasaddress = static fn(DOMNode $node): bool => preg_match(
            '/mailto:|[\w.+-]+@[\w-]+(?:\.[\w-]+)+/iu',
            $node->ownerDocument->saveHTML($node)
        ) === 1;
        if ($block instanceof DOMElement && in_array($block->nodeName, ['ul', 'ol'], true)) {
            foreach (iterator_to_array($block->getElementsByTagName('li'), false) as $item) {
                // The innermost item only: its parent item may hold notes of its own.
                if ($item->getElementsByTagName('li')->length === 0 && $hasaddress($item)) {
                    $item->parentNode->removeChild($item);
                }
            }
        }
        return !$hasaddress($block);
    }

    /**
     * The fields to write with a new notes text, which no teacher has read yet.
     *
     * @param string $html Notes.
     * @param string|null $docid Google Doc id.
     * @return array Field => value of googlemeet_recordings.
     */
    public static function new_content(string $html, ?string $docid): array {
        return ['notestext' => $html, 'notesdocid' => $docid, 'notesreviewed' => 0];
    }

    /**
     * Version of a stored notes text, so that a release names the text the teacher read.
     *
     * @param string $notestext Stored googlemeet_recordings.notestext.
     * @return string
     */
    public static function version(string $notestext): string {
        return sha1($notestext);
    }

    /**
     * Whether students may read the notes of a recording they can open.
     *
     * @param stdClass $recording Row with notesreviewed.
     * @return bool
     */
    public static function is_visible_to_students(stdClass $recording): bool {
        return !ai_review::is_required() || !empty($recording->notesreviewed);
    }

    /**
     * Template context of the notes tab: nothing at all for a reader who may not have the notes.
     *
     * @param stdClass $recording Full recording row.
     * @param \context_module $context Module context.
     * @return array
     */
    public static function hub_context(stdClass $recording, \context_module $context): array {
        $canreview = has_capability(ai_review::CAPABILITY, $context);
        $notes = ($canreview || self::is_visible_to_students($recording)) ? self::only_notes($recording->notestext ?? '') : '';
        if ($notes === '') {
            return ['hasnotes' => false, 'notes' => '', 'notesreview' => false];
        }
        $review = $canreview && ai_review::is_required();
        return [
            'hasnotes' => true,
            'notes' => format_text($notes, FORMAT_HTML, ['context' => $context]),
            'notesreview' => $review,
            'notesreleased' => $review && !empty($recording->notesreviewed),
            'notesseen' => $review ? self::version((string)$recording->notestext) : '',
        ];
    }

    /**
     * Release the notes of a recording to students, or withdraw them, and log it.
     *
     * The caller checks the capability and that the recording belongs to the activity. Only the text the
     * teacher read is released; a withdrawal needs no such match. Nothing is written or logged when the
     * notes already are in the state asked for.
     *
     * @param int $recordingid googlemeet_recordings id.
     * @param \context_module $context Module context.
     * @param bool $release True to release, false to withdraw.
     * @param string $seen {@see self::version()} of the notes the teacher read.
     * @return array ['released' => bool the state now, 'changed' => bool the notes are not the ones read]
     * @throws \moodle_exception When another request holds the recording.
     */
    public static function review(int $recordingid, \context_module $context, bool $release, string $seen): array {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('mod_googlemeet')->get_lock('notes_review_' . $recordingid, 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            $row = $DB->get_record('googlemeet_recordings', ['id' => $recordingid], 'id, notestext, notesreviewed', MUST_EXIST);
            $current = (string)$row->notestext;
            if ($release && trim($current) === '') {
                return ['released' => false, 'changed' => false];
            }
            if ($release && !hash_equals(self::version($current), $seen)) {
                return ['released' => !empty($row->notesreviewed), 'changed' => true];
            }
            if ($release === !empty($row->notesreviewed)) {
                return ['released' => $release, 'changed' => false];
            }
            if ($release) {
                // The sync writes notes without this lock: the text is part of the condition of the write.
                $sametext = $DB->sql_compare_text('notestext', 1000000) . ' = ' . $DB->sql_compare_text(':notes', 1000000);
                $DB->set_field_select(
                    'googlemeet_recordings',
                    'notesreviewed',
                    1,
                    'id = :id AND ' . $sametext,
                    ['id' => $recordingid, 'notes' => $current]
                );
                if (!$DB->get_field('googlemeet_recordings', 'notesreviewed', ['id' => $recordingid])) {
                    return ['released' => false, 'changed' => true];
                }
            } else {
                $DB->set_field('googlemeet_recordings', 'notesreviewed', 0, ['id' => $recordingid]);
            }
            recording_notes_reviewed::create([
                'context' => $context,
                'objectid' => $recordingid,
                'other' => ['released' => $release],
            ])->trigger();
            return ['released' => $release, 'changed' => false];
        } finally {
            $lock->release();
        }
    }
}
