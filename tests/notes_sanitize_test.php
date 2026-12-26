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

defined('MOODLE_INTERNAL') || die();

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for notes HTML sanitization.
 *
 * @package   mod_googlemeet
 * @category  test
 * @copyright 2026 PreparaOposiciones
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_googlemeet\client::class)]
final class notes_sanitize_test extends \advanced_testcase {
    /**
     * Invoke the private sanitize_notes_html() via reflection.
     *
     * @param string $html Raw Google Docs export.
     * @return string
     */
    private function sanitize(string $html): string {
        $client = new \ReflectionClass(client::class);
        $method = $client->getMethod('sanitize_notes_html');
        // The method reads no instance state, so the constructor can be skipped.
        $instance = $client->newInstanceWithoutConstructor();
        return $method->invoke($instance, $html);
    }

    /**
     * Script tags and their content are removed; the text survives.
     */
    public function test_strips_script_tags(): void {
        $this->resetAfterTest();
        $out = $this->sanitize('<html><body><p>Hola</p><script>alert(1)</script></body></html>');
        $this->assertStringContainsString('Hola', $out);
        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringNotContainsString('alert(1)', $out);
    }

    /**
     * Headings and lists survive the cleaning.
     */
    public function test_keeps_structure(): void {
        $this->resetAfterTest();
        $out = $this->sanitize('<html><body><h2>Temas</h2><ul><li>Punto A</li><li>Punto B</li></ul></body></html>');
        $this->assertStringContainsString('Punto A', $out);
        $this->assertStringContainsString('<li>', $out);
    }

    /**
     * Empty input gives an empty string.
     */
    public function test_empty_input_returns_empty(): void {
        $this->resetAfterTest();
        $this->assertSame('', $this->sanitize(''));
    }

    /**
     * The lines of cleaned notes, as a reader sees them.
     *
     * @param string $html Cleaned notes.
     * @return string[]
     */
    private static function lines(string $html): array {
        $text = html_entity_decode(strip_tags(preg_replace('~<br\b[^>]*>|</(?:p|li|h\d)>~i', "\n", $html)), ENT_QUOTES, 'UTF-8');
        return array_values(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
    }

    /**
     * Of a whole document of Google, the two sections of the notes are left and nothing after them.
     */
    public function test_a_whole_document_leaves_its_two_sections(): void {
        $out = $this->sanitize(file_get_contents(__DIR__ . '/fixtures/gemini_notes_pt_br.html'));
        $this->assertSame([
            'Resumo',
            'A turma comparou duas versões da Independência',
            'Fontes da época',
            'Ana Souza apresentou duas cartas e pediu que a turma apontasse as diferenças.',
            'Trabalho da semana',
            'Cada grupo escolhe uma carta e escreve uma página.',
            'Detalhes',
            'Duas cartas da Independência: Ana Souza leu as cartas e mostrou onde as versões se contradizem (00:00:01).',
        ], self::lines($out));
    }

    /**
     * Only the line that opens the tab of the transcript goes: a note that says what the top of the document says stays.
     */
    public function test_a_repeated_line_that_is_a_note_stays(): void {
        $top = '<h2>Class 7</h2><p>12 Mar 2026</p><p>Two letters compared</p>';
        $transcript = '<h2>Class 7 - Transcript</h2><h3>00:00:01</h3><p>Ana: Hello.</p>';

        $notes = '<h3>Summary</h3><p>Two letters compared</p>';
        $this->assertSame(['Summary', 'Two letters compared'], self::lines($this->sanitize($top . $notes . $transcript)));
        $this->assertSame(
            ['Summary', 'Two letters compared'],
            self::lines($this->sanitize("{$top}{$notes}<p>12 Mar 2026</p>{$transcript}"))
        );
        // Without a transcript no tab was opened.
        $this->assertSame(
            ['Summary', 'A text', 'Two letters compared'],
            self::lines($this->sanitize("{$top}<h3>Summary</h3><p>A text</p><p>Two letters compared</p>"))
        );
        // A last line said nowhere above is a note.
        $this->assertSame(
            ['Summary', 'A text', '19 Mar 2026'],
            self::lines($this->sanitize("{$top}<h3>Summary</h3><p>A text</p><p>19 Mar 2026</p>{$transcript}"))
        );
    }
}
