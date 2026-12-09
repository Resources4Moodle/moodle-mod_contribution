<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_contribution\local\moderation;

use mod_contribution\local\review\moderation;

/**
 * The word filter of the moderation queue (Section 12.2): the words that mark a comment, from the site's list and the
 * censor filter's (local\review\moderation::words()), found as whole words whatever their capitals, and a comment's
 * text with them highlighted.
 *
 * The words are found in the plain text before it is escaped, so a word never matches inside the markup of another
 * word's highlight; where two found words overlap, the one that starts first wins, then the longer one (a phrase over
 * a word inside it). A long list is split into several patterns, so no pattern grows past what PCRE compiles. The
 * page names the marked words in text too, so the highlight is never the only sign (accessibility).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class word_filter {
    /** @var int The most words one pattern holds. */
    const CHUNK = 200;

    /** @var string[] The words, lower case, longest first. */
    protected $words = [];

    /** @var string[] The patterns, each for up to CHUNK words. */
    protected $patterns = [];

    /**
     * Sets the filter up.
     *
     * @param string[]|null $words The words, or null for the site's (local\review\moderation::words()).
     */
    public function __construct(?array $words = null) {
        $clean = [];
        foreach ($words ?? moderation::words() as $word) {
            $word = \core_text::strtolower(trim((string)$word));
            if ($word !== '') {
                $clean[$word] = $word;
            }
        }
        $clean = array_values($clean);
        usort($clean, fn($a, $b) => \core_text::strlen($b) <=> \core_text::strlen($a) ?: strcmp($a, $b));
        $this->words = $clean;
        foreach (array_chunk($clean, self::CHUNK) as $chunk) {
            $alternatives = implode('|', array_map(fn($word) => preg_quote($word, '/'), $chunk));
            $this->patterns[] = '/(?<![\p{L}\p{N}])(' . $alternatives . ')(?![\p{L}\p{N}])/iu';
        }
    }

    /**
     * The words of the filter.
     *
     * @return string[] Lower case, longest first.
     */
    public function words(): array {
        return $this->words;
    }

    /**
     * Whether the filter has no words (nothing is ever marked).
     *
     * @return bool
     */
    public function is_empty(): bool {
        return !$this->patterns;
    }

    /**
     * The words of the filter a text holds, as whole words, ignoring capitals.
     *
     * @param string $text The text.
     * @return string[] The words found, lower case, in the order they first appear.
     */
    public function matches(string $text): array {
        $out = [];
        foreach ($this->spans($text) as $span) {
            $out[$span[2]] = $span[2];
        }
        return array_values($out);
    }

    /**
     * A text escaped for HTML, its line breaks kept, with the filter's words in mark elements.
     *
     * @param string $text The plain text.
     * @return string HTML.
     */
    public function highlight(string $text): string {
        $html = '';
        $position = 0;
        foreach ($this->spans($text) as [$offset, $length]) {
            $html .= s(substr($text, $position, $offset - $position)) . '<mark>' . s(substr($text, $offset, $length)) . '</mark>';
            $position = $offset + $length;
        }
        return nl2br($html . s(substr($text, $position)), false);
    }

    /**
     * Where the words are in a text, without overlaps: the word that starts first, then the longer one.
     *
     * @param string $text The text.
     * @return array[] [byte offset, byte length, the word in lower case], by offset. A text that is not valid UTF-8 has
     *     none (it is shown escaped, unmarked).
     */
    protected function spans(string $text): array {
        if ($text === '') {
            return [];
        }
        $all = [];
        foreach ($this->patterns as $pattern) {
            if (preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE)) {
                foreach ($found[1] as [$word, $offset]) {
                    $all[] = [(int)$offset, strlen($word), \core_text::strtolower($word)];
                }
            }
        }
        usort($all, fn($a, $b) => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);
        $out = [];
        $end = 0;
        foreach ($all as $span) {
            if ($span[0] >= $end) {
                $out[] = $span;
                $end = $span[0] + $span[1];
            }
        }
        return $out;
    }
}
