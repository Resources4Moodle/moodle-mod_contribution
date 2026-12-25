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
 * Who sees what: the lines the rating page says, from the round's real settings, so a rater knows that an honest split
 * cannot be seen by the people rated.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class visibility_text {
    /**
     * The lines for a rater's task: whether they can be asked why follows its method, settings and questions.
     *
     * @param task $task The task.
     * @return string[]
     */
    public static function for_task(task $task): array {
        $why = $task->method->confirms_flat($task->config) || ($task->questions && $task->method->proposes());
        $lines = self::lines($task->round, !empty($task->questions), $why);
        $lone = lone_rater::of($task);
        if ($lone->ofeveryone) {
            // Nobody else rates the people on this list: their results are not "made from everyone's ratings", nor is
            // feedback "mixed with everyone else's"; and team-mates know whose words these are however they are
            // written.
            $lines[0] = get_string('whosees_ratings_only', 'mod_contribution');
            $mixed = array_search(get_string('whosees_feedback_mixed_one', 'mod_contribution'), $lines, true);
            if ($mixed !== false) {
                $lines[$mixed] = get_string('whosees_feedback_only', 'mod_contribution');
            }
            $lines = array_values(array_diff($lines, $lone->ofteammates ? [get_string('whosees_words', 'mod_contribution')] : []));
        }
        return $lines;
    }

    /**
     * The lines for a round.
     *
     * @param stdClass $round The round.
     * @param bool $questions Whether the round asks evidence questions.
     * @param bool $why Whether a rater can be asked why: everyone (nearly) the same, or points far from their own
     *     answers.
     * @return string[]
     */
    public static function lines(stdClass $round, bool $questions = false, bool $why = false): array {
        $out = [get_string(
            anonymity::one_known_rater($round) ? 'whosees_ratings_lead' : 'whosees_ratings',
            'mod_contribution'
        )];
        if (\mod_contribution\local\round\round_settings::results_tell($round)) {
            // Hidden from the teachers too, by an order or on a scale: the results are what they see.
            $out[] = get_string('whosees_results_tell', 'mod_contribution');
        }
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
                $least = (int)($round->feedbackmin ?? 1);
                $out[] = $least > 1 ? get_string('whosees_feedback_mixed', 'mod_contribution', $least)
                    : get_string('whosees_feedback_mixed_one', 'mod_contribution');
            }
        }
        if (
            ($prompts || !empty($round->askwelldone) || ($round->justify ?? 'none') !== 'none')
                && ($round->anonymity ?? '') !== anonymity::VISIBLE
        ) {
            // The limit of every promise about comments: their own words.
            $out[] = get_string('whosees_words', 'mod_contribution');
        }
        if ($questions) {
            $out[] = get_string('whosees_evidence', 'mod_contribution');
        }
        if ($why) {
            // Teachers read what a rater writes then, by itself in a round that hides its raters from them too.
            $apart = \mod_contribution\local\review\itemised::guards($round);
            $out[] = get_string($apart ? 'whosees_lines_apart' : 'whosees_lines', 'mod_contribution');
        }
        if (evidence::nominations_on($round)) {
            $out[] = get_string('whosees_nominations', 'mod_contribution');
        }
        return $out;
    }
}
