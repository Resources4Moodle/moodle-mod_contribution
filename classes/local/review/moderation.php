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

namespace mod_contribution\local\review;

/**
 * Moderation of the comments raters wrote (Section 12.2 as the owner changed it, M5-OI-2 and M6-D2): the store's
 * constants, the marked words, a rating's prompt answers and the history of its steps. The queue, the actions and the
 * counts are local\moderation (comments, queue, moderator), which read by round and write the same rows.
 *
 * A comment is what one submitted rating says about the person rated: its justification and its answers to the
 * round's prompts. A teacher never edits it: they approve it, or withhold it with a note. Approval is the default, so
 * a comment nobody acted on is shown as written once the results are released; a withheld comment is never shown,
 * and both the person rated and the rater see that it was withheld, with the note. Every action is kept (the full
 * history); the latest decides. Comments with words of the site's list (and of the censor filter's, when it is
 * installed) are marked for a teacher's look. Release is never blocked by comments waiting (M6-D3): its confirmation
 * names them. A teacher limited to their own groups moderates the comments about their teams' people.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moderation {
    /** @var string Approved: shown as written. */
    const APPROVE = 'approve';
    /** @var string Withheld with a note: not shown. */
    const WITHHOLD = 'withhold';
    /** @var string The moderated field: the whole comment of a rating. */
    const FIELD = 'comment';

    /** @var bool|null Whether the censor filter counts as installed, in a unit test only; null: as it is. */
    protected static $censorfortesting = null;

    /**
     * Makes the censor filter count as installed or not, for a unit test (no site here has it: core no longer ships
     * it); null for the site as it is.
     *
     * @param bool|null $installed Whether it counts as installed, or null.
     * @return void
     */
    public static function set_censor_for_testing(?bool $installed): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            // @codeCoverageIgnoreStart
            // Refuses outside unit tests; PHPUnit cannot reach it.
            throw new \coding_exception('Only for unit tests');
            // @codeCoverageIgnoreEnd
        }
        self::$censorfortesting = $installed;
    }

    /**
     * Whether the censor filter is installed.
     *
     * @return bool
     */
    protected static function censor_installed(): bool {
        return self::$censorfortesting ?? (\core_component::get_component_directory('filter_censor') !== null);
    }
    /**
     * The words that mark a comment: the site's list, and the censor filter's when that filter is installed and the
     * site uses its words.
     *
     * @return string[] Lower case, longest first.
     */
    public static function words(): array {
        $lists = [(string)get_config('mod_contribution', 'moderationwords')];
        $censor = get_config('mod_contribution', 'moderationcensor');
        if (($censor === false || !empty($censor)) && self::censor_installed()) {
            $own = (string)get_config('filter_censor', 'badwords');
            $lists[] = $own !== '' ? $own : (get_string_manager()->string_exists('badwords', 'filter_censor')
                ? get_string('badwords', 'filter_censor') : '');
        }
        $words = [];
        foreach ($lists as $list) {
            foreach (preg_split('/[,\r\n]+/', $list) as $word) {
                $word = \core_text::strtolower(trim($word));
                if ($word !== '') {
                    $words[$word] = $word;
                }
            }
        }
        usort($words, fn($a, $b) => \core_text::strlen($b) <=> \core_text::strlen($a) ?: strcmp($a, $b));
        return $words;
    }

    /**
     * The marked words a text holds, as whole words, ignoring capitals.
     *
     * @param string $text The text.
     * @param string[] $words The words (words()).
     * @return string[]
     */
    public static function matches(string $text, array $words): array {
        $found = [];
        foreach ($words as $word) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/iu', $text)) {
                $found[] = $word;
            }
        }
        return $found;
    }

    /**
     * A text with its marked words highlighted, escaped for HTML.
     *
     * @param string $text The text.
     * @param string[] $words The words.
     * @return string HTML.
     */
    public static function highlight(string $text, array $words): string {
        // The words are found in the plain text, so one word never matches inside another's mark element.
        return (new \mod_contribution\local\moderation\word_filter($words))->highlight($text);
    }

    /**
     * A rating's prompt answers, labelled (the answers left empty are left out).
     *
     * @param string $feedback The rating's feedback (JSON keyed by prompt).
     * @return array[] [{prompt, label, text}]
     */
    public static function answers(string $feedback): array {
        $answers = [];
        foreach (json_decode($feedback, true) ?: [] as $prompt => $text) {
            if (trim((string)$text) === '') {
                continue;
            }
            $key = 'prompt_' . clean_param((string)$prompt, PARAM_ALPHA);
            $answers[] = ['prompt' => (string)$prompt, 'label' => get_string_manager()->string_exists($key, 'mod_contribution')
                ? get_string($key, 'mod_contribution') : s($prompt), 'text' => (string)$text];
        }
        return $answers;
    }

    /**
     * The moderation history of some ratings, oldest first.
     *
     * @param int[] $ratingids The ratings.
     * @return array[] ratingid => [{action, note, usermodified, timecreated}]
     */
    public static function history_of(array $ratingids): array {
        global $DB;
        $out = [];
        // A thousand ratings a query at most: PostgreSQL refuses more than 65,535 parameters in one.
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ratingids))), 1000) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $rows = $DB->get_records_select(
                'contribution_moderation',
                "ratingid $in",
                $params,
                'timecreated, id',
                'id, ratingid, action, note, usermodified, timecreated'
            );
            foreach ($rows as $row) {
                $out[(int)$row->ratingid][] = $row;
            }
        }
        return $out;
    }

    /**
     * The ratings whose comment is withheld now (the latest action), among some.
     *
     * @param int[] $ratingids The ratings.
     * @return string[] ratingid => the teacher's note.
     */
    public static function withheld(array $ratingids): array {
        $out = [];
        foreach (self::history_of($ratingids) as $ratingid => $steps) {
            $latest = end($steps);
            if ($latest->action === self::WITHHOLD) {
                $out[$ratingid] = (string)$latest->note;
            }
        }
        return $out;
    }
}
