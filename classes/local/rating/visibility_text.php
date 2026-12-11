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

namespace mod_contribution\local\rating;

use mod_contribution\local\moderation\visibility;
use stdClass;

/**
 * Who sees what (SPEC 23.1, the owner's A1): the lines the rating page says, from the round's real settings, so a rater
 * knows that an honest split cannot be seen by the people rated. Each line follows a setting: the ratings (never shown
 * to other students), the justifications (teachers only, or the person rated without or with the rater's name), the
 * feedback (consolidated, in random order, without the rater's name, above the privacy minimum; or teachers only), the
 * evidence answers and the nominations (teachers only).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class visibility_text {
    /**
     * The lines for a round.
     *
     * @param stdClass $round The round.
     * @param bool $questions Whether the round asks evidence questions.
     * @return string[]
     */
    public static function lines(stdClass $round, bool $questions = false): array {
        $out = [get_string('whosees_ratings', 'mod_contribution')];
        $shown = visibility::of($round);
        if (($round->justify ?? 'none') !== 'none') {
            if (!empty($round->justifyprivate) || $shown === visibility::HIDDEN) {
                $out[] = get_string('whosees_justify_teachers', 'mod_contribution');
            } else {
                $out[] = get_string('whosees_justify_' . $shown, 'mod_contribution');
            }
        }
        $prompts = array_filter(explode(',', (string)($round->prompts ?? '')));
        if ($prompts || !empty($round->askwelldone)) {
            if ($shown === visibility::HIDDEN) {
                $out[] = get_string('whosees_feedback_teachers', 'mod_contribution');
            } else if ($shown === visibility::NAMED) {
                $out[] = get_string('whosees_feedback_named', 'mod_contribution');
            } else {
                $out[] = get_string('whosees_feedback_mixed', 'mod_contribution', max(1, (int)($round->feedbackmin ?? 1)));
            }
        }
        if ($questions) {
            $out[] = get_string('whosees_evidence', 'mod_contribution');
        }
        if (evidence::nominations_on($round)) {
            $out[] = get_string('whosees_nominations', 'mod_contribution');
        }
        return $out;
    }
}
